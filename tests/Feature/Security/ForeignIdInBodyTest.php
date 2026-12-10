<?php

namespace Tests\Feature\Security;

// ══════════════════════════════════════════════════════════════════
//  ForeignIdInBodyTest
//
//  A hand-made request can put ANY record number into a form field.
//  Here a signed-in admin of company A sends company B's customer,
//  supplier, item, category, channel, owner, sale … in every place a
//  form accepts one. Each must be refused with an error on that very
//  field, and nothing may be saved.
//
//  Controls: the same request with company A's OWN record is not
//  refused on that field (so the refusal means "foreign", not "wrong
//  field name").
//
//  Run:  php artisan test --group=security
// ══════════════════════════════════════════════════════════════════

use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Custody;
use App\Models\EquipmentPurchase;
use App\Models\Expense;
use App\Models\InventoryPurchase;
use App\Models\Item;
use App\Models\Owner;
use App\Models\OwnerTransaction;
use App\Models\Payment;
use App\Models\PaymentChannel;
use App\Models\Sale;
use App\Models\SaleDraft;
use App\Models\SalesChannel;
use App\Models\User;
use App\Models\Vendor;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Security\Support\ForeignRecords;
use Tests\TestCase;

#[Group('security')]
class ForeignIdInBodyTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    private User $adminA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyA = Company::factory()->create(['business_types' => ['service', 'trading', 'production']]);
        $this->companyB = Company::factory()->create(['business_types' => ['service', 'trading', 'production']]);

        // 'language' is set explicitly: a factory-made user does not carry the database default in memory.
        $this->adminA = User::factory()->companyAdmin($this->companyA)->create(['language' => 'en']);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: class-string, 4: class-string}> label => [url, field, foreign model, model that must not gain a row] */
    public static function foreignIdFields(): array
    {
        return [
            'sale: customer'                  => ['/app/sales', 'customer_id', Customer::class, Sale::class],
            'sale: sales channel'             => ['/app/sales', 'sales_channel_id', SalesChannel::class, Sale::class],
            'sale: item on a line'            => ['/app/sales', 'lines.0.item_id', Item::class, Sale::class],
            'sale: payment channel'           => ['/app/sales', 'payment_channel_id', PaymentChannel::class, Sale::class],
            'expense: supplier'               => ['/app/expenses', 'vendor_id', Vendor::class, Expense::class],
            'expense: category'               => ['/app/expenses', 'category_id', Category::class, Expense::class],
            'expense: payment channel'        => ['/app/expenses', 'payment_channel_id', PaymentChannel::class, Expense::class],
            'recurring expense: supplier'     => ['/app/expenses/recurring', 'vendor_id', Vendor::class, Expense::class],
            'recurring expense: category'     => ['/app/expenses/recurring', 'category_id', Category::class, Expense::class],
            'stock purchase: supplier'        => ['/app/inventory-purchases', 'vendor_id', Vendor::class, InventoryPurchase::class],
            'stock purchase: item on a line'  => ['/app/inventory-purchases', 'lines.0.item_id', Item::class, InventoryPurchase::class],
            'stock purchase: payment channel' => ['/app/inventory-purchases', 'payment_channel_id', PaymentChannel::class, InventoryPurchase::class],
            'equipment: supplier'             => ['/app/equipment-purchases', 'vendor_id', Vendor::class, EquipmentPurchase::class],
            'equipment: category'             => ['/app/equipment-purchases', 'category_id', Category::class, EquipmentPurchase::class],
            'custody: holder'                 => ['/app/custodies', 'holder_id', Vendor::class, Custody::class],
            'receipt: customer'               => ['/app/payments/receive', 'customer_id', Customer::class, Payment::class],
            'receipt: sale'                   => ['/app/payments/receive', 'sale_id', Sale::class, Payment::class],
            'receipt: payment channel'        => ['/app/payments/receive', 'payment_channel_id', PaymentChannel::class, Payment::class],
            'payment out: supplier'           => ['/app/payments/pay', 'vendor_id', Vendor::class, Payment::class],
            'payment out: category'           => ['/app/payments/pay', 'category_id', Category::class, Payment::class],
            'owner transaction: owner'        => ['/app/owner-transactions', 'owner_id', Owner::class, OwnerTransaction::class],
            'owner transaction: channel'      => ['/app/owner-transactions', 'payment_channel_id', PaymentChannel::class, OwnerTransaction::class],
        ];
    }

    #[DataProvider('foreignIdFields')]
    public function test_a_record_of_another_company_is_refused_in_a_form_field(string $url, string $field, string $modelClass, string $countedModel): void
    {
        $foreign = ForeignRecords::create($modelClass, $this->companyB->id);
        $table = (new $countedModel)->getTable();
        $before = DB::table($table)->count();

        $payload = [];
        Arr::set($payload, $field, $foreign['id']);

        $response = $this->actingAs($this->adminA)->post($url, $payload);

        $response->assertSessionHasErrors($field);
        $this->assertSame($before, DB::table($table)->count(), "[SEC-FOREIGN-ID · HIGH] {$field}: a record was saved using another company's record number.");
    }

    // ── controls: the same field with the company's OWN record is accepted ──

    public function test_the_same_field_with_the_companys_own_record_is_not_refused(): void
    {
        $customer = ForeignRecords::create(Customer::class, $this->companyA->id);
        $vendor = ForeignRecords::create(Vendor::class, $this->companyA->id);
        $category = ForeignRecords::create(Category::class, $this->companyA->id, ['kind' => 'expense']);

        $this->actingAs($this->adminA)->post('/app/sales', ['customer_id' => $customer['id']])
            ->assertSessionDoesntHaveErrors('customer_id');

        $this->actingAs($this->adminA)->post('/app/expenses', ['vendor_id' => $vendor['id'], 'category_id' => $category['id']])
            ->assertSessionDoesntHaveErrors(['vendor_id', 'category_id']);
    }

    // ── the two fields that are not checked by an exists() rule ──

    public function test_paying_another_companys_bill_is_refused_and_records_nothing(): void
    {
        $foreignBill = ForeignRecords::create(Expense::class, $this->companyB->id);
        $before = DB::table('payments')->count();

        $response = $this->actingAs($this->adminA)->post('/app/payments/pay', [
            'payable_type' => 'expense',
            'payable_id'   => $foreignBill['id'],
            'date'         => now()->toDateString(),
            'amount'       => 100,
            'method'       => 'cash',
        ]);

        $this->assertContains($response->getStatusCode(), [302, 404, 422]);
        $this->assertSame($before, DB::table('payments')->count(), '[SEC-FOREIGN-ID · CRITICAL] A payment was recorded against another company\'s bill.');
        $this->assertSame(0, DB::table('payments')->where('company_id', $this->companyB->id)->count(), 'Another company\'s books received a payment.');
    }

    public function test_saving_a_sale_never_deletes_another_companys_draft(): void
    {
        app(JournalService::class)->seedChartOfAccounts($this->companyA);
        Category::seedDefaults($this->companyA->id);
        $customer = Customer::create(['company_id' => $this->companyA->id, 'name' => 'Own customer']);

        $foreignDraft = ForeignRecords::create(SaleDraft::class, $this->companyB->id, ['data' => '{}']);
        $before = ForeignRecords::snapshot($foreignDraft['table'], $foreignDraft['id']);

        $this->actingAs($this->adminA)->post('/app/sales', [
            'customer_id' => $customer->id,
            'date'        => now()->toDateString(),
            'lines'       => [['item_id' => null, 'qty' => 1, 'unit_price' => 100]],
            'vat_rate'    => 0,
            'mode'        => 'now',
            'method'      => 'cash',
            'draft_id'    => $foreignDraft['id'],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Sale::query()->count(), 'The control sale was not saved, so this check proved nothing.');
        $this->assertSame($before, ForeignRecords::snapshot($foreignDraft['table'], $foreignDraft['id']), '[SEC-FOREIGN-ID · HIGH] Saving a sale deleted another company\'s draft.');
    }
}
