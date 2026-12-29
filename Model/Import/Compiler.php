<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Import;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Engine;
use KramKit\ShippingTableRates\Model\Rate;

class Compiler
{
    /**
     * @param Csv $csv
     * @param Zones $zones
     */
    public function __construct(private readonly Csv $csv, private readonly Zones $zones)
    {
    }

    /**
     * Pass validated records to a transactional sink. No expanded rule objects survive a batch.
     *
     * @param string $source
     * @param string $zones
     * @param callable $accept
     * @return array
     */
    public function build(string $source, string $zones, callable $accept): array
    {
        $areas = $this->zones->parse($zones);
        $buckets = $titles = $errors = [];
        $count = $bytes = 0;
        foreach ($this->csv->rows($source, Engine::HEADER) as $line => $fields) {
            try {
                foreach ($this->expand($fields, $areas, $line) as $rate) {
                    $code = $rate->method;
                    $this->checkService($rate, $titles);
                    $titles[$code] = $rate->title;
                    $data = $rate->fields();
                    $payload = json_encode(array_values($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    $excluded = json_encode($rate->exclusions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    $bytes += strlen($payload) + strlen($excluded);
                    if (++$count > Csv::LIMIT || $bytes > 50331648) {
                        $this->rejectExpansion($line);
                    }
                    // Sorting compact strings keeps the sweep independent of PHP object memory.
                    $buckets[$code][] = $rate->postal->start . "\t" . $rate->postal->upperBound()
                        . "\t" . $line . "\t" . $payload . "\t" . $excluded;
                    $accept([
                        'position' => $count,
                        'source_line' => $line,
                        'country' => $data['country'],
                        'region' => $data['region'],
                        'postal_key' => $rate->postal->lookupKey(),
                        'group_code' => $data['group'],
                        'method' => $code,
                        'priority' => $rate->priority,
                        'payload' => $payload,
                        'exclusions' => $excluded,
                    ]);
                }
            } catch (Rejected $e) {
                throw $e;
            } catch (InvalidArgumentException $e) {
                $errors[] = ['row' => $line, 'message' => $e->getMessage()];
                if (count($errors) === 100) {
                    break;
                }
            }
        }
        if ($errors) {
            throw new Rejected($errors);
        }
        if (!$count) {
            throw new InvalidArgumentException('Add at least one valid rate before saving a draft.');
        }
        $warnings = [];
        foreach ($buckets as $bucket) {
            $this->inspect($bucket, $warnings);
        }
        return ['services' => $titles, 'warnings' => array_values($warnings), 'count' => $count];
    }

    /**
     * Expand one source row into validated destination rules.
     *
     * @param array $fields
     * @param array $areas
     * @param int $line
     * @return \Generator
     */
    private function expand(array $fields, array $areas, int $line): \Generator
    {
        if (!str_starts_with($fields['country'], '@')) {
            yield new Rate($fields, $line);
            return;
        }
        $key = substr($fields['country'], 1);
        if (!isset($areas[$key]) || !in_array($fields['region'], ['', '*'], true)
            || !in_array($fields['postcode'], ['', '*'], true)
        ) {
            throw new InvalidArgumentException('Use a defined zone with unrestricted region and postcode.');
        }
        foreach ($areas[$key][0] as [$country, $region, $postcode]) {
            $location = compact('country', 'region', 'postcode');
            yield new Rate(array_replace($fields, $location), $line, $areas[$key][1] ?? []);
        }
    }

    /**
     * Verify the service title and ensure at least one destination survives.
     *
     * @param Rate $rate
     * @param array $titles
     * @return void
     */
    private function checkService(Rate $rate, array $titles): void
    {
        $code = $rate->method;
        if (isset($titles[$code]) && $titles[$code] !== $rate->title) {
            throw new InvalidArgumentException('Use a consistent title for each method.');
        }
        if ($rate->excludes($rate)) {
            throw new InvalidArgumentException('A zone exclusion removes an entire included area.');
        }
        if (!isset($titles[$code]) && count($titles) >= 200) {
            throw new InvalidArgumentException('Use up to 200 service codes.');
        }
    }

    /**
     * Stop compilation immediately on a hard capacity limit.
     *
     * @param int $line
     * @return never
     */
    private function rejectExpansion(int $line): never
    {
        throw new Rejected([['row' => $line, 'message' => 'Reduce the expanded zone table size.']]);
    }

    /**
     * Rehydrate only intervals that may intersect. Fail closed on pathologically dense tables.
     *
     * @param string[] $bucket
     * @param array $warnings
     * @return void
     */
    private function inspect(array $bucket, array &$warnings): void
    {
        sort($bucket, SORT_STRING);
        $checks = 0;
        $errors = [];
        foreach ($bucket as $i => $packed) {
            [, $end, $line, $row, $zones] = explode("\t", $packed);
            $first = null;
            for ($j = $i + 1; isset($bucket[$j]); $j++) {
                [$start, , $nextLine, $other, $otherZones] = explode("\t", $bucket[$j]);
                if (strcmp($start, $end) > 0) {
                    break;
                }
                if (++$checks > 1500000) {
                    throw new InvalidArgumentException('Too many postal intersections. Split by zone.');
                }
                if ($line === $nextLine) {
                    continue;
                }
                $first ??= $this->hydrate($row, (int)$line, $zones);
                $second = $this->hydrate($other, (int)$nextLine, $otherZones);
                if (!$first->overlaps($second)) {
                    continue;
                }
                if ($first->priority === $second->priority) {
                    $errors[] = [
                        'row' => (int)$nextLine,
                        'message' => "Overlaps row $line for {$first->method}. Split conditions or change priority.",
                    ];
                    if (count($errors) >= 100) {
                        throw new Rejected($errors);
                    }
                    continue;
                }
                [$winner, $loser] = $first->priority > $second->priority ? [$first, $second] : [$second, $first];
                if (count($warnings) < 100 && $winner->covers($loser)) {
                    $warnings[$loser->line] = "Row {$winner->line} shadows an area of row {$loser->line}.";
                }
            }
        }
        if ($errors) {
            throw new Rejected($errors);
        }
    }

    /**
     * Build an engine row from validated index data.
     *
     * @param string $payload
     * @param int $line
     * @param string $excluded
     * @return Rate
     */
    public function hydrate(string $payload, int $line, string $excluded): Rate
    {
        return new Rate(
            array_combine(explode(',', Engine::HEADER), json_decode($payload, true, 8, JSON_THROW_ON_ERROR)),
            $line,
            json_decode($excluded, true, 8, JSON_THROW_ON_ERROR)
        );
    }
}
