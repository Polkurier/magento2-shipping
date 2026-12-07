<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Plugin\Quote;

use Magento\Quote\Api\Data\ShippingMethodExtensionFactory;
use Magento\Quote\Api\Data\ShippingMethodInterface;
use Magento\Quote\Model\Cart\ShippingMethodConverter;
use Magento\Store\Model\StoreManagerInterface;
use Polkurier\Shipping\Api\CarrierLogoProviderInterface;
use Polkurier\Shipping\Model\Carrier\Polkurier;

/**
 * Adds the carrier's logo to each of the module's shipping methods, as the "method_logo"
 * extension attribute, for checkout to show next to the method name.
 */
readonly class ShippingMethodLogoPlugin
{
    public function __construct(
        private ShippingMethodExtensionFactory $extensionFactory,
        private CarrierLogoProviderInterface $carrierLogoProvider,
        private StoreManagerInterface $storeManager,
    ) {}

    /**
     * @param \Magento\Quote\Model\Quote\Address\Rate $rateModel
     * @param string $quoteCurrencyCode
     */
    public function afterModelToDataObject(
        ShippingMethodConverter $subject,
        ShippingMethodInterface $result,
        $rateModel,
        $quoteCurrencyCode,
    ): ShippingMethodInterface {
        if ($result->getCarrierCode() !== Polkurier::CODE || !$result->getMethodCode()) {
            return $result;
        }
        $store = $rateModel->getAddress()?->getQuote()?->getStore() ?? $this->storeManager->getStore();
        $logo = $this->carrierLogoProvider->getLogoUrl(
            Polkurier::buildShippingMethod((string)$result->getMethodCode()),
            (int)$store->getId(),
        );
        if ($logo === null) {
            return $result;
        }
        $extension = $result->getExtensionAttributes() ?? $this->extensionFactory->create();
        $extension->setMethodLogo($logo);

        return $result->setExtensionAttributes($extension);
    }
}
