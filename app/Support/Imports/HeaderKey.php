<?php

namespace App\Support\Imports;

use App\Support\NameNormalizer;

// ══════════════════════════════════════════════════════════════════
//  How a header or a dropdown value typed in Excel is compared with
//  the expected labels: NameNormalizer::key() (spaces and capitals
//  ignored) plus Arabic diacritics and the tatweel removed and the
//  alef forms made one, so "مورّد" and "مورد", or "يُشترى بـ" and
//  "يشترى ب", are the same word.
// ══════════════════════════════════════════════════════════════════
final class HeaderKey
{
    public static function of(mixed $text): string
    {
        $key = NameNormalizer::key(is_scalar($text) ? (string) $text : '');

        $key = preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', $key) ?? $key;

        return strtr($key, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي']);
    }
}
