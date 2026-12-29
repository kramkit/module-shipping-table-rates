<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Test\Unit;

use KramKit\ShippingTableRates\Model\Engine;
use KramKit\ShippingTableRates\Model\Import\Compiler;
use KramKit\ShippingTableRates\Model\Import\Csv;
use KramKit\ShippingTableRates\Model\Import\Zones;
use KramKit\ShippingTableRates\Model\Shipment;
use PHPUnit\Framework\TestCase;

class BoundaryMatrixTest extends TestCase
{
    private const TABLE = Engine::HEADER . "\n"
        . "ground,Ground,US,*,*,*,0,25,,,,,5,0,0.50,0,,,0\n"
        . "ground,Ground,US,*,*,*,0,25,,,75,,0,,,,,,10\n"
        . "ground,Ground,US,AK,*,*,0,25,,,,,16,0,1,0,,,20\n"
        . "express,Express,US,*,*,*,0,10,,,,,12,0.50,1,0,,30,0\n"
        . "local,Local delivery,US,MA,01000..01999,*,0,25,,,,,3,,,,,,0\n"
        . "bulk,Bulk,US,*,*,1,,,3,8,,,2,0,0,10,5,11,0\n";

    public function testOneThousandShipmentsAgainstIndependentPriceExpectations(): void
    {
        $csv = new Csv();
        $compiler = new Compiler($csv, new Zones($csv));
        $rates = [];
        $compiler->build(self::TABLE, '', static function (array $r) use (&$rates, $compiler): void {
            $rates[] = $compiler->hydrate($r['payload'], $r['source_line'], $r['exclusions']);
        });
        $engine = new Engine();
        $weights = [0, 1, 9.9999, 10, 10.0001, 24.9999, 25, 25.0001];
        $subtotals = [0, 74.9999, 75, 75.0001, 120];
        $quantities = [1, 2.9999, 3, 7.9999, 8];
        $destinations = [['MA', '00999'], ['MA', '01000'], ['MA', '01999'], ['MA', '02000'], ['AK', '99501']];
        for ($i = 0; $i < 1000; ++$i) {
            [$region, $zip] = $destinations[$i % 5];
            $qty = $quantities[intdiv($i, 5) % 5];
            $subtotal = $subtotals[intdiv($i, 25) % 5];
            $weight = $weights[intdiv($i, 125)];
            $group = $i % 2;
            $expected = [];
            if ($weight < 25) {
                $normal = $subtotal >= 75 ? 0 : 5 + $weight / 2;
                $expected['ground'] = $region === 'AK' ? 16 + $weight : $normal;
                if ($weight < 10) {
                    $expected['express'] = min(30, 12 + $qty / 2 + $weight);
                }
                if ($region === 'MA' && (int)$zip >= 1000 && (int)$zip <= 1999) {
                    $expected['local'] = 3;
                }
            }
            if ($group === 1 && $qty >= 3 && $qty < 8) {
                $expected['bulk'] = max(5, min(11, 2 + $subtotal / 10));
            }
            $expected = array_map(static fn($value) => number_format($value, 2, '.', ''), $expected);
            $shipment = new Shipment('US', $region, $zip, (string)$weight, (string)$qty, (string)$subtotal, $group);
            $direct = $engine->quote(self::TABLE, $shipment);
            $indexed = $engine->decide($rates, $shipment, false)['methods'];
            self::assertSame($expected, array_map(static fn($rate) => $rate['price'], $direct), "Package $i");
            self::assertSame($direct, $indexed, "Compiled package $i");
        }
    }
}
