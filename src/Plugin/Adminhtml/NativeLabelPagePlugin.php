<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Plugin\Adminhtml;

use Magento\Backend\App\Action;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Model\Order\Shipment;
use Magento\Shipping\Controller\Adminhtml\Order\Shipment\CreateLabel;
use Magento\Shipping\Model\Shipping\LabelGenerator;
use Polkurier\Shipping\Api\Data\ShipmentDraft\PackInterface;
use Polkurier\Shipping\Api\Data\ShipmentDraftInterface;
use Polkurier\Shipping\Controller\Adminhtml\Bankaccount\Save as BankAccountSave;
use Polkurier\Shipping\Controller\Adminhtml\Shipment\Save as ShipmentSave;
use Polkurier\Shipping\Model\Carrier\Polkurier;
use Polkurier\Shipping\Model\Shipment\Native\NativeLabelPackageMapper;
use Polkurier\Shipping\Model\Shipment\Native\NativeLabelService;
use Polkurier\Shipping\Model\Shipment\OrderLoader;
use Polkurier\Shipping\Model\Shipment\Placement\ManualEntrySaver;

/**
 * What Magento's shipment pages know and the label flow needs, for orders placed with a Polkurier
 * method ({@see NativeLabelService}):
 *
 * - the options posted with the label request, and what the admin may enter by hand, put on the
 *   Magento shipment for the carrier ({@see LabelGenerator::create()}, which has both); a postal
 *   order to a sender typed in is refused there, on the draft as it's placed;
 * - the permissions behind the label, on Magento's {@see \Magento\Shipping\Controller\Adminhtml\Order\Shipment\Save}
 *   (with a label) and {@see CreateLabel} (a label for a shipment made without one, given by its
 *   id). Both answer the packaging window in JSON and check only Magento's own permissions. Asking
 *   for the label places a Polkurier order, so it needs the permission to place them. A bank
 *   account number typed in needs the permission to change the bank accounts. Without the
 *   permission to change the addresses or the pack templates, keeping the sender or a package
 *   typed in is dropped, with a warning;
 * - after either, what became of the entries typed in to be kept ({@see ManualEntrySaver}).
 */
readonly class NativeLabelPagePlugin
{
    public function __construct(
        private OrderLoader $orderLoader,
        private ManualEntrySaver $manualEntrySaver,
        private ShipmentRepositoryInterface $shipmentRepository,
        private AuthorizationInterface $authorization,
        private ManagerInterface $messageManager,
        private JsonFactory $jsonFactory,
    ) {}

    public function aroundExecute(Action $subject, callable $proceed): mixed
    {
        $request = $subject->getRequest();
        $data = (array)$request->getParam('shipment', []);
        $labelAsked = $subject instanceof CreateLabel || !empty($data['create_shipping_label']);
        if (!$labelAsked || $this->orderLoader->findForPolkurier($this->getOrderId($request)) === null) {
            return $proceed();
        }
        if (!$this->authorization->isAllowed(ShipmentSave::ADMIN_RESOURCE)) {
            return $this->jsonFactory->create()->setData([
                'error' => true,
                'message' => (string)__('You are not allowed to place Polkurier orders.'),
            ]);
        }
        $allowed = ShipmentSave::getManualEntryPermissions($this->authorization);
        $options = (array)$request->getParam(NativeLabelService::OPTIONS_PARAM, []);
        // The options are laid over the order's defaults, which choose to type an account in when
        // there is none: a number posted without that choice is typed in as well.
        $choice = $options[ShipmentDraftInterface::FIELD_COD_BANK_ACCOUNT_ID] ?? '';
        $numberTypedIn = $choice === ShipmentDraftInterface::NEW
            || \trim((string)($options[ShipmentDraftInterface::FIELD_NEW_BANK_ACCOUNT_NUMBER] ?? '')) !== '';
        if ($numberTypedIn && !$allowed[ShipmentDraftInterface::FIELD_NEW_BANK_ACCOUNT]) {
            return $this->jsonFactory->create()->setData([
                'error' => true,
                'message' => (string)BankAccountSave::describeTypingNotAllowed(),
            ]);
        }
        if (!$allowed[ShipmentDraftInterface::FIELD_KEEP_NEW_SENDER]) {
            $request->setParams([NativeLabelService::OPTIONS_PARAM => $this->removeKeepNewSender($options)]);
        }
        if (!$allowed[PackInterface::FIELD_KEEP_AS]) {
            $request->setParams(['packages' => $this->removeKeepAs((array)$request->getParam('packages', []))]);
        }
        $result = $proceed();
        $this->manualEntrySaver->takeOutcome()->send($this->messageManager);

        return $result;
    }

    public function beforeCreate(LabelGenerator $subject, Shipment $shipment, RequestInterface $request): null
    {
        $options = $request->getParam(NativeLabelService::OPTIONS_PARAM);
        if (Polkurier::isOrderOf($shipment->getOrder())) {
            if (\is_array($options)) {
                $shipment->setData(NativeLabelService::FIELD_OPTIONS, $options);
            }
            $shipment->setData(
                NativeLabelService::FIELD_ALLOWED_ENTRIES,
                ShipmentSave::getManualEntryPermissions($this->authorization),
            );
        }

        return null;
    }

    private function getOrderId(RequestInterface $request): int
    {
        $orderId = (int)$request->getParam('order_id');
        $shipmentId = (int)$request->getParam('shipment_id');
        if ($orderId > 0 || $shipmentId <= 0) {
            return $orderId;
        }
        try {
            return (int)$this->shipmentRepository->get($shipmentId)->getOrderId();
        } catch (NoSuchEntityException) {
            // Magento's action reports the missing shipment.
            return 0;
        }
    }

    /**
     * @param array<string, mixed> $options as the shipment page posts them
     *
     * @return array<string, mixed>
     */
    private function removeKeepNewSender(array $options): array
    {
        $kept = \filter_var($options[ShipmentDraftInterface::FIELD_KEEP_NEW_SENDER] ?? false, \FILTER_VALIDATE_BOOLEAN);
        if (!$kept) {
            return $options;
        }
        $options[ShipmentDraftInterface::FIELD_KEEP_NEW_SENDER] = '';
        if (($options[ShipmentDraftInterface::FIELD_SENDER_ADDRESS_ID] ?? '') === ShipmentDraftInterface::NEW) {
            $address = \array_map(
                static fn(string $key): string => \trim((string)($options[$key] ?? '')),
                ShipmentDraftInterface::NEW_SENDER_FIELDS,
            );
            $this->messageManager->addWarningMessage(ManualEntrySaver::describeNotAllowed(
                \trim((string)($options[ShipmentDraftInterface::FIELD_NEW_SENDER_NAME] ?? ''))
                    ?: ManualEntrySaver::buildAddressName($address),
                __('Addresses'),
            ));
        }

        return $options;
    }

    /**
     * @param array<int|string, mixed> $packages as Magento posts them
     *
     * @return array<int|string, mixed>
     */
    private function removeKeepAs(array $packages): array
    {
        foreach ($packages as $key => $package) {
            $name = \is_array($package)
                ? \trim((string)($package['params'][NativeLabelPackageMapper::KEEP_AS_PARAM] ?? ''))
                : '';
            if ($name === '') {
                continue;
            }
            unset($packages[$key]['params'][NativeLabelPackageMapper::KEEP_AS_PARAM]);
            $this->messageManager->addWarningMessage(ManualEntrySaver::describeNotAllowed($name, __('Pack templates')));
        }

        return $packages;
    }
}
