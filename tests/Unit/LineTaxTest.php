<?php

namespace Tests\Unit;

use App\Support\LineTax;
use PHPUnit\Framework\TestCase;

/**
 * Per-line VAT and withholding maths used by sales, purchases and returns.
 */
class LineTaxTest extends TestCase
{
    public function test_no_lines_gives_all_zeros(): void
    {
        $r = LineTax::compute([]);

        $this->assertSame([], $r['lines']);
        $this->assertSame(0.0, $r['subtotal']);
        $this->assertSame(0.0, $r['vat_amount']);
        $this->assertSame(0.0, $r['withholding_amount']);
        $this->assertSame(0.0, $r['total']);
        $this->assertSame(0.0, $r['effective_vat_rate']);
    }

    public function test_a_plain_line_without_tax(): void
    {
        $r = LineTax::compute([['qty' => 2, 'unit_price' => 50]]);

        $this->assertSame(100.0, $r['lines'][0]['line_total']);
        $this->assertSame(0.0, $r['lines'][0]['vat_amount']);
        $this->assertSame(100.0, $r['subtotal']);
        $this->assertSame(100.0, $r['total']);
    }

    public function test_vat_is_added_to_the_total(): void
    {
        $r = LineTax::compute([['qty' => 1, 'unit_price' => 1000, 'vat_rate' => 14]]);

        $this->assertSame(140.0, $r['vat_amount']);
        $this->assertSame(1140.0, $r['total']);
        $this->assertSame(14.0, $r['effective_vat_rate']);
    }

    public function test_withholding_is_taken_off_the_total(): void
    {
        $r = LineTax::compute([['qty' => 1, 'unit_price' => 1000, 'vat_rate' => 14, 'withholding_rate' => 1]]);

        $this->assertSame(10.0, $r['withholding_amount']);
        $this->assertSame(1130.0, $r['total']); // 1000 + 140 - 10
    }

    public function test_withholding_is_calculated_on_the_net_amount_not_on_vat(): void
    {
        $r = LineTax::compute([['qty' => 1, 'unit_price' => 200, 'vat_rate' => 14, 'withholding_rate' => 5]]);

        $this->assertSame(10.0, $r['lines'][0]['withholding_amount']);
        $this->assertSame(28.0, $r['lines'][0]['vat_amount']);
    }

    public function test_fallback_rate_is_used_when_a_line_has_none(): void
    {
        $r = LineTax::compute([['qty' => 1, 'unit_price' => 100]], 14.0);

        $this->assertSame(14.0, $r['lines'][0]['vat_rate']);
        $this->assertSame(14.0, $r['vat_amount']);
    }

    public function test_fallback_is_used_for_blank_and_non_numeric_rates(): void
    {
        $r = LineTax::compute([
            ['qty' => 1, 'unit_price' => 100, 'vat_rate' => ''],
            ['qty' => 1, 'unit_price' => 100, 'vat_rate' => 'abc'],
            ['qty' => 1, 'unit_price' => 100, 'vat_rate' => null],
        ], 14.0);

        foreach ($r['lines'] as $line) {
            $this->assertSame(14.0, $line['vat_rate']);
        }
        $this->assertSame(42.0, $r['vat_amount']);
    }

    public function test_an_explicit_zero_rate_beats_the_fallback(): void
    {
        $r = LineTax::compute([['qty' => 1, 'unit_price' => 100, 'vat_rate' => 0]], 14.0);

        $this->assertSame(0.0, $r['lines'][0]['vat_rate']);
        $this->assertSame(0.0, $r['vat_amount']);
    }

    public function test_numeric_strings_work_like_numbers(): void
    {
        $r = LineTax::compute([['qty' => '3', 'unit_price' => '10.50', 'vat_rate' => '14']]);

        $this->assertSame(31.5, $r['subtotal']);
        $this->assertSame(4.41, $r['vat_amount']);
    }

    public function test_mixed_rates_across_lines_give_a_blended_effective_rate(): void
    {
        $r = LineTax::compute([
            ['qty' => 1, 'unit_price' => 100, 'vat_rate' => 14],
            ['qty' => 1, 'unit_price' => 100, 'vat_rate' => 0],
        ]);

        $this->assertSame(200.0, $r['subtotal']);
        $this->assertSame(14.0, $r['vat_amount']);
        $this->assertSame(7.0, $r['effective_vat_rate']);
        $this->assertSame(214.0, $r['total']);
    }

    public function test_each_line_is_rounded_before_adding_up(): void
    {
        // 3 x 0.335 = 1.005 -> 1.01 per line; three such lines = 3.03
        $line = ['qty' => 3, 'unit_price' => 0.335];
        $r = LineTax::compute([$line, $line, $line]);

        $this->assertSame(1.01, $r['lines'][0]['line_total']);
        $this->assertSame(3.03, $r['subtotal']);
    }

    public function test_missing_qty_or_price_counts_as_zero(): void
    {
        $r = LineTax::compute([['unit_price' => 100], ['qty' => 5]]);

        $this->assertSame(0.0, $r['subtotal']);
        $this->assertCount(2, $r['lines']);
    }

    public function test_a_line_that_is_not_an_array_is_treated_as_empty(): void
    {
        $r = LineTax::compute(['oops', ['qty' => 1, 'unit_price' => 10]]);

        $this->assertCount(2, $r['lines']);
        $this->assertSame(0.0, $r['lines'][0]['line_total']);
        $this->assertSame(10.0, $r['subtotal']);
    }

    public function test_line_keys_are_renumbered_from_zero(): void
    {
        $r = LineTax::compute([5 => ['qty' => 1, 'unit_price' => 10], 9 => ['qty' => 1, 'unit_price' => 20]]);

        $this->assertSame([0, 1], array_keys($r['lines']));
        $this->assertSame(30.0, $r['subtotal']);
    }

    public function test_each_line_reports_its_own_rates(): void
    {
        $r = LineTax::compute([['qty' => 1, 'unit_price' => 100, 'vat_rate' => 14, 'withholding_rate' => 3]]);

        $this->assertSame(14.0, $r['lines'][0]['vat_rate']);
        $this->assertSame(3.0, $r['lines'][0]['withholding_rate']);
    }
}
