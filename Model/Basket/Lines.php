<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Basket;

use InvalidArgumentException;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Model\Quote\Item\AbstractItem;
use Magento\Store\Model\ScopeInterface;

class Lines
{
    /**
     * Load product metadata and store units for quote items.
     *
     * @param CollectionFactory $products
     * @param ScopeConfigInterface $config
     */
    public function __construct(
        private readonly CollectionFactory $products,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /**
     * Normalize Magento shipping units and priced rows for one shipping address.
     *
     * @param AbstractItem[] $items
     * @param int $store
     * @param Policy $policy
     * @return array{lines:list<Line>,virtual:float}
     */
    public function collect(array $items, int $store, Policy $policy): array
    {
        $attributes = $this->productAttributes($items, $store, $policy);
        $weightUnit = $policy->get('dimensional') === '1'
            ? (string)$this->config->getValue('general/locale/weight_unit', ScopeInterface::SCOPE_STORE, $store)
            : '';
        if ($policy->get('dimensional') === '1' && !in_array($weightUnit, ['kgs', 'lbs'], true)) {
            throw new InvalidArgumentException('Select a supported store weight unit for dimensional weight.');
        }
        $catalogIncludesTax = $this->taxFlag('price_includes_tax', $store);
        $includeTax = $policy->get('subtotal_basis') === 'inclusive'
            || ($policy->get('subtotal_basis') === 'native' && $catalogIncludesTax);
        $taxDiscount = $policy->get('subtotal_basis') !== 'native' && $this->taxFlag('apply_after_discount', $store);
        $discountIncludesTax = $this->taxFlag('discount_tax', $store);
        $subtotal = fn(AbstractItem $item): float => $this->subtotal(
            $item,
            $includeTax,
            $policy->get('discount_basis') === 'after',
            $taxDiscount,
            $discountIncludesTax
        );

        $lines = [];
        $virtual = 0.0;
        foreach ($items as $item) {
            if ($item->getParentItem() || $item->isDeleted()) {
                continue;
            }
            $product = $item->getProduct();
            if (!$product) {
                throw new InvalidArgumentException('A shipping item has no catalog product.');
            }
            $children = array_filter(
                $item->getChildren() ?: [],
                static fn(AbstractItem $child): bool => !$child->isDeleted()
            );
            $prices = $item->isChildrenCalculated() && $children ? $children : [$item];
            $physicalSubtotal = 0.0;
            foreach ($prices as $pricedItem) {
                if ($pricedItem->getProduct()->isVirtual()) {
                    $virtual += $subtotal($pricedItem);
                } else {
                    $physicalSubtotal += $subtotal($pricedItem);
                }
            }
            if ($product->isVirtual()) {
                continue;
            }

            if ($children && $item->isShipSeparately()) {
                $physical = array_filter(
                    $children,
                    static fn(AbstractItem $child): bool => !$child->getProduct()->isVirtual()
                );
                $totalQty = array_sum(array_map(
                    static fn(AbstractItem $child): float => (float)$child->getTotalQty(),
                    $physical
                ));
                foreach ($physical as $child) {
                    $qty = (float)$child->getTotalQty();
                    $portion = $totalQty > 0 ? $qty / $totalQty : 0;
                    $weight = $product->getWeightType()
                        ? (float)$item->getWeight() * (float)$item->getQty() * $portion
                        : (float)$child->getWeight() * $qty;
                    $amount = $item->isChildrenCalculated() ? $subtotal($child) : $physicalSubtotal * $portion;
                    $lines[] = $this->line(
                        $child,
                        $item,
                        $child->getProduct(),
                        $qty,
                        $weight,
                        $amount,
                        $attributes,
                        $weightUnit,
                        $policy
                    );
                }
                continue;
            }

            $variant = $product->getTypeId() === 'configurable' && $children ? reset($children) : null;
            $qty = (float)$item->getQty();
            $lines[] = $this->line(
                $variant ?: $item,
                $variant ? $item : null,
                $variant ? $variant->getProduct() : $product,
                $qty,
                (float)$item->getWeight() * $qty,
                $physicalSubtotal,
                $attributes,
                $weightUnit,
                $policy
            );
        }
        return ['lines' => $lines, 'virtual' => $policy->get('virtual_subtotal') === 'include' ? $virtual : 0.0];
    }

    /**
     * Load only configured attributes, including custom attributes absent from the quote collection.
     *
     * @param AbstractItem[] $items
     * @param int $store
     * @param Policy $policy
     * @return array<int, array<string, mixed>>
     */
    private function productAttributes(array $items, int $store, Policy $policy): array
    {
        $codes = $policy->get('dimensional') === '1'
            ? array_map('trim', explode(',', $policy->get('dimension_attributes')))
            : [];
        if ($policy->get('class_attribute') !== '') {
            $codes[] = $policy->get('class_attribute');
        }
        if (!$codes || !$items) {
            return [];
        }

        $products = [];
        foreach ($items as $item) {
            $product = $item->getProduct();
            if ($product) {
                $products[(int)$product->getId()] = $product;
            }
            foreach ($item->getChildren() ?: [] as $child) {
                $product = $child->getProduct();
                if ($product) {
                    $products[(int)$product->getId()] = $product;
                }
            }
        }
        $attributes = [];
        $missing = [];
        foreach ($products as $id => $product) {
            foreach ($codes as $code) {
                if ($product->hasData($code)) {
                    $attributes[$id][$code] = $product->getData($code);
                } elseif ($id > 0) {
                    $missing[$id][$code] = $code;
                }
            }
        }
        if ($missing) {
            $collection = $this->products->create()->setStoreId($store)
                ->addIdFilter(array_keys($missing))->addAttributeToSelect(array_unique($codes));
            foreach ($collection as $product) {
                $id = (int)$product->getId();
                foreach ($missing[$id] ?? [] as $code) {
                    $attributes[$id][$code] = $product->getData($code);
                }
            }
        }
        return $attributes;
    }

    /**
     * Calculate the shipping class, billable weight and waiver scope for a physical row.
     *
     * @param AbstractItem $source
     * @param AbstractItem|null $parent
     * @param Product $product
     * @param float $qty
     * @param float $weight
     * @param float $subtotal
     * @param array $attributes
     * @param string $weightUnit
     * @param Policy $policy
     * @return Line
     */
    private function line(
        AbstractItem $source,
        ?AbstractItem $parent,
        Product $product,
        float $qty,
        float $weight,
        float $subtotal,
        array $attributes,
        string $weightUnit,
        Policy $policy
    ): Line {
        if (!is_finite($qty) || $qty <= 0 || !is_finite($weight) || $weight < 0) {
            throw new InvalidArgumentException('Invalid shipping item quantity or weight.');
        }
        $catalog = $attributes[(int)$product->getId()] ?? [];
        $class = trim((string)($catalog[$policy->get('class_attribute')] ?? ''));
        $class = $class === '' ? 'default' : $class;
        if (!isset($policy->classes[$class])) {
            throw new InvalidArgumentException('A product has an undefined shipping class.');
        }
        $weightSource = 'actual';
        if ($weightUnit !== '') {
            [$weight, $weightSource] = $this->billableWeight($qty, $weight, $catalog, $weightUnit, $policy);
        }

        [$freeQty, $method] = $this->waiver($source, $parent, $qty);
        return new Line($class, $qty, $weight, $subtotal, $weightSource, $freeQty, $method);
    }

    /**
     * Resolve Magento's item and inherited parent markers and method codes.
     *
     * @param AbstractItem $source
     * @param AbstractItem|null $parent
     * @param float $qty
     * @return array
     */
    private function waiver(AbstractItem $source, ?AbstractItem $parent, float $qty): array
    {
        $free = $source->getFreeShipping();
        $method = (string)$source->getFreeShippingMethod();
        $parentFree = $parent?->getFreeShipping();
        if (!$parentFree) {
            return [$this->freeQty($free, $qty), $method];
        }
        $parentMethod = (string)$parent->getFreeShippingMethod();
        if (!$free || (is_numeric($parentFree) && ($method === '' || $method === $parentMethod)
            && ($free === true || (is_numeric($free) && (float)$free === (float)$parentFree)))
        ) {
            // Magento can copy a parent's bounded promotion to each child or mark it true on the child.
            $parentQty = (float)$parent->getQty();
            $waivedQty = $parentQty > 0 ? $qty * $this->freeQty($parentFree, $parentQty) / $parentQty : 0.0;
            return [$waivedQty, $parentMethod];
        }
        return [$this->freeQty($free, $qty), $method === '' ? $parentMethod : $method];
    }

    /**
     * Convert to cubic centimeters per kilogram, then to the configured store weight unit.
     *
     * @param float $qty
     * @param float $actual
     * @param array $catalog
     * @param string $unit
     * @param Policy $policy
     * @return array
     */
    private function billableWeight(float $qty, float $actual, array $catalog, string $unit, Policy $policy): array
    {
        $volume = 1.0;
        $factor = ['cm' => 1.0, 'mm' => 0.1, 'in' => 2.54][$policy->get('dimension_unit')];
        foreach (array_map('trim', explode(',', $policy->get('dimension_attributes'))) as $attribute) {
            $value = $catalog[$attribute] ?? null;
            if (!is_numeric($value) || $value <= 0 || !is_finite((float)$value)) {
                if ($policy->get('missing_dimensions') === 'withhold') {
                    throw new InvalidArgumentException('A physical item is missing valid shipping dimensions.');
                }
                return [$actual, 'missing_actual'];
            }
            $volume *= (float)$value * $factor;
        }
        $kg = $volume / (float)$policy->get('dimension_divisor');
        $dimensional = $qty * ($unit === 'lbs' ? $kg / 0.45359237 : $kg);
        return $dimensional > $actual ? [$dimensional, 'dimensional'] : [$actual, 'actual'];
    }

    /**
     * Interpret true as a whole-line waiver and a numeric marker as a quantity limit.
     *
     * @param mixed $marker
     * @param float $qty
     * @return float
     */
    private function freeQty(mixed $marker, float $qty): float
    {
        if ($marker === true) {
            return $qty;
        }
        return is_numeric($marker) ? min($qty, max(0.0, (float)$marker)) : 0.0;
    }

    /**
     * Resolve Magento's configured merchandise tax and discount order.
     *
     * @param string $option
     * @param int $store
     * @return bool
     */
    private function taxFlag(string $option, int $store): bool
    {
        return $this->config->isSetFlag('tax/calculation/' . $option, ScopeInterface::SCOPE_STORE, $store);
    }

    /**
     * Read merchandise values at the shipping collection step.
     *
     * @param AbstractItem $item
     * @param bool $includeTax
     * @param bool $afterDiscount
     * @param bool $reduceTaxOnDiscount
     * @param bool $discountIncludesTax
     * @return float
     */
    private function subtotal(
        AbstractItem $item,
        bool $includeTax,
        bool $afterDiscount,
        bool $reduceTaxOnDiscount,
        bool $discountIncludesTax
    ): float {
        $net = (float)$item->getBaseRowTotal();
        $gross = (float)($item->getBaseRowTotalInclTax() ?? $net);
        $discount = $afterDiscount ? (float)$item->getBaseDiscountAmount() : 0.0;
        if ($reduceTaxOnDiscount && $discount > 0 && $net > 0 && $gross > 0) {
            if ($includeTax && !$discountIncludesTax) {
                $discount *= $gross / $net;
            } elseif (!$includeTax && $discountIncludesTax) {
                $discount *= $net / $gross;
            }
        }
        return max(0.0, ($includeTax ? $gross : $net) - $discount);
    }
}
