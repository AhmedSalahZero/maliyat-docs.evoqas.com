<?php

namespace Tests\Unit;

use App\Support\Imports\HeaderKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Excel import: column titles typed by people are matched loosely so that
 * small spelling differences don't break an import.
 */
class HeaderKeyTest extends TestCase
{
    public function test_english_headers_ignore_case_and_spacing(): void
    {
        $this->assertSame('unit price', HeaderKey::of('  Unit   PRICE '));
    }

    public function test_arabic_diacritics_are_removed(): void
    {
        $this->assertSame(HeaderKey::of('الاسم'), HeaderKey::of("الاِسْمُ"));
    }

    public function test_tatweel_stretching_is_removed(): void
    {
        $this->assertSame(HeaderKey::of('الاسم'), HeaderKey::of('الاـــسم'));
    }

    public static function alefForms(): array
    {
        return [
            'hamza above' => ['أحمد', 'احمد'],
            'hamza below' => ['إبراهيم', 'ابراهيم'],
            'madda'       => ['آمنة', 'امنة'],
        ];
    }

    #[DataProvider('alefForms')]
    public function test_all_alef_forms_match_a_plain_alef(string $typed, string $plain): void
    {
        $this->assertSame(HeaderKey::of($plain), HeaderKey::of($typed));
    }

    public function test_alef_maksura_matches_ya(): void
    {
        $this->assertSame(HeaderKey::of('على'), HeaderKey::of('علي'));
    }

    public function test_numbers_are_accepted_as_headers(): void
    {
        $this->assertSame('2026', HeaderKey::of(2026));
    }

    public function test_empty_and_null_give_empty_key(): void
    {
        $this->assertSame('', HeaderKey::of(null));
        $this->assertSame('', HeaderKey::of(''));
        $this->assertSame('', HeaderKey::of('   '));
    }

    public function test_different_headers_stay_different(): void
    {
        $this->assertNotSame(HeaderKey::of('الاسم'), HeaderKey::of('الهاتف'));
    }
}
