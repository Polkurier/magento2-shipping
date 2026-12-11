<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Controller\Adminhtml\Shipment;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Polkurier\Shipping\Api\Data\ShipmentDraft\PackInterface;
use Polkurier\Shipping\Api\Data\ShipmentDraftInterface;
use Polkurier\Shipping\Api\Data\ShipmentInterface;
use Polkurier\Shipping\Api\ShipmentManagementInterface;
use Polkurier\Shipping\Controller\Adminhtml\Address\Save as AddressSave;
use Polkurier\Shipping\Controller\Adminhtml\Bankaccount\Save as BankAccountSave;
use Polkurier\Shipping\Controller\Adminhtml\Packtemplate\Save as PackTemplateSave;
use Polkurier\Shipping\Controller\Adminhtml\ReadsPostDataTrait;
use Polkurier\Shipping\Model\Admin\FlashMessageCollectorFactory;
use Polkurier\Shipping\Model\Admin\UnverifiedBankAccountMessageFactory;
use Polkurier\Shipping\Model\Shipment\Draft\DraftHydrator;
use Polkurier\Shipping\Model\Shipment\OrderLoader;
use Polkurier\Shipping\Model\Shipment\Placement\CreateOrderMessageMapper;
use Polkurier\Shipping\Model\Shipment\Placement\ManualEntrySaver;
use Polkurier\Shipping\Model\Shipment\Placement\RejectedDraftStorage;

/**
 * Places the Polkurier order from the shipment form. Only an admin allowed to change the bank accounts
 * may type in a bank account number, and only one allowed to change the addresses may have cash on
 * delivery paid out by postal order to a sender typed in. Senders and parcels typed in are kept as
 * addresses or pack templates only if the admin is allowed to change that list.
 */
class Save extends Action implements HttpPostActionInterface
{
    use ReadsPostDataTrait;

    public const string ADMIN_RESOURCE = 'Magento_Sales::ship';
    public const string ROUTE = 'polkurier/shipment/save';

    public function __construct(
        Context $context,
        private readonly ShipmentManagementInterface $shipmentManagement,
        private readonly DraftHydrator $draftHydrator,
        private readonly RejectedDraftStorage $rejectedDraftStorage,
        private readonly ManualEntrySaver $manualEntrySaver,
        private readonly FlashMessageCollectorFactory $flashMessageCollectorFactory,
        private readonly OrderLoader $orderLoader,
        private readonly CreateOrderMessageMapper $createOrderMessageMapper,
        private readonly UnverifiedBankAccountMessageFactory $unverifiedBankAccountMessageFactory,
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $data = $this->getPostData();
        $orderId = (int)($data['order_id'] ?? 0);
        $draft = $this->draftHydrator->createFromArray($data);
        $allowed = self::getManualEntryPermissions($this->_authorization);
        if ($draft->isNewBankAccount() && !$allowed[ShipmentDraftInterface::FIELD_NEW_BANK_ACCOUNT]) {
            return $this->refuse($orderId, $draft, (string)BankAccountSave::describeTypingNotAllowed());
        }
        $order = $this->orderLoader->find($orderId);
        if ($order !== null && !$allowed[CreateOrderMessageMapper::FIELD_POSTAL_ORDER_TO_NEW_SENDER]
            && $this->createOrderMessageMapper->isPostalOrderToNewSender($draft, (int)$order->getStoreId())
        ) {
            return $this->refuse($orderId, $draft, (string)CreateOrderMessageMapper::describePostalOrderNotAllowed());
        }

        try {
            $shipment = $this->shipmentManagement->create($orderId, $this->keepOnlyAllowed($draft, $allowed));
        } catch (LocalizedException $e) {
            return $this->refuse($orderId, $draft, $e);
        }

        if ($shipment->getState() === ShipmentInterface::STATE_UNKNOWN) {
            $this->messageManager->addWarningMessage(__(
                'Polkurier did not confirm the order, so it may or may not have been placed. '
                . 'It\'s looked up in Polkurier automatically, and the order\'s Polkurier section shows the outcome. '
                . '(%1)',
                (string)$shipment->getLastError(),
            ));
        } else {
            // Placed, with what went wrong after, if anything (the Magento shipment, say), in one message.
            $this->flashMessageCollectorFactory->create()
                ->addSuccess(__(
                    'Polkurier order %1 placed. Waybills: %2.',
                    $shipment->getPolkurierNumber(),
                    \implode(', ', $shipment->getWaybills()) ?: (string)__('not issued yet'),
                ))
                ->addWarning((string)$shipment->getLastError())
                ->send($this->messageManager);
        }

        // Once it's placed, report what became of the entries typed in to be kept.
        $this->manualEntrySaver->takeOutcome()->send($this->messageManager);

        // To the placed shipment's page, whatever the outcome.
        return $this->resultRedirectFactory->create()->setPath('*/*/view', ['id' => $shipment->getId()]);
    }

