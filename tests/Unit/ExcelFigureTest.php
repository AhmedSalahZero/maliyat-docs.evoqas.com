<?php

namespace Tests\Unit;

use App\Support\Reports\ExcelReportExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Excel report export: figures typed as text ("EGP 1,250.00") become real
 * Excel numbers, and text that could run as a formula is made safe.
 */
class ExcelFigureTest extends TestCase
{
    public static function figures(): array
    {
        return [
            'currency with decimals' => ['EGP 1,250.00', 1250.0, '"EGP "#,##0.00;"EGP "-#,##0.00'],
            'plain negative'         => ['-300.5', -300.5, '#,##0.0'],
            'whole number'           => ['12', 12.0, '#,##0'],
            'thousands'              => ['1,234,567', 1234567.0, '#,##0'],
            'percent'                => ['34.2%', 0.342, '0.0%'],
            'whole percent'          => ['50%', 0.5, '0%'],
            'plus before currency'   => ['+EGP 500.00', 500.0, '"EGP "#,##0.00;"EGP "-#,##0.00'],
            'minus before currency'  => ['-EGP 200.00', -200.0, '"EGP "#,##0.00;"EGP "-#,##0.00'],
            'minus after currency'   => ['EGP -200.00', -200.0, '"EGP "#,##0.00;"EGP "-#,##0.00'],
            'dollar sign'            => ['$99.50', 99.5, '"$ "#,##0.00;"$ "-#,##0.00'],
            'surrounding spaces'     => ['  42  ', 42.0, '#,##0'],
        ];
    }

    #[DataProvider('figures')]
    public function test_figures_are_read_as_numbers(string $text, float $value, string $format): void
    {
        $r = ExcelReportExporter::parseFigure($text);

        $this->assertNotEmpty($r, "Could not read figure: {$text}");
        $this->assertEqualsWithDelta($value, $r[0], 0.0000001);
        $this->assertSame($format, $r[1]);
    }

    public function test_two_minus_signs_cancel_out(): void
    {
        $r = ExcelReportExporter::parseFigure('-EGP -5.00');

        $this->assertEqualsWithDelta(5.0, $r[0], 0.0000001);
    }

    public static function notFigures(): array
    {
        return [
            'words'              => ['Total sales'],
            'empty'              => [''],
            'a date'             => ['2026-01-15'],
            'two numbers'        => ['12 34'],
            'bad thousands'      => ['1,23,4'],
            'long letters prefix'=> ['ABCDEFGHIJ 12'],
            'trailing text'      => ['12 pcs'],
            'formula'            => ['=SUM(A1:A2)'],
            'lone sign'          => ['-'],
        ];
    }

    #[DataProvider('notFigures')]
    public function test_other_text_stays_text(string $text): void
    {
        $this->assertNull(ExcelReportExporter::parseFigure($text));
    }

    private function safe(mixed $value): mixed
    {
        $m = new \ReflectionMethod(ExcelReportExporter::class, 'safeCell');
        $m->setAccessible(true);

        return $m->invoke(null, $value);
    }

    public static function dangerous(): array
    {
        return [
            'formula'  => ['=1+1'],
            'plus'     => ['+cmd|calc'],
            'minus'    => ['-2+3'],
            'at sign'  => ['@SUM(A1)'],
            'hyperlink'=> ['=HYPERLINK("http://evil","click")'],
        ];
    }

    #[DataProvider('dangerous')]
    public function test_formula_looking_text_is_neutralised(string $text): void
    {
        $this->assertSame("'".$text, $this->safe($text));
    }

    public function test_ordinary_text_is_untouched(): void
    {
        $this->assertSame('Nile Star', $this->safe('Nile Star'));
        $this->assertSame('a=b', $this->safe('a=b'));
        $this->assertSame('نجمة النيل', $this->safe('نجمة النيل'));
    }

    public function test_numbers_and_blanks_are_untouched(): void
    {
        $this->assertSame(12.5, $this->safe(12.5));
        $this->assertSame(-3, $this->safe(-3));
        $this->assertSame('', $this->safe(''));
        $this->assertNull($this->safe(null));
    }
}
