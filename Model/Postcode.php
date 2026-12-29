<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model;

use InvalidArgumentException;

/** Postal numbers stay strings so that 02108 and 2108 remain different destinations. */
class Postcode
{
    public const SEPARATORS = [' ', '-'];

    /** @var string */
    public readonly string $start;
    /** @var string|null */
    private readonly ?string $end;
    /** @var bool */
    private readonly bool $prefix;

    /**
     * Build an exact match, postal prefix or inclusive range from a CSV cell.
     *
     * @param string $value
     */
    public function __construct(string $value)
    {
        if (preg_match('/^(\d{1,32})\.\.(\d{1,32})$/D', $value, $parts)
            && strlen($parts[1]) === strlen($parts[2]) && strcmp($parts[1], $parts[2]) <= 0
        ) {
            $this->start = $parts[1];
            $this->end = $parts[2];
            $this->prefix = false;
            return;
        }
        $normalized = strtoupper(str_replace(self::SEPARATORS, '', trim($value)));
        if ($value !== '' && $value !== '*' && !preg_match('/^[A-Z0-9]{1,32}\*?$/D', $normalized)) {
            throw new InvalidArgumentException('Use a postcode, a prefix like K1A* or a range like 01000..01999.');
        }
        $this->start = rtrim($normalized, '*');
        $this->prefix = $normalized === '' || str_ends_with($normalized, '*');
        $this->end = null;
    }

    /**
     * Return an inclusive sort bound. The tilde sorts after every valid postal character.
     */
    public function upperBound(): string
    {
        return $this->prefix ? $this->start . '~' : ($this->end ?? $this->start);
    }

    /**
     * Index ranges by their common numeric prefix and width. Final comparisons remain exact.
     */
    public function lookupKey(): string
    {
        if ($this->end === null) {
            return ($this->prefix ? '^' : '=') . $this->start;
        }
        $length = strlen($this->start);
        $i = 0;
        while ($i < $length && $this->start[$i] === $this->end[$i]) {
            ++$i;
        }
        return 'r' . $length . ':' . substr($this->start, 0, $i);
    }

    /**
     * Determine complete coverage, including the width of numeric intervals.
     *
     * @param Postcode $other
     * @return bool
     */
    public function covers(self $other): bool
    {
        if ($other->prefix) {
            return $this->prefix && $this->matches($other->start);
        }
        return $this->matches($other->start) && $this->matches($other->end ?? $other->start);
    }

    /**
     * Test an already normalized destination.
     *
     * @param string $code
     * @return bool
     */
    public function matches(string $code): bool
    {
        if ($this->end !== null) {
            return strlen($code) === strlen($this->start) && preg_match('/^\d+$/D', $code)
                && strcmp($code, $this->start) >= 0 && strcmp($code, $this->end) <= 0;
        }
        return $this->prefix ? str_starts_with($code, $this->start) : $code === $this->start;
    }

    /**
     * Determine whether two postal conditions share a possible destination.
     *
     * @param Postcode $other
     * @return bool
     */
    public function intersects(self $other): bool
    {
        if ($this->end === null && !$this->prefix) {
            return $other->matches($this->start);
        }
        if ($other->end === null && !$other->prefix) {
            return $this->matches($other->start);
        }
        if ($this->prefix && $other->prefix) {
            return $this->matches($other->start) || $other->matches($this->start);
        }
        if ($this->prefix) {
            return $other->intersects($this);
        }
        $width = strlen($this->start);
        if ($other->prefix) {
            if (strlen($other->start) > $width || !preg_match('/^\d*$/D', $other->start)) {
                return false;
            }
            $start = str_pad($other->start, $width, '0');
            $end = str_pad($other->start, $width, '9');
        } else {
            if (strlen($other->start) !== $width) {
                return false;
            }
            $start = $other->start;
            $end = $other->end;
        }
        return strcmp($start, $this->end) <= 0 && strcmp($end, $this->start) >= 0;
    }
}
