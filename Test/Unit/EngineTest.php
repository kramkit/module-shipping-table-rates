<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Test\Unit;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Engine;
use KramKit\ShippingTableRates\Model\Shipment;
use PHPUnit\Framework\TestCase;

class EngineTest extends TestCase
{
    private const HEADER = [
        'method', 'title', 'country', 'region', 'postcode', 'group',
        'min_weight', 'max_weight', 'min_qty', 'max_qty', 'min_subtotal', 'max_subtotal',
        'base', 'per_item', 'per_weight', 'percent', 'minimum', 'maximum', 'priority',
    ];

    public function testCalculatesComponentsAndRoundsHalfUp(): void
    {
        $csv = $this->csv([
            'base' => '1.005', 'per_item' => '0.25', 'per_weight' => '0.10', 'percent' => '2',
        ]);
        $quote = (new Engine())->quote($csv, $this->shipment(weight: '2', qty: '3', subtotal: '10'));

        self::assertSame('Standard', $quote['standard']['title']);
        self::assertSame('2.16', $quote['standard']['price']);
        self::assertSame(2, $quote['standard']['row']);
    }

    public function testAppliesCapsBeforeRounding(): void
    {
        $engine = new Engine();
        $shipment = $this->shipment();
        self::assertSame('2.01', $engine->quote($this->csv([
            'base' => '1', 'minimum' => '2.005',
        ]), $shipment)['standard']['price']);
        self::assertSame('3.00', $engine->quote($this->csv([
            'base' => '9', 'maximum' => '3',
        ]), $shipment)['standard']['price']);
    }

    public function testUsesHighestPriorityIndependentlyForEachMethod(): void
    {
        $csv = $this->csv(
            ['base' => '5', 'priority' => '0'],
            ['base' => '3', 'priority' => '10', 'country' => 'US'],
            ['method' => 'express', 'title' => 'Express', 'base' => '12']
        );
        $quotes = (new Engine())->quote($csv, $this->shipment());
        self::assertSame('3.00', $quotes['standard']['price']);
        self::assertSame(3, $quotes['standard']['row']);
        self::assertSame('12.00', $quotes['express']['price']);
    }

    public function testAdjacentBoundsAreAllowedAndMaximumIsExclusive(): void
    {
        $csv = $this->csv(
            ['min_weight' => '0', 'max_weight' => '5', 'base' => '1'],
            ['min_weight' => '5', 'max_weight' => '10', 'base' => '2']
        );
        $engine = new Engine();
        $engine->validate($csv);
        self::assertSame('1.00', $engine->quote($csv, $this->shipment(weight: '4.9999'))['standard']['price']);
        self::assertSame('2.00', $engine->quote($csv, $this->shipment(weight: '5'))['standard']['price']);
        self::assertSame([], $engine->quote($csv, $this->shipment(weight: '10')));
    }

    public function testPostcodeMatchingNormalizesAndSupportsPrefixAndNumericRanges(): void
    {
        $engine = new Engine();
        $prefix = $this->csv(['postcode' => 'ab12*']);
        self::assertArrayHasKey('standard', $engine->quote($prefix, $this->shipment(postcode: 'AB 12-3CD')));
        self::assertSame([], $engine->quote($prefix, $this->shipment(postcode: 'AB13 3CD')));

        $range = $this->csv(['postcode' => '01000..01999']);
        self::assertArrayHasKey('standard', $engine->quote($range, $this->shipment(postcode: '01-999')));
        self::assertSame([], $engine->quote($range, $this->shipment(postcode: '1999')));
        self::assertSame([], $engine->quote($range, $this->shipment(postcode: '02000')));

        $exact = $this->csv(['postcode' => 'AB 12-3CD']);
        self::assertArrayHasKey('standard', $engine->quote($exact, $this->shipment(postcode: 'ab123cd')));
    }

