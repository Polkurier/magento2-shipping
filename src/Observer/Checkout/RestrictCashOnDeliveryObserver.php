<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Observer\Checkout;

use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Polkurier\Shipping\Api\PickupPointManagementInterface;
use Polkurier\Shipping\Model\Carrier\CarrierCatalog;
use Polkurier\Shipping\Model\Carrier\CarrierFeatureResolver;
use Polkurier\Shipping\Model\Carrier\Polkurier;
use Polkurier\Shipping\Model\Config\ConfigProvider;
use Polkurier\Webservice\Exception\Exception as PolkurierException;

/**
 * Turns cash-on-delivery payment off when the chosen Polkurier carrier, or the chosen pickup point,
 * cannot collect it. When Polkurier cannot be asked, or doesn't say whether the point takes cash,
 * payment is left as it is.
 *
 * Event: payment_method_is_active
 */
readonly class RestrictCashOnDeliveryObserver implements ObserverInterface
{
    public function __construct(
        private ConfigProvider $configProvider,
        private CarrierCatalog $carrierCatalog,
        private CarrierFeatureResolver $carrierFeatureResolver,
        private PickupPointManagementInterface $pickupPointManagement,
    ) {}

    public function execute(Observer $observer): void
    {
        /** @var DataObject $result */
        $result = $observer->getEvent()->getData('result');
        /** @var MethodInterface $method */
        $method = $observer->getEvent()->getData('method_instance');
        /** @var CartInterface|null $quote */
        $quote = $observer->getEvent()->getData('quote');
        if ($quote === null || !$result->getData('is_available')) {
            return;
        }
        $storeId = (int)$quote->getStoreId();
        if (!\in_array($method->getCode(), $this->configProvider->getCodPaymentMethods($storeId), true)) {
            return;
        }
        if (!$quote instanceof Quote) {
            return;
        }
        foreach ($this->getDeliveries($quote) as [$shippingMethod, $addressId]) {
            if (!$this->isCollectingCod($quote, $shippingMethod, $addressId)) {
                $result->setData('is_available', false);

                return;
            }
        }
    }

    /**
     * The Polkurier deliveries of the cart: one, or one per address in multi-address checkout.
     *
     * @return array<int, array{string, int|null}> shipping method and the address in multi-address
     *     checkout, else null
     */
    private function getDeliveries(Quote $quote): array
    {
        if (!$quote->getIsMultiShipping()) {
            $method = (string)$quote->getShippingAddress()->getShippingMethod();

            return Polkurier::extractMethodCode($method) !== null ? [[$method, null]] : [];
        }
        $deliveries = [];
        foreach ($quote->getAllShippingAddresses() as $address) {
            $method = (string)$address->getShippingMethod();
            if (Polkurier::extractMethodCode($method) !== null) {
                $deliveries[] = [$method, (int)$address->getId()];
            }
        }

        return $deliveries;
    }

    /**
     * Whether the delivery's carrier, and its pickup point if any, collect cash on delivery.
     */
    private function isCollectingCod(Quote $quote, string $shippingMethod, ?int $addressId): bool
    {
        try {
            $carrier = $this->carrierCatalog->getCarrier((string)Polkurier::extractMethodCode($shippingMethod));
            if ($carrier === null || !$this->carrierFeatureResolver->isCodAvailable($carrier)) {
                return false;
            }
            $point = $this->pickupPointManagement->getSelectedPoint((int)$quote->getId(), $shippingMethod, $addressId);

            return $point === null || !$this->pickupPointManagement->isCodRefused($point);
        } catch (PolkurierException|LocalizedException) {
            // Polkurier's failure is logged where it happened; a cart not saved yet has no point.
            return true;
        }
    }
}
