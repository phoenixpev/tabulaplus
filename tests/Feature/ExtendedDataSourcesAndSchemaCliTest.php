<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\ApprovalAction;
use Tabula\Actions\TransitionAction;
use Tabula\Actions\WebhookAction;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DnsResolver;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\ExecutionMode;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Tests\Tmp\CliSchemaOrdersTable;

final class ExtendedDataSourcesAndSchemaCliTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        config()->set('tabula.routing.export_throttle', null);
        config()->set('tabula.routing.filter_options_throttle', null);
    }

    public function test_http_get_filter_options_and_sync_csv_export_work_on_query_builder_and_collection_datasources(): void
    {
        DB::table('orders')->insert([
            [
                'order_number' => 'DS-101',
                'notes' => 'Alpha Co',
                'status' => 'paid',
                'amount_cents' => 15000,
                'currency' => 'USD',
            ],
            [
                'order_number' => 'DS-102',
                'notes' => 'Beta Co',
                'status' => 'pending',
                'amount_cents' => 35000,
                'currency' => 'USD',
            ],
        ]);

        Route::table('/http-qb-orders', HttpQueryBuilderOrdersTable::class)->name('http.qb');
        Route::table('/http-col-orders', HttpCollectionOrdersTable::class)->name('http.col');

        // 1. QueryBuilderDataSource HTTP GET + filter options + export
        $qbGet = $this->getJson('/http-qb-orders?sort=amount_cents&direction=desc')->assertOk();
        $qbGet->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'DS-102');

        $this->getJson('/http-qb-orders/filters/status/options?q=pa')
            ->assertOk()
            ->assertJsonPath('options.0.value', 'paid');

        $qbExport = $this->postJson('/http-qb-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'query' => ['filters' => ['status' => 'paid']],
        ])->assertOk();
        $qbCsv = $qbExport->streamedContent();
        $this->assertStringContainsString('DS-101', $qbCsv);
        $this->assertStringNotContainsString('DS-102', $qbCsv);

        // 2. CollectionDataSource HTTP GET + filter options + selected/filtered export
        $colGet = $this->getJson('/http-col-orders?sort=order_number')->assertOk();
        $colGet->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'MEM-1');
        $firstKey = (string) $colGet->json('data.0._key');

        $this->getJson('/http-col-orders/filters/status/options?q=act')
            ->assertOk()
            ->assertJsonPath('options.0.value', 'active');

        $colExport = $this->postJson('/http-col-orders/export', [
            'format' => 'csv',
            'scope' => 'selected',
            'columns' => ['order_number', 'customer_name'],
            'keys' => [$firstKey],
        ])->assertOk();
        $colCsv = $colExport->streamedContent();
        $this->assertStringContainsString('MEM-1', $colCsv);
        $this->assertStringNotContainsString('MEM-2', $colCsv);
    }

    public function test_ops_actions_execute_cleanly_over_http_action_endpoint(): void
    {
        $this->app->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        $this->app->forgetInstance(OutboundUrlGuard::class);

        Http::fake([
            'https://erp.example.test/webhook' => Http::response(['ok' => true], 200),
        ]);
        Queue::fake();

        $o1 = Order::create(['order_number' => 'ACT-1', 'notes' => 'A', 'status' => 'pending', 'amount_cents' => 1000]);
        Route::table('/http-ops-orders', HttpOpsActionsOrdersTable::class)->name('http.ops');

        $list = $this->getJson('/http-ops-orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');

        // Row TransitionAction
        $this->postJson('/http-ops-orders/action', [
            'scope' => 'row',
            'action' => 'start_processing',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame('processing', $o1->fresh()->status);

        // Calling TransitionAction again fails 403 since status is no longer pending!
        $this->postJson('/http-ops-orders/action', [
            'scope' => 'row',
            'action' => 'start_processing',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertForbidden();

        // Bulk WebhookAction
        $this->postJson('/http-ops-orders/action', [
            'scope' => 'bulk',
            'action' => 'sync_erp',
            'keys' => [$rowKey],
            'input' => [],
        ])->assertOk()->assertJsonPath('ok', true);

        Http::assertSentCount(1);
    }

    public function test_tabula_schema_command_emits_json_schema_2020_12_and_openapi_31_with_dynamic_extensions(): void
    {
        $files = new Filesystem;
        $tmpDir = sys_get_temp_dir().'/tabula_schema_cli_'.uniqid('', true);
        $files->makeDirectory($tmpDir.'/Tables', 0755, true);

        $dynamicTableFile = $tmpDir.'/Tables/CliSchemaOrdersTable.php';
        $outputFile = $tmpDir.'/out/openapi.json';

        $files->put($dynamicTableFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace Tabula\Tests\Tmp;

use Illuminate\Database\Eloquent\Builder;
use Tabula\AbstractTable;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Filters\SelectFilter;
use Tabula\Tests\Fixtures\Models\Order;

final class CliSchemaOrdersTable extends AbstractTable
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
            BooleanColumn::make('is_priority', 'Priority'),
            TextColumn::make('custom_attrs', 'Custom')->dynamic(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}
PHP);

        require_once $dynamicTableFile;

        try {
            // 1. JSON Schema Draft 2020-12 stdout test
            $exit = Artisan::call('tabula:schema', [
                'table' => CliSchemaOrdersTable::class,
                '--format' => 'json-schema',
            ]);
            $this->assertSame(0, $exit);

            $jsonSchema = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('https://json-schema.org/draft/2020-12/schema', $jsonSchema['$schema']);
            $this->assertSame('#/$defs/CliSchemaOrdersTableRow', $jsonSchema['$ref']);

            $cellsDef = $jsonSchema['$defs']['CliSchemaOrdersTableCells'];
            $this->assertTrue($cellsDef['additionalProperties']);
            $this->assertTrue($cellsDef['x-tabula-dynamic']);
            $this->assertTrue($cellsDef['properties']['custom_attrs']['x-tabula-dynamic']);
            $this->assertSame(['string', 'null'], $cellsDef['properties']['order_number']['type']);
            $this->assertSame(['number', 'null'], $cellsDef['properties']['amount_cents']['type']);
            $this->assertSame('boolean', $cellsDef['properties']['is_priority']['type']);
            $this->assertSame(['pending', 'paid'], $jsonSchema['$defs']['CliSchemaOrdersTableFilters']['properties']['status']['enum']);

            // 2. OpenAPI 3.1 --all --output= file test
            $exitOpenApi = Artisan::call('tabula:schema', [
                '--format' => 'openapi',
                '--all' => true,
                '--path' => [$tmpDir.'/Tables'],
                '--output' => $outputFile,
            ]);
            $this->assertSame(0, $exitOpenApi);
            $this->assertFileExists($outputFile);

            $openApi = json_decode($files->get($outputFile), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('3.1.0', $openApi['openapi']);
            $this->assertArrayHasKey('/cli_schema_orders', $openApi['paths']);
            $this->assertArrayHasKey('CliSchemaOrdersTablePayload', $openApi['components']['schemas']);
            $this->assertTrue($openApi['components']['schemas']['CliSchemaOrdersTableCells']['x-tabula-dynamic']);

            // 3. Invalid format exits with failure
            $badExit = Artisan::call('tabula:schema', [
                'table' => CliSchemaOrdersTable::class,
                '--format' => 'yaml',
            ]);
            $this->assertSame(1, $badExit);
        } finally {
            $files->deleteDirectory($tmpDir);
        }
    }
}

final class HttpQueryBuilderOrdersTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return QueryBuilderDataSource::make(static fn () => DB::table('orders'));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
            TextColumn::make('status', 'Status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->optionsFromQuery(),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv'])->mode(ExecutionMode::Sync);
    }
}

final class HttpCollectionOrdersTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make([
            ['id' => 1, 'order_number' => 'MEM-1', 'customer_name' => 'Alpha', 'status' => 'active'],
            ['id' => 2, 'order_number' => 'MEM-2', 'customer_name' => 'Beta', 'status' => 'archived'],
        ]);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            TextColumn::make('customer_name', 'Customer'),
            TextColumn::make('status', 'Status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->optionsFromQuery(),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv'])->mode(ExecutionMode::Sync);
    }
}

final class HttpOpsActionsOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function search(): ?SearchConfig
    {
        return null;
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
        ];
    }

    public function rowActions(): array
    {
        return [
            TransitionAction::make('start_processing', 'Process')->from('pending')->to('processing'),
            ApprovalAction::make('approve_it', 'Approve')->from('processing'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            WebhookAction::make('sync_erp', 'Sync ERP')->url('https://erp.example.test/webhook'),
        ];
    }
}
