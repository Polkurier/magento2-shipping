<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Model\PickupPoint;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Polkurier\Shipping\Api\Data\QuotePointInterface;
use Polkurier\Shipping\Api\PickupPointManagementInterface;
use Polkurier\Shipping\Api\QuotePointRepositoryInterface;
use Polkurier\Shipping\Model\Carrier\CarrierCatalog;
use Polkurier\Shipping\Model\Carrier\CarrierFeatureResolver;
use Polkurier\Shipping\Model\Carrier\Polkurier;
use Polkurier\Shipping\Model\Config\ConfigProvider;
use Polkurier\Shipping\Model\QuotePointFactory;
use Polkurier\Shipping\Model\Sdk\ErrorMessageResolver;
use Polkurier\Webservice\Dto\Response\Carrier;
use Polkurier\Webservice\Dto\Response\CourierPoint;
use Polkurier\Webservice\Enum\Courier\PointFunctionEnum;
use Polkurier\Webservice\Enum\Courier\PointRequirementEnum;
use Polkurier\Webservice\Exception\Exception as PolkurierException;

/**
 * What the browser says about a point is not trusted: the point is looked up by its code, has to be
 * open and do what the map shows points for, and its label and whether it takes cash on delivery
 * come from that lookup. The single-address checkout's point is stored under address 0.
 */
readonly class PickupPointManagement implements PickupPointManagementInterface
{
    public function __construct(
        private CartRepositoryInterface $cartRepository,
        private QuotePointRepositoryInterface $quotePointRepository,
        private QuotePointFactory $quotePointFactory,
        private CarrierCatalog $carrierCatalog,
        private CarrierFeatureResolver $carrierFeatureResolver,
        private PointFinder $pointFinder,
        private ConfigProvider $configProvider,
        private ErrorMessageResolver $errorMessageResolver,
    ) {}

    public function selectPoint(
        int $cartId,
        string $shippingMethod,
        string $pointId,
        ?int $addressId = null,
    ): QuotePointInterface {
        $cart = $this->loadCart($cartId);
        $storedAddressId = $this->resolveAddressId($cart, $addressId);
        $carrierCode = Polkurier::extractMethodCode($shippingMethod);
        $pointId = \trim($pointId);
        if ($carrierCode === null) {
            throw new InputException(__('The selected delivery method doesn\'t deliver to pickup points.'));
        }
        if ($pointId === '') {
            throw new InputException(__('Choose a pickup point for the selected delivery method.'));
        }
        try {
            $carrier = $this->carrierCatalog->getCarrier($carrierCode);
            if ($carrier === null || !$this->carrierFeatureResolver->isRecipientPointAllowed($carrier)) {
                throw new InputException(__('The selected delivery method doesn\'t deliver to pickup points.'));
            }
            $point = $this->pointFinder->find($pointId, $carrierCode);
        } catch (PolkurierException) {
            // The point is kept by its code, to be checked when placed.
            $point = null;
        }
        if ($point === false) {
            throw new NoSuchEntityException(__('The chosen pickup point is not available. Choose another one.'));
        }
        if ($point !== null && !$this->isUsable($point, (int)$cart->getStoreId())) {
            throw new InputException(__('The chosen pickup point is not available. Choose another one.'));
        }

        $selected = $this->quotePointRepository->getForQuote($cartId, $storedAddressId)
            ?? $this->quotePointFactory->create()->setQuoteId($cartId)->setQuoteAddressId($storedAddressId);
        $selected->setMethodCode($carrierCode)
            ->setPointId($pointId)
            // Unknown unless Polkurier says: no label, and cash on delivery taken to be accepted.
            ->setPointLabel($point !== null ? \mb_substr(self::buildLabel($point), 0, 512) : null)
            ->setPointCod($point?->cod);
        $this->quotePointRepository->save($selected);

        return $selected;
    }

    public function clearPoint(int $cartId, ?int $addressId = null): void
    {
        $this->quotePointRepository->deleteForQuote(
            $cartId,
            $this->resolveAddressId($this->loadCart($cartId), $addressId),
        );
    }

    public function getSelectedPoint(int $cartId, string $shippingMethod, ?int $addressId = null): ?QuotePointInterface
    {
        $carrierCode = Polkurier::extractMethodCode($shippingMethod);
        if ($carrierCode === null) {
            return null;
        }
        $point = $this->quotePointRepository->getForQuote(
            $cartId,
            $this->resolveAddressId($this->loadCart($cartId), $addressId),
        );

        return $point !== null && $point->getMethodCode() === $carrierCode ? $point : null;
    }

    public function getPointRequirement(string $shippingMethod): PointRequirementEnum
    {
        $carrierCode = Polkurier::extractMethodCode($shippingMethod);
        $carrier = $carrierCode !== null ? $this->getCarrier($carrierCode) : null;

        return $carrier?->additionalData?->pointsMap->recipientPoint ?? PointRequirementEnum::None;
    }

    public function isCodRefused(QuotePointInterface $point): bool
    {
        if ($point->getPointCod() !== false) {
            return false;
        }
        $carrier = $this->getCarrier($point->getMethodCode());

        return $carrier !== null && $this->carrierFeatureResolver->isCodAvailable($carrier);
    }

    public function describePoint(QuotePointInterface $point): string
    {
        return PointDescriptionBuilder::formatPoint($point->getPointId(), $point->getPointLabel());
    }

    /**
     * The label a selected point is stored with: its name, when Polkurier gives one, and its address.
     */
    private static function buildLabel(CourierPoint $point): string
    {
        return \implode(', ', \array_filter([\trim($point->name), PointFinder::formatAddress($point)]));
    }

    /**
     * @throws LocalizedException when Polkurier can't be asked
     */
    private function getCarrier(string $carrierCode): ?Carrier
    {
        try {
            return $this->carrierCatalog->getCarrier($carrierCode);
        } catch (PolkurierException $e) {
            throw new LocalizedException($this->errorMessageResolver->createPhrase($e), $e);
        }
    }

    /**
     * @throws NoSuchEntityException
     */
    private function loadCart(int $cartId): Quote
    {
        $cart = $this->cartRepository->get($cartId);
        if (!$cart instanceof Quote) {
            throw new NoSuchEntityException(__('The cart %1 doesn\'t exist.', $cartId));
        }

        return $cart;
    }

    /**
     * The address the cart's point is stored under: 0 for the single-address checkout. Magento's
     * mark of a multi-address cart isn't asked: it can outlast the multi-address checkout until the
     * one-page checkout's shipping step is saved.
     *
     * @throws NoSuchEntityException when the address isn't one of the cart's shipping addresses
     */
    private function resolveAddressId(Quote $cart, ?int $addressId): int
    {
        if ($addressId === null) {
            return 0;
        }
        foreach ($cart->getAllShippingAddresses() as $address) {
            if ((int)$address->getId() === $addressId) {
                return $addressId;
            }
        }
        throw new NoSuchEntityException(__('The cart has no shipping address %1.', $addressId));
    }

    /**
     * Whether the point is open and does everything the map is set to show points for, such as
     * handing out parcels.
     */
    private function isUsable(CourierPoint $point, int $storeId): bool
    {
        if (!$point->available) {
            return false;
        }
        $functions = \array_map(
            static fn(PointFunctionEnum $function): string => $function->value,
            $point->functions,
        );
        foreach ($this->configProvider->getMapPointFunctions($storeId) as $required) {
            if (!\in_array($required->value, $functions, true)) {
                return false;
            }
        }

        return true;
    }
}
