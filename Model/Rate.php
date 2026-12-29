<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model;

use InvalidArgumentException;

class Rate
{
    private const DIMENSIONS = ['weight', 'qty', 'subtotal'];

    /** @var Postcode */
    public readonly Postcode $postal;
    /** @var array<string,string> */
    private readonly array $fields;
    /** @var string */
    public readonly string $method;
    /** @var string */
    public readonly string $title;
    /** @var int */
    public readonly int $priority;

    /**
     * Validate one CSV record and retain its physical line number.
     *
     * @param array $fields
     * @param int $line
     * @param array $exclusions
     */
    public function __construct(
        array $fields,
        public readonly int $line,
        public readonly array $exclusions = []
    ) {
        $this->method = $fields['method'];
        $this->title = $fields['title'];
        if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $this->method)) {
            throw new InvalidArgumentException(
                'Use up to 32 lowercase letters, digits or underscores. Start with a letter.'
            );
        }
        if ($this->title === '' || mb_strlen($this->title) > 80 || preg_match('/^[=+@-]|[<>]/u', $this->title)) {
            throw new InvalidArgumentException('Use a plain method title of 1 to 80 characters.');
        }
        foreach (['group', 'region'] as $field) {
            if ($fields[$field] === '') {
                $fields[$field] = '*';
            }
        }
        $fields['country'] = strtoupper($fields['country']);
        $fields['region'] = mb_strtoupper($fields['region'], 'UTF-8');
        if (!preg_match('/^(?:[A-Z]{2}|\*)$/D', $fields['country'])
            || !preg_match('/^(?:[\p{L}\p{N} ._-]{1,32}|\*)$/uD', $fields['region'])
            || !preg_match('/^(?:0|[1-9]\d{0,8}|\*)$/D', $fields['group'])
        ) {
            throw new InvalidArgumentException('Check the country code, region and customer group ID.');
        }
        $this->postal = new Postcode($fields['postcode']);
        if ($fields['priority'] !== '' && !preg_match('/^\d{1,5}$/D', $fields['priority'])) {
            throw new InvalidArgumentException('Priority must be an integer from 0 to 99999.');
        }
        $this->priority = (int)$fields['priority'];
        foreach (self::DIMENSIONS as $dimension) {
            $min = 'min_' . $dimension;
            $max = 'max_' . $dimension;
            $fields[$min] = $this->decimal($fields, $min);
            $fields[$max] = $this->decimal($fields, $max, '');
            if ($fields[$max] !== '' && bccomp($fields[$min], $fields[$max], 4) >= 0) {
                throw new InvalidArgumentException($max . ' must be greater than ' . $min . '.');
            }
        }
        foreach (['base', 'per_item', 'per_weight', 'percent', 'minimum', 'maximum'] as $field) {
            $fields[$field] = $this->decimal($fields, $field, $field === 'maximum' ? '' : '0');
        }
        if (bccomp($fields['percent'], '100', 4) > 0
            || ($fields['maximum'] !== '' && bccomp($fields['minimum'], $fields['maximum'], 4) > 0)
        ) {
            throw new InvalidArgumentException('Check the percentage (0 to 100) and the minimum and maximum fees.');
        }
        $this->fields = $fields;
    }

    /**
     * Resolve the blank value policy before accepting a charge or boundary.
     *
     * @param array $fields
     * @param string $name
     * @param string $default
     * @return string
     */
    private function decimal(array $fields, string $name, string $default = '0'): string
    {
        if ($fields[$name] === '' && $name !== 'base') {
            return $default;
        }
        if (!preg_match(Shipment::DECIMAL_PATTERN, $fields[$name])) {
            throw new InvalidArgumentException('Use up to four decimal places and no sign for ' . $name . '.');
        }
        return $fields[$name];
    }

    /**
     * Check the intersection of all conditions for one method and priority.
     *
     * @param Rate $other
     * @return bool
     */
    public function overlaps(self $other): bool
    {
        $a = $this->fields;
        $b = $other->fields;
        foreach (['country', 'region', 'group'] as $key) {
            if ($a[$key] !== '*' && $b[$key] !== '*' && $a[$key] !== $b[$key]) {
                return false;
            }
        }
        foreach (self::DIMENSIONS as $dimension) {
            $min = 'min_' . $dimension;
            $max = 'max_' . $dimension;
            if (($a[$max] !== '' && bccomp($a[$max], $b[$min], 4) <= 0)
                || ($b[$max] !== '' && bccomp($b[$max], $a[$min], 4) <= 0)
            ) {
                return false;
            }
        }
        return $this->postal->intersects($other->postal)
            && !$this->excludes($other) && !$other->excludes($this);
    }

    /**
     * Identify the first mismatch or a missing address field that could affect eligibility.
     *
     * @param Shipment $shipment
     * @return string
     */
    public function status(Shipment $shipment): string
    {
        $f = $this->fields;
        if ($f['country'] !== '*' && $f['country'] !== $shipment->country) {
            return 'country';
        }
        if ($f['group'] !== '*' && $f['group'] !== (string)$shipment->group) {
            return 'group';
        }
        foreach (self::DIMENSIONS as $dimension) {
            $value = $shipment->$dimension;
            $max = $f['max_' . $dimension];
            if (bccomp($value, $f['min_' . $dimension], 4) < 0 || ($max !== '' && bccomp($value, $max, 4) >= 0)) {
                return $dimension;
            }
        }
        if ($shipment->region !== '' && $f['region'] !== '*' && $shipment->region !== $f['region']) {
            return 'region';
        }
        if ($shipment->postcode !== '' && !$this->postal->matches($shipment->postcode)) {
            return 'postcode';
        }
        foreach ($this->exclusions as [$country, $region, $postal]) {
            if (($country !== '*' && $shipment->country !== $country)
                || ($region !== '*' && $shipment->region !== '' && $shipment->region !== $region)
            ) {
                continue;
            }
            $pattern = new Postcode($postal);
            if ($shipment->postcode !== '' && !$pattern->matches($shipment->postcode)) {
                continue;
            }
            if (($region !== '*' && $shipment->region === '')
                || ($shipment->postcode === '' && !$pattern->matches(''))
            ) {
                return 'incomplete';
            }
            return 'excluded';
        }
        if (($shipment->region === '' && $f['region'] !== '*')
            || ($shipment->postcode === '' && !$this->postal->matches(''))
        ) {
            return 'incomplete';
        }
        return 'matched';
    }

    /**
     * Return the normalized row for the revision index.
     */
    public function fields(): array
    {
        return $this->fields;
    }

    /**
     * Identify a row fully covered by a higher-priority rule.
     *
     * @param Rate $other
     * @return bool
     */
    public function covers(self $other): bool
    {
        if ($this->exclusions && $this->exclusions !== $other->exclusions) {
            return false;
        }
        foreach (['country', 'region', 'group'] as $key) {
            if ($this->fields[$key] !== '*' && $this->fields[$key] !== $other->fields[$key]) {
                return false;
            }
        }
        foreach (self::DIMENSIONS as $dimension) {
            $min = 'min_' . $dimension;
            $max = 'max_' . $dimension;
            if (bccomp($this->fields[$min], $other->fields[$min], 4) > 0
                || ($this->fields[$max] !== '' && ($other->fields[$max] === ''
                    || bccomp($this->fields[$max], $other->fields[$max], 4) < 0))
            ) {
                return false;
            }
        }
        return $this->postal->covers($other->postal);
    }

    /**
     * Check whether a zone exception completely removes a second destination.
     *
     * @param Rate $other
     * @return bool
     */
    public function excludes(self $other): bool
    {
        foreach ($this->exclusions as [$country, $region, $postal]) {
            if (($country === '*' || $country === $other->fields['country'])
                && ($region === '*' || $region === $other->fields['region'])
                && (new Postcode($postal))->covers($other->postal)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Compute the base-currency fee using exact decimals and one final rounding step.
     *
     * @param Shipment $shipment
     * @return string
     */
    public function price(Shipment $shipment): string
    {
        if ($shipment->free) {
            return '0.00';
        }
        $f = $this->fields;
        $total = bcadd($f['base'], bcmul($f['per_item'], $shipment->qty, 8), 10);
        $total = bcadd($total, bcmul($f['per_weight'], $shipment->weight, 8), 10);
        $total = bcadd($total, bcdiv(bcmul($f['percent'], $shipment->subtotal, 8), '100', 10), 10);
        if (bccomp($total, $f['minimum'], 10) < 0) {
            $total = $f['minimum'];
        }
        if ($f['maximum'] !== '' && bccomp($total, $f['maximum'], 10) > 0) {
            $total = $f['maximum'];
        }
        // All charges are nonnegative. Round once, after applying the fee limits.
        return bcadd($total, '0.005', 2);
    }
}
