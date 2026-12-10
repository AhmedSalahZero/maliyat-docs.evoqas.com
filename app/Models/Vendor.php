<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vendor extends Model
{
    use HasFactory, BelongsToCompany;

    protected $fillable = ['company_id', 'name', 'type'];

    /**
     * The helper supplier the Opening Balance screen files opening
     * stock and equipment under. People never pick it, so every
     * list and dropdown leaves it out (see scopeSelectable).
     */
    public const SYSTEM_OPENING_NAME = 'Opening Balance';

    /** Real suppliers and employees only — not the system helper. */
    public function scopeSelectable($query)
    {
        return $query->where('name', '!=', self::SYSTEM_OPENING_NAME);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /**
     * The one reusable vendor/employee a "Cash Expense" (Expense
     * tab) is filed under, so the person recording it is never
     * asked to pick a vendor/employee — same pattern as
     * Customer::cashCustomer(), reused via Company::cash_vendor_id.
     */
    public static function cashVendor(int $companyId): self
    {
        $company = Company::find($companyId);

        if ($company?->cash_vendor_id) {
            $existing = static::find($company->cash_vendor_id);
            if ($existing) {
                return $existing;
            }
        }

        $vendor = static::create(['company_id' => $companyId, 'name' => 'Cash Vendor', 'type' => 'vendor']);

        $company?->forceFill(['cash_vendor_id' => $vendor->id])->save();

        return $vendor;
    }

    public function inventoryPurchases(): HasMany
    {
        return $this->hasMany(InventoryPurchase::class);
    }

    public function equipmentPurchases(): HasMany
    {
        return $this->hasMany(EquipmentPurchase::class);
    }

    /**
     * Custodies held by this vendor/employee.
     */
    public function custodies(): HasMany
    {
        return $this->hasMany(Custody::class, 'holder_id');
    }

    /**
     * Payments logged against this supplier with no bill behind them
     * — Pay Money's "or log a generic payment", tagged with a
     * vendor. Same reasoning as Customer::standalonePayments():
     * money that really moved between the company and this supplier
     * belongs on their statement whether or not a bill was raised
     * for it first.
     */
    public function standalonePayments(): HasMany
    {
        return $this->hasMany(Payment::class)->whereNull('payable_type');
    }

    /** Goods we sent back to this supplier (see PurchaseReturn). */
    public function purchaseReturns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class);
    }
}