    public function testUnknownAddressSuppressesOnlyMethodWithPotentialHigherPriority(): void
    {
        $csv = $this->csv(
            ['base' => '5', 'priority' => '0'],
            ['region' => 'CA', 'postcode' => '90*', 'base' => '3', 'priority' => '10'],
            ['method' => 'express', 'title' => 'Express', 'base' => '9']
        );
        $engine = new Engine();
        $unknown = $engine->quote($csv, $this->shipment(region: '', postcode: ''));
        self::assertArrayNotHasKey('standard', $unknown);
        self::assertArrayHasKey('express', $unknown);
        $known = $engine->quote($csv, $this->shipment(region: 'NY', postcode: '10001'));
        self::assertSame('5.00', $known['standard']['price']);
    }

    public function testScopedGroupDoesNotMatchUnknownGroup(): void
    {
        $csv = $this->csv(['group' => '2']);
        $engine = new Engine();
        self::assertSame([], $engine->quote($csv, $this->shipment(group: null)));
        self::assertSame([], $engine->quote($csv, $this->shipment(group: 1)));
        self::assertArrayHasKey('standard', $engine->quote($csv, $this->shipment(group: 2)));
    }

    public function testFreeShippingOverridesEligibleMethodsOnly(): void
    {
        $csv = $this->csv(
            ['base' => '8'],
            ['method' => 'other', 'title' => 'Other', 'country' => 'GB', 'base' => '9']
        );
        $quotes = (new Engine())->quote($csv, $this->shipment(free: true));
        self::assertSame('0.00', $quotes['standard']['price']);
        self::assertArrayNotHasKey('other', $quotes);
    }

    public function testRejectsOverlappingRulesAtEqualPriorityEvenWhenPricesMatch(): void
    {
        $csv = $this->csv(
            ['postcode' => 'AB*', 'min_qty' => '1', 'max_qty' => '4'],
            ['postcode' => 'AB12', 'min_qty' => '3', 'max_qty' => '5']
        );
        $this->expectException(InvalidArgumentException::class);
        (new Engine())->validate($csv);
    }

