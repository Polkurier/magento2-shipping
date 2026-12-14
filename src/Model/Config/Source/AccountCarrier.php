<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Model\Config\Source;

use Magento\Framework\Exception\LocalizedException;
use Polkurier\Shipping\Model\Carrier\CarrierCatalog;
use Polkurier\Shipping\Model\Carrier\CarrierNameProvider;

/**
 * Every carrier of the Polkurier account, for choosing the available carriers.
 * Empty until the account is configured and reachable.
 */
readonly class AccountCarrier extends AbstractOptions
{
    public function __construct(
        private CarrierCatalog $carrierCatalog,
    ) {}

    public function toArray(): array
    {
        try {
            $carriers = $this->carrierCatalog->getAccountCarriers();
        } catch (LocalizedException) {
            return [];
        }
        $options = [];
        foreach ($carriers as $code => $carrier) {
            $options[$code] = CarrierNameProvider::resolveName($carrier->name, $code);
        }

        return $options;
    }
}
