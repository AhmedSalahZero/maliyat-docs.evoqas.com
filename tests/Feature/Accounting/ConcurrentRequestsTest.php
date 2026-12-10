<?php

namespace Tests\Feature\Accounting;

use App\Http\Requests\App\StoreReceiptRequest;
use App\Http\Requests\App\StoreSaleRequest;
use App\Models\Payment;
use App\Models\Sale;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * F8 with two real requests: two PHP processes, each with its own
 * database connection, as two people pressing Save at the same moment.
 *
 * ConcurrencyTest runs both requests on one connection, so it cannot
 * show that the second request waits for the first one's lock. Here the
 * data is committed (no RefreshDatabase transaction) so both processes
 * see it. Request A is held for 1.5 seconds right after its form was
 * validated; request B starts half a second later and passes its own
 * form check while A has not written yet. Without the lock and the
 * second check both are saved.
 */
class ConcurrentRequestsTest extends TestCase
{
    use AccountingScenario;
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);
    }

    protected function tearDown(): void
    {
        // Committed data would be seen by the next test class.
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    public function test_two_cashiers_sell_the_last_five_bottles_at_the_same_moment(): void
    {
        $oil = $this->item('Cooking Oil 1L');
        $this->buy($this->vendor(), [['item_id' => $oil->id, 'qty' => 5, 'qty_per_uom' => 1, 'unit_price' => 52.40]], '2026-11-01', ['vat_rate' => 0]);

        $sale = fn (int $customerId) => ['customer_id' => $customerId, 'date' => '2026-11-10', 'lines' => [['item_id' => $oil->id, 'qty' => 5, 'unit_price' => 68.50]], 'vat_rate' => 0, 'mode' => 'later'];

        $results = $this->sendTogether(
            ['POST', '/app/sales', $sale($this->customer('Cairo Mart')->id), StoreSaleRequest::class],
            ['POST', '/app/sales', $sale($this->customer('El Nour Stores')->id), StoreSaleRequest::class],
        );

        $this->assertSame(1, Sale::where('company_id', $this->company->id)->count(), 'sales saved: '.json_encode($results));
        $this->assertEqualsWithDelta(5, (float) DB::table('sale_lines')->where('item_id', $oil->id)->sum('qty'), 0.0001);
        $this->assertEqualsWithDelta(0, $this->stockQty($oil->id), 0.0001, 'stock on hand');
        $this->assertTrue(collect($results)->contains(fn ($r) => isset($r['errors']['lines.0.qty'])), 'the second cashier is told the stock is gone');
    }

    public function test_two_people_record_the_same_receipt_at_the_same_moment(): void
    {
        $oil = $this->item('Cooking Oil 1L');
        $this->buy($this->vendor(), [['item_id' => $oil->id, 'qty' => 50, 'qty_per_uom' => 1, 'unit_price' => 52.40]], '2026-11-01', ['vat_rate' => 0]);
        $sale = $this->sell([['item_id' => $oil->id, 'qty' => 20, 'unit_price' => 68.50]], '2026-11-10', ['vat_rate' => 0]);

        // 1,370 by bank and 1,370 by Instapay: different bodies, so the duplicate-submission guard does not stop the second.
        $results = $this->sendTogether(
            ['POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-11', 'amount' => 1370, 'method' => 'bank'], StoreReceiptRequest::class],
            ['POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-11', 'amount' => 1370, 'method' => 'instapay'], StoreReceiptRequest::class],
        );

        $paid = (float) Payment::where('payable_type', Sale::class)->where('payable_id', $sale->id)->sum('amount');
        $this->assertEqualsWithDelta(1370, $paid, 0.004, 'paid on an invoice of 1,370: '.json_encode($results));
        $this->assertEqualsWithDelta(0, $this->gl('1100'), 0.004, 'Accounts Receivable');
    }

    /**
     * A is held after validation; B starts half a second later.
     *
     * @return list<array{status: int, errors: array<string, list<string>>}>
     */
    private function sendTogether(array $a, array $b): array
    {
        $processes = [
            $this->process($a, startDelayMs: 0, holdMs: 1500),
            $this->process($b, startDelayMs: 500, holdMs: 0),
        ];

        foreach ($processes as $process) {
            $process->start();
        }

        return array_map(function (Process $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());

            // PHP can print harmless warnings (for example an Imagick version
            // notice) before the answer. Read only the JSON part.
            $output = $process->getOutput();
            $start  = strpos($output, '{"status"');
            $end    = strrpos($output, '}');
            $result = ($start !== false && $end !== false && $end > $start)
                ? json_decode(substr($output, $start, $end - $start + 1), true)
                : null;
            $this->assertIsArray($result, 'request process output: '.$process->getOutput().$process->getErrorOutput());

            return $result;
        }, $processes);
    }

    private function process(array $request, int $startDelayMs, int $holdMs): Process
    {
        [$method, $url, $body, $formRequest] = $request;

        return new Process(
            [PHP_BINARY, __DIR__.'/Fixtures/send_request.php', (string) $this->admin->id, $method, $url, json_encode($body), (string) $startDelayMs, (string) $holdMs, $formRequest],
            base_path(),
            [
                'APP_ENV'          => 'testing',
                'DB_CONNECTION'    => config('database.default'),
                'DB_DATABASE'      => DB::connection()->getDatabaseName(),
                'CACHE_STORE'      => 'array',
                'SESSION_DRIVER'   => 'array',
                'QUEUE_CONNECTION' => 'sync',
                'MAIL_MAILER'      => 'log',
                'XDEBUG_MODE'      => 'off',
            ],
            timeout: 60,
        );
    }
}
