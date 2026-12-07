<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Test\Unit\Plugin\Checkout;

use Magento\Checkout\Api\Data\ShippingInformationInterface;
use Magento\Checkout\Api\ShippingInformationManagementInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Polkurier\Shipping\Api\Data\QuotePointInterface;
use Polkurier\Shipping\Api\PickupPointManagementInterface;
use Polkurier\Shipping\Plugin\Checkout\ShippingInformationManagementPlugin;
use Polkurier\Shipping\Test\Unit\Support\ShippingInformationExtensionWithPoint;
use Polkurier\Webservice\Enum\Courier\PointRequirementEnum;

#[CoversClass(ShippingInformationManagementPlugin::class)]
#[AllowMockObjectsWithoutExpectations]
class ShippingInformationManagementPluginTest extends TestCase
{
    private PointRequirementEnum|LocalizedException $requirement = PointRequirementEnum::Required;

    /**
     * @var string[] what was done with the cart's point
     */
    private array $done = [];

    public function testThePointChosenInCheckoutIsSelectedForTheMethod(): void
    {
        $information = $this->createInformation('INPOST_PACZKOMAT', ' KRA01M ');

        $arguments = $this->createPlugin()->beforeSaveAddressInformation(
            $this->createStub(ShippingInformationManagementInterface::class),
            '15',
            $information,
        );

        self::assertSame([15, $information], $arguments);
        self::assertSame(['select 15 polkurier_INPOST_PACZKOMAT KRA01M'], $this->done);
    }

    public function testAMethodThatNeedsAPointRefusesNone(): void
    {
        $this->expectException(InputException::class);
        $this->expectExceptionMessage('Choose a pickup point for the selected delivery method.');

        $this->save($this->createInformation('INPOST_PACZKOMAT', null));
    }

    public function testWithoutAPointOrWithAMethodToTheDoorThePointSelectedBeforeIsCleared(): void
    {
        $this->requirement = PointRequirementEnum::Optional;
        $this->save($this->createInformation('DPD_PICKUP', ''));
        $this->requirement = PointRequirementEnum::None;
        $this->save($this->createInformation('DPD', 'WAW195M'));

        self::assertSame(['clear 15', 'clear 15'], $this->done);
    }

    public function testWhenPolkurierCantBeAskedAPointSentIsKeptAndNoneIsAskedFor(): void
    {
        $this->requirement = new LocalizedException(__('Polkurier didn\'t answer.'));

        $this->save($this->createInformation('INPOST_PACZKOMAT', 'WAW195M'));
        $this->save($this->createInformation('INPOST_PACZKOMAT', null));

        self::assertSame(['select 15 polkurier_INPOST_PACZKOMAT WAW195M', 'clear 15'], $this->done);
    }

    private function save(ShippingInformationInterface $information): void
    {
        $this->createPlugin()->beforeSaveAddressInformation(
            $this->createStub(ShippingInformationManagementInterface::class),
            15,
            $information,
        );
    }

    private function createPlugin(): ShippingInformationManagementPlugin
    {
        $points = $this->createStub(PickupPointManagementInterface::class);
        $points->method('getPointRequirement')->willReturnCallback(function (): PointRequirementEnum {
            if ($this->requirement instanceof LocalizedException) {
                throw $this->requirement;
            }

            return $this->requirement;
        });
        $points->method('selectPoint')->willReturnCallback(
            function (int $cartId, string $method, string $pointId): QuotePointInterface {
                $this->done[] = "select $cartId $method $pointId";

                return $this->createStub(QuotePointInterface::class);
            },
        );
        $points->method('clearPoint')->willReturnCallback(function (int $cartId): void {
            $this->done[] = "clear $cartId";
        });

        return new ShippingInformationManagementPlugin($points);
    }

    private function createInformation(string $method, ?string $pointId): ShippingInformationInterface
    {
        $extension = null;
        if ($pointId !== null) {
            $extension = $this->createStub(ShippingInformationExtensionWithPoint::class);
            $extension->method('getPickupPointId')->willReturn($pointId);
        }
        $information = $this->createStub(ShippingInformationInterface::class);
        $information->method('getShippingCarrierCode')->willReturn('polkurier');
        $information->method('getShippingMethodCode')->willReturn($method);
        $information->method('getExtensionAttributes')->willReturn($extension);

        return $information;
    }
}
