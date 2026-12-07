<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Model\PickupPoint;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Checkout\Model\Session;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Polkurier\Shipping\Api\Data\QuotePointInterface;
use Polkurier\Shipping\Api\QuotePointRepositoryInterface;
use Polkurier\Shipping\Controller\Map\Token;
use Polkurier\Shipping\Model\Carrier\CarrierCatalog;
use Polkurier\Shipping\Model\Carrier\CarrierFeatureResolver;
use Polkurier\Shipping\Model\Carrier\Polkurier;
use Polkurier\Shipping\Model\CarrierConfig\CarrierConfigProvider;
use Polkurier\Shipping\Model\Config\ConfigProvider;
use Polkurier\Webservice\Dto\Response\Carrier;
use Polkurier\Webservice\Enum\Courier\PointFunctionEnum;
use Polkurier\Webservice\Exception\Exception as PolkurierException;

/**
 * Tells the checkout which Polkurier methods deliver to a pickup point, and how to open the map.
 *
 * The map token comes with it when there is one, along with when it stops working; the page asks
 * tokenUrl for a fresh one when it has none or it's about to run out. Never breaks checkout: if
 * Polkurier cannot be asked, no method offers the map, and the server refuses an order that needed
 * a point without one.
 */
readonly class MapConfigProvider implements ConfigProviderInterface
{
    public function __construct(
        private ConfigProvider $configProvider,
        private CarrierConfigProvider $carrierConfigProvider,
        private CarrierCatalog $carrierCatalog,
        private CarrierFeatureResolver $carrierFeatureResolver,
        private MapTokenProvider $mapTokenProvider,
        private QuotePointRepositoryInterface $quotePointRepository,
        private Session $checkoutSession,
        private StoreManagerInterface $storeManager,
        private UrlInterface $url,
    ) {}

    /**
     * @return array{pickupPoints: array<string, mixed>}
     */
    public function getConfig(): array
    {
        $quoteId = (int)$this->checkoutSession->getQuoteId();

        return [
            'pickupPoints' => $this->getMapConfig($quoteId ? $this->quotePointRepository->getForQuote($quoteId) : null),
        ];
    }

    /**
     * The map's own settings, for any page that opens it (see the polkurier_points_map layout
     * handle): the token, where the map comes from and how it starts, the point filters, and the
     * point networks it shows for each method that delivers to a point. No method when Polkurier
     * can't be asked: the map isn't offered then.
     *
     * @return array<string, mixed>
     */
    public function getMapSettings(): array
    {
        return $this->buildMapSettings($this->getPointCarriers());
    }

    /**
     * What the regular checkout's point picker needs: the map's settings, and for each method that
     * delivers to a point whether it must and whether its carrier collects cash on delivery, with
     * the point already chosen.
     *
     * @param QuotePointInterface|null $point the point already chosen, if any
     *
     * @return array<string, mixed>
     */
    private function getMapConfig(?QuotePointInterface $point): array
    {
        $carriers = $this->getPointCarriers();
        $config = $this->buildMapSettings($carriers);
        foreach ($carriers as $code => $carrier) {
            $config['methods']->{$code} += [
                'required' => $this->carrierFeatureResolver->isRecipientPointRequired($carrier),
                'cod' => $this->carrierFeatureResolver->isCodAvailable($carrier),
            ];
        }

        return $config + [
            'selected' => $point === null ? null : [
                'method' => $point->getMethodCode(),
                'id' => $point->getPointId(),
                'label' => (string)$point->getPointLabel(),
                'cod' => $point->getPointCod(),
            ],
        ];
    }

    /**
     * @param array<string, Carrier> $carriers the carriers whose methods deliver to a point, by code
     *
     * @return array<string, mixed>
     */
    private function buildMapSettings(array $carriers): array
    {
        $storeId = (int)$this->storeManager->getStore()->getId();
        $methods = [];
        foreach ($carriers as $code => $carrier) {
            $methods[$code] = ['providers' => $this->carrierFeatureResolver->getPointProviders($carrier)];
        }
        // Without a token now, the page asks for one when the map is opened; methods that need a
        // point are only offered while there's a map ({@see \Polkurier\Shipping\Model\Carrier\RateCollector}).
        $token = $methods !== [] ? $this->mapTokenProvider->getTokenWithExpiry() : ['token' => '', 'expires' => 0];

        return [
            'methods' => (object)$methods,
            'token' => $token['token'],
            'tokenExpires' => $token['expires'],
            'tokenUrl' => $this->url->getUrl(Token::ROUTE),
            'baseUrl' => $this->configProvider->getMapUrl() . '/',
            'latitude' => $this->configProvider->getMapLatitude($storeId),
            'longitude' => $this->configProvider->getMapLongitude($storeId),
            'zoom' => $this->configProvider->getMapZoom($storeId),
            'showList' => $this->configProvider->shouldShowMapList($storeId),
            'showSearch' => $this->configProvider->shouldShowMapSearch($storeId),
            'functions' => \array_map(
                static fn(PointFunctionEnum $function): string => $function->value,
                $this->configProvider->getMapPointFunctions($storeId),
            ),
            // Shipping methods name the method's carrier after it: "polkurier_DPD".
            'carrierCode' => Polkurier::CODE,
        ];
    }

    /**
     * The carriers switched on whose methods deliver to a point, by code; none when Polkurier can't
     * be asked.
     *
     * @return array<string, Carrier>
     */
    private function getPointCarriers(): array
    {
        if (!$this->configProvider->isActive((int)$this->storeManager->getStore()->getId())) {
            return [];
        }
        $carriers = [];
        try {
            foreach ($this->carrierConfigProvider->getActive() as $code => $carrierConfig) {
                $carrier = $this->carrierCatalog->getCarrier($code);
                if ($carrier !== null && $this->carrierFeatureResolver->isRecipientPointAllowed($carrier)) {
                    $carriers[$code] = $carrier;
                }
            }
        } catch (PolkurierException) {
            return [];
        }

        return $carriers;
    }
}