    public function testRejectsIncorrectHeader(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Engine())->validate("method,title\nstandard,Standard\n");
    }

    public function testRejectsNegativeOrOverPreciseRates(): void
    {
        foreach (['-1', '1.00001'] as $base) {
            try {
                (new Engine())->validate($this->csv(['base' => $base]));
                self::fail('Invalid rate was accepted: ' . $base);
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testPrefixAndRangeConflictInEitherRowOrder(): void
    {
        $engine = new Engine();
        foreach ([
            ['01000..01999', '01*'], ['019*', '01000..01999'], ['01000..01999', '01999..03000'],
            ['*', 'K1A0B1'], ['10*', '100*'], ['01-999', '01999'],
        ] as [$a, $b]) {
            try {
                $engine->validate($this->csv(['postcode' => $a], ['postcode' => $b]));
                self::fail('An overlap was accepted.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('Rows 2 and 3 overlap', $e->getMessage());
            }
        }
    }

    public function testDisjointPostalAndGroupRulesDoNotBlockEachOther(): void
    {
        $csv = $this->csv(
            ['postcode' => '01*', 'group' => '0'],
            ['postcode' => '01000..01999', 'group' => '1', 'base' => '2'],
            ['postcode' => '02000..02999', 'base' => '3'],
            ['postcode' => '2A*', 'base' => '4'],
            ['postcode' => '2000..2999', 'base' => '5']
        );
        $engine = new Engine();
        foreach ([['01001', 0, '1.00'], ['01001', 1, '2.00'], ['02000', 1, '3.00'],
            ['2A7', 1, '4.00'], ['2000', 1, '5.00']] as [$postal, $group, $price]) {
            $shipment = $this->shipment(postcode: $postal, group: $group);
            self::assertSame($price, $engine->quote($csv, $shipment)['standard']['price']);
        }
    }

    public function testQuotedUnicodeLabelBomAndPhysicalRowNumbers(): void
    {
        $title = 'Éclair, "Montréal"';
        $csv = "\xEF\xBB\xBF" . str_replace("\n", "\r\n\r\n", $this->csv(['title' => $title]));
        $method = (new Engine())->quote($csv, $this->shipment())['standard'];
        self::assertSame($title, $method['title']);
        self::assertSame(3, $method['row']);
    }

    public function testSubtotalAndQuantityLimitsAndPriorityTrace(): void
    {
        $csv = $this->csv(
            ['base' => '20'],
            ['min_subtotal' => '75', 'max_subtotal' => '100', 'min_qty' => '1.5', 'max_qty' => '3',
                'base' => '0', 'priority' => '1']
        );
        $engine = new Engine();
        $decision = $engine->explain($csv, $this->shipment(qty: '1.5', subtotal: '75'));
        self::assertSame([2 => 'matched', 3 => 'selected'], $decision['reasons']);
        self::assertSame('0.00', $decision['methods']['standard']['price']);
        self::assertSame('qty', $engine->explain($csv, $this->shipment(qty: '3', subtotal: '75'))['reasons'][3]);
        self::assertSame('subtotal', $engine->explain($csv, $this->shipment(qty: '2', subtotal: '100'))['reasons'][3]);
    }

    public function testInvalidDraftNeverReplacesLastGoodTable(): void
    {
        $engine = new Engine();
        $good = $this->csv(['base' => '7.10']);
        $engine->validate($good);
        foreach ([
            $this->csv(['postcode' => '10..009']), $this->csv(['postcode' => '999..100']),
            $this->csv(['title' => '=1+2']), $this->csv(['title' => '<script>']),
            $this->csv(['base' => '']), $this->csv(['percent' => '100.0001']),
            $this->csv(['min_qty' => '5', 'max_qty' => '5']), $this->csv(['method' => 'A B']),
            $this->csv(['minimum' => '2', 'maximum' => '1']), $this->csv(['priority' => '1e3']),
            $this->csv(['title' => 'First'], ['title' => 'Second', 'priority' => '1']),
            $good . "extra,fields\n", $good . "\xFF", $good . "\0", $good . str_repeat(' ', 60000),
            str_replace('Standard', '"Standard', $good), Engine::HEADER,
        ] as $bad) {
            try {
                $engine->validate($bad);
                self::fail('Invalid CSV was accepted.');
            } catch (InvalidArgumentException) {
                self::assertSame('7.10', $engine->quote($good, $this->shipment())['standard']['price']);
            }
        }
        self::assertSame([], $engine->quote('', $this->shipment()));
    }

    public function testMaximumNumberOfRatesAndLeadingZeroLookup(): void
    {
        $rows = [];
        for ($i = 0; $i < Engine::MAX_ROWS; $i++) {
            $rows[] = ['postcode' => sprintf('%05d', $i)];
        }
        $engine = new Engine();
        $result = $engine->quote($this->csv(...$rows), $this->shipment(postcode: '00499'));
        self::assertSame(501, $result['standard']['row']);
        $rows[] = ['postcode' => '00500'];
        $this->expectException(InvalidArgumentException::class);
        $engine->validate($this->csv(...$rows));
    }

    public function testIncompleteAddressCannotRevealAFalseFallback(): void
    {
        $engine = new Engine();
        $table = $this->csv(
            ['country' => 'US', 'priority' => '1'],
            ['country' => 'US', 'region' => 'AK', 'priority' => '2', 'base' => '17']
        );
        $decision = $engine->explain($table, $this->shipment(region: '', postcode: ''));
        self::assertSame([2 => 'withheld', 3 => 'incomplete'], $decision['reasons']);
        self::assertSame([], $decision['methods']);
        self::assertSame('17.00', $engine->quote($table, $this->shipment(region: 'ak'))['standard']['price']);
    }

    private function csv(array ...$rows): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, self::HEADER, ',', '"', '');
        foreach ($rows as $row) {
            $defaults = array_fill_keys(self::HEADER, '');
            $defaults = array_replace($defaults, [
                'method' => 'standard', 'title' => 'Standard', 'country' => '*',
                'base' => '1', 'priority' => '0',
            ], $row);
            fputcsv($stream, array_values($defaults), ',', '"', '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        return $csv;
    }

    private function shipment(
        string $country = 'US',
        string $region = 'CA',
        string $postcode = '90210',
        string $weight = '1',
        string $qty = '1',
        string $subtotal = '10',
        ?int $group = null,
        bool $free = false
    ): Shipment {
        return new Shipment($country, $region, $postcode, $weight, $qty, $subtotal, $group, $free);
    }
}
