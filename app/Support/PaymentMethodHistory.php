<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * The payment method a record had before an edit changed it.
 * JournalService needs it to tell an old wallet record
 * (booked to the bank before the wallet got its own account) from a
 * bank record the user has just switched to the wallet: both have
 * their last entry on the bank.
 */
class PaymentMethodHistory
{
    /** @var array<string, ?string> "Class#id" => method before the edit */
    private array $before = [];

    public function remember(Model $record, ?string $method): void
    {
        $this->before[$this->key($record)] = $method;
    }

    public function before(Model $record): ?string
    {
        return $this->before[$this->key($record)] ?? null;
    }

    private function key(Model $record): string
    {
        return $record::class.'#'.$record->getKey();
    }
}
