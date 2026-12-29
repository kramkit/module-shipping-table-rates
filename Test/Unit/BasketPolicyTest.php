<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Test\Unit;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Basket\Calculator;
use KramKit\ShippingTableRates\Model\Basket\Lines;
use KramKit\ShippingTableRates\Model\Basket\Policy;
use KramKit\ShippingTableRates\Model\Engine;
use KramKit\ShippingTableRates\Model\Revision\Snapshot;
use KramKit\ShippingTableRates\Model\Shipment;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Item;
use PHPUnit\Framework\TestCase;

class BasketPolicyTest extends TestCase
{
    public function testDefaultPolicyPreservesExistingAlphaFixtures(): void
    {
        $snapshot = $this->snapshot(file_get_contents(dirname(__DIR__, 2) . '/examples/rates.csv'));
        $calculator = $this->calculator();
        foreach ([
            ['US', 'MA', '01001', 1, 1, 15, ['ground' => '5.50', 'express' => '13.50', 'local' => '3.00']],
            ['US', 'MA', '01001', 4, 4, 60, ['ground' => '7.00', 'express' => '18.00', 'local' => '3.00']],
            ['US', 'AK', '99501', 1, 1, 15, ['ground' => '17.00', 'express' => '13.50']],
            ['US', 'NY', '10001', 1, 1, 100, ['ground' => '0.00', 'express' => '13.50']],
            ['CA', 'ON', 'K1A 0B1', 1, 1, 15, ['courier' => '8.00']],
            ['GB', '', 'SW1A 1AA', 1, 1, 15, []],
        ] as [$country, $region, $postcode, $qty, $weight, $value, $prices]) {
            $request = (new RateRequest())->setDestCountryId($country)->setDestRegionCode($region)
                ->setDestPostcode($postcode)->setPackageQty($qty)->setPackageWeight($weight)->setPackageValue($value);
            $before = $request->getData();
            self::assertSame($prices, $this->prices($calculator->explain($request, 7, $snapshot)));
            self::assertSame($before, $request->getData());
        }
    }

    public function testDefaultPolicySupportsTargetedShippingInSyntheticRequest(): void
    {
        $item = (new DataObject())->setFreeShipping(true)->setFreeShippingMethod('kramkitrates_ground');
        $result = $this->calculator()->explain($this->request([$item])->setFreeShipping(true), 7, $this->services());
        self::assertSame(['ground' => '0.00', 'freight' => '25.00'], $this->prices($result));
        self::assertSame('31.00', $result['methods']['ground']['cost']);
        self::assertSame('method', $result['trace']['ground']['whole']['waiver']);
    }

    public function testDimensionalClassesRestrictMethodsAndAggregatePerClass(): void
    {
        $small = $this->product(11, ['shipping_length' => 10, 'shipping_width' => 10, 'shipping_height' => 10]);
        $bulky = $this->product(12, [
            'shipping_length' => 50, 'shipping_width' => 30, 'shipping_height' => 20, 'shipping_class' => 'oversize',
        ]);
        $request = $this->request([$this->item($small, 1, 2), $this->item($bulky, 1, 3)])->setPackageWeight(5);
        $settings = [
            'dimensional' => '1',
            'class_attribute' => 'shipping_class',
            'class_rules' => "default=ground,freight\noversize=freight",
        ];
        foreach (['whole' => '13.00', 'sum' => '18.00', 'max' => '11.00'] as $mode => $price) {
            $calculator = $this->calculator($settings + ['class_aggregation' => $mode], [$small, $bulky]);
            $decision = $calculator->explain($request, 7, $this->services());
            self::assertSame(['freight' => $price], $this->prices($decision));
            $partition = $mode === 'whole' ? 'whole' : 'oversize';
            self::assertSame(['freight'], $decision['eligible'][$partition]);
            self::assertSame(1, $decision['partitions'][$partition]['weights']['dimensional']);
        }
    }

