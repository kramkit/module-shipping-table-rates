<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model;

use InvalidArgumentException;

class Shipment
{
    public const DECIMAL_PATTERN = '/^\d{1,10}(?:\.\d{1,4})?$/D';

    /** @var string */
    public readonly string $country;
    /** @var string */
    public readonly string $region;
    /** @var string */
    public readonly string $postcode;

    /**
     * Normalize destination fields and validate a package in website base units.
     *
     * @param string $country
     * @param string $region
     * @param string $postcode
     * @param string $weight
     * @param string $qty
     * @param string $subtotal
     * @param int|null $group
     * @param bool $free
     */
    public function __construct(
        string $country,
        string $region,
        string $postcode,
        public readonly string $weight,
        public readonly string $qty,
        public readonly string $subtotal,
        public readonly ?int $group = null,
        public readonly bool $free = false
    ) {
        $this->country = strtoupper(trim($country));
        $this->region = mb_strtoupper(trim($region), 'UTF-8');
        $this->postcode = strtoupper(str_replace(Postcode::SEPARATORS, '', trim($postcode)));
        if (!preg_match('/^[A-Z]{2}$/D', $this->country)
            || !preg_match('/^[\p{L}\p{N} ._-]{0,32}$/uD', $this->region)
            || !preg_match('/^[A-Z0-9]{0,32}$/D', $this->postcode)
        ) {
            throw new InvalidArgumentException('Invalid destination.');
        }
        if (!preg_match(self::DECIMAL_PATTERN, $qty)
            || !preg_match(self::DECIMAL_PATTERN, $weight)
            || !preg_match(self::DECIMAL_PATTERN, $subtotal)
            || bccomp($qty, '0', 4) <= 0 || ($group !== null && $group < 0)
        ) {
            throw new InvalidArgumentException('Invalid package values.');
        }
    }
}
