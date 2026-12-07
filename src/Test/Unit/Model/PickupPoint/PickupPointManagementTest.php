<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Test\Unit\Model\PickupPoint;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Polkurier\Shipping\Api\QuotePointRepositoryInterface;
use Polkurier\Shipping\Model\Carrier\CarrierCatalog;
use Polkurier\Shipping\Model\Carrier\CarrierFeatureResolver;
use Polkurier\Shipping\Model\Config\ConfigProvider;
use Polkurier\Shipping\Model\PickupPoint\PickupPointManagement;
use Polkurier\Shipping\Model\PickupPoint\PointDescriptionBuilder;
use Polkurier\Shipping\Model\PickupPoint\PointFinder;
use Polkurier\Shipping\Model\QuotePoint;
use Polkurier\Shipping\Model\QuotePointFactory;
use Polkurier\Shipping\Model\Sdk\ErrorMessageResolver;
use Polkurier\Webservice\Dto\Response\Carrier;
use Polkurier\Webservice\Dto\Response\Carrier\AdditionalData;
use Polkurier\Webservice\Dto\Response\Carrier\AdditionalData\Cod;
use Polkurier\Webservice\Dto\Response\Carrier\AdditionalData\PointsMap;
use Polkurier\Webservice\Dto\Response\CourierPoint;
use Polkurier\Webservice\Enum\Courier\PointFunctionEnum;
use Polkurier\Webservice\Enum\Courier\PointRequirementEnum;
use Polkurier\Webservice\Exception\ConnectionException;

#[CoversClass(PickupPointManagement::class)]
#[CoversClass(PointFinder::class)]
#[CoversClass(PointDescriptionBuilder::class)]
#[AllowMockObjectsWithoutExpectations]
class PickupPointManagementTest extends TestCase
{
    private ?QuotePoint $saved = null;

    /**
     * @var string[] the cart and address ids of the points taken away
     */
    private array $deleted = [];

    /**
     * @var string|null the carrier the point stored for the cart was selected for
     */
    private ?string $stored = null;

    private ?PointRequirementEnum $requirement = PointRequirementEnum::Required;

    private bool $carrierCollectsCod = true;

    private bool $multiAddress = false;

    private bool $carrierOutage = false;

    private bool $pointOutage = false;

    public function testAnOpenPointThatHandsOutParcelsIsStoredWithItsNameAndAddress(): void
    {
        $selected = $this->createManagement(new CourierPoint(
            'WAW195M',
            name: 'Żabka',
            available: true,
            functions: [PointFunctionEnum::Collect, PointFunctionEnum::Send],
            address: '00-001 Warszawa, Krótka 5',
        ))->selectPoint(5, 'polkurier_DHL_POINT', ' WAW195M ');

        self::assertSame($this->saved, $selected);
        self::assertSame(['DHL_POINT', 'WAW195M'], [$selected->getMethodCode(), $selected->getPointId()]);
        self::assertSame('Żabka, 00-001 Warszawa, Krótka 5', $selected->getPointLabel());
        self::assertSame([5, 0], [$selected->getQuoteId(), $selected->getQuoteAddressId()]);
    }

    public function testAPointWithoutANameOrAddressLineIsLabelledByItsStreetAndTown(): void
    {
        $this->createManagement(new CourierPoint(
            'WAW195M',
            city: 'Warszawa',
            zip: '00-001',
            street: 'Krótka 5',
            available: true,
            functions: [PointFunctionEnum::Collect],
        ))->selectPoint(5, 'polkurier_INPOST_PACZKOMAT', 'WAW195M');

        self::assertSame('Krótka 5, 00-001 Warszawa', $this->saved?->getPointLabel());
    }

    public function testAClosedPointOrOneThatOnlyTakesParcelsInIsRefused(): void
    {
        foreach ([
            'closed' => new CourierPoint('WAW195M', available: false, functions: [PointFunctionEnum::Collect]),
            'parcels in only' => new CourierPoint('WAW01N', available: true, functions: [PointFunctionEnum::Send]),
        ] as $case => $point) {
            try {
                $this->createManagement($point)->selectPoint(5, 'polkurier_INPOST_PACZKOMAT', $point->id);
                self::fail($case);
            } catch (InputException) {
            }
        }
        self::assertNull($this->saved);
    }