    public function testDimensionConversionAndMissingDimensionPolicies(): void
    {
        $box = $this->product(11, ['shipping_length' => 20, 'shipping_width' => 10, 'shipping_height' => 5]);
        $request = $this->request([$this->item($box, 1, 1)])->setPackageQty(1)->setPackageWeight(1);
        $settings = ['dimensional' => '1', 'dimension_unit' => 'in'];
        $pounds = ['general/locale/weight_unit' => 'lbs'];
        $result = $this->calculator($settings, [$box], $pounds)->explain($request, 7, $this->services());
        // 1000 cubic inches is 16,387.064 cubic centimeters, or 7.2255 lb billable weight.
        self::assertSame('12.23', $this->prices($result)['freight']);
        $box->unsetData('shipping_height');
        $result = $this->calculator($settings, [$box], $pounds)->explain($request, 7, $this->services());
        self::assertSame('6.00', $this->prices($result)['freight']);
        self::assertSame(['missing_actual' => 1], $result['partitions']['whole']['weights']);
        $result = $this->calculator($settings + ['missing_dimensions' => 'withhold'], [$box], $pounds)
            ->explain($request, 7, $this->services());
        self::assertSame([], $this->prices($result));
        self::assertStringContainsString('missing valid shipping dimensions', $result['reason']);
    }

    public function testExplicitTaxBasisCouponAndVirtualPolicies(): void
    {
        $physical = $this->item($this->product(11), 1, 1, 40, 48, 10);
        $virtual = $this->item($this->product(12, [], true), 1, 0, 50, 60);
        $request = $this->request([$physical, $virtual])->setPackageQty(1)->setPackageWeight(1);
        $tax = ['tax/calculation/apply_after_discount' => '1'];
        $settings = ['subtotal_basis' => 'exclusive', 'virtual_subtotal' => 'exclude'];
        $result = $this->calculator($settings, [], $tax)->explain($request, 7, $this->services());
        self::assertSame(30.0, $result['partitions']['whole']['total']['subtotal']);
        $settings = ['subtotal_basis' => 'inclusive', 'virtual_subtotal' => 'exclude'];
        $result = $this->calculator($settings, [], $tax)->explain($request, 7, $this->services());
        self::assertSame(36.0, $result['partitions']['whole']['total']['subtotal']);
        $settings = ['subtotal_basis' => 'inclusive', 'discount_basis' => 'before'];
        $result = $this->calculator($settings, [], $tax)->explain($request, 7, $this->services());
        self::assertSame(108.0, $result['partitions']['whole']['total']['subtotal']);
        $request->setAllItems([$virtual]);
        self::assertSame([], $this->prices($this->calculator($settings)->explain($request, 7, $this->services())));
    }

    public function testPartialFreeReratesChargeableShareForOnlyTargetedMethod(): void
    {
        $item = $this->item($this->product(11), 4, 2, 40, 40);
        $item->setFreeShipping(1)->setFreeShippingMethod('kramkitrates_ground');
        $request = $this->request([$item])->setPackageQty(4)->setPackageWeight(8)->setFreeShipping(true);
        $decision = $this->calculator(['partial_free' => '1'])->explain($request, 7, $this->services());
        self::assertSame(['ground' => '17.00', 'freight' => '13.00'], $this->prices($decision));
        self::assertSame(
            ['qty' => 3.0, 'weight' => 6.0, 'subtotal' => 30.0],
            $decision['trace']['ground']['whole']['charged']
        );
        self::assertSame('', $decision['trace']['freight']['whole']['waiver']);
        self::assertSame('items', $decision['trace']['ground']['whole']['waiver']);
        $decision = $this->calculator(['partial_free' => '1', 'free_methods' => 'freight'])
            ->explain($request, 7, $this->services());
        self::assertSame(['ground' => '21.00', 'freight' => '13.00'], $this->prices($decision));
        $decision = $this->calculator()->explain($request, 7, $this->services());
        self::assertSame(['ground' => '21.00', 'freight' => '13.00'], $this->prices($decision));
    }

    public function testUsesVariantDimensionsBundleChildrenAndIndependentGroupedLines(): void
    {
        $variant = $this->product(12, ['shipping_length' => 50, 'shipping_width' => 30, 'shipping_height' => 20]);
        $configurable = $this->item($this->product(11, ['type_id' => 'configurable']), 2, 3, 60, 60);
        $variantItem = $this->item($variant, 1, 3);
        $variantItem->setParentItem($configurable);
        $bundle = $this->item($this->product(13, ['type_id' => 'bundle']), 2, 4, separate: true, dynamic: true);
        $component = $this->item($this->product(14), 3, 4, 120, 120);
        $component->setParentItem($bundle);
        $grouped = $this->item($this->product(15), 1, 1, 10, 10);
        $request = $this->request([$configurable, $variantItem, $bundle, $component, $grouped]);
        $request->setPackageQty(9)->setPackageWeight(31)->setPackageValue(190)->setPackageValueWithDiscount(190);
        $calculator = $this->calculator(['dimensional' => '1', 'subtotal_basis' => 'exclusive'], [$variant]);
        $result = $calculator->explain($request, 7, $this->services());
        self::assertSame(
            ['qty' => 9.0, 'weight' => 37.0, 'subtotal' => 190.0],
            $result['partitions']['whole']['total']
        );
        self::assertSame(['dimensional' => 1, 'missing_actual' => 2], $result['partitions']['whole']['weights']);
    }

