<?php

namespace Tests\Unit;

use App\Services\MovingAverageCostingService;
use App\Services\StockTimeline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Small stock helpers: how a quantity or date is shown, and the cost of a line.
 */
class StockHelpersTest extends TestCase
{
    public static function quantities(): array
    {
        return [
            'whole'        => [7.0, '7'],
            'half'         => [2.5, '2.5'],
            'two places'   => [2.25, '2.25'],
            'trailing 0'   => [3.10, '3.1'],
            'zero'         => [0.0, '0'],
            'thousands'    => [1234.5, '1,234.5'],
            'rounds to 2'  => [1.999, '2'],
        ];
    }

    #[DataProvider('quantities')]
    public function test_readable_quantity_has_no_trailing_zeros(float $qty, string $text): void
    {
        $this->assertSame($text, StockTimeline::readableQty($qty));
    }

    public function test_normalize_date_gives_an_iso_date(): void
    {
        $this->assertSame('2026-03-05', StockTimeline::normalizeDate('2026-03-05'));
        $this->assertSame('2026-03-05', StockTimeline::normalizeDate('2026-03-05 14:30:00'));
    }

    public function test_normalize_date_returns_empty_for_bad_input(): void
    {
        $this->assertSame('', StockTimeline::normalizeDate(null));
        $this->assertSame('', StockTimeline::normalizeDate(''));
        $this->assertSame('', StockTimeline::normalizeDate('   '));
        $this->assertSame('', StockTimeline::normalizeDate(20260305));
        $this->assertSame('', StockTimeline::normalizeDate(['2026-03-05']));
        $this->assertSame('', StockTimeline::normalizeDate('not a date at all'));
    }

    public function test_quantities_are_kept_to_four_decimals(): void
    {
        $this->assertSame(4, MovingAverageCostingService::QTY_DECIMALS);
    }

    public static function lineCosts(): array
    {
        return [
            'simple'            => [10.0, 5.5, 55.0],
            'fraction qty'      => [2.5, 10.0, 25.0],
            'rounds half up'    => [3.0, 0.335, 1.01],
            'long decimals'     => [0.3333, 3.0, 1.0],
            'zero qty'          => [0.0, 99.0, 0.0],
            'zero cost'         => [5.0, 0.0, 0.0],
        ];
    }

    #[DataProvider('lineCosts')]
    public function test_line_cost_is_qty_times_unit_cost_in_money(float $qty, float $cost, float $expected): void
    {
        $this->assertSame($expected, MovingAverageCostingService::lineCost($qty, $cost));
    }
}
