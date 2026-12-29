<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Test\Unit;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Engine;
use KramKit\ShippingTableRates\Model\Import\Compiler;
use KramKit\ShippingTableRates\Model\Import\Csv;
use KramKit\ShippingTableRates\Model\Import\NativeConverter;
use KramKit\ShippingTableRates\Model\Import\Rejected;
use KramKit\ShippingTableRates\Model\Import\Zones;
use KramKit\ShippingTableRates\Model\Postcode;
use KramKit\ShippingTableRates\Model\Shipment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImportTest extends TestCase
{
    private const GROUND = 'ground,Ground,US,*,*,*,0,25,,,,,5,0,0.50,0,,,0';
    private const NATIVE = "Country,Region/State,Zip/Postal Code,Weight (and above),Shipping Price\n";

    /** @var Csv */
    private Csv $csv;
    /** @var Compiler */
    private Compiler $compiler;

    protected function setUp(): void
    {
        $this->csv = new Csv();
        $this->compiler = new Compiler($this->csv, new Zones($this->csv));
    }

    public function testUtf8QuotedLabelAndPhysicalLines(): void
    {
        $data = "\xEF\xBB\xBF" . Engine::HEADER . "\r\n\r\n"
            . str_replace('Ground', '"München, ""Nord"""', self::GROUND);
        $rows = iterator_to_array($this->csv->rows($data, Engine::HEADER));
        self::assertSame([3], array_keys($rows));
        self::assertSame('München, "Nord"', $rows[3]['title']);
        $encoded = $this->csv->encode($rows[3]);
        self::assertSame(array_values($rows[3]), str_getcsv($encoded, ',', '"', ''));
    }

    public static function badInputs(): array
    {
        return [
            ['bad,header'],
            [Engine::HEADER . "\n" . self::GROUND . ','],
            [Engine::HEADER . "\n\"unterminated"],
            [Engine::HEADER . "\n" . str_repeat('A', 1025)],
            [Engine::HEADER . "\n" . self::GROUND . "\0"],
            [Engine::HEADER . "\n\xff"],
        ];
    }

    #[DataProvider('badInputs')]
    public function testInvalidSourceIsRejected(string $source): void
    {
        $this->expectException(InvalidArgumentException::class);
        iterator_to_array($this->csv->rows($source, Engine::HEADER));
    }

    public function testZoneExceptionDoesNotConflictWithItsOwnSeparateRate(): void
    {
        $definitions = Zones::HEADER . "\nnormal,US,*,*,0\nnormal,US,AK,*,1";
        $data = Engine::HEADER . "\n" . str_replace('US', '@normal', self::GROUND)
            . "\n" . str_replace(['US,*', ',5,'], ['US,AK', ',12,'], self::GROUND);
        $rates = [];
        $this->compiler->build($data, $definitions, function (array $record) use (&$rates): void {
            $rates[] = $this->compiler->hydrate($record['payload'], $record['source_line'], $record['exclusions']);
        });
        $engine = new Engine();
        foreach (['MA' => '6.00', 'AK' => '13.00', '' => null] as $region => $price) {
            $shipment = new Shipment('US', $region, '01001', '2', '1', '60', 0);
            self::assertSame($price, $engine->decide($rates, $shipment)['methods']['ground']['price'] ?? null);
        }
    }

    public function testShadowedAreaAndAmbiguousDuplicate(): void
    {
        $base = Engine::HEADER . "\n" . self::GROUND . "\n";
        $report = $this->compiler->build($base . self::GROUND . '2', '', static fn() => null);
        self::assertCount(1, $report['warnings']);
        self::assertStringContainsString('Row 3 shadows an area of row 2', $report['warnings'][0]);
        $this->expectException(Rejected::class);
        $this->expectExceptionMessage('Row 3. Overlaps row 2');
        $this->compiler->build($base . self::GROUND, '', static fn() => null);
    }

    public function testRangeBucketKeepsWidthAndLeadingZeros(): void
    {
        self::assertSame('r5:01', (new Postcode('01000..01999'))->lookupKey());
        self::assertSame('^01', (new Postcode('01*'))->lookupKey());
        self::assertSame('=01001', (new Postcode('01001'))->lookupKey());
        self::assertFalse((new Postcode('01000..01999'))->matches('1001'));
    }

    public function testConvertedLaddersRetainRegionZipAndZipPlusFourPrecedence(): void
    {
        $source = self::NATIVE . "USA,*,*,5,6\nUS,*,*,0,9\nUSA,MA,01001,5,2\nUS,MA,01001-1234,5,1";
        $table = (new NativeConverter($this->csv))->convert(
            $source,
            'weight',
            'ground',
            'Ground',
            ['US' => 'US', 'USA' => 'US']
        );
        $engine = new Engine();
        foreach ([
            ['01001', '4.9999', '9.00'],
            ['01001', '5', '2.00'],
            ['01001-9876', '5', '2.00'],
            ['01001-1234', '5', '1.00'],
            ['1001', '5', '6.00'],
        ] as [$zip, $weight, $expected]) {
            $shipment = new Shipment('US', 'MA', $zip, $weight, '1', '5', 0);
            self::assertSame($expected, $engine->quote($table, $shipment)['ground']['price']);
        }
    }

    public function testEquivalentThresholdsAreDuplicates(): void
    {
        $this->expectExceptionMessage('Row 3. Duplicate destination and threshold.');
        (new NativeConverter($this->csv))->convert(
            self::NATIVE . "US,*,*,1.5,8\nUSA,*,*,1.5000,3",
            'weight',
            'ground',
            'Ground',
            ['US' => 'US', 'USA' => 'US']
        );
    }
}
