<?php

namespace Tests\Unit;

use App\Support\FinancialRules;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shared money rules every form relies on: limits, rounding and the
 * "are these two amounts the same?" tolerance. No database needed.
 */
class FinancialRulesTest extends TestCase
{
    public function test_the_limits_are_the_agreed_business_numbers(): void
    {
        $this->assertSame(999999999.99, FinancialRules::MAX_AMOUNT);
        $this->assertSame(1000000, FinancialRules::MAX_QTY);
        $this->assertSame(0.004, FinancialRules::AMOUNT_TOLERANCE);
        $this->assertSame('2000-01-01', FinancialRules::MIN_DATE);
    }

    public function test_amount_rule_defaults_to_one_piastre_minimum(): void
    {
        $this->assertSame(['numeric', 'min:0.01', 'max:999999999.99'], FinancialRules::amount());
    }

    public function test_amount_rule_accepts_a_custom_minimum(): void
    {
        $this->assertSame(['numeric', 'min:0', 'max:999999999.99'], FinancialRules::amount(0));
        $this->assertSame(['numeric', 'min:5', 'max:999999999.99'], FinancialRules::amount(5));
    }

    public function test_quantity_rule_uses_the_quantity_ceiling(): void
    {
        $this->assertSame(['numeric', 'min:0.01', 'max:1000000'], FinancialRules::qty());
        $this->assertSame(['numeric', 'min:1', 'max:1000000'], FinancialRules::qty(1));
    }

    public function test_date_rule_stops_at_today_and_starts_in_2000(): void
    {
        $rule = FinancialRules::date();

        $this->assertSame('date', $rule[0]);
        $this->assertSame('after_or_equal:2000-01-01', $rule[1]);
        $this->assertSame('before_or_equal:'.Carbon::today()->toDateString(), $rule[2]);
    }

    public function test_due_date_rule_allows_up_to_ten_years_ahead(): void
    {
        $rule = FinancialRules::dueDate();

        $this->assertSame('date', $rule[0]);
        $this->assertSame('after_or_equal:2000-01-01', $rule[1]);
        $this->assertSame('before_or_equal:'.Carbon::today()->addYears(10)->toDateString(), $rule[2]);
    }

    public function test_latest_allowed_dates_look_like_iso_dates(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', FinancialRules::latestAllowedDate());
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', FinancialRules::latestAllowedDueDate());
        $this->assertTrue(FinancialRules::latestAllowedDueDate() > FinancialRules::latestAllowedDate());
    }

    public static function equalPairs(): array
    {
        return [
            'identical'            => [100.00, 100.00, true],
            'under half a piastre' => [100.00, 100.0039, true],
            'just inside'          => [10.0, 10.003, true],
            'one piastre apart'    => [100.00, 100.01, false],
            'order does not matter'=> [100.01, 100.00, false],
            'float noise'          => [0.1 + 0.2, 0.3, true],
            'negative values'      => [-50.0, -50.003, true],
            'zero and tiny'        => [0.0, 0.001, true],
        ];
    }

    #[DataProvider('equalPairs')]
    public function test_amounts_equal_uses_the_tolerance(float $a, float $b, bool $expected): void
    {
        $this->assertSame($expected, FinancialRules::amountsEqual($a, $b));
    }

    public static function atLeastPairs(): array
    {
        return [
            'exactly enough'        => [100.00, 100.00, true],
            'more than enough'      => [150.00, 100.00, true],
            'short by float noise'  => [99.997, 100.00, true],
            'short by one piastre'  => [99.99, 100.00, false],
            'far too little'        => [10.0, 100.00, false],
        ];
    }

    #[DataProvider('atLeastPairs')]
    public function test_amount_at_least(float $actual, float $expected, bool $result): void
    {
        $this->assertSame($result, FinancialRules::amountAtLeast($actual, $expected));
    }

    public static function moneyCases(): array
    {
        return [
            'already 2 places'        => [12.34, 12.34],
            'rounds half up'          => [1.005, 1.01],
            'classic float trap'      => [2.675, 2.68],
            'rounds down below half'  => [1.004, 1.0],
            'whole number'            => [7.0, 7.0],
            'zero'                    => [0.0, 0.0],
            'large amount'            => [123456789.126, 123456789.13],
            'product of qty x price'  => [3 * 33.333, 100.0],
            'negative half'           => [-1.005, -1.01],
        ];
    }

    #[DataProvider('moneyCases')]
    public function test_money_rounds_to_two_places_half_up(float $in, float $out): void
    {
        $this->assertSame($out, FinancialRules::money($in));
    }
}
