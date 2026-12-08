<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Api;

/**
 * The logos the merchant uploaded for the account's carriers, shown next to the shipping methods.
 *
 * @api
 */
interface CarrierLogoProviderInterface
{
    /**
     * @param string $shippingMethod e.g. "polkurier_DPD"
     * @param int|null $storeId the current store when null
     *
     * @return string|null null for a method without a logo, or of another carrier
     */
    public function getLogoUrl(string $shippingMethod, ?int $storeId = null): ?string;
}
