<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Revision;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Import\Csv;
use KramKit\ShippingTableRates\Model\Import\Rejected;
use KramKit\ShippingTableRates\Model\Shipment;

class Scenarios
{
    public const HEADER = 'name,country,region,postcode,weight,qty,subtotal,group,free,expected_method,max_price';

    /**
     * @param Csv $csv
     */
    public function __construct(private readonly Csv $csv)
    {
    }

    /**
     * Parse a reusable synthetic test suite. A blank group represents unknown customer context.
     *
     * @param string $source
     * @return array
     */
    public function parse(string $source): array
    {
        $suite = [];
        foreach ($this->csv->rows($source, self::HEADER, true) as $line => $row) {
            $name = $row['name'];
            if ($name === '' || mb_strlen($name) > 80 || preg_match('/^[+=@-]|[<>]/u', $name)
                || isset($suite[$name]) || !preg_match('/^\d{0,9}$/D', $row['group'])
                || !in_array($row['free'], ['0', '1'], true)
                || !preg_match('/^(?:[a-z][a-z0-9_]{0,31})?$/D', $row['expected_method'])
                || ($row['max_price'] !== '' && !preg_match(Shipment::DECIMAL_PATTERN, $row['max_price']))
            ) {
                $message = 'Scenarios. Check the unique name, group, free flag, service and fee limit.';
                throw new Rejected([['row' => $line, 'message' => $message]]);
            }
            try {
                $shipment = new Shipment(
                    $row['country'],
                    $row['region'],
                    $row['postcode'],
                    $row['weight'],
                    $row['qty'],
                    $row['subtotal'],
                    $row['group'] === '' ? null : (int)$row['group'],
                    $row['free'] === '1'
                );
                $suite[$name] = [$shipment, $row['expected_method'], $row['max_price']];
            } catch (InvalidArgumentException $e) {
                throw new Rejected([['row' => $line, 'message' => 'Scenarios. ' . $e->getMessage()]]);
            }
        }
        return $suite;
    }

    /**
     * Compare every method, including an expected service missing from both tables.
     *
     * @param Snapshot $before
     * @param Snapshot $after
     * @param string $source
     * @param array $warnings
     * @return array
     */
    public function compare(Snapshot $before, Snapshot $after, string $source, array $warnings = []): array
    {
        $suite = $this->parse($source);
        $summary = array_fill_keys(['added', 'lost', 'unchanged', 'increased', 'decreased', 'unavailable'], 0);
        $summary['scenarios'] = count($suite);
        $summary['failures'] = 0;
        $summary['new_free'] = 0;
        $changes = [];
        foreach ($suite as $name => [$shipment, $expected, $ceiling]) {
            $previous = $before->quote($shipment);
            $decision = $after->explain($shipment);
            $draft = $decision['methods'];
            $codes = array_keys($previous + $draft + ($expected === '' ? [] : [$expected => true]));
            $failed = false;
            foreach ($codes ?: [''] as $code) {
                $old = $previous[$code]['price'] ?? null;
                $new = $draft[$code]['price'] ?? null;
                $status = match (true) {
                    $new === null => $old === null ? 'unavailable' : 'lost',
                    $old === null => 'added',
                    $old === $new => 'unchanged',
                    bccomp($old, $new, 2) < 0 => 'increased',
                    default => 'decreased',
                };
                ++$summary[$status];
                $issues = [];
                if ($new === null && $expected !== '' && $code === $expected) {
                    $issues[] = 'Required service missing';
                    $failed = true;
                }
                if ($new !== null && ($expected === '' || $expected === $code)
                    && $ceiling !== '' && bccomp($new, $ceiling, 4) > 0
                ) {
                    $issues[] = 'Above maximum ' . $ceiling;
                    $failed = true;
                }
                if (!$draft) {
                    $issues[] = in_array('incomplete', $decision['reasons'], true)
                        ? 'Incomplete destination' : 'No coverage for this shipment';
                } elseif ($new === null) {
                    $issues[] = 'No matching service row';
                }
                if ($new === '0.00' && $old !== '0.00' && !$shipment->free) {
                    ++$summary['new_free'];
                    $issues[] = 'New free delivery';
                }
                $row = $draft[$code]['row'] ?? null;
                $reason = implode('. ', $issues);
                if ($reason !== '' && count($warnings) < 200) {
                    $warnings[] = $name . ' · ' . $code . ' — ' . $reason;
                }
                $changes[] = [
                    'scenario' => (string)$name,
                    'method' => $code,
                    'before' => $old,
                    'after' => $new,
                    'status' => $status,
                    'before_row' => $previous[$code]['row'] ?? null,
                    'row' => $row,
                    'reason' => $reason,
                ];
                if (count($changes) > 30000) {
                    throw new InvalidArgumentException('Split suites exceeding 30,000 service results.');
                }
            }
            if ($failed) {
                ++$summary['failures'];
            }
        }
        if (!$suite) {
            $warnings[] = 'Add at least one scenario before approval.';
        }
        return [
            'active_id' => $before->id,
            'revision_id' => $after->id,
        ] + compact('changes', 'summary', 'warnings');
    }
}
