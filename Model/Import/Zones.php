<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Import;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Postcode;

class Zones
{
    public const HEADER = 'zone,country,region,postcode,exclude';

    /**
     * @param Csv $csv
     */
    public function __construct(private readonly Csv $csv)
    {
    }

    /**
     * Validate named areas before a rate references them.
     *
     * @param string $source
     * @return array
     */
    public function parse(string $source): array
    {
        $zones = [];
        foreach ($this->csv->rows($source, self::HEADER, true) as $line => $row) {
            $key = $row['zone'];
            $country = strtoupper($row['country']);
            $region = mb_strtoupper($row['region'] === '' ? '*' : $row['region']);
            if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $key)
                || !preg_match('/^(?:[A-Z]{2}|\*)$/D', $country)
                || !preg_match('/^(?:[\p{L}\p{N} ._-]{1,32}|\*)$/uD', $region)
                || !in_array($row['exclude'], ['0', '1'], true)
            ) {
                $message = 'Zones. Check the zone name, destination and 0/1 exclusion.';
                throw new Rejected([['row' => $line, 'message' => $message]]);
            }
            try {
                new Postcode($row['postcode']);
            } catch (InvalidArgumentException $e) {
                throw new Rejected([['row' => $line, 'message' => 'Zones. ' . $e->getMessage()]]);
            }
            $zones[$key][(int)$row['exclude']][] = [$country, $region, $row['postcode']];
        }
        foreach ($zones as $key => $parts) {
            if (empty($parts[0]) || count($parts[1] ?? []) > 100) {
                throw new InvalidArgumentException("Zone $key needs an included area and at most 100 exclusions.");
            }
        }
        return $zones;
    }
}
