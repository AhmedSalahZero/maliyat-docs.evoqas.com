<?php

namespace App\Support\Imports;

// ══════════════════════════════════════════════════════════════════
//  One column of an import template.
//
//    key       the field name the model and Form Request use
//    required  the header must be in the file (row values are
//              checked by the Form Request rules, not by this flag)
//    options   value => translation key, for a dropdown in the
//              template. The cell may hold the English or Arabic
//              label, or the value itself.
//    numeric   a number column. Every other column without a
//              dropdown is formatted as Text in the template, so
//              Excel keeps a leading zero (phone numbers) and does
//              not turn "1/2" into a date.
// ══════════════════════════════════════════════════════════════════
final class ImportColumn
{
    /**
     * @param  array<string, string>  $options
     */
    public function __construct(
        public readonly string $key,
        public readonly bool $required = false,
        public readonly array $options = [],
        public readonly bool $numeric = false,
    ) {}

    public function label(?string $locale = null): string
    {
        return __("imports.columns.{$this->key}", [], $locale);
    }

    public function isText(): bool
    {
        return ! $this->numeric && $this->options === [];
    }

    public function optionLabel(string $value, ?string $locale = null): string
    {
        return __($this->options[$value], [], $locale);
    }
}
