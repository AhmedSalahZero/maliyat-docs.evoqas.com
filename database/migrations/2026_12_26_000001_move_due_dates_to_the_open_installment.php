<?php

use App\Models\EquipmentPurchase;
use App\Models\Expense;
use App\Models\InventoryPurchase;
use App\Models\Sale;
use App\Support\FinancialRules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// ══════════════════════════════════════════════════════════════════
//  A sale or bill paid in installments kept the first installment's
//  date as its due date however much had been paid. From now on it is
//  the date of the first installment still open
//  (PaymentRecorderService::syncDueDate()); this brings the records
//  saved before that in line.
//
//  A due date that someone typed by hand (it is not the first
//  installment's) stays, and is kept on the open installment, as long as
//  it is not later than the next one. Once an installment has been paid,
//  a typed date before the open one's was about the paid one, so it goes.
//
//  Only query-builder reads and writes, so later changes to the models
//  cannot change what this did.
// ══════════════════════════════════════════════════════════════════
return new class extends Migration
{
    private const TABLES = [
        'sales'               => [Sale::class, true],
        'inventory_purchases' => [InventoryPurchase::class, true],
        'expenses'            => [Expense::class, false],
        'equipment_purchases' => [EquipmentPurchase::class, false],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table => [$model, $hasReturns]) {
            DB::table($table)
                ->whereExists(fn ($q) => $q->from('installments')
                    ->where('installments.payable_type', $model)
                    ->whereColumn('installments.payable_id', "{$table}.id"))
                ->orderBy('id')
                ->chunkById(200, function ($records) use ($table, $model, $hasReturns) {
                    $ids = $records->pluck('id');

                    $installments = DB::table('installments')->where('payable_type', $model)->whereIn('payable_id', $ids)
                        ->orderBy('sequence')->get()->groupBy('payable_id');
                    $paid = DB::table('payments')->where('payable_type', $model)->whereIn('payable_id', $ids)
                        ->groupBy('payable_id')->selectRaw('payable_id, SUM(amount) AS paid')->pluck('paid', 'payable_id');

                    foreach ($records as $record) {
                        $owed = (float) $record->amount - ($hasReturns ? (float) $record->returns_applied : 0.0);

                        // Settled in full: nothing is due any more.
                        if ($owed - (float) ($paid[$record->id] ?? 0) > FinancialRules::AMOUNT_TOLERANCE) {
                            $this->alignDueDate($table, $record, $installments[$record->id], (float) ($paid[$record->id] ?? 0));
                        }
                    }
                });
        }
    }

    private function alignDueDate(string $table, object $record, $installments, float $paid): void
    {
        $covered = 0.0;
        $index = $installments->count() - 1;

        foreach ($installments->values() as $i => $installment) {
            $covered = round($covered + (float) $installment->amount, 2);

            if ($covered - $paid > FinancialRules::AMOUNT_TOLERANCE) {
                $index = $i;
                break;
            }
        }

        $open    = $installments->values()[$index];
        $next    = $installments->values()[$index + 1] ?? null;
        $openDue = substr((string) $open->due_date, 0, 10);
        $current = $record->due_date === null ? null : substr((string) $record->due_date, 0, 10);
        $first   = substr((string) $installments->first()->due_date, 0, 10);

        if ($current === $openDue) {
            return;
        }

        $typedByHand = $current !== null && $current !== $first && ($index === 0 || $current > $openDue);

        if ($typedByHand && ($next === null || $current <= substr((string) $next->due_date, 0, 10))) {
            DB::table('installments')->where('id', $open->id)->update(['due_date' => $current]);

            return;
        }

        DB::table($table)->where('id', $record->id)->update(['due_date' => $openDue]);
    }

    public function down(): void
    {
        // The dates it replaced said when an installment already paid was due.
    }
};
