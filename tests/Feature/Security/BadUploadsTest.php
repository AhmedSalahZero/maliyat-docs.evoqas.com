<?php

namespace Tests\Feature\Security;

// ══════════════════════════════════════════════════════════════════
//  BadUploadsTest
//
//  The only upload in the app is the Excel import (customers, vendors,
//  owners, items, categories). Attacks tried here: a program file, a
//  program disguised as .xlsx, a double extension, a web page called
//  .xls, an oversized file, no file at all, an unknown list name, and
//  a signed-out visitor. None may be stored. A genuine .xlsx is the
//  control: it must be accepted.
//
//  Run:  php artisan test --group=security
// ══════════════════════════════════════════════════════════════════

use App\Jobs\ProcessImportJob;
use App\Models\Company;
use App\Models\ImportRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('security')]
class BadUploadsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Queue::fake();

        $this->admin = User::factory()->companyAdmin(Company::factory()->create())->create(['language' => 'en']);
    }

    private function upload(?UploadedFile $file, string $entity = 'customers'): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->post(
            '/app/imports/'.$entity,
            $file ? ['file' => $file] : [],
            ['Accept' => 'application/json']
        );
    }

    /** @return array<string, array{0: UploadedFile}> */
    public static function badFiles(): array
    {
        return [
            'a PHP program'                     => [fn () => self::realFile('evil.php', '<?php system($_GET["c"]);')],
            'a program disguised as .xlsx'      => [fn () => self::realFile('customers.xlsx', '<?php system($_GET["c"]);')],
            'a double extension'                => [fn () => self::realFile('customers.php.xlsx', '<?php echo 1;')],
            'a web page called .xls'            => [fn () => self::realFile('customers.xls', '<html><script>alert(1)</script></html>')],
            'a CSV (not allowed)'               => [fn () => self::realFile('customers.csv', "name\nAcme\n")],
            'a PDF'                             => [fn () => UploadedFile::fake()->create('customers.pdf', 10, 'application/pdf')],
            'an oversized file (6 MB)'          => [fn () => UploadedFile::fake()->create('customers.xlsx', 6000, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_a_bad_file_is_refused_and_nothing_is_stored(\Closure $makeFile): void
    {
        $response = $this->upload($makeFile());

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('file');

        $this->assertSame([], Storage::disk('local')->allFiles(), '[SEC-UPLOAD · HIGH] A refused upload was still written to disk.');
        $this->assertSame(0, ImportRun::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_no_file_at_all_is_refused(): void
    {
        $this->upload(null)->assertStatus(422)->assertJsonValidationErrors('file');

        $this->assertSame(0, ImportRun::query()->count());
    }

    public function test_an_unknown_list_name_is_not_found_and_nothing_is_stored(): void
    {
        $this->upload($this->realWorkbook(), 'passwd')->assertNotFound();
        $this->upload($this->realWorkbook(), '..%2F..%2Fetc')->assertNotFound();

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, ImportRun::query()->count());
    }

    public function test_a_signed_out_visitor_can_not_upload(): void
    {
        $this->post('/app/imports/customers', ['file' => $this->realWorkbook()], ['Accept' => 'application/json'])
            ->assertStatus(401);

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_genuine_workbook_is_accepted_and_kept_in_the_private_folder_of_the_company(): void
    {
        $response = $this->upload($this->realWorkbook());

        $response->assertStatus(201);

        $run = ImportRun::query()->firstOrFail();
        $this->assertSame($this->admin->company_id, (int) $run->company_id);
        $this->assertStringStartsWith('imports/'.$this->admin->company_id.'/', $run->file_path, 'The upload is not kept in its own company\'s folder.');
        Storage::disk('local')->assertExists($run->file_path);
        $this->assertStringNotContainsString('..', $run->file_path);
        Queue::assertPushed(ProcessImportJob::class);
    }

    public function test_the_stored_file_name_never_comes_from_the_visitor(): void
    {
        $file = new UploadedFile($this->realWorkbookPath(), '../../../public/shell.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $this->upload($file)->assertStatus(201);

        $run = ImportRun::query()->firstOrFail();
        $this->assertStringNotContainsString('shell', $run->file_path);
        $this->assertStringNotContainsString('..', $run->file_path);
    }

    // ── helpers ─────────────────────────────────────────────────

    /**
     * A REAL file on disk with the given name and content. Laravel's fake()
     * files report their type from the NAME alone, so they cannot tell a
     * program called .xlsx from a spreadsheet; a real file is judged by its
     * actual content, exactly like a browser upload.
     */
    public static function realFile(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function realWorkbookPath(): string
    {
        $sheet = new Spreadsheet;
        $sheet->getActiveSheet()->fromArray([['name'], ['Acme Trading']]);

        $path = tempnam(sys_get_temp_dir(), 'wb').'.xlsx';
        IOFactory::createWriter($sheet, 'Xlsx')->save($path);

        return $path;
    }

    private function realWorkbook(): UploadedFile
    {
        return new UploadedFile(
            $this->realWorkbookPath(),
            'customers.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }
}
