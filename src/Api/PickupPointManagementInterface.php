<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Api;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Polkurier\Shipping\Api\Data\QuotePointInterface;
use Polkurier\Webservice\Enum\Courier\PointRequirementEnum;

/**
 * The pickup point a customer selects at checkout for a shipping method, such as "polkurier_DPD".
 *
 * A cart's point belongs to a shipping address: $addressId names one of the cart's shipping
 * addresses, as in the multi-address checkout; null stands for the single-address checkout's point,
 * whether or not Magento still marks the cart multi-address.
 *
 * @api
 */
interface PickupPointManagementInterface
{
    /**
     * Checks the point with Polkurier (it exists, is open and serves the method's carrier) and
     * stores it, with its name and address as the label. When Polkurier can't be asked, the point
     * is stored by its code alone, with no label.
     *
     * @param int $cartId
     * @param string $shippingMethod
     * @param string $pointId
     * @param int|null $addressId
     *
     * @return \Polkurier\Shipping\Api\Data\QuotePointInterface the point as stored
     * @throws NoSuchEntityException when the cart, the address or the point doesn't exist
     * @throws InputException when the method doesn't deliver to points, no point is given, or the point
     *     can't be used
     */
    public function selectPoint(
        int $cartId,
        string $shippingMethod,
        string $pointId,
        ?int $addressId = null,
    ): QuotePointInterface;

    /**
     * @param int $cartId
     * @param int|null $addressId
     *
     * @return void
     * @throws NoSuchEntityException when the cart or the address doesn't exist
     */
    public function clearPoint(int $cartId, ?int $addressId = null): void;

    /**
     * @param int $cartId
     * @param string $shippingMethod
     * @param int|null $addressId
     *
     * @return \Polkurier\Shipping\Api\Data\QuotePointInterface|null the stored point when it was
     *     selected for that method
     * @throws NoSuchEntityException when the cart or the address doesn't exist
     */
    public function getSelectedPoint(int $cartId, string $shippingMethod, ?int $addressId = null): ?QuotePointInterface;

    /**
     * Whether the method delivers to a pickup point, and whether it must. Methods of other carriers
     * don't.
     *
     * @param string $shippingMethod
     *
     * @return \Polkurier\Webservice\Enum\Courier\PointRequirementEnum
     * @throws LocalizedException when Polkurier can't be asked; checkout goes on without the answer
     */
    public function getPointRequirement(string $shippingMethod): PointRequirementEnum;

    /**
     * Whether the point doesn't take cash on delivery although its carrier collects it.
     *
     * @param \Polkurier\Shipping\Api\Data\QuotePointInterface $point
     *
     * @return bool
     * @throws LocalizedException when Polkurier can't be asked
     */
    public function isCodRefused(QuotePointInterface $point): bool;

    /**
     * The point's code, followed by its label in parentheses when it has one.
     *
     * @param \Polkurier\Shipping\Api\Data\QuotePointInterface $point
     *
     * @return string
     */
    public function describePoint(QuotePointInterface $point): string;
}
