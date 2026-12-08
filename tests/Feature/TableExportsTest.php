<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use OpenSpout\Writer\XLSX\Writer;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\ExecutionMode;
use Tabula\Events\TableExportCompleted;
use Tabula\Events\TableExportDownloaded;
use Tabula\Events\TableExportRequested;
use Tabula\Exceptions\MissingExportDependencyException;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryContext;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableExportsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);
    }

    public function test_sync_csv_export_enforces_column_allowlists_masked_guard_drift_and_formula_neutralization(): void
    {
        Event::fake([TableExportRequested::class]);

        $o1 = Order::create([
            'order_number' => '=cmd|calc',
            'status' => 'pending',
            'amount_cents' => 1500,
            'notes' => '+1+1',
            'internal_secret' => 'SEC-1234',
        ]);
        $o2 = Order::create([
            'order_number' => 'ORD-200',
            'status' => 'completed',
            'amount_cents' => 2500,
            'notes' => '@SUM(1,2)',
            'internal_secret' => 'SEC-9999',
        ]);

        Route::table('/exp-orders', SyncExportOrdersTable::class)->name('exp.orders');

        $list = $this->getJson('/exp-orders')->assertOk();
        $list->assertJsonPath('schema.capabilities.exports', true)
            ->assertJsonPath('schema.exports.formats.0.key', 'csv');

        $rowKey1 = (string) $list->json('data.0._key');

        // Reject hidden column (422).
        $this->postJson('/exp-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'hidden_col'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['columns']);

        // Reject non-exportable column (422).
        $this->postJson('/exp-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'no_export_col'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['columns']);

        // Reject MaskedTextCell without exportUnmasked() opt-in (422).
        $this->postJson('/exp-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'internal_secret'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['columns']);

        // Reject expected_count drift with 409 selection_drift.
        $this->postJson('/exp-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'keys' => [],
            'excluded_keys' => [],
            'expected_count' => 99,
            'query' => [],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'selection_drift')
            ->assertJsonPath('expected_count', 99)
            ->assertJsonPath('actual_count', 2);

        // Sync selected export succeeds, runs afterPaginate, includes metadata header + watermark + formula protection + unmasked opt-in column.
        $response = $this->postJson('/exp-orders/export', [
            'format' => 'csv',
            'scope' => 'selected',
            'columns' => ['order_number', 'amount_cents', 'notes', 'opted_secret'],
            'keys' => [$rowKey1],
            'excluded_keys' => [],
            'expected_count' => 1,
            'query' => [],
        ]);

        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Report,"Sync Export Orders"', $csv);
        $this->assertStringContainsString("'=cmd|calc", $csv);
        $this->assertStringContainsString("'+1+1", $csv);
        $this->assertStringContainsString('PRELOADED-TAG', $csv);
        $this->assertStringContainsString('Watermark Footer', $csv);
        $this->assertStringNotContainsString('ORD-200', $csv);

        Event::assertDispatched(TableExportRequested::class, static fn (TableExportRequested $e): bool => $e->mode === 'sync' && $e->scope === 'selected');
        unset($o1, $o2);
    }

    public function test_queued_export_job_actor_owned_status_signed_download_and_database_status_store(): void
    {
        Event::fake([TableExportCompleted::class, TableExportDownloaded::class]);

        Schema::create('tabula_exports', static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128);
            $table->string('owner_id', 128);
            $table->string('status', 32);
            $table->string('format', 16);
            $table->string('disk', 64)->nullable();
            $table->string('path', 255)->nullable();
            $table->string('filename', 255)->nullable();
            $table->integer('processed_rows')->default(0);
            $table->integer('total_rows')->nullable();
            $table->text('download_url')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        config()->set('tabula.exports.queue.status_store', 'database');

        Order::create(['order_number' => 'Q-1', 'status' => 'pending', 'amount_cents' => 100]);
        Order::create(['order_number' => 'Q-2', 'status' => 'pending', 'amount_cents' => 200]);

        Route::table('/queued-exp', QueuedExportOrdersTable::class)->name('queued.exp');

        $alice = $this->makeUser(1);
        $bob = $this->makeUser(2);

        $init = $this->actingAs($alice)->postJson('/queued-exp/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ], ['Idempotency-Key' => 'q-exp-1']);

        $init->assertStatus(202)
            ->assertJsonPath('mode', 'queued')
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('poll_interval_ms', 2000);

        $exportId = (string) $init->json('export_id');
        $statusUrl = (string) $init->json('status_url');

        // Idempotent replay returns same 202 payload.
        $this->actingAs($alice)->postJson('/queued-exp/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ], ['Idempotency-Key' => 'q-exp-1'])
            ->assertStatus(202)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('export_id', $exportId);

        // Wrong actor cannot read export status (403).
        $this->actingAs($bob)->getJson($statusUrl)->assertStatus(403);

        // Owner reads completed status and signed download_url.
        $statusRes = $this->actingAs($alice)->getJson($statusUrl)->assertOk();
        $statusRes->assertJsonPath('status', 'completed')
            ->assertJsonPath('processed_rows', 2)
            ->assertJsonPath('total_rows', 2);

        $downloadUrl = (string) $statusRes->json('download_url');
        $this->assertNotEmpty($downloadUrl);

        Event::assertDispatched(TableExportCompleted::class, static fn (TableExportCompleted $e): bool => $e->rowCount === 2);

        // Tampered signature or wrong actor fails with 403 on download.
        $this->actingAs($alice)->getJson($downloadUrl.'tamper')->assertStatus(403);
        $this->actingAs($bob)->getJson($downloadUrl)->assertStatus(403);

        // Authorized owner downloads file and dispatches TableExportDownloaded.
        $downloadRes = $this->actingAs($alice)->get($downloadUrl);
        $downloadRes->assertOk();
        $this->assertStringContainsString('Q-1', $downloadRes->streamedContent());
        $this->assertStringContainsString('Q-2', $downloadRes->streamedContent());

        Event::assertDispatched(TableExportDownloaded::class, static fn (TableExportDownloaded $e): bool => $e->exportId === $exportId && $e->rowCount === 2);
    }

    public function test_xlsx_export_throws_missing_dependency_exception_when_openspout_absent(): void
    {
        if (class_exists(Writer::class)) {
            $this->markTestSkipped('openspout/openspout is installed in this environment.');
        }

        Order::create(['order_number' => 'XLSX-1']);
        Route::table('/xlsx-exp', XlsxExportOrdersTable::class)->name('xlsx.exp');

        $this->withoutExceptionHandling();
        $this->expectException(MissingExportDependencyException::class);

        $this->postJson('/xlsx-exp/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ]);
    }

    public function test_export_status_and_download_recheck_export_authorization_and_presence(): void
    {
        Order::create(['order_number' => 'AUTH-1', 'status' => 'pending', 'amount_cents' => 100]);

        Route::table('/rev-exp', RevocableExportOrdersTable::class)->name('rev.exp');
        Route::table('/no-exp', NoExportOrdersTable::class)->name('no.exp');

        RevocableExportOrdersTable::$authorized = true;
        $alice = $this->makeUser(1);

        $init = $this->actingAs($alice)->postJson('/rev-exp/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202);

        $statusUrl = (string) $init->json('status_url');
        $downloadUrl = (string) $this->actingAs($alice)->getJson($statusUrl)->assertOk()->json('download_url');
        $this->assertNotEmpty($downloadUrl);

        // Revoke export permission after export was queued: status() and signed download() MUST return 403 for owner!
        RevocableExportOrdersTable::$authorized = false;
        $this->actingAs($alice)->getJson($statusUrl)->assertStatus(403);
        $this->actingAs($alice)->getJson($downloadUrl)->assertStatus(403);

        // Unconfigured export() returns 404 on status() and signed download().
        $noExportSigned = URL::temporarySignedRoute('no.exp.export.download', now()->addMinutes(10), [
            'exportId' => 'missing-id',
        ]);
        $this->actingAs($alice)->getJson('/no-exp/export/missing-id')->assertStatus(404);
        $this->actingAs($alice)->getJson($noExportSigned)->assertStatus(404);
    }

    public function test_sync_page_export_executes_page_and_eager_loads_once_and_queued_page_skips_eager_loads(): void
    {
        $c1 = Customer::create(['name' => 'Alice', 'email' => 'alice@test.local']);
        $c2 = Customer::create(['name' => 'Bob', 'email' => 'bob@test.local']);

        foreach (range(1, 5) as $i) {
            $order = Order::create([
                'customer_id' => $i % 2 === 0 ? $c2->id : $c1->id,
                'order_number' => "PAGE-{$i}",
                'status' => 'pending',
                'amount_cents' => $i * 100,
            ]);
            OrderItem::create(['order_id' => $order->id, 'sku' => "SKU-{$i}", 'qty' => $i]);
        }

        Route::table('/sync-page-exp', SyncEagerPageExportOrdersTable::class)->name('sync.page.exp');
        Route::table('/queued-page-exp', QueuedEagerPageExportOrdersTable::class)->name('queued.page.exp');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->postJson('/sync-page-exp/export', [
            'format' => 'csv',
            'scope' => 'page',
            'columns' => ['order_number', 'customer_name', 'item_skus'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['page' => 1, 'per_page' => 2],
        ])->assertOk();

        $csv = $res->streamedContent();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertStringContainsString('PAGE-1', $csv);
        $this->assertStringContainsString('Alice', $csv);
        $this->assertStringContainsString('SKU-1', $csv);
        $this->assertStringNotContainsString('PAGE-3', $csv);

        $selects = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_starts_with(strtoupper(ltrim((string) $q['query'])), 'SELECT'),
        ));
        $orderSelects = array_filter($selects, static fn (array $q): bool => str_contains((string) $q['query'], 'from "orders"'));
        $customerSelects = array_filter($selects, static fn (array $q): bool => str_contains((string) $q['query'], 'from "customers"'));
        $itemSelects = array_filter($selects, static fn (array $q): bool => str_contains((string) $q['query'], 'from "order_items"'));

        $this->assertCount(1, $orderSelects);
        $this->assertCount(1, $customerSelects);
        $this->assertCount(1, $itemSelects);

        Queue::fake();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson('/queued-page-exp/export', [
            'format' => 'csv',
            'scope' => 'page',
            'columns' => ['order_number', 'customer_name', 'item_skus'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['page' => 2, 'per_page' => 2],
        ])->assertStatus(202);

        $queuedQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, array_filter($queuedQueries, static fn (array $q): bool => str_contains((string) $q['query'], 'from "customers"')));
        $this->assertCount(0, array_filter($queuedQueries, static fn (array $q): bool => str_contains((string) $q['query'], 'from "order_items"')));
    }

    private function makeUser(int $id): GenericUser
    {
        return new GenericUser(['id' => $id]);
    }
}

final class SyncExportOrdersTable extends AbstractTable
{
    private static array $afterPaginateBag = [];

    public function query(): Builder
    {
        return Order::query();
    }

    public function afterPaginate(Collection $pageModels, TableQueryContext $context): array
    {
        self::$afterPaginateBag = [];

        foreach ($pageModels as $m) {
            self::$afterPaginateBag[$m->id] = 'PRELOADED-TAG';
        }

        return ['tags' => self::$afterPaginateBag];
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount'),
            TextColumn::make('notes', 'Notes'),
            TextColumn::make('hidden_col')->visible(false),
            TextColumn::make('no_export_col')->exportable(false),
            Column::make('internal_secret')->component(MaskedTextCell::make()),
            Column::make('opted_secret', 'Secret')
                ->value(static fn (Order $o): string => (self::$afterPaginateBag[$o->id] ?? '').':'.$o->internal_secret)
                ->component(MaskedTextCell::make()->exportUnmasked(true)),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->withMetadataHeader(true)
            ->watermark('Watermark Footer');
    }
}

final class QueuedExportOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->chunkSize(1)
            ->filename('queued-orders');
    }
}

final class XlsxExportOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync);
    }
}

final class RevocableExportOrdersTable extends AbstractTable
{
    public static bool $authorized = true;

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->authorize(static fn (): bool => self::$authorized)
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued);
    }
}

final class NoExportOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function export(): ?ExportConfig
    {
        return null;
    }
}

final class SyncEagerPageExportOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->with(['customer', 'items'])->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('customer_name', 'Customer Name')->attribute('customer.name'),
            TextColumn::make('item_skus', 'Item SKUs')->attribute('items.*.sku'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync);
    }

    public function configure(TableConfig $config): void
    {
        $config->perPageOptions([2, 10, 25]);
    }
}

final class QueuedEagerPageExportOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->with(['customer', 'items'])->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('customer_name', 'Customer Name')->attribute('customer.name'),
            TextColumn::make('item_skus', 'Item SKUs')->attribute('items.*.sku'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued);
    }

    public function configure(TableConfig $config): void
    {
        $config->perPageOptions([2, 10, 25]);
    }
}
