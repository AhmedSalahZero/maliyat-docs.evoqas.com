<?php

namespace Tests\Feature\Imports;

use App\Jobs\ProcessImportJob;
use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\ImportRun;
use App\Models\Item;
use App\Models\Owner;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

// ══════════════════════════════════════════════════════════════════
//  Excel import for the settings lists (customers, suppliers and
//  employees, owners, items).
//
//  The rule the whole feature hangs on: a file is saved only when
//  EVERY row passes. One bad row means nothing is saved, and the user
//  gets the row number, the column and the reason for each problem.
//
//  The queue is `sync` in tests, so the upload request runs the job.
//  One test also runs the job with nobody signed in, the way a real
//  queue worker does, because the company filter on the models only
//  applies when somebody is signed in.
// ══════════════════════════════════════════════════════════════════
class ExcelImportTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->company = Company::factory()->create(['business_types' => ['trading']]);
        $this->user    = User::factory()->companyAdmin($this->company)->create(['language' => 'en']);
    }

    /**
     * Build an .xlsx with the given header row and data rows. A row
     * given as null is left completely empty.
     *
     * @param  list<string>             $headers
     * @param  list<list<mixed>|null>   $rows
     */
    private function xlsx(array $headers, array $rows, ?callable $tweak = null): UploadedFile
    {
        $book  = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray($headers, null, 'A1');

        foreach ($rows as $i => $row) {
            if ($row !== null) {
                $sheet->fromArray($row, null, 'A'.($i + 2), true);
            }
        }

        if ($tweak) {
            $tweak($sheet);
        }

        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'list.xlsx', null, null, true);
    }

    private function upload(string $entity, UploadedFile $file, ?User $as = null): \Illuminate\Testing\TestResponse
    {
        Cache::flush();

        return $this->actingAs($as ?? $this->user)
            ->postJson(route('app.imports.store', $entity), ['file' => $file]);
    }

    private function importRun(int $id): ImportRun
    {
        return ImportRun::query()->findOrFail($id);
    }

    // ── A clean file is saved, for each list ─────────────────────

    public function test_a_clean_customer_file_is_saved_for_this_company_only(): void
    {
        $response = $this->upload('customers', $this->xlsx(['Name', 'Phone'], [
            ['  Cairo   Trading ', '01001234567'],
            ['Delta Stores', null],
        ]))->assertCreated();

        $run = $this->importRun($response->json('id'));
        $this->assertSame('completed', $run->status);
        $this->assertSame(2, $run->total_rows);
        $this->assertSame(2, $run->processed_rows);

        $saved = Customer::withoutGlobalScopes()->where('company_id', $this->company->id)->orderBy('name')->get();
        $this->assertSame(['Cairo Trading', 'Delta Stores'], $saved->pluck('name')->all());
        $this->assertSame('01001234567', $saved[0]->phone);
        $this->assertNull($saved[1]->phone);
    }

    public function test_arabic_headers_and_arabic_type_names_are_understood(): void
    {
        $response = $this->upload('vendors', $this->xlsx(['الاسم', 'النوع'], [
            ['شركة النيل', 'مورّد'],
            ['أحمد علي', 'موظف'],
            ['Nile Freight', 'Vendor'],
        ]))->assertCreated();

        $this->assertSame('completed', $this->importRun($response->json('id'))->status);
        $this->assertSame(
            ['vendor', 'employee', 'vendor'],
            collect(['شركة النيل', 'أحمد علي', 'Nile Freight'])
                ->map(fn ($n) => Vendor::withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', $n)->value('type'))
                ->all()
        );
    }

    public function test_owners_are_saved(): void
    {
        $response = $this->upload('owners', $this->xlsx(['Name'], [['Mona Hassan'], ['Karim Adel']]))->assertCreated();

        $this->assertSame('completed', $this->importRun($response->json('id'))->status);
        $this->assertSame(2, Owner::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    public function test_items_get_the_same_defaults_as_the_add_form(): void
    {
        // The add form (StoreItemRequest::prepareForValidation) fills
        // trading / Carton / 1 / unit for anything left blank.
        $this->actingAs($this->user)->post(route('app.items.store'), ['name' => 'Manual Sugar'], ['X-Inertia' => 'true']);

        $response = $this->upload('items', $this->xlsx(
            ['Name', 'Bought as', 'Units inside', 'Base unit'],
            [['Imported Sugar', null, null, null], ['Rice', 'Sack', '25', 'kg']]
        ))->assertCreated();

        $this->assertSame('completed', $this->importRun($response->json('id'))->status);

        $columns = ['type', 'uom', 'qty_per_uom', 'base_unit_name'];
        $manual  = Item::withoutGlobalScopes()->where('name', 'Manual Sugar')->first($columns)->toArray();
        $import  = Item::withoutGlobalScopes()->where('name', 'Imported Sugar')->first($columns)->toArray();
        $this->assertEquals($manual, $import);

        $rice = Item::withoutGlobalScopes()->where('name', 'Rice')->first();
        $this->assertSame(['trading', 'Sack', 25.0, 'kg'], [$rice->type, $rice->uom, (float) $rice->qty_per_uom, $rice->base_unit_name]);
    }

    public function test_a_trading_company_cannot_import_production_item_types(): void
    {
        // The Type column only exists for companies with Production on.
        // A trading company sending one anyway is told the column is
        // not one of its template's, and nothing is saved.
        $response = $this->upload('items', $this->xlsx(['Name', 'Type'], [['Flour', 'Product']]))->assertCreated();

        $run = $this->importRun($response->json('id'));
        $this->assertSame('failed_validation', $run->status);
        $this->assertSame(['row' => 1, 'column' => 'Type'], ['row' => $run->errors[0]['row'], 'column' => $run->errors[0]['column']]);
        $this->assertSame(0, Item::withoutGlobalScopes()->count());
    }

    public function test_a_production_company_can_set_the_item_type(): void
    {
        $this->company->update(['business_types' => ['trading', 'production']]);

        $response = $this->upload('items', $this->xlsx(['Name', 'Type'], [['Flour', 'Raw material'], ['Bread', 'Product'], ['Juice', null]]))->assertCreated();

        $this->assertSame('completed', $this->importRun($response->json('id'))->status);
        $this->assertSame('raw_material', Item::withoutGlobalScopes()->where('name', 'Flour')->value('type'));
        $this->assertSame('product', Item::withoutGlobalScopes()->where('name', 'Bread')->value('type'));
        $this->assertSame('trading', Item::withoutGlobalScopes()->where('name', 'Juice')->value('type'));
    }

    // ── One bad row: nothing saved, and the row is named ─────────

    public function test_one_bad_row_saves_nothing_and_reports_the_real_row_number(): void
    {
        $rows = [];
        for ($i = 1; $i <= 10; $i++) {
            $rows[] = ["Customer {$i}", null];
        }
        $rows[3]  = null;                                // sheet row 5 left empty
        $rows[6]  = [null, '0100'];                      // sheet row 8: no name
        $rows[8]  = [str_repeat('x', 151), null];        // sheet row 10: name too long

        $response = $this->upload('customers', $this->xlsx(['Name', 'Phone'], $rows))->assertCreated();

        $run = $this->importRun($response->json('id'));
        $this->assertSame('failed_validation', $run->status);
        $this->assertSame(0, Customer::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
        $this->assertSame([8, 10], collect($run->errors)->pluck('row')->all());
        $this->assertSame('Name', $run->errors[0]['column']);
        $this->assertSame(2, $run->error_count);
        $this->assertSame(9, $run->total_rows, 'The empty row is not counted.');

        $this->getJson(route('app.imports.show', $run))
            ->assertOk()
            ->assertJsonPath('status', 'failed_validation')
            ->assertJsonPath('errors.0.row', 8);
    }

    public function test_messages_follow_the_language_of_the_person_who_uploaded(): void
    {
        $this->user->update(['language' => 'ar']);

        $response = $this->upload('customers', $this->xlsx(['الاسم'], [[str_repeat('س', 151)], ['عميل']]))->assertCreated();

        $message = $this->importRun($response->json('id'))->errors[0]['message'];
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $message);
        $this->assertSame('الاسم', $this->importRun($response->json('id'))->errors[0]['column']);
    }

    // ── Duplicate names ──────────────────────────────────────────

    public function test_a_name_repeated_inside_the_file_is_refused(): void
    {
        $response = $this->upload('owners', $this->xlsx(['Name'], [['Mona Hassan'], ['Sara'], ['  mona   HASSAN']]))->assertCreated();

        $run = $this->importRun($response->json('id'));
        $this->assertSame('failed_validation', $run->status);
        $this->assertSame(4, $run->errors[0]['row']);
        $this->assertStringContainsString('2', $run->errors[0]['message'], 'The message should point at the first row with that name.');
        $this->assertSame(0, Owner::withoutGlobalScopes()->count());
    }

    public function test_a_name_that_already_exists_is_refused_once(): void
    {
        Item::create(['company_id' => $this->company->id, 'name' => 'Sugar', 'type' => 'trading', 'uom' => 'Carton', 'qty_per_uom' => 1, 'base_unit_name' => 'unit']);

        $response = $this->upload('items', $this->xlsx(['Name'], [['Rice'], [' sugar ']]))->assertCreated();

        $run = $this->importRun($response->json('id'));
        $this->assertSame('failed_validation', $run->status);
        $this->assertCount(1, $run->errors, 'One problem must be reported once.');
        $this->assertSame(3, $run->errors[0]['row']);
        $this->assertSame(1, Item::withoutGlobalScopes()->count());
    }

    public function test_reserved_system_names_are_refused_even_before_they_exist(): void
    {
        // "Cash Customer" is created on the first cash sale. If an
        // import took the name first, the company would end up with two.
        $this->assertNull($this->company->cash_customer_id);

        $response = $this->upload('customers', $this->xlsx(['Name'], [['cash customer']]))->assertCreated();
        $this->assertSame('failed_validation', $this->importRun($response->json('id'))->status);

        $response = $this->upload('vendors', $this->xlsx(['Name', 'Type'], [['Opening Balance', 'Vendor']]))->assertCreated();
        $this->assertSame('failed_validation', $this->importRun($response->json('id'))->status);
    }

    public function test_another_companys_names_do_not_count_as_duplicates(): void
    {
        $other = Company::factory()->create();
        Customer::create(['company_id' => $other->id, 'name' => 'Delta Stores']);

        $response = $this->upload('customers', $this->xlsx(['Name'], [['Delta Stores']]))->assertCreated();

        $this->assertSame('completed', $this->importRun($response->json('id'))->status);
    }

    public function test_the_job_keeps_to_one_company_when_nobody_is_signed_in(): void
    {
        // A real queue worker has no signed-in user, so the automatic
        // company filter on the models is off.
        $other = Company::factory()->create();
        Owner::create(['company_id' => $other->id, 'name' => 'Shared Name']);

        $file = $this->xlsx(['Name'], [['Shared Name']]);
        $path = $file->store('imports/'.$this->company->id, 'local');

        $run = ImportRun::create([
            'company_id' => $this->company->id, 'user_id' => $this->user->id, 'entity' => 'owners',
            'file_path' => $path, 'original_name' => 'list.xlsx', 'status' => 'pending',
        ]);

        Auth::logout();
        $this->assertGuest();

        (new ProcessImportJob($run->id))->handle();

        $this->assertSame('completed', $run->refresh()->status);
        $this->assertSame(1, Owner::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
        $this->assertSame(1, Owner::withoutGlobalScopes()->where('company_id', $other->id)->count());
        Storage::disk('local')->assertMissing($path);
    }

    // ── The file itself ──────────────────────────────────────────

    public function test_a_missing_required_column_is_reported_on_row_one(): void
    {
        $response = $this->upload('vendors', $this->xlsx(['Name'], [['Nile Freight']]))->assertCreated();

        $run = $this->importRun($response->json('id'));
        $this->assertSame('failed_validation', $run->status);
        $this->assertSame(1, $run->errors[0]['row']);
        $this->assertSame(0, Vendor::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    public function test_a_file_with_no_rows_is_reported(): void
    {
        $response = $this->upload('owners', $this->xlsx(['Name'], []))->assertCreated();

        $run = $this->importRun($response->json('id'));
        $this->assertSame('failed_validation', $run->status);
        $this->assertNotEmpty($run->errors);
    }

    public function test_more_than_the_row_limit_is_refused_without_saving(): void
    {
        $rows = [];
        for ($i = 1; $i <= 5001; $i++) {
            $rows[] = ["Owner {$i}"];
        }

        $response = $this->upload('owners', $this->xlsx(['Name'], $rows))->assertCreated();

        $this->assertSame('failed_validation', $this->importRun($response->json('id'))->status);
        $this->assertSame(0, Owner::withoutGlobalScopes()->count());
    }

    public function test_only_excel_files_are_accepted(): void
    {
        $this->upload('owners', UploadedFile::fake()->create('list.csv', 5, 'text/csv'))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload('owners', UploadedFile::fake()->create('list.php', 5, 'application/x-php'))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload('owners', UploadedFile::fake()->create('big.xlsx', 6000, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'))->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertSame(0, ImportRun::count());
    }

    // A file dropped on the dialog skips the picker's .xlsx filter, so
    // this refusal is what an Arabic user reads.
    public function test_a_refused_file_is_explained_in_arabic(): void
    {
        $this->user->update(['language' => 'ar']);

        $files = [
            UploadedFile::fake()->create('list.csv', 5, 'text/csv'),
            UploadedFile::fake()->create('big.xlsx', 6000, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
        ];

        foreach ($files as $file) {
            $messages = $this->upload('owners', $file)->assertUnprocessable()->json('errors.file');

            $this->assertNotEmpty($messages);
            foreach ($messages as $message) {
                $this->assertMatchesRegularExpression('/\p{Arabic}/u', $message);
                $this->assertDoesNotMatchRegularExpression('/[A-Za-z]/', str_replace(['xlsx', 'xls'], '', $message), $message);
            }
        }
    }

    public function test_an_unknown_list_is_not_found(): void
    {
        $this->upload('opening-balance', $this->xlsx(['Name'], [['x']]))->assertNotFound();
        $this->actingAs($this->user)->get(route('app.imports.template', 'opening-balance'))->assertNotFound();
    }

    public function test_numbers_in_a_general_cell_come_through_without_decimals(): void
    {
        $response = $this->upload('customers', $this->xlsx(['Name', 'Phone'], [['A', null], ['B', null]], function ($sheet) {
            $sheet->setCellValueExplicit('B2', '01001234567', DataType::TYPE_STRING);
            $sheet->setCellValue('B3', 201001234567);  // typed into a General cell
        }))->assertCreated();

        $this->assertSame('completed', $this->importRun($response->json('id'))->status);
        $this->assertSame('01001234567', Customer::withoutGlobalScopes()->where('name', 'A')->value('phone'));
        $this->assertSame('201001234567', Customer::withoutGlobalScopes()->where('name', 'B')->value('phone'));
    }

    // ── One upload at a time, and other companies' runs ─────────

    public function test_a_second_upload_waits_for_the_first(): void
    {
        $running = ImportRun::create([
            'company_id' => $this->company->id, 'user_id' => $this->user->id, 'entity' => 'owners',
            'file_path' => 'imports/x.xlsx', 'original_name' => 'x.xlsx', 'status' => 'validating',
        ]);

        $this->upload('owners', $this->xlsx(['Name'], [['Mona']]))
            ->assertStatus(409)
            ->assertJsonPath('id', $running->id);

        $this->assertSame(0, Owner::withoutGlobalScopes()->count());

        // A different list is not blocked.
        $this->upload('customers', $this->xlsx(['Name'], [['Mona']]))->assertCreated();
    }

    public function test_two_different_files_back_to_back_are_both_accepted(): void
    {
        // The duplicate-submission guard sees every uploaded file as
        // the same body; it must not block a second, different file.
        $this->actingAs($this->user)->postJson(route('app.imports.store', 'owners'), ['file' => $this->xlsx(['Name'], [['Mona']])])->assertCreated();
        $this->actingAs($this->user)->postJson(route('app.imports.store', 'owners'), ['file' => $this->xlsx(['Name'], [['Sara']])])->assertCreated();

        $this->assertSame(2, Owner::withoutGlobalScopes()->count());
    }

    public function test_another_companys_run_is_not_visible(): void
    {
        $other     = Company::factory()->create();
        $otherUser = User::factory()->companyAdmin($other)->create();
        $run       = ImportRun::create([
            'company_id' => $other->id, 'user_id' => $otherUser->id, 'entity' => 'owners',
            'file_path' => 'imports/x.xlsx', 'original_name' => 'x.xlsx', 'status' => 'failed_validation',
            'errors' => [['row' => 2, 'column' => 'Name', 'value' => 'Secret', 'message' => 'x']],
        ]);

        $this->actingAs($this->user)->getJson(route('app.imports.show', $run))->assertNotFound();
    }

    public function test_an_employee_can_import_like_they_can_add_by_hand(): void
    {
        $employee = User::factory()->employee($this->company)->create(['language' => 'en']);

        $this->upload('owners', $this->xlsx(['Name'], [['Mona']]), $employee)->assertCreated();
        $this->assertSame(1, Owner::withoutGlobalScopes()->count());
    }

    public function test_a_company_whose_trial_ended_cannot_import(): void
    {
        $this->company->forceFill(['trial_ends_at' => now()->subDay()])->save();

        $this->upload('owners', $this->xlsx(['Name'], [['Mona']]))->assertRedirect(route('login'));
        $this->assertSame(0, ImportRun::count());
    }

    // ── Stuck runs and resuming after a reload ───────────────────

    public function test_a_run_stuck_while_working_is_reported_as_failed(): void
    {
        $run = ImportRun::create([
            'company_id' => $this->company->id, 'user_id' => $this->user->id, 'entity' => 'owners',
            'file_path' => 'imports/x.xlsx', 'original_name' => 'x.xlsx', 'status' => 'saving',
        ]);
        $run->forceFill(['updated_at' => now()->subMinutes(16)])->saveQuietly();

        $this->actingAs($this->user)->getJson(route('app.imports.show', $run))->assertJsonPath('status', 'failed');
    }

    public function test_a_waiting_run_is_not_marked_failed_by_age(): void
    {
        // A queued job that has not started yet will still run; calling
        // it failed would release the one-at-a-time lock too early.
        $run = ImportRun::create([
            'company_id' => $this->company->id, 'user_id' => $this->user->id, 'entity' => 'owners',
            'file_path' => 'imports/x.xlsx', 'original_name' => 'x.xlsx', 'status' => 'pending',
        ]);
        $run->forceFill(['updated_at' => now()->subMinutes(30)])->saveQuietly();

        $this->actingAs($this->user)->getJson(route('app.imports.show', $run))->assertJsonPath('status', 'pending');
    }

    public function test_a_run_that_never_left_the_queue_for_an_hour_is_released(): void
    {
        // The job was lost (queue cleared, push failed). Without this
        // the list would answer "still being processed" forever.
        Storage::disk('local')->put('imports/lost.xlsx', 'x');
        $run = ImportRun::create([
            'company_id' => $this->company->id, 'user_id' => $this->user->id, 'entity' => 'owners',
            'file_path' => 'imports/lost.xlsx', 'original_name' => 'x.xlsx', 'status' => 'pending',
        ]);
        $run->forceFill(['updated_at' => now()->subMinutes(61)])->saveQuietly();

        $this->actingAs($this->user)->getJson(route('app.imports.show', $run))->assertJsonPath('status', 'failed');
        Storage::disk('local')->assertMissing('imports/lost.xlsx');

        $this->upload('owners', $this->xlsx(['Name'], [['Hassan']]))->assertCreated();
    }

    public function test_a_failed_push_to_the_queue_does_not_block_the_list(): void
    {
        config(['queue.default' => 'missing-connection']);

        $this->upload('owners', $this->xlsx(['Name'], [['Hassan']]))->assertStatus(503);

        $run = ImportRun::query()->sole();
        $this->assertSame('failed', $run->status);
        Storage::disk('local')->assertMissing($run->file_path);

        config(['queue.default' => 'sync']);
        $this->upload('owners', $this->xlsx(['Name'], [['Hassan']]))->assertCreated();
    }

    public function test_the_job_stops_before_the_queue_hands_it_to_another_worker(): void
    {
        $job = new ProcessImportJob(1);

        $this->assertLessThan(90, $job->timeout, 'retry_after defaults to 90 on a server whose .env lacks DB_QUEUE_RETRY_AFTER.');
    }

    public function test_the_latest_run_can_be_picked_up_again_after_a_reload(): void
    {
        $failed = ImportRun::create([
            'company_id' => $this->company->id, 'user_id' => $this->user->id, 'entity' => 'customers',
            'file_path' => 'imports/x.xlsx', 'original_name' => 'x.xlsx', 'status' => 'failed_validation',
            'errors' => [['row' => 3, 'column' => 'Name', 'value' => null, 'message' => 'x']], 'error_count' => 1,
        ]);

        $this->actingAs($this->user)->getJson(route('app.imports.latest', 'customers'))->assertJsonPath('id', $failed->id);
        $this->actingAs($this->user)->getJson(route('app.imports.latest', 'owners'))->assertNoContent();
    }

    public function test_a_run_that_was_already_claimed_is_not_processed_twice(): void
    {
        $file = $this->xlsx(['Name'], [['Mona']]);
        $path = $file->store('imports/'.$this->company->id, 'local');
        $run  = ImportRun::create([
            'company_id' => $this->company->id, 'user_id' => $this->user->id, 'entity' => 'owners',
            'file_path' => $path, 'original_name' => 'list.xlsx', 'status' => 'validating',
        ]);

        (new ProcessImportJob($run->id))->handle();

        $this->assertSame(0, Owner::withoutGlobalScopes()->count());
        $this->assertSame('validating', $run->refresh()->status);
    }

    // ── The template ─────────────────────────────────────────────

    public function test_the_template_downloads_in_the_users_language_with_dropdowns(): void
    {
        $this->user->update(['language' => 'ar']);

        $response = $this->actingAs($this->user)->get(route('app.imports.template', 'vendors'))->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getSheet(0);

        $this->assertSame(['الاسم', 'النوع'], [$sheet->getCell('A1')->getValue(), $sheet->getCell('B1')->getValue()]);
        $this->assertTrue($sheet->getRightToLeft());

        $validation = $sheet->getDataValidation('B2');
        $this->assertSame('list', $validation->getType());
        $this->assertStringContainsString('موظف', $validation->getFormula1());
    }

    public function test_the_template_follows_the_language_on_screen_not_the_saved_one(): void
    {
        // Saved on the server as Arabic, but the screen (and the download
        // link) is in English.
        $this->user->update(['language' => 'ar']);

        $headers = function (string $query) {
            $response = $this->actingAs($this->user)->get(route('app.imports.template', 'customers').$query)->assertOk();
            $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
            file_put_contents($path, $response->streamedContent());
            $sheet = IOFactory::load($path)->getSheet(0);

            return [$sheet->getCell('A1')->getValue(), $sheet->getRightToLeft()];
        };

        $this->assertSame(['Name', false], $headers('?lang=en'));
        $this->assertSame(['الاسم', true], $headers('?lang=ar'));
        // No language sent, or nonsense: the saved language is used.
        $this->assertSame(['الاسم', true], $headers(''));
        $this->assertSame(['الاسم', true], $headers('?lang=fr'));
    }

    public function test_the_customer_template_keeps_phone_numbers_as_text(): void
    {
        $response = $this->actingAs($this->user)->get(route('app.imports.template', 'customers'))->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getSheet(0);

        $this->assertSame(['Name', 'Phone'], [$sheet->getCell('A1')->getValue(), $sheet->getCell('B1')->getValue()]);
        // Text format on the whole column (not cell by cell, which would
        // make the sheet look thousands of rows long).
        $xf = $sheet->getColumnDimension('B')->getXfIndex();
        $this->assertSame('@', $sheet->getParent()->getCellXfByIndex($xf)->getNumberFormat()->getFormatCode());
        $this->assertSame(1, $sheet->getHighestRow());
    }

    public function test_the_item_template_has_a_type_column_only_with_production(): void
    {
        $headers = function () {
            $response = $this->actingAs($this->user)->get(route('app.imports.template', 'items'))->assertOk();
            $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
            file_put_contents($path, $response->streamedContent());

            return IOFactory::load($path)->getSheet(0)->rangeToArray('A1:F1')[0];
        };

        $this->assertNotContains('Type', $headers());

        $this->company->update(['business_types' => ['trading', 'production']]);
        $this->assertContains('Type', $headers());
    }

    // ── Review round 1 ───────────────────────────────────────────

    public function test_a_formula_is_read_as_the_value_excel_shows(): void
    {
        // The name points at the user's own second sheet. Only the
        // first sheet is loaded, so working the formula out again
        // would give #REF!; Excel's saved result is what the user sees.
        $file = $this->xlsx(['Name'], [], function ($sheet) {
            $other = $sheet->getParent()->createSheet();
            $other->setTitle('My list');
            $other->setCellValue('A1', 'Nile Stores');
            $sheet->setCellValue('A2', "='My list'!A1");
        });

        $response = $this->upload('customers', $file)->assertCreated();

        $this->assertSame('completed', $this->importRun($response->json('id'))->status);
        $this->assertSame(['Nile Stores'], Customer::withoutGlobalScopes()->where('company_id', $this->company->id)->pluck('name')->all());
    }

    public function test_a_cell_showing_an_excel_error_is_refused(): void
    {
        $file = $this->xlsx(['Name'], [['Real Co']], fn ($sheet) => $sheet->setCellValue('A3', '=NA()'));

        $response = $this->upload('customers', $file)->assertCreated();

        $run = $this->importRun($response->json('id'));
        $this->assertSame('failed_validation', $run->status);
        $this->assertSame(3, $run->errors[0]['row']);
        $this->assertSame('#N/A', $run->errors[0]['value']);
        $this->assertSame(0, Customer::withoutGlobalScopes()->count());
    }

    public function test_a_filled_column_with_an_unknown_header_is_refused(): void
    {
        // "Mobile" instead of "Phone": every phone would be dropped
        // without a word if the column were ignored.
        $response = $this->upload('customers', $this->xlsx(['Name', 'Mobile'], [['Cairo Trading', '01001234567']]))->assertCreated();

        $run = $this->importRun($response->json('id'));
        $this->assertSame('failed_validation', $run->status);
        $this->assertSame(1, $run->errors[0]['row']);
        $this->assertSame('Mobile', $run->errors[0]['column']);
        $this->assertStringContainsString('Phone', $run->errors[0]['message']);
        $this->assertSame(0, Customer::withoutGlobalScopes()->count());
    }

    public function test_an_empty_column_with_any_header_is_ignored(): void
    {
        $response = $this->upload('customers', $this->xlsx(['Name', 'Notes'], [['Cairo Trading', null]]))->assertCreated();

        $this->assertSame('completed', $this->importRun($response->json('id'))->status);
    }

    public function test_arabic_headers_match_without_the_tatweel_or_marks(): void
    {
        $response = $this->upload('items', $this->xlsx(['الاسم', 'يشترى ب', 'عدد الوحدات بداخله', 'الوحدة الاساسية'], [
            ['زيت', 'كرتونة', 12, 'زجاجة'],
        ]))->assertCreated();

        $this->assertSame('completed', $this->importRun($response->json('id'))->status);
        $item = Item::withoutGlobalScopes()->where('company_id', $this->company->id)->sole();
        $this->assertSame(['كرتونة', 12, 'زجاجة'], [$item->uom, (int) $item->qty_per_uom, $item->base_unit_name]);
    }

    public function test_a_row_holding_only_invisible_spaces_counts_as_empty(): void
    {
        $response = $this->upload('owners', $this->xlsx(['Name'], [['Hassan'], ["\u{00A0}\u{200B} "]]))->assertCreated();

        $run = $this->importRun($response->json('id'));
        $this->assertSame('completed', $run->status);
        $this->assertSame(1, $run->total_rows);
    }

    public function test_a_reserved_name_is_reported_as_reserved_not_as_existing(): void
    {
        $response = $this->upload('vendors', $this->xlsx(['Name', 'Type'], [['Cash Vendor', 'Vendor']]))->assertCreated();

        $message = $this->importRun($response->json('id'))->errors[0]['message'];
        $this->assertSame(__('imports.errors.reserved_name', ['name' => 'Cash Vendor']), $message);
    }

    public function test_a_wrong_dropdown_value_says_what_is_allowed(): void
    {
        $this->user->update(['language' => 'ar']);

        $response = $this->upload('vendors', $this->xlsx(['الاسم', 'النوع'], [['شركة النيل', 'مورد خامات']]))->assertCreated();

        $message = $this->importRun($response->json('id'))->errors[0]['message'];
        $this->assertStringNotContainsString('الـال', $message);
        $this->assertStringContainsString('مورّد', $message);
        $this->assertStringContainsString('موظف', $message);
    }

    public function test_the_template_keeps_every_text_column_as_text(): void
    {
        // "1/2" typed in a General cell turns into a date in Excel.
        $response = $this->actingAs($this->user)->get(route('app.imports.template', 'items'))->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getSheet(0);

        foreach (['A' => 'Name', 'B' => 'Bought as', 'D' => 'Base unit'] as $letter => $header) {
            $this->assertSame($header, $sheet->getCell("{$letter}1")->getValue());
            $xf = $sheet->getColumnDimension($letter)->getXfIndex();
            $this->assertSame('@', $sheet->getParent()->getCellXfByIndex($xf)->getNumberFormat()->getFormatCode(), $header);
        }
    }

    // ── Categories (the second list on the items tab) ────────────

    public function test_categories_are_saved_like_the_add_form(): void
    {
        $response = $this->upload('categories', $this->xlsx(['Name', 'Used for'], [
            ['Fuel', 'Expenses'],
            ['Forklift', 'Equipment & vehicles'],
            ['تغليف', 'المصروفات'],
        ]))->assertCreated();

        $this->assertSame('completed', $this->importRun($response->json('id'))->status);

        $saved = Category::withoutGlobalScopes()->where('company_id', $this->company->id)->get()->keyBy('name');
        $this->assertSame('expense', $saved['Fuel']->kind);
        $this->assertNull($saved['Fuel']->default_useful_life_years);
        $this->assertSame('equipment', $saved['Forklift']->kind);
        $this->assertSame(Category::DEFAULT_EQUIPMENT_USEFUL_LIFE_YEARS, (int) $saved['Forklift']->default_useful_life_years);
        $this->assertSame('expense', $saved['تغليف']->kind);
    }

    public function test_a_category_name_is_a_duplicate_only_within_the_same_use(): void
    {
        Category::create(['company_id' => $this->company->id, 'name' => 'Other', 'kind' => 'expense']);

        $response = $this->upload('categories', $this->xlsx(['Name', 'Used for'], [['Other', 'Equipment & vehicles']]))->assertCreated();
        $this->assertSame('completed', $this->importRun($response->json('id'))->status);

        $response = $this->upload('categories', $this->xlsx(['Name', 'Used for'], [['other', 'Expenses']]))->assertCreated();
        $run = $this->importRun($response->json('id'));
        $this->assertSame('failed_validation', $run->status);
        $this->assertSame(2, $run->errors[0]['row']);

        $response = $this->upload('categories', $this->xlsx(['Name', 'Used for'], [['Fuel', 'Expenses'], ['fuel', 'Expenses']]))->assertCreated();
        $this->assertSame(3, $this->importRun($response->json('id'))->errors[0]['row']);
    }
}