    public function testAnUnknownPointIsRefused(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $this->createManagement(false)->selectPoint(5, 'polkurier_INPOST_PACZKOMAT', 'XXX01');
    }

    public function testAPointCantBeSelectedForAMethodThatDoesntDeliverToPoints(): void
    {
        $this->requirement = PointRequirementEnum::None;

        // To the door, of another carrier, and of a carrier the account doesn't have.
        foreach (['polkurier_DPD', 'flatrate_flatrate', 'polkurier_UNKNOWN'] as $method) {
            try {
                $this->createManagement()->selectPoint(5, $method, 'WAW195M');
                self::fail($method);
            } catch (InputException) {
            }
        }
        self::assertNull($this->saved);
    }

    public function testAPointMustBeGiven(): void
    {
        $this->expectExceptionMessage('Choose a pickup point for the selected delivery method.');

        $this->createManagement()->selectPoint(5, 'polkurier_INPOST_PACZKOMAT', ' ');
    }

    public function testWhenTheCarriersCantBeReadThePointIsStoredByItsCodeAlone(): void
    {
        $this->carrierOutage = true;

        $this->createManagement()->selectPoint(5, 'polkurier_INPOST_PACZKOMAT', 'WAW195M');

        self::assertSame('WAW195M', $this->saved?->getPointId());
        self::assertNull($this->saved->getPointLabel(), 'Its address is unknown.');
        self::assertNull($this->saved->getPointCod());
    }

    public function testWhenThePointCantBeLookedUpItIsStoredByItsCodeAlone(): void
    {
        $this->pointOutage = true;

        $this->createManagement()->selectPoint(5, 'polkurier_INPOST_PACZKOMAT', 'WAW195M');

        self::assertNull($this->saved?->getPointLabel());
        self::assertNull($this->saved->getPointCod(), 'Not known whether it takes cash.');
    }

    public function testEachAddressOfAMultiAddressCartHasItsOwnPoint(): void
    {
        $this->multiAddress = true;
        $management = $this->createManagement(new CourierPoint(
            'WAW195M',
            available: true,
            functions: [PointFunctionEnum::Collect],
            cod: true,
        ));

        $management->selectPoint(5, 'polkurier_INPOST_PACZKOMAT', 'WAW195M', 12);
        $management->clearPoint(5, 13);

        self::assertSame([5, 12], [$this->saved?->getQuoteId(), $this->saved->getQuoteAddressId()]);
        self::assertTrue($this->saved->getPointCod());
        self::assertSame(['5/13'], $this->deleted);
    }

    public function testNoAddressIsTheSingleAddressCheckoutsPointEvenOnACartStillMarkedMultiAddress(): void
    {
        $this->multiAddress = true;

        $this->createManagement()->clearPoint(5);

        self::assertSame(['5/0'], $this->deleted);
    }

    public function testAnAddressMustBeOneOfTheCartsShippingAddresses(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $this->createManagement()->clearPoint(5, 99);
    }

    public function testTheSelectedPointCountsOnlyForTheMethodItWasSelectedFor(): void
    {
        $this->stored = 'INPOST_PACZKOMAT';
        $management = $this->createManagement();

        self::assertNotNull($management->getSelectedPoint(5, 'polkurier_INPOST_PACZKOMAT'));
        self::assertNull($management->getSelectedPoint(5, 'polkurier_INPOST_PACZKOMAT_ECONOMY'));
        self::assertNull($management->getSelectedPoint(5, 'flatrate_flatrate'));
    }

    public function testThePointRequirementIsTheCarriersAndNoneForOtherCarriers(): void
    {
        $this->requirement = PointRequirementEnum::Optional;
        $management = $this->createManagement();

        self::assertSame(PointRequirementEnum::Optional, $management->getPointRequirement('polkurier_DPD_PICKUP'));
        self::assertSame(PointRequirementEnum::None, $management->getPointRequirement('flatrate_flatrate'));

        $this->requirement = null;
        self::assertSame(
            PointRequirementEnum::None,
            $this->createManagement()->getPointRequirement('polkurier_DPD'),
            'A carrier saying nothing about points delivers to the door.',
        );

        $this->carrierOutage = true;
        $this->expectException(LocalizedException::class);
        $this->createManagement()->getPointRequirement('polkurier_DPD');
    }

