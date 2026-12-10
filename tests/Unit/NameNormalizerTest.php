<?php

namespace Tests\Unit;

use App\Support\NameNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Customer / supplier / item names are cleaned so that "Nile  Star" and
 * "nile star" are recognised as the same name (duplicate checks, imports).
 */
class NameNormalizerTest extends TestCase
{
    public function test_plain_names_are_unchanged(): void
    {
        $this->assertSame('Nile Star', NameNormalizer::clean('Nile Star'));
    }

    public function test_surrounding_spaces_are_trimmed(): void
    {
        $this->assertSame('Nile Star', NameNormalizer::clean("   Nile Star \n"));
    }

    public function test_inner_runs_of_spaces_collapse_to_one(): void
    {
        $this->assertSame('Nile Star Co', NameNormalizer::clean("Nile   Star \t\n Co"));
    }

    public function test_non_breaking_and_wide_spaces_count_as_spaces(): void
    {
        $this->assertSame('A B', NameNormalizer::clean("A\u{00A0}B"));
        $this->assertSame('A B', NameNormalizer::clean("A\u{2003}B"));
        $this->assertSame('A B', NameNormalizer::clean("A\u{3000}B"));
    }

    public static function invisibleMarks(): array
    {
        return [
            'zero width space'        => ["\u{200B}"],
            'left-to-right mark'      => ["\u{200E}"],
            'right-to-left mark'      => ["\u{200F}"],
            'left-to-right embedding' => ["\u{202A}"],
            'right-to-left override'  => ["\u{202E}"],
            'byte order mark'         => ["\u{FEFF}"],
        ];
    }

    #[DataProvider('invisibleMarks')]
    public function test_invisible_direction_marks_are_removed(string $mark): void
    {
        $this->assertSame('Nile Star', NameNormalizer::clean($mark.'Nile'.$mark.' Star'.$mark));
    }

    public function test_arabic_names_survive(): void
    {
        $this->assertSame('نجمة النيل', NameNormalizer::clean("  نجمة\u{200F}   النيل "));
    }

    public function test_non_text_becomes_empty(): void
    {
        $this->assertSame('', NameNormalizer::clean(null));
        $this->assertSame('', NameNormalizer::clean(123));
        $this->assertSame('', NameNormalizer::clean(['a']));
        $this->assertSame('', NameNormalizer::clean(''));
        $this->assertSame('', NameNormalizer::clean("  \u{200B} "));
    }

    public function test_key_ignores_case_and_spacing(): void
    {
        $this->assertSame('nile star', NameNormalizer::key('  NILE   Star '));
        $this->assertSame(NameNormalizer::key('Nile Star'), NameNormalizer::key("nile\u{00A0}STAR"));
    }

    public function test_key_lowercases_accented_letters(): void
    {
        $this->assertSame('café', NameNormalizer::key('CAFÉ'));
    }

    public function test_key_of_non_text_is_empty(): void
    {
        $this->assertSame('', NameNormalizer::key(null));
        $this->assertSame('', NameNormalizer::key(42));
    }

    public function test_different_names_get_different_keys(): void
    {
        $this->assertNotSame(NameNormalizer::key('Nile Star'), NameNormalizer::key('Nile Stars'));
    }
}
