<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — ProductionLaborCloseout
//
//  "We estimated this much labor on production runs, the real wages
//  turned out lower, and the rest will never be paid." One of these
//  releases that part of the estimate back out of Cost of Goods Sold,
//  on purpose and on the record. Deleting it puts the estimate back.
//  See JournalService::postProductionLaborCloseout().
// ══════════════════════════════════════════════════════════════════
class ProductionLaborCloseout extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'date', 'amount', 'note', 'created_by'];

    protected $casts = [
        'date'   => 'date',
        'amount' => 'decimal:2',
    ];
}
