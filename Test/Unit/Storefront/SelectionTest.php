<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Test\Unit\Storefront;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Storefront\Selection;
use Magento\Catalog\Api\Data\ProductCustomOptionInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\DataObject;
use PHPUnit\Framework\TestCase;

class SelectionTest extends TestCase
{
    public function testBuildsNativeBuyRequestFromSupportedFields(): void
    {
        $text = $this->option(2, ProductCustomOptionInterface::OPTION_TYPE_FIELD);
        $multiple = $this->option(3, ProductCustomOptionInterface::OPTION_TYPE_MULTIPLE);

        $request = (new Selection())->request(
            $this->product(Type::TYPE_SIMPLE, [5], [$text, $multiple]),
            5,
            3,
            '2.5000',
            [],
            [2 => 'Réserve 東京', 3 => ['18', '21']]
        );

        self::assertSame([
            'qty' => 2.5,
            'super_attribute' => [],
            'options' => [2 => 'Réserve 東京', 3 => [18, 21]],
        ], $request->getData());
    }

    public function testRejectsOptionsOutsideTheSelectedProduct(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Selection())->request($this->product(Type::TYPE_SIMPLE, [5]), 5, 0, '1', [], [2 => 'other']);
    }

    public function testRejectsUnassignedProducts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Selection())->request($this->product(Type::TYPE_SIMPLE, [5]), 3, 0, '1', [], []);
    }

    public function testRejectsVariantOutsideTheCurrentWebsite(): void
    {
        $type = $this->createMock(Configurable::class);
        $parent = $this->product(Configurable::TYPE_CODE, [5]);
        $parent->method('getTypeInstance')->willReturn($type);
        $type->method('getConfigurableAttributes')->willReturn([new DataObject(['attribute_id' => 7])]);
        $type->expects(self::once())
            ->method('getProductByAttributes')
            ->with([7 => 11], $parent)
            ->willReturn($this->product(Type::TYPE_SIMPLE, [6]));

        $this->expectException(InvalidArgumentException::class);
        (new Selection())->request($parent, 5, 3, '1', [7 => '11'], []);
    }

    public function testFileOptionsMakeAProductIneligible(): void
    {
        $file = $this->option(2, ProductCustomOptionInterface::OPTION_TYPE_FILE);
        self::assertFalse((new Selection())->canEstimate($this->product(Type::TYPE_SIMPLE, [5], [$file])));
    }

    private function product(string $type, array $websites, array $options = []): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getTypeId')->willReturn($type);
        $product->method('isVirtual')->willReturn(false);
        $product->method('getStatus')->willReturn(1);
        $product->method('isVisibleInSiteVisibility')->willReturn(true);
        $product->method('isSaleable')->willReturn(true);
        $product->method('getWebsiteIds')->willReturn($websites);
        $product->method('getOptions')->willReturn($options);
        return $product;
    }

    private function option(int $id, string $type): ProductCustomOptionInterface
    {
        $option = $this->createStub(ProductCustomOptionInterface::class);
        $option->method('getOptionId')->willReturn($id);
        $option->method('getType')->willReturn($type);
        return $option;
    }
}