    public function testQuoteGroupControlsGroupRates(): void
    {
        $request = $this->request([(new DataObject())->setQuote((new DataObject())->setCustomerGroupId(2))]);
        $row = 'vip,VIP,US,*,*,2,,,,,,,12,,,,,,0';
        $decision = $this->calculator()->explain($request, 7, $this->snapshot(Engine::HEADER . "\n" . $row));
        self::assertSame(['vip' => '12.00'], $this->prices($decision));
        self::assertSame(2, $decision['group']);
    }

    public function testClassRulesRejectContradictionsAndExpressions(): void
    {
        $invalid = ["default=*\ndefault=ground", 'default=*,ground', 'default=ground,ground', 'oversize=40+2'];
        foreach ($invalid as $value) {
            try {
                new Policy(['class_rules' => $value]);
                self::fail('Invalid shipping class configuration accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    private function calculator(array $settings = [], array $products = [], array $other = []): Calculator
    {
        $values = ['general/locale/weight_unit' => 'kgs'];
        foreach ($settings as $field => $value) {
            $values[Policy::PREFIX . $field] = $value;
        }
        $values = array_replace($values, $other);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(static fn(string $path) => $values[$path] ?? null);
        $config->method('isSetFlag')->willReturnCallback(static fn(string $path): bool => !empty($values[$path]));
        $factory = $this->createStub(CollectionFactory::class);
        $collection = $this->createStub(Collection::class);
        $collection->method('setStoreId')->willReturnSelf();
        $collection->method('addIdFilter')->willReturnSelf();
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator($products));
        $factory->method('create')->willReturn($collection);
        return new Calculator($config, new Lines($factory, $config));
    }

    private function product(int $id, array $data = [], bool $virtual = false): Product
    {
        $product = new class ($virtual) extends Product {
            public function __construct(private readonly bool $virtual)
            {
            }

            public function isVirtual(): bool
            {
                return $this->virtual;
            }
        };
        return $product->setData($data + ['entity_id' => $id, 'type_id' => 'simple']);
    }

    private function item(
        Product $product,
        int $qty,
        int $weight,
        int $subtotal = 0,
        int $subtotalTax = 0,
        int $discount = 0,
        bool $separate = false,
        bool $dynamic = false
    ): Item {
        $item = new class ($product, $separate, $dynamic) extends Item {
            public function __construct(
                private readonly Product $catalogProduct,
                private readonly bool $separate,
                private readonly bool $dynamic
            ) {
            }

            public function getProduct(): Product
            {
                return $this->catalogProduct;
            }

            public function isShipSeparately(): bool
            {
                return $this->separate;
            }

            public function isChildrenCalculated(): bool
            {
                return $this->dynamic;
            }
        };
        return $item->setData([
            'product_id' => $product->getId(), 'qty' => $qty, 'weight' => $weight, 'base_row_total' => $subtotal,
            'base_row_total_incl_tax' => $subtotalTax, 'base_discount_amount' => $discount,
        ]);
    }

    private function request(array $items = []): RateRequest
    {
        return (new RateRequest())->setAllItems($items)->setDestCountryId('US')->setDestRegionCode('MA')
            ->setDestPostcode('01001')->setPackageQty(2)->setPackageWeight(20)->setPackageValue(40)
            ->setPackageValueWithDiscount(40);
    }

    private function services(): Snapshot
    {
        $rows = [
            'ground,Ground,US,*,*,*,,,,,,,5,1,1,10,,,0',
            'freight,Freight,US,*,*,*,,,,,,,5,0,1,0,,,0',
        ];
        return $this->snapshot(Engine::HEADER . "\n" . implode("\n", $rows));
    }

    private function snapshot(string $csv): Snapshot
    {
        $engine = new Engine();
        return new Snapshot(0, static fn(Shipment $shipment): array => $engine->explain($csv, $shipment));
    }

    private function prices(array $decision): array
    {
        return array_map(static fn(array $method): string => $method['price'], $decision['methods']);
    }
}
