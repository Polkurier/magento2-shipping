<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Observer\Checkout;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Polkurier\Shipping\Api\PickupPointManagementInterface;
use Polkurier\Webservice\Enum\Courier\PointRequirementEnum;

/**
 * Refuses to place an order whose delivery method needs a pickup point when none was selected for
 * that method, whatever route the order came in by. When Polkurier can't be asked, the order goes
 * through rather than being lost.
 *
 * Event: sales_model_service_quote_submit_before
 */
readonly class ValidatePickupPointObserver implements ObserverInterface
{
    public function __construct(
        private PickupPointManagementInterface $pickupPointManagement,
    ) {}

    /**
     * @throws LocalizedException
     */
    public function execute(Observer $observer): void
    {
        /** @var Quote $quote */
        $quote = $observer->getEvent()->getData('quote');
        if ($quote->isVirtual()) {
            return;
        }
        $shippingMethod = (string)$quote->getShippingAddress()->getShippingMethod();
        try {
            $requirement = $this->pickupPointManagement->getPointRequirement($shippingMethod);
        } catch (LocalizedException) {
            return;
        }
        if ($requirement === PointRequirementEnum::Required
            && $this->pickupPointManagement->getSelectedPoint((int)$quote->getId(), $shippingMethod) === null
        ) {
            throw new InputException(__('Choose a pickup point for the selected delivery method.'));
        }
    }
}
