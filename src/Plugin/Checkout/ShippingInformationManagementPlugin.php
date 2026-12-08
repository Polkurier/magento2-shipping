<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Plugin\Checkout;

use Magento\Checkout\Api\Data\ShippingInformationInterface;
use Magento\Checkout\Api\ShippingInformationManagementInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Polkurier\Shipping\Api\PickupPointManagementInterface;
use Polkurier\Webservice\Enum\Courier\PointRequirementEnum;

/**
 * Takes the pickup point chosen in checkout along with the shipping method: selects it, or clears
 * the one selected before when the method delivers to the door.
 */
readonly class ShippingInformationManagementPlugin
{
    public function __construct(
        private PickupPointManagementInterface $pickupPointManagement,
    ) {}

    /**
     * @return array{0: int, 1: ShippingInformationInterface}
     * @throws InputException
     * @throws NoSuchEntityException
     */
    public function beforeSaveAddressInformation(
        ShippingInformationManagementInterface $subject,
        mixed $cartId,
        ShippingInformationInterface $addressInformation,
    ): array {
        $cartId = (int)$cartId;
        $shippingMethod = $addressInformation->getShippingCarrierCode() . '_'
            . $addressInformation->getShippingMethodCode();
        $pointId = \trim((string)$addressInformation->getExtensionAttributes()?->getPickupPointId());
        try {
            $requirement = $this->pickupPointManagement->getPointRequirement($shippingMethod);
        } catch (LocalizedException) {
            // Polkurier can't be asked. Checkout goes on: a point sent is kept by its code, and none
            // is asked for.
            $requirement = null;
        }

        if ($pointId !== '' && $requirement !== PointRequirementEnum::None) {
            $this->pickupPointManagement->selectPoint($cartId, $shippingMethod, $pointId);
        } elseif ($requirement === PointRequirementEnum::Required) {
            throw new InputException(__('Choose a pickup point for the selected delivery method.'));
        } else {
            $this->pickupPointManagement->clearPoint($cartId);
        }

        return [$cartId, $addressInformation];
    }
}
