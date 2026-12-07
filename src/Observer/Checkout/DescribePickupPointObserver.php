<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Observer\Checkout;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Polkurier\Shipping\Api\PickupPointManagementInterface;
use Polkurier\Shipping\Logger\Logger;
use Polkurier\Shipping\Model\PickupPoint\PointDescriptionBuilder;

/**
 * Adds the pickup point selected in checkout to the shipping description of the order being
 * placed, before it's saved and its e-mail sent (see {@see PointDescriptionBuilder}). A failure is
 * logged: the order goes through as it is, with the point still copied to it.
 *
 * Event: sales_model_service_quote_submit_before
 */
readonly class DescribePickupPointObserver implements ObserverInterface
{
    public function __construct(
        private PickupPointManagementInterface $pickupPointManagement,
        private PointDescriptionBuilder $pointDescriptionBuilder,
        private Logger $logger,
    ) {}

    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('order');
        $quote = $observer->getEvent()->getData('quote');
        if (!$order instanceof Order || !$quote instanceof Quote) {
            return;
        }
        try {
            $point = $this->pickupPointManagement->getSelectedPoint(
                (int)$quote->getId(),
                (string)$order->getShippingMethod(),
            );
            if ($point !== null) {
                $order->setShippingDescription($this->pointDescriptionBuilder->describe(
                    (string)$order->getShippingDescription(),
                    $point->getPointId(),
                    $point->getPointLabel(),
                ));
            }
        } catch (\Throwable $e) {
            $this->logger->error('Pickup point not added to the shipping description', [
                'order' => $order->getIncrementId(),
                'exception' => $e,
            ]);
        }
    }
}
