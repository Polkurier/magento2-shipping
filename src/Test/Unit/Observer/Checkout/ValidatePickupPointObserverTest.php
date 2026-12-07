<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Test\Unit\Observer\Checkout;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Polkurier\Shipping\Api\Data\QuotePointInterface;
use Polkurier\Shipping\Api\PickupPointManagementInterface;
use Polkurier\Shipping\Observer\Checkout\ValidatePickupPointObserver;
use Polkurier\Webservice\Enum\Courier\PointRequirementEnum;

#[CoversClass(ValidatePickupPointObserver::class)]
#[AllowMockObjectsWithoutExpectations]
class ValidatePickupPointObserverTest extends TestCase
{
    private PointRequirementEnum|LocalizedException $requirement = PointRequirementEnum::Required;

    private ?QuotePointInterface $selected = null;

    public function testAMethodThatNeedsAPointNeedsOneSelectedForIt(): void
    {
        $this->expectException(InputException::class);
        $this->expectExceptionMessage('Choose a pickup point for the selected delivery method.');

        $this->createObserver()->execute($this->createEvent('polkurier_INPOST_PACZKOMAT'));
    }

    public function testWithAPointSelectedOrNoneNeededTheOrderGoesOn(): void
    {
        $this->selected = $this->createStub(QuotePointInterface::class);
        $this->createObserver()->execute($this->createEvent('polkurier_INPOST_PACZKOMAT'));

        $this->selected = null;
        $this->requirement = PointRequirementEnum::Optional;
        $this->createObserver()->execute($this->createEvent('polkurier_DPD_PICKUP'));
        $this->requirement = PointRequirementEnum::None;
        $this->createObserver()->execute($this->createEvent('flatrate_flatrate'));

        $this->addToAssertionCount(3);
    }

    public function testWhenPolkurierCantBeAskedOrTheOrderIsVirtualTheOrderGoesOn(): void
    {
        $this->createObserver()->execute($this->createEvent('polkurier_INPOST_PACZKOMAT', true));
        $this->requirement = new LocalizedException(__('Polkurier didn\'t answer.'));
        $this->createObserver()->execute($this->createEvent('polkurier_INPOST_PACZKOMAT'));

        $this->addToAssertionCount(2);
    }

    private function createObserver(): ValidatePickupPointObserver
    {
        $points = $this->createStub(PickupPointManagementInterface::class);
        $points->method('getPointRequirement')->willReturnCallback(function (): PointRequirementEnum {
            if ($this->requirement instanceof LocalizedException) {
                throw $this->requirement;
            }

            return $this->requirement;
        });
        $points->method('getSelectedPoint')->willReturnCallback(fn(): ?QuotePointInterface => $this->selected);

        return new ValidatePickupPointObserver($points);
    }

    private function createEvent(string $method, bool $virtual = false): Observer
    {
        $address = $this->getMockBuilder(Address::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getShippingMethod'])
            ->getMock();
        $address->method('getShippingMethod')->willReturn($method);
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getShippingAddress', 'isVirtual', 'getId'])
            ->getMock();
        $quote->method('getShippingAddress')->willReturn($address);
        $quote->method('isVirtual')->willReturn($virtual);
        $quote->method('getId')->willReturn(5);

        return new Observer(['event' => new Event(['quote' => $quote])]);
    }
}
