<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Basket;

use InvalidArgumentException;

class Policy
{
    public const PREFIX = 'carriers/kramkitrates/';
    private const CODE = '/^[a-z][a-z0-9_]{0,31}$/D';
    private const OPTIONS = [
        'dimensional' => ['0', '1'],
        'dimension_unit' => ['cm', 'mm', 'in'],
        'missing_dimensions' => ['actual', 'withhold'],
        'class_aggregation' => ['whole', 'sum', 'max'],
        'subtotal_basis' => ['native', 'exclusive', 'inclusive'],
        'discount_basis' => ['after', 'before'],
        'virtual_subtotal' => ['include', 'exclude'],
        'partial_free' => ['0', '1'],
    ];
    public const DEFAULTS = [
        'dimensional' => '0',
        'dimension_attributes' => 'shipping_length,shipping_width,shipping_height',
        'dimension_unit' => 'cm',
        'dimension_divisor' => '5000',
        'missing_dimensions' => 'actual',
        'class_attribute' => '',
        'class_rules' => 'default=*',
        'class_aggregation' => 'whole',
        'subtotal_basis' => 'native',
        'discount_basis' => 'after',
        'virtual_subtotal' => 'include',
        'partial_free' => '0',
        'free_methods' => '',
    ];

    /** @var array<string, string> */
    private readonly array $settings;
    /** @var array<string, list<string>> */
    public readonly array $classes;
    /** @var list<string> */
    public readonly array $freeMethods;

    /**
     * Apply store overrides and validate rule syntax.
     *
     * @param string[] $settings
     */
    public function __construct(array $settings)
    {
        $this->settings = array_replace(self::DEFAULTS, $settings);
        foreach ($this->settings as $field => $value) {
            $this->validate($field, $value);
        }
        $this->classes = $this->get('class_attribute') === ''
            ? ['default' => ['*']]
            : $this->classRules($this->get('class_rules'));
        $this->freeMethods = $this->methods($this->get('free_methods'), false);
    }

    /**
     * Read an effective configuration value.
     *
     * @param string $field
     * @return string
     */
    public function get(string $field): string
    {
        return $this->settings[$field];
    }

    /**
     * Determine whether the native package needs physical-line calculations.
     *
     * @return bool
     */
    public function rateLines(): bool
    {
        return $this->get('class_attribute') !== '' || $this->get('dimensional') === '1'
            || $this->get('subtotal_basis') !== 'native' || $this->get('virtual_subtotal') === 'exclude'
            || $this->get('partial_free') === '1';
    }

    /**
     * Reject unsupported values and malformed rules.
     *
     * @param string $field
     * @param string $value
     * @return void
     */
    private function validate(string $field, string $value): void
    {
        if (isset(self::OPTIONS[$field]) && !in_array($value, self::OPTIONS[$field], true)) {
            throw new InvalidArgumentException('Choose a supported shipping policy option.');
        }
        switch ($field) {
            case 'dimension_attributes':
                $attributes = array_map('trim', explode(',', $value));
                if (count($attributes) !== 3 || count(array_unique($attributes)) !== 3) {
                    throw new InvalidArgumentException('Enter three distinct product attribute codes.');
                }
                foreach ($attributes as $attribute) {
                    $this->validateCode($attribute);
                }
                break;
            case 'dimension_divisor':
                if (!preg_match('/^[1-9][0-9]{0,6}(?:\.[0-9]{1,4})?$/D', $value)) {
                    throw new InvalidArgumentException('Enter a dimensional divisor from 1 to 9,999,999.9999.');
                }
                break;
            case 'class_attribute':
                if ($value !== '') {
                    $this->validateCode($value);
                }
                break;
            case 'class_rules':
                $this->classRules($value);
                break;
            case 'free_methods':
                $this->methods($value, false);
                break;
        }
    }

    /**
     * Read one allowlist per class and require an explicit default.
     *
     * @param string $text
     * @return array<string, list<string>>
     */
    private function classRules(string $text): array
    {
        if (strlen($text) > 8192) {
            throw new InvalidArgumentException('Shipping class rules must be at most 8,192 bytes.');
        }
        $classes = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $pair = array_map('trim', explode('=', $line, 2));
            if (count($pair) !== 2) {
                throw new InvalidArgumentException('Enter each class rule as class_code=method_code,method_code.');
            }
            [$class, $methods] = $pair;
            $this->validateCode($class);
            if (isset($classes[$class]) || count($classes) >= 32 || $methods === '') {
                throw new InvalidArgumentException('Define up to 32 unique shipping classes with at least one method.');
            }
            $classes[$class] = $this->methods($methods, true);
        }
        if (!isset($classes['default'])) {
            throw new InvalidArgumentException('Define a default shipping class for products with a blank class.');
        }
        return $classes;
    }

    /**
     * Parse a bounded allowlist of stable carrier method codes.
     *
     * @param string $value
     * @param bool $allowWildcard
     * @return list<string>
     */
    private function methods(string $value, bool $allowWildcard): array
    {
        if ($value === '' || ($allowWildcard && $value === '*')) {
            return $value === '' ? [] : ['*'];
        }
        $methods = array_map('trim', explode(',', $value));
        if (count($methods) > 32 || count(array_unique($methods)) !== count($methods)) {
            throw new InvalidArgumentException('Use up to 32 distinct method codes in each shipping policy list.');
        }
        foreach ($methods as $method) {
            $this->validateCode($method);
        }
        return $methods;
    }

    /**
     * Validate a shipping class, attribute or method code.
     *
     * @param string $value
     * @return void
     */
    private function validateCode(string $value): void
    {
        if (!preg_match(self::CODE, $value)) {
            throw new InvalidArgumentException(
                'Use codes of up to 32 lowercase letters, numbers or underscores. Start with a letter.'
            );
        }
    }
}