    /**
     * What an admin may enter by hand on the shipment screens, by draft field: a bank account typed
     * in ({@see BankAccountSave::describeTypingNotAllowed()}), a postal order to a sender typed in
     * ({@see CreateOrderMessageMapper::FIELD_POSTAL_ORDER_TO_NEW_SENDER}), and keeping a sender, bank
     * account or parcel typed in, which needs the right to change that list.
     *
     * @return array<string, bool>
     */
    public static function getManualEntryPermissions(AuthorizationInterface $authorization): array
    {
        $bankAccounts = $authorization->isAllowed(BankAccountSave::ADMIN_RESOURCE);
        $addresses = $authorization->isAllowed(AddressSave::ADMIN_RESOURCE);

        return [
            ShipmentDraftInterface::FIELD_NEW_BANK_ACCOUNT => $bankAccounts,
            ShipmentDraftInterface::FIELD_KEEP_NEW_BANK_ACCOUNT => $bankAccounts,
            CreateOrderMessageMapper::FIELD_POSTAL_ORDER_TO_NEW_SENDER => $addresses,
            ShipmentDraftInterface::FIELD_KEEP_NEW_SENDER => $addresses,
            PackInterface::FIELD_KEEP_AS => $authorization->isAllowed(PackTemplateSave::ADMIN_RESOURCE),
        ];
    }

    /**
     * Back to the shipment form, which opens with the refused draft.
     *
     * @param LocalizedException|string $reason a refusal described for the merchant; one over
     *        unverified bank accounts is shown with links to the accounts
     */
    private function refuse(int $orderId, ShipmentDraftInterface $draft, LocalizedException|string $reason): Redirect
    {
        $message = $reason instanceof LocalizedException
            ? $this->unverifiedBankAccountMessageFactory->createMessage($reason)
            : null;
        if ($message !== null) {
            $this->messageManager->addMessage($message);
        } else {
            $this->messageManager->addErrorMessage(\is_string($reason) ? $reason : $reason->getMessage());
        }
        // Typed as a stored draft, as the screen reads one: a posted "0" is not a ticked box.
        $this->rejectedDraftStorage->keep(['order_id' => $orderId] + $this->draftHydrator->convertToArray($draft));

        return $this->resultRedirectFactory->create()->setPath('*/*/create', ['order_id' => $orderId]);
    }

    /**
     * The draft, no longer asking to keep what the admin may not change; a warning says so instead.
     *
     * @param array<string, bool> $allowed {@see getManualEntryPermissions()}
     */
    private function keepOnlyAllowed(ShipmentDraftInterface $draft, array $allowed): ShipmentDraftInterface
    {
        if ($draft->isNewSender() && $draft->isKeepingNewSender()
            && !$allowed[ShipmentDraftInterface::FIELD_KEEP_NEW_SENDER]
        ) {
            $draft->setKeepingNewSender(false);
            $this->messageManager->addWarningMessage(ManualEntrySaver::describeNotAllowed(
                $draft->getNewSenderName() ?: ManualEntrySaver::buildAddressName($draft->getNewSenderAddress()),
                __('Addresses'),
            ));
        }
        if (!$allowed[PackInterface::FIELD_KEEP_AS]) {
            foreach ($draft->getPacks() as $pack) {
                if ($pack->getKeepAs() !== '' && $pack->getTemplateId() === null) {
                    $this->messageManager->addWarningMessage(
                        ManualEntrySaver::describeNotAllowed($pack->getKeepAs(), __('Pack templates')),
                    );
                    $pack->setKeepAs('');
                }
            }
        }

        return $draft;
    }
}
