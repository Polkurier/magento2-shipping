<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Test\Unit\Model\PickupPoint;

use Magento\Checkout\Model\Session;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Polkurier\Shipping\Api\Data\CarrierConfigInterface;
use Polkurier\Shipping\Api\QuotePointRepositoryInterface;
use Polkurier\Shipping\Model\Carrier\CarrierCatalog;
use Polkurier\Shipping\Model\Carrier\CarrierFeatureResolver;
use Polkurier\Shipping\Model\CarrierConfig\CarrierConfigProvider;
use Polkurier\Shipping\Model\Config\ConfigProvider;
use Polkurier\Shipping\Model\PickupPoint\MapConfigProvider;
use Polkurier\Shipping\Model\PickupPoint\MapTokenProvider;
use Polkurier\Shipping\Model\QuotePoint;
use Polkurier\Webservice\Dto\Response\Carrier;
use Polkurier\Webservice\Dto\Response\Carrier\AdditionalData;
use Polkurier\Webservice\Dto\Response\Carrier\AdditionalData\PointsMap;
use Polkurier\Webservice\Enum\Courier\PointRequirementEnum;
use Polkurier\Webservice\Exception\ConnectionException;

#[CoversClass(MapConfigProvider::class)]
#[AllowMockObjectsWithoutExpectations]
class MapConfigProviderTest extends TestCase
{
    private bool $carrierOutage = false;

    /**
     * How many times the carrier list was asked for.
     */
    private int $carrierReads = 0;

    public function testAMethodNeedingAPointIsOfferedWithTheMapsToken(): void
    {
        $config = $this->createProvider('map-token')->getConfig()['pickupPoints'];

        self::assertSame('map-token', $config['token']);
        self::assertTrue(((array)$config['methods'])['INPOST_PACZKOMAT']['required']);
    }

    public function testWithoutATokenThePageAsksForOneWhenTheMapOpens(): void
    {
        $config = $this->createProvider('')->getConfig()['pickupPoints'];

        self::assertSame(
            ['', 0, 'https://shop.test/pickup-points/map/token/'],
            [$config['token'], $config['tokenExpires'], $config['tokenUrl']],
        );
        self::assertTrue(
            ((array)$config['methods'])['INPOST_PACZKOMAT']['required'],
            'Still asked for: the methods are offered only with a map.',
        );
    }

    public function testTheTokenComesWithWhenItRunsOut(): void
    {
        self::assertSame(1790014400, $this->createProvider('map-token')->getConfig()['pickupPoints']['tokenExpires']);
    }

    public function testTheChosenPointHasOneShapeForEveryCheckout(): void
    {
        $point = $this->createStub(QuotePoint::class);
        $point->method('getMethodCode')->willReturn('INPOST_PACZKOMAT');
        $point->method('getPointId')->willReturn('WAW195M');
        $point->method('getPointLabel')->willReturn('Krótka 5, Warszawa');
        $point->method('getPointCod')->willReturn(false);

        self::assertSame(
            ['method' => 'INPOST_PACZKOMAT', 'id' => 'WAW195M', 'label' => 'Krótka 5, Warszawa', 'cod' => false],
            $this->createProvider('map-token', $point)->getConfig()['pickupPoints']['selected'],
        );
        self::assertNull($this->createProvider('map-token')->getConfig()['pickupPoints']['selected']);
    }

    public function testTheMapsOwnSettingsSayNothingAboutPoints(): void
    {
        $settings = $this->createProvider('map-token')->getMapSettings();

        self::assertSame(['INPOST_PACZKOMAT' => ['providers' => ['inpost']]], (array)$settings['methods']);
        self::assertSame(['map-token', 'polkurier'], [$settings['token'], $settings['carrierCode']]);
        self::assertArrayNotHasKey('selected', $settings);
    }

    public function testWhenPolkurierCantBeAskedCheckoutHasNoMapAndItsAskedOnce(): void
    {
        $this->carrierOutage = true;

        $config = $this->createProvider('map-token')->getConfig()['pickupPoints'];

        self::assertSame([], (array)$config['methods']);
        self::assertSame('', $config['token']);
        self::assertSame(1, $this->carrierReads);
    }

    private function createProvider(string $token, ?QuotePoint $selected = null): MapConfigProvider
    {
        $config = $this->createStub(ConfigProvider::class);
        $config->method('isActive')->willReturn(true);
        $config->method('getMapPointFunctions')->willReturn([]);
        $carrierConfigs = $this->createStub(CarrierConfigProvider::class);
        $carrierConfigs->method('getActive')
            ->willReturn(['INPOST_PACZKOMAT' => $this->createStub(CarrierConfigInterface::class)]);
        $catalog = $this->createStub(CarrierCatalog::class);
        $catalog->method('getCarrier')->willReturnCallback(function (): Carrier {
            $this->carrierReads++;
            if ($this->carrierOutage) {
                throw new ConnectionException('Timed out');
            }

            return new Carrier('INPOST_PACZKOMAT', 'Paczkomat', false, new AdditionalData(
                pointsMap: new PointsMap(['inpost'], recipientPoint: PointRequirementEnum::Required),
            ));
        });
        $tokens = $this->createStub(MapTokenProvider::class);
        $tokens->method('getTokenWithExpiry')
            ->willReturn(['token' => $token, 'expires' => $token !== '' ? 1790014400 : 0]);
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturn('https://shop.test/pickup-points/map/token/');
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $session = $this->createStub(Session::class);
        $session->method('getQuoteId')->willReturn(5);
        $points = $this->createStub(QuotePointRepositoryInterface::class);
        $points->method('getForQuote')->willReturn($selected);

        return new MapConfigProvider(
            $config,
            $carrierConfigs,
            $catalog,
            new CarrierFeatureResolver(),
            $tokens,
            $points,
            $session,
            $storeManager,
            $url,
        );
    }
}
