<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Test\Unit;

use KramKit\ShippingTableRates\Model\Engine;
use KramKit\ShippingTableRates\Model\Import\Csv;
use KramKit\ShippingTableRates\Model\Import\Rejected;
use KramKit\ShippingTableRates\Model\Revision\Scenarios;
use KramKit\ShippingTableRates\Model\Revision\Snapshot;
use KramKit\ShippingTableRates\Model\Shipment;
use PHPUnit\Framework\TestCase;

class ScenariosTest extends TestCase
{
    private const GROUND = "ground,Ground,US,*,*,*,0,25,,,,,5,0,0.50,0,,,0\n";
    private const LOCAL = "local,Local,US,MA,01000..01999,*,0,25,,,,,3,,,,,,0\n";

    public function testLossFreeRateAndOverchargeRetainSourceRows(): void
    {
        $before = $this->snapshot(5, self::GROUND . self::LOCAL);
        $after = $this->snapshot(8, str_replace(',5,0,0.50', ',0,0,0', self::GROUND)
            . str_replace(['01000', ',3,'], ['01002', ',8,'], self::LOCAL));
        $suite = Scenarios::HEADER . "\nBoundary,US,MA,01001,2,1,60,0,0,local,3\n"
            . "Inside,US,MA,01002,1,1,30,0,0,local,3";
        $report = (new Scenarios(new Csv()))->compare($before, $after, $suite);
        self::assertSame(5, $report['active_id']);
        self::assertSame(8, $report['revision_id']);
        self::assertSame(1, $report['summary']['lost']);
        self::assertSame(1, $report['summary']['increased']);
        self::assertSame(2, $report['summary']['failures']);
        self::assertSame(2, $report['summary']['new_free']);
        self::assertSame(3, $report['changes'][1]['before_row']);
        self::assertNull($report['changes'][1]['row']);
        self::assertSame(3, $report['changes'][3]['row']);
        self::assertStringContainsString('Required service missing', $report['changes'][1]['reason']);
        self::assertStringContainsString('Above maximum', $report['changes'][3]['reason']);
    }

    public function testEmptyCoverageIsExplicitEvenWhenBothQuotesAreEmpty(): void
    {
        $snapshot = $this->snapshot(3, self::GROUND);
        $report = (new Scenarios(new Csv()))->compare(
            $snapshot,
            $snapshot,
            Scenarios::HEADER . "\nOverseas,GB,,SW1A,2,1,60,0,0,air,30"
        );
        self::assertSame(1, $report['summary']['unavailable']);
        self::assertSame(1, $report['summary']['failures']);
        self::assertStringContainsString('No coverage', $report['changes'][0]['reason']);
    }

    public function testDuplicateNamesFailBeforeComparison(): void
    {
        $this->expectException(Rejected::class);
        $duplicate = "\nBoundary,US,MA,01001,2,1,60,0,0,local,3";
        (new Scenarios(new Csv()))->parse(Scenarios::HEADER . $duplicate . $duplicate);
    }

    private function snapshot(int $id, string $rows): Snapshot
    {
        $engine = new Engine();
        return new Snapshot($id, static fn(Shipment $s) => $engine->explain(Engine::HEADER . "\n" . $rows, $s));
    }
}
