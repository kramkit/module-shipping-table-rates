<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model;

use InvalidArgumentException;

class Engine
{
    public const HEADER = 'method,title,country,region,postcode,group,min_weight,max_weight,min_qty,max_qty,'
        . 'min_subtotal,max_subtotal,base,per_item,per_weight,percent,minimum,maximum,priority';
    public const MAX_BYTES = 60000;
    public const MAX_ROWS = 500;

    /** @var string|null */
    private ?string $lastCsv = null;
    /** @var list<Rate> */
    private array $rates = [];

    /**
     * Check the whole table, including ambiguous rows outside any sample shipment.
     *
     * @param string $csv
     * @return void
     */
    public function validate(string $csv): void
    {
        $this->compile($csv);
    }

    /**
     * List stable method codes and titles for Magento configuration.
     *
     * @param string $csv
     * @return array<string,string>
     */
    public function methods(string $csv): array
    {
        $methods = [];
        foreach ($this->compile($csv) as $rate) {
            $methods[$rate->method] = $rate->title;
        }
        return $methods;
    }

    /**
     * Return one price per eligible method.
     *
     * @param string $csv
     * @param Shipment $shipment
     * @return array<string,array{title:string,price:string,row:int,priority:int}>
     */
    public function quote(string $csv, Shipment $shipment): array
    {
        return $this->explain($csv, $shipment)['methods'];
    }

    /**
     * Add operator-only row decisions to the method list.
     *
     * @param string $csv
     * @param Shipment $shipment
     * @return array
     */
    public function explain(string $csv, Shipment $shipment): array
    {
        return $this->decide($this->compile($csv), $shipment);
    }

    /**
     * Apply the same winner and incomplete-address rules to an indexed candidate set.
     *
     * @param iterable<Rate> $rates
     * @param Shipment $shipment
     * @param bool $trace
     * @return array
     */
    public function decide(iterable $rates, Shipment $shipment, bool $trace = true): array
    {
        $winners = $pending = $reasons = [];
        foreach ($rates as $rate) {
            $status = $rate->status($shipment);
            if ($trace && (($reasons[$rate->line] ?? '') !== 'matched')) {
                $reasons[$rate->line] = $status;
            }
            $code = $rate->method;
            if ($status === 'incomplete') {
                $pending[$code] = max($pending[$code] ?? -1, $rate->priority);
            }
            if ($status === 'matched' && (!isset($winners[$code]) || $winners[$code]->priority < $rate->priority)) {
                $winners[$code] = $rate;
            }
        }
        $methods = [];
        foreach ($winners as $code => $rate) {
            if (($pending[$code] ?? -1) >= $rate->priority) {
                $reasons[$rate->line] = 'withheld';
                continue;
            }
            $reasons[$rate->line] = 'selected';
            $methods[$code] = [
                'title' => $rate->title,
                'price' => $rate->price($shipment),
                'row' => $rate->line,
                'priority' => $rate->priority,
            ];
        }
        return ['methods' => $methods, 'reasons' => $reasons];
    }

    /**
     * Reuse the latest successful parse only when the entire CSV is identical.
     *
     * @param string $csv
     * @return list<Rate>
     */
    private function compile(string $csv): array
    {
        if ($this->lastCsv === $csv) {
            return $this->rates;
        }
        if (strlen($csv) > self::MAX_BYTES || !mb_check_encoding($csv, 'UTF-8')
            || preg_match('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/', $csv)
        ) {
            throw new InvalidArgumentException('Use a UTF-8 CSV up to 60,000 bytes without control characters.');
        }
        if (trim($csv) === '') {
            return [];
        }
        $lines = preg_split('/\r\n|\r|\n/', preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        if (array_shift($lines) !== self::HEADER) {
            throw new InvalidArgumentException('The CSV header does not match the sample. Keep all columns in order.');
        }
        $keys = explode(',', self::HEADER);
        $rates = $buckets = $titles = [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $number = $index + 2;
            if (count($rates) >= self::MAX_ROWS) {
                throw new InvalidArgumentException('Use at most 500 rates per table.');
            }
            if (strlen($line) > 1024
                || !preg_match('/^(?:"(?:[^"]|"")*"|[^",]*)(?:,(?:"(?:[^"]|"")*"|[^",]*))*$/D', $line)
            ) {
                throw new InvalidArgumentException("Row $number has invalid CSV quoting or exceeds 1,024 bytes.");
            }
            $values = array_map('trim', str_getcsv($line, ',', '"', ''));
            if (count($values) !== count($keys)) {
                throw new InvalidArgumentException("Row $number must contain 19 columns.");
            }
            try {
                $rate = new Rate(array_combine($keys, $values), $number);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("Row $number. " . $e->getMessage(), 0, $e);
            }
            $code = $rate->method;
            if (isset($titles[$code]) && $titles[$code] !== $rate->title) {
                throw new InvalidArgumentException("Row $number changes the title of an existing method.");
            }
            $titles[$code] = $rate->title;
            $buckets[$code . ':' . $rate->priority][] = $rate;
            $rates[] = $rate;
        }
        if (!$rates) {
            throw new InvalidArgumentException('Add a rate below the header or clear the entire field.');
        }
        foreach ($buckets as $bucket) {
            if (count($bucket) > 1) {
                $this->checkConflicts($bucket);
            }
        }
        $this->lastCsv = $csv;
        return $this->rates = $rates;
    }

    /**
     * Compare only intersecting postal intervals, then check the remaining conditions.
     *
     * @param list<Rate> $rates
     */
    private function checkConflicts(array $rates): void
    {
        usort($rates, static fn(Rate $a, Rate $b): int => strcmp($a->postal->start, $b->postal->start));
        foreach ($rates as $index => $first) {
            $end = $first->postal->upperBound();
            for ($i = $index + 1; isset($rates[$i]); $i++) {
                $next = $rates[$i];
                if (strcmp($next->postal->start, $end) > 0) {
                    break;
                }
                if ($first->overlaps($next)) {
                    $lines = [min($first->line, $next->line), max($first->line, $next->line)];
                    throw new InvalidArgumentException(
                        "Rows $lines[0] and $lines[1] overlap for {$first->method}. "
                        . 'Split their conditions or change priority.'
                    );
                }
            }
        }
    }
}