    public function testCashOnDeliveryIsRefusedWhenThePointDoesntTakeWhatTheCarrierCollects(): void
    {
        $management = $this->createManagement();
        $point = $this->createPoint('INPOST_PACZKOMAT')->setPointCod(false);

        self::assertTrue($management->isCodRefused($point));
        self::assertFalse($management->isCodRefused((clone $point)->setPointCod(true)));
        self::assertFalse($management->isCodRefused((clone $point)->setPointCod(null)), 'Not known: taken to.');

        $this->carrierCollectsCod = false;
        self::assertFalse($this->createManagement()->isCodRefused($point), 'Nothing to collect.');
    }

    public function testAPointIsDescribedByItsCodeAndLabel(): void
    {
        $management = $this->createManagement();
        $point = $this->createPoint('DHL_POINT')->setPointId('4503194');

        self::assertSame('4503194', $management->describePoint($point));
        self::assertSame(
            '4503194 (Żabka, 02-156 Warszawa, Lechicka 14)',
            $management->describePoint($point->setPointLabel('Żabka, 02-156 Warszawa, Lechicka 14')),
        );
    }

    private function createPoint(string $carrierCode): QuotePoint
    {
        /** @var QuotePoint $point */
        $point = (new ObjectManager($this))->getObject(QuotePoint::class);

        return $point->setMethodCode($carrierCode);
    }

    /**
     * @param CourierPoint|false|null $point what Polkurier finds: false for no such point
     */
    private function createManagement(CourierPoint|false|null $point = null): PickupPointManagement
    {
        $repository = $this->createStub(QuotePointRepositoryInterface::class);
        $repository->method('getForQuote')->willReturnCallback(
            fn(): ?QuotePoint => $this->stored !== null ? $this->createPoint($this->stored) : null,
        );
        $repository->method('save')->willReturnCallback(function (QuotePoint $point): void {
            $this->saved = $point;
        });
        $repository->method('deleteForQuote')->willReturnCallback(function (int $quoteId, int $addressId = 0): void {
            $this->deleted[] = $quoteId . '/' . $addressId;
        });
        $factory = $this->createStub(QuotePointFactory::class);
        $factory->method('create')->willReturnCallback(fn(): QuotePoint => $this->createPoint(''));
        $catalog = $this->createStub(CarrierCatalog::class);
        $catalog->method('getCarrier')->willReturnCallback(function (string $code): ?Carrier {
            if ($this->carrierOutage) {
                throw new ConnectionException('Timed out');
            }
            if ($code === 'UNKNOWN') {
                return null;
            }

            return new Carrier($code, $code, false, new AdditionalData(
                cod: new Cod($this->carrierCollectsCod, '', false),
                pointsMap: new PointsMap(['INPOST'], recipientPoint: $this->requirement),
            ));
        });
        $catalog->method('findPoint')->willReturnCallback(function () use ($point): ?CourierPoint {
            if ($this->pointOutage) {
                throw new ConnectionException('Timed out');
            }
            if ($point === false) {
                return null;
            }

            return $point ?? new CourierPoint('WAW195M', available: true, functions: [PointFunctionEnum::Collect]);
        });
        $features = new CarrierFeatureResolver();
        $config = $this->createStub(ConfigProvider::class);
        $config->method('getMapPointFunctions')->willReturn([PointFunctionEnum::Collect]);
        $cart = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getAllShippingAddresses', 'getId', 'getStoreId'])->getMock();
        $cart->method('getId')->willReturn(5);
        $cart->method('getStoreId')->willReturn(1);
        $cart->setData('is_multi_shipping', $this->multiAddress);
        $addresses = [];
        foreach ([12, 13] as $id) {
            $address = $this->createStub(Address::class);
            $address->method('getId')->willReturn($id);
            $addresses[] = $address;
        }
        $cart->method('getAllShippingAddresses')->willReturn($addresses);
        $errors = $this->createStub(ErrorMessageResolver::class);
        $errors->method('createPhrase')->willReturn(__('Polkurier didn\'t answer.'));
        $carts = $this->createStub(CartRepositoryInterface::class);
        $carts->method('get')->willReturn($cart);

        return new PickupPointManagement(
            $carts,
            $repository,
            $factory,
            $catalog,
            $features,
            new PointFinder($catalog, $features),
            $config,
            $errors,
        );
    }
}
