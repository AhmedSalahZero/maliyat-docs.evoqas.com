<?php

namespace App\Support\Imports;

/**
 * A cell that shows an Excel error (#N/A, #REF! ...) or a formula
 * whose result could not be read. It is reported on its row, never
 * saved as text.
 */
final class BadCell
{
    public function __construct(public readonly string $shown) {}
}
