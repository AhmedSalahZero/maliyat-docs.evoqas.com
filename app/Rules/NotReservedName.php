<?php

namespace App\Rules;

use App\Support\NameNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — NotReservedName
//  Location: app/Rules/NotReservedName.php
//
//  The Opening Balance screen files its documents under a helper
//  supplier and a helper category named "Opening Balance". Both are
//  hidden from every list, so a real supplier or category must not
//  take that name, on create or on rename, or it vanishes with them.
// ══════════════════════════════════════════════════════════════════
class NotReservedName implements ValidationRule
{
    public function __construct(private readonly string $reserved) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (NameNormalizer::key((string) $value) === NameNormalizer::key($this->reserved)) {
            $fail(__('imports.errors.reserved_name', ['name' => $value]));
        }
    }
}
