<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Test\Unit\Ui\Component\Form\Shipment;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\UrlInterface;
use Magento\Sales\Helper\Data as SalesData;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Polkurier\Shipping\Api\AddressRepositoryInterface;
use Polkurier\Shipping\Enum\Config\ParcelWeightEnum;
use Polkurier\Shipping\Model\Admin\Formatter;
use Polkurier\Shipping\Model\Carrier\CarrierNoticeProvider;
use Polkurier\Shipping\Model\Config\ConfigProvider;
use Polkurier\Shipping\Model\Config\Source\AdditionalService;
use Polkurier\Shipping\Model\Config\Source\CodReturnType;
use Polkurier\Shipping\Model\Config\Source\CodType;
use Polkurier\Shipping\Model\Config\Source\PackType;
use Polkurier\Shipping\Model\Config\Source\PickupMode;
use Polkurier\Shipping\Model\Config\Source\ShipmentType;
use Polkurier\Shipping\Model\PickupPoint\AdminMapConfigProvider;
use Polkurier\Shipping\Model\ResourceModel\Shipment\Collection;
use Polkurier\Shipping\Model\ResourceModel\Shipment\CollectionFactory;
use Polkurier\Shipping\Model\Shipment\Native\NativeShipmentService;
use Polkurier\Shipping\Model\Shipment\OrderLoader;
use Polkurier\Shipping\Model\Shipment\Placement\RejectedDraftStorage;
use Polkurier\Shipping\Model\Shipment\Placement\SenderMapper;
use Polkurier\Shipping\Model\Shipment\Screen\RetriableShipmentFinder;
use Polkurier\Shipping\Model\Shipment\Screen\ScreenDataProvider;
use Polkurier\Shipping\Model\Shipment\Screen\ShipmentOptionsProvider;
use Polkurier\Shipping\Model\Shipment\Valuation\OrderAmountCalculator;
use Polkurier\Shipping\Ui\Component\Form\Shipment\DataProvider;
use Polkurier\Webservice\Enum\Order\ShipmentTypeEnum;

#[CoversClass(DataProvider::class)]
#[AllowMockObjectsWithoutExpectations]
class DataProviderTest extends TestCase
{
    /**
     * @var string[] ACL resources the admin is denied
     */
    private array $denied = [];

    /**
     * @var array<string, bool>|null what the screen's values were filtered with
     */
    private ?array $filtered = null;

    /**
     * @var bool[] whether a bank account to type in was asked for, per call
     */
    private array $typingAsked = [];

    public function testTheScreenIsToldWhatTheAdminMayEnterByHand(): void
    {
        $data = $this->createProvider()->getData()[15];

        self::assertSame(
            [
                'new_bank_account' => true,
                'keep_new_bank_account' => true,
                'postal_order_to_new_sender' => true,
                'keep_new_sender' => true,
                'keep_as' => true,
            ],
            $data['allowed_entries'],
        );
        self::assertSame($data['allowed_entries'], $this->filtered);
    }

    public function testAnAdminWithoutTheRightsGetsNoneOfTheEntriesTheyAllowNorTheirValues(): void
    {
        $this->denied = [
            'Polkurier_Shipping::bank_accounts',
            'Polkurier_Shipping::addresses',
            'Polkurier_Shipping::pack_templates',
        ];
        $provider = $this->createProvider();

        $data = $provider->getData()[15];
        $provider->getMeta();

        $none = [
            'new_bank_account' => false,
            'keep_new_bank_account' => false,
            'postal_order_to_new_sender' => false,
            'keep_new_sender' => false,
            'keep_as' => false,
        ];
        self::assertSame($none, $data['allowed_entries']);
        self::assertSame($none, $this->filtered, 'The draft and any refused or retried one are cleared of them.');
        self::assertSame([false, false], $this->typingAsked, 'The bank account choices and their labels.');
    }

    private function createProvider(): DataProvider
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            static fn(string $name): ?string => $name === 'order_id' ? '15' : null,
        );
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')
            ->willReturnCallback(fn(string $resource): bool => !\in_array($resource, $this->denied, true));
        $order = $this->createStub(Order::class);
        $order->method('getStoreId')->willReturn(1);
        $orders = $this->createStub(OrderLoader::class);
        $orders->method('getForPolkurier')->willReturn($order);
        $screen = $this->createStub(ScreenDataProvider::class);
        $screen->method('removeNotAllowed')->willReturnCallback(function (array $values, array $allowed): array {
            $this->filtered = $allowed;

            return $values;
        });
        $screen->method('getAmounts')->willReturn(\array_fill_keys(
            ['grand_total', 'shipping_charged', 'cod_collected', 'cod_remaining', 'shipping_covered'],
            0.0,
        ));
        $screen->method('describeRecipientPoint')->willReturn(['id' => '', 'closed' => false]);
        $options = $this->createStub(ShipmentOptionsProvider::class);
        $options->method('getBankAccountChoices')->willReturnCallback(function (bool $canTypeIn): array {
            $this->typingAsked[] = $canTypeIn;

            return [];
        });
        $collections = $this->createStub(CollectionFactory::class);
        $collections->method('create')->willReturn($this->createStub(Collection::class));
        $settings = $this->createStub(ConfigProvider::class);
        $settings->method('getDefaultShipmentType')->willReturn(ShipmentTypeEnum::Box);
        $settings->method('getParcelWeight')->willReturn(ParcelWeightEnum::Products);

        return new DataProvider(
            'polkurier_shipment_form_data_source',
            'id',
            'order_id',
            $collections,
            $request,
            $orders,
            $this->createStub(RejectedDraftStorage::class),
            $this->createStub(AddressRepositoryInterface::class),
            $options,
            $this->createStub(UrlInterface::class),
            $this->createStub(ShipmentType::class),
            $this->createStub(CodType::class),
            $this->createStub(CodReturnType::class),
            $this->createStub(AdditionalService::class),
            $this->createStub(PickupMode::class),
            $this->createStub(SenderMapper::class),
            $this->createStub(CarrierNoticeProvider::class),
            $this->createStub(OrderAmountCalculator::class),
            $this->createStub(Formatter::class),
            $this->createStub(NativeShipmentService::class),
            $screen,
            $this->createStub(PackType::class),
            $this->createStub(RetriableShipmentFinder::class),
            $settings,
            $this->createStub(SalesData::class),
            $this->createStub(AdminMapConfigProvider::class),
            $authorization,
        );
    }
}
