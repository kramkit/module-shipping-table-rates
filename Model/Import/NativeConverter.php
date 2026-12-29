<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Import;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Engine;
use KramKit\ShippingTableRates\Model\Rate;
use KramKit\ShippingTableRates\Model\Shipment;

class NativeConverter
{
    private const HEADINGS = [
        'weight' => 'Weight (and above)',
        'price' => 'Order Subtotal (and above)',
        'qty' => '# of Items (and above)',
    ];

    /**
     * @param Csv $csv
     */
    public function __construct(private readonly Csv $csv)
    {
    }

    /**
     * Convert Magento threshold ladders separately for each destination.
     *
     * @param string $source
     * @param string $format
     * @param string $method
     * @param string $title
     * @param array $countryCodes
     * @return string
     */
    public function convert(string $source, string $format, string $method, string $title, array $countryCodes): string
    {
        if (!isset(self::HEADINGS[$format])) {
            throw new InvalidArgumentException('Choose a native weight, subtotal or quantity file.');
        }
        $dimension = $format === 'price' ? 'subtotal' : $format;
        $rows = [];
        $errors = [];
        foreach ($this->csv->records($source) as $line => $values) {
            if ($line === 1) {
                $header = ['Country', 'Region/State', 'Zip/Postal Code', self::HEADINGS[$format], 'Shipping Price'];
                if ($values !== $header) {
                    throw new InvalidArgumentException('The file must match the selected native en_US export header.');
                }
                continue;
            }
            if (count($values) !== 5) {
                throw new Rejected([['row' => $line, 'message' => 'Expected five native fields.']]);
            }
            [$country, $region, $postal, $threshold, $price] = $values;
            $country = strtoupper($country);
            $country = $country === '*' ? '*' : ($countryCodes[$country] ?? '');
            $region = $region === '' ? '*' : mb_strtoupper($region);
            $postal = $postal === '' ? '*' : strtoupper($postal);
            if ($country === '' || !preg_match('/^(?:\*|[A-Z0-9 -]{1,32})$/D', $postal)
                || !preg_match(Shipment::DECIMAL_PATTERN, $threshold)
                || !preg_match(Shipment::DECIMAL_PATTERN, $price)
            ) {
                $errors[] = ['row' => $line, 'message' => 'Check the ISO country, postal code, threshold and price.'];
            } else {
                $key = implode("\t", [$country, $region, $postal]);
                $value = bcadd($threshold, '0', 4);
                if (isset($rows[$key][$value])) {
                    $errors[] = ['row' => $line, 'message' => 'Duplicate destination and threshold.'];
                } else {
                    $rows[$key][$value] = $price;
                }
            }
            if (count($errors) >= 100) {
                break;
            }
        }
        if ($errors) {
            throw new Rejected($errors);
        }
        if (!$rows) {
            throw new InvalidArgumentException('The native table has no rates.');
        }
        $source = Engine::HEADER . "\n";
        foreach ($rows as $key => $steps) {
            [$country, $region, $postal] = explode("\t", $key);
            uksort($steps, static fn($a, $b) => bccomp((string)$a, (string)$b, 4));
            $limits = array_keys($steps);
            foreach ($limits as $i => $lower) {
                $fields = array_fill_keys(explode(',', Engine::HEADER), '');
                $fields = array_replace($fields, compact('method', 'title', 'country', 'region'), [
                    'postcode' => $postal, 'base' => $steps[$lower],
                    'min_' . $dimension => $lower, 'max_' . $dimension => $limits[$i + 1] ?? '',
                    'priority' => (string)(($country === '*' ? 0 : 8) + ($region === '*' ? 0 : 4)
                        + ($postal === '*' ? 0 : 2)),
                ]);
                new Rate($fields, $i + 2);
                $source .= $this->csv->encode($fields);
                // Preserve five-digit US rates for ZIP+4. A full nine-digit override still wins.
                if ($country === 'US' && preg_match('/^\d{5}$/D', $postal)) {
                    $fields['postcode'] = $postal . '0000..' . $postal . '9999';
                    $fields['priority'] = (string)((int)$fields['priority'] - 1);
                    $source .= $this->csv->encode($fields);
                }
                if (strlen($source) > Csv::BYTES) {
                    throw new InvalidArgumentException('The converted table exceeds 12 MiB. Split the source file.');
                }
            }
        }
        return $source;
    }
}
