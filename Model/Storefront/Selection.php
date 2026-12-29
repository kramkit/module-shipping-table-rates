<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Storefront;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Shipment;
use Magento\Catalog\Api\Data\ProductCustomOptionInterface as Option;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\DataObject;

class Selection
{
    private const DATE_FIELDS = [
        'date' => '/^\d{1,4}[^\d\p{C}]{1,4}\d{1,2}[^\d\p{C}]{1,4}\d{1,4}$/uD',
        'year' => '/^[1-9]\d{3}$/D',
        'month' => '/^(?:0?[1-9]|1[0-2])$/D',
        'day' => '/^(?:0?[1-9]|[12]\d|3[01])$/D',
        'hour' => '/^(?:[01]?\d|2[0-3])$/D',
        'minute' => '/^[0-5]?\d$/D',
        'day_part' => '/^(?:am|pm)$/iD',
    ];

    /**
     * Determine whether the product has a supported and saleable selection.
     *
     * @param Product $product
     * @return bool
     */
    public function canEstimate(Product $product): bool
    {
        if (!in_array($product->getTypeId(), [Type::TYPE_SIMPLE, Configurable::TYPE_CODE], true)
            || $product->isVirtual()
            || (int)$product->getStatus() !== Status::STATUS_ENABLED
            || !$product->isVisibleInSiteVisibility()
            || !$product->isSaleable()
        ) {
            return false;
        }
        foreach ($product->getOptions() ?: [] as $option) {
            if ($option->getType() === Option::OPTION_TYPE_FILE) {
                return false;
            }
        }
        return true;
    }

    /**
     * Build the buy request from the selected variant and supported custom options.
     *
     * @param Product $product
     * @param int $websiteId
     * @param int $customerGroupId
     * @param string $quantity
     * @param array $attributes
     * @param array $options
     * @return DataObject
     */
    public function request(
        Product $product,
        int $websiteId,
        int $customerGroupId,
        string $quantity,
        array $attributes,
        array $options
    ): DataObject {
        if (!preg_match(Shipment::DECIMAL_PATTERN, $quantity)
            || bccomp($quantity, '0', 4) <= 0
            || bccomp($quantity, '100000', 4) > 0
            || !$this->belongsToWebsite($product, $websiteId)
            || !$this->canEstimate($product)
        ) {
            throw new InvalidArgumentException();
        }

        $product->setCustomerGroupId($customerGroupId);
        $attributes = $this->attributes($product, $attributes, $websiteId, $customerGroupId);
        return new DataObject([
            'qty' => (float)$quantity,
            'super_attribute' => $attributes,
            'options' => $this->options($product, $options),
        ]);
    }

    /**
     * Validate the selection against the parent and its linked child product.
     *
     * @param Product $product
     * @param array $values
     * @param int $websiteId
     * @param int $group
     * @return array<int, int>
     */
    private function attributes(Product $product, array $values, int $websiteId, int $group): array
    {
        if ($product->getTypeId() !== Configurable::TYPE_CODE) {
            if ($values) {
                throw new InvalidArgumentException();
            }
            return [];
        }

        $type = $product->getTypeInstance();
        $selected = [];
        foreach ($type->getConfigurableAttributes($product) as $attribute) {
            $id = (int)$attribute->getAttributeId();
            $selected[$id] = $this->positiveId($values[$id] ?? null);
        }
        if (!$selected || count($values) !== count($selected)) {
            throw new InvalidArgumentException();
        }

        $child = $type->getProductByAttributes($selected, $product);
        if (!$child instanceof Product
            || $child->getTypeId() !== Type::TYPE_SIMPLE
            || $child->isVirtual()
            || (int)$child->getStatus() !== Status::STATUS_ENABLED
            || !$this->belongsToWebsite($child, $websiteId)
            || !$child->isSaleable()
        ) {
            throw new InvalidArgumentException();
        }
        foreach ($child->getOptions() ?: [] as $option) {
            if ($option->getType() === Option::OPTION_TYPE_FILE) {
                throw new InvalidArgumentException();
            }
        }
        $child->setCustomerGroupId($group);
        return $selected;
    }

    /**
     * Check product assignment to the current website.
     *
     * @param Product $product
     * @param int $websiteId
     * @return bool
     */
    private function belongsToWebsite(Product $product, int $websiteId): bool
    {
        return in_array($websiteId, array_map('intval', $product->getWebsiteIds()), true);
    }

    /**
     * Normalize only values belonging to custom options on the selected product.
     *
     * @param Product $product
     * @param array $values
     * @return array
     */
    private function options(Product $product, array $values): array
    {
        $defined = [];
        foreach ($product->getOptions() ?: [] as $option) {
            $defined[(int)$option->getOptionId()] = $option->getType();
        }
        $result = [];
        foreach ($values as $id => $value) {
            $type = $defined[$this->positiveId($id)] ?? null;
            if ($type === null) {
                throw new InvalidArgumentException();
            }
            $result[$id] = match ($type) {
                Option::OPTION_TYPE_FIELD, Option::OPTION_TYPE_AREA => $this->text($value),
                Option::OPTION_TYPE_DROP_DOWN, Option::OPTION_TYPE_RADIO =>
                    $value === '' ? '' : $this->positiveId($value),
                Option::OPTION_TYPE_CHECKBOX, Option::OPTION_TYPE_MULTIPLE => $this->multiple($value),
                Option::OPTION_TYPE_DATE, Option::OPTION_TYPE_DATE_TIME, Option::OPTION_TYPE_TIME =>
                    $this->date($value),
                default => throw new InvalidArgumentException(),
            };
        }
        return $result;
    }

    /**
     * Accept integer IDs from the browser or GraphQL schema.
     *
     * @param mixed $value
     * @return int
     */
    private function positiveId(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9]\d{0,9}$/D', (string)$value)) {
            throw new InvalidArgumentException();
        }
        return (int)$value;
    }

    /**
     * Validate text input before native custom option processing.
     *
     * @param mixed $value
     * @return string
     */
    private function text(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 8192 || !mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/D', $value)
        ) {
            throw new InvalidArgumentException();
        }
        return $value;
    }

    /**
     * Normalize a list of selected values for a multi-select control.
     *
     * @param mixed $value
     * @return list<int>
     */
    private function multiple(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 100) {
            throw new InvalidArgumentException();
        }
        return array_values(array_unique(array_map($this->positiveId(...), $value)));
    }

    /**
     * Accept date components used by the product form and check calendar dates.
     *
     * @param mixed $value
     * @return array
     */
    private function date(mixed $value): array
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException();
        }
        $result = [];
        foreach ($value as $field => $input) {
            if (!isset(self::DATE_FIELDS[$field]) || !is_string($input) || strlen($input) > 32) {
                throw new InvalidArgumentException();
            }
            if ($input !== '') {
                if (!preg_match(self::DATE_FIELDS[$field], $input)) {
                    throw new InvalidArgumentException();
                }
                $result[$field] = $input;
            }
        }
        if (isset($result['month'], $result['day'], $result['year'])
            && !checkdate((int)$result['month'], (int)$result['day'], (int)$result['year'])
        ) {
            throw new InvalidArgumentException();
        }
        return $result;
    }
}
