<?php

namespace App\Support\Imports;

use RuntimeException;

/**
 * The file as a whole cannot be imported (missing column, no rows,
 * too many rows, unreadable). Reported to the user as a row 1 error.
 */
final class ImportFileException extends RuntimeException
{
    public function __construct(string $message, public readonly int $row = 1, public readonly ?string $column = null)
    {
        parent::__construct($message);
    }
}
