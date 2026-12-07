<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Test\Unit\Observer\Checkout;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Polkurier\Shipping\Api\Data\QuotePointInterface;
use Polkurier\Shipping\Api\PickupPointManagementInterface;
use Polkurier\Shipping\Logger\Logger;
use Polkurier\Shipping\Model\PickupPoint\PointDescriptionBuilder;
use Polkurier\Shipping\Observer\Checkout\DescribePickupPointObserver;

#[CoversClass(DescribePickupPointObserver::class)]
#[CoversClass(PointDescriptionBuilder::class)]
#[AllowMockObjectsWithoutExpectations]
class DescribePickupPointObserverTest extends TestCase
{
    /**
     * @var string[] the shipping methods the point was asked for
     */
    private array $askedFor = [];

    public function testThePointGoesIntoTheShippingDescription(): void
    {
        $order = $this->createOrder('polkurier_INPOST_PACZKOMAT');

        $this->createObserver($this->createPoint('WAW01A', 'ul. Prosta 1, 00-001 Warszawa'))
            ->execute($this->createEvent($order));

        self::assertSame(
            'Paczkomat InPost, pickup point WAW01A (ul. Prosta 1, 00-001 Warszawa)',
            $order->getShippingDescription(),
        );
        self::assertSame(['polkurier_INPOST_PACZKOMAT'], $this->askedFor);
    }

    public function testAPointWithoutALabelGoesInByItsCode(): void
    {
        $order = $this->createOrder('polkurier_INPOST_PACZKOMAT');

        $this->createObserver($this->createPoint('KRA02B', null))->execute($this->createEvent($order));

        self::assertSame('Paczkomat InPost, pickup point KRA02B', $order->getShippingDescription());
    }

    public function testWithoutAPointSelectedForTheMethodNothingChanges(): void
    {
        $order = $this->createOrder('flatrate_flatrate');

        $this->createObserver(null)->execute($this->createEvent($order));

        self::assertSame('Paczkomat InPost', $order->getShippingDescription());
    }

    public function testAnAddressTooLongForTheColumnIsLeftOutButNotThePoint(): void
    {
        $text = (new PointDescriptionBuilder())->describe('Paczkomat InPost', 'WAW01A', \str_repeat('x', 300));

        self::assertSame('Paczkomat InPost, pickup point WAW01A', $text);
    }

    private function createObserver(?QuotePointInterface $point): DescribePickupPointObserver
    {
        $points = $this->createStub(PickupPointManagementInterface::class);
        $points->method('getSelectedPoint')
            ->willReturnCallback(function (int $cartId, string $method) use ($point): ?QuotePointInterface {
                $this->askedFor[] = $method;

                return $point;
            });

        return new DescribePickupPointObserver(
            $points,
            new PointDescriptionBuilder(),
            $this->createStub(Logger::class),
        );
    }

    private function createPoint(string $id, ?string $label): QuotePointInterface
    {
        $point = $this->createStub(QuotePointInterface::class);
        $point->method('getPointId')->willReturn($id);
        $point->method('getPointLabel')->willReturn($label);

        return $point;
    }

    private function createOrder(string $method): Order
    {
        /** @var Order $order */
        $order = (new ObjectManager($this))->getObject(Order::class);

        return $order->setShippingMethod($method)->setShippingDescription('Paczkomat InPost');
    }

    private function createEvent(Order $order): Observer
    {
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn(7);

        return new Observer(['event' => new Event(['order' => $order, 'quote' => $quote])]);
    }
}
