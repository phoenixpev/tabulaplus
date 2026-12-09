<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use App\Enums\ScfOrderStatus;
use App\Models\ScfCustomer;
use App\Models\ScfOrder;
use App\Models\ScfOrderItem;
use App\Tables\LegacyMetricsTable;
use App\Tables\ScfOrdersTable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tabula\AbstractTable;
use Tabula\Tests\TestCase;

final class GenerateTableFromSchemaTest extends TestCase
{
    private string $tempBase;

    private string $originalBasePath;

    private string $originalAppPath;

    private Filesystem $files;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;
        $this->originalBasePath = $this->app->basePath();
        $this->originalAppPath = $this->app->path();

        $this->tempBase = sys_get_temp_dir().'/tabula-schema-gen-'.bin2hex(random_bytes(6));
        $this->files->ensureDirectoryExists($this->tempBase.'/app/Models');
        $this->files->ensureDirectoryExists($this->tempBase.'/app/Enums');
        $this->files->ensureDirectoryExists($this->tempBase.'/app/Tables');

        $this->app->setBasePath($this->tempBase);
        $this->app->useAppPath($this->tempBase.'/app');

        $this->seedSchemaAndFixtureModels();
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBasePath);
        $this->app->useAppPath($this->originalAppPath);

        if (is_dir($this->tempBase)) {
            $this->files->deleteDirectory($this->tempBase);
        }

        parent::tearDown();
    }

    public function test_tabula_generate_discovers_eloquent_model_wires_relations_filters_actions_and_passes_doctor_strict_and_pint(): void
    {
        $this->artisan('tabula:generate', [
            'table' => 'scf_orders',
            '--with-relations' => true,
            '--with-filters' => true,
            '--with-actions' => true,
            '--route' => true,
            '--page' => 'ScfOrders/Index',
        ])
            ->expectsOutputToContain('Tabula Schema Generator — Table: scf_orders')
            ->expectsOutputToContain('Eloquent model App\Models\ScfOrder')
            ->expectsOutputToContain("Route::table('/scf-orders', ScfOrdersTable::class)")
            ->expectsOutputToContain("->withPage('ScfOrders/Index')")
            ->expectsOutputToContain("import { DataTable, type TableInitialPayload } from '@tabula'")
            ->assertExitCode(0);

        $file = $this->tempBase.'/app/Tables/ScfOrdersTable.php';
        $this->assertFileExists($file);

        $contents = (string) file_get_contents($file);

        $this->assertStringContainsString('declare(strict_types=1);', $contents);
        $this->assertStringContainsString('namespace App\Tables;', $contents);
        $this->assertStringContainsString('public function authorize(Request $request): bool', $contents);
        $this->assertStringContainsString('return $request->user() !== null;', $contents);
        $this->assertStringContainsString("return ScfOrder::query()->with(['customer']);", $contents);
        $this->assertStringContainsString("TextColumn::make('customer_name', 'Customer')", $contents);
        $this->assertStringContainsString("->attribute('customer.name')", $contents);
        $this->assertStringContainsString("->sortable(SortByRelation::belongsTo('customer', 'name'))", $contents);
        $this->assertStringContainsString("EnumColumn::make('status', 'Status')->enum(ScfOrderStatus::class)->sortable()", $contents);
        $this->assertStringContainsString("MoneyColumn::make('amount_cents', 'Amount')->inCents()->currencyColumn('currency')->sortable()", $contents);
        $this->assertStringContainsString("TextColumn::make('currency', 'Currency')->hiddenByDefault()", $contents);
        $this->assertStringContainsString("BooleanColumn::make('is_priority', 'Is Priority')->sortable()", $contents);
        $this->assertStringContainsString("DateColumn::make('ordered_at', 'Ordered At')->format('datetime')->sortable()->nulls(NullsPosition::Last)", $contents);
        $this->assertStringContainsString("CountColumn::make('items_count', 'Items')->relation('items')->sortable()", $contents);
        $this->assertStringContainsString('new TimestampsPlugin(created: true, updated: true, sortable: true)', $contents);
        $this->assertStringContainsString('new SoftDeletesPlugin,', $contents);
        $this->assertStringNotContainsString('new SoftDeletesPlugin()', $contents);
        $this->assertStringContainsString("->asyncOptions(static fn () => ScfCustomer::query(), valueKey: 'id', labelKey: 'name')", $contents);
        $this->assertStringContainsString("SelectFilter::make('status', 'Status')->options(ScfOrderStatus::class)", $contents);
        $this->assertStringContainsString("NumberRangeFilter::make('amount_cents', 'Amount')->multiplier(100)", $contents);
        $this->assertStringContainsString("BooleanFilter::make('is_priority', 'Is Priority')", $contents);
        $this->assertStringContainsString("DateRangeFilter::make('ordered_at', 'Ordered At')", $contents);
        $this->assertStringContainsString('DeleteAction::make()->undoable()', $contents);
        $this->assertStringContainsString('ExportSelectedAction::make()', $contents);
        $this->assertStringContainsString("// JSON column [metadata]: map specific fields via TextColumn::make('...')->jsonPath('metadata->key')", $contents);

        // Sensitive / hard-blocked columns excluded; unindexed notes must not have sortable().
        $this->assertStringNotContainsString("'password'", $contents);
        $this->assertStringNotContainsString("'remember_token'", $contents);
        $this->assertStringNotContainsString("'api_key'", $contents);
        $this->assertStringContainsString("TextColumn::make('notes', 'Notes')\n                ->component(TruncatedTextCell::make()->maxLength(80)),", $contents);

        // Pint verification on generated PHP.
        $this->assertPassesPint($file);

        // Runtime execution + tabula:doctor --strict verification.
        require_once $file;
        $tableClass = ScfOrdersTable::class;
        $this->assertTrue(is_subclass_of($tableClass, AbstractTable::class));

        $customerId = DB::table('scf_customers')->insertGetId([
            'name' => 'Acme Robotics',
            'email' => 'ops@acme.test',
        ]);
        $orderId = DB::table('scf_orders')->insertGetId([
            'customer_id' => $customerId,
            'order_number' => 'ORD-9001',
            'status' => 'paid',
            'amount_cents' => 25000,
            'currency' => 'USD',
            'is_priority' => true,
            'ordered_at' => '2026-01-15 10:00:00',
            'notes' => 'Handle with care',
            'api_key' => 'secret_123',
            'password' => 'hashed',
            'created_at' => '2026-01-15 10:00:00',
            'updated_at' => '2026-01-15 10:00:00',
        ]);
        DB::table('scf_order_items')->insert([
            ['scf_order_id' => $orderId, 'sku' => 'SKU-1'],
            ['scf_order_id' => $orderId, 'sku' => 'SKU-2'],
        ]);

        Route::table('/generated-scf-orders', $tableClass)->name('generated.scf_orders');

        $user = new class extends Authenticatable
        {
            public int $id = 1;
        };
        $request = Request::create('/generated-scf-orders');
        $request->setUserResolver(static fn (): Authenticatable => $user);

        /** @var AbstractTable<mixed> $instance */
        $instance = $this->app->make($tableClass);
        $payload = $instance->toInertiaProp($request);

        $this->assertCount(1, $payload['data']);
        $this->assertSame('Acme Robotics', $payload['data'][0]['cells']['customer_name']);
        $this->assertSame(2, $payload['data'][0]['cells']['items_count']);
        $this->assertSame('paid', $payload['data'][0]['cells']['status']['value'] ?? $payload['data'][0]['cells']['status']);

        $this->artisan('tabula:doctor', [
            '--strict' => true,
            '--path' => [$this->tempBase.'/app/Tables'],
        ])->assertExitCode(0);
    }

    public function test_include_sensitive_and_include_foreign_keys_keep_credentials_blocked_and_mask_sensitive_columns(): void
    {
        $this->artisan('tabula:generate', [
            'table' => 'scf_orders',
            '--name' => 'SensitiveScfOrdersTable',
            '--include-sensitive' => true,
            '--include-foreign-keys' => true,
        ])
            ->expectsOutputToContain('Hard-blocked credential column [password] cannot be included')
            ->assertExitCode(0);

        $file = $this->tempBase.'/app/Tables/SensitiveScfOrdersTable.php';
        $contents = (string) file_get_contents($file);

        $this->assertStringNotContainsString("'password'", $contents);
        $this->assertStringNotContainsString("'remember_token'", $contents);
        $this->assertStringContainsString("TextColumn::make('api_key', 'Api Key')", $contents);
        $this->assertStringContainsString('->component(MaskedTextCell::make())', $contents);
        $this->assertStringContainsString('->sortable(false)', $contents);
        $this->assertStringContainsString('->searchable(false)', $contents);
        $this->assertStringContainsString('->exportable(false)', $contents);
        $this->assertStringContainsString("NumberColumn::make('customer_id', 'Customer Id')", $contents);

        $this->assertPassesPint($file);
    }

    public function test_raw_table_without_model_scaffolds_query_builder_data_source_and_executes_cleanly(): void
    {
        Schema::create('legacy_metrics', static function (Blueprint $table): void {
            $table->string('metric_uid')->primary();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->string('event_type')->index();
            $table->string('actor_email')->index();
            $table->json('payload')->nullable();
            $table->timestamp('occurred_at')->index();
            $table->softDeletes();
        });

        $this->artisan('tabula:generate', [
            'table' => 'legacy_metrics',
            '--with-filters' => true,
            '--with-actions' => true,
        ])
            ->expectsOutputToContain('Data source: QueryBuilderDataSource')
            ->expectsOutputToContain('Skipped DeleteAction for [legacy_metrics]')
            ->assertExitCode(0);

        $file = $this->tempBase.'/app/Tables/LegacyMetricsTable.php';
        $this->assertFileExists($file);

        $contents = (string) file_get_contents($file);

        $this->assertStringContainsString('public function dataSource(): ?DataSource', $contents);
        $this->assertStringContainsString('return QueryBuilderDataSource::make(', $contents);
        $this->assertStringContainsString("keyColumn: 'metric_uid',", $contents);
        $this->assertStringContainsString("->rowKey('metric_uid')", $contents);
        $this->assertStringContainsString("// TODO: Scope query to the authenticated user's tenant", $contents);
        $this->assertStringContainsString("SelectFilter::make('event_type', 'Event Type')->optionsFromQuery()->searchable()", $contents);
        $this->assertStringContainsString("DateRangeFilter::make('occurred_at', 'Occurred At')", $contents);
        $this->assertStringContainsString("DateColumn::make('occurred_at', 'Occurred At')->format('datetime')->sortable()->defaultSort('desc')", $contents);
        $this->assertStringContainsString('ExportSelectedAction::make()', $contents);
        $this->assertStringNotContainsString('DeleteAction', $contents);
        $this->assertStringNotContainsString('new SoftDeletesPlugin', $contents);
        $this->assertStringNotContainsString('asyncOptions', $contents);

        $this->assertPassesPint($file);

        require_once $file;
        $tableClass = LegacyMetricsTable::class;

        DB::table('legacy_metrics')->insert([
            'metric_uid' => 'met-001',
            'tenant_id' => 7,
            'event_type' => 'login',
            'actor_email' => 'user@example.test',
            'occurred_at' => '2026-02-01 12:00:00',
        ]);

        Route::table('/legacy-metrics', $tableClass)->name('legacy.metrics');

        $user = new class extends Authenticatable
        {
            public int $id = 1;
        };
        $request = Request::create('/legacy-metrics');
        $request->setUserResolver(static fn (): Authenticatable => $user);

        /** @var AbstractTable<mixed> $instance */
        $instance = $this->app->make($tableClass);
        $payload = $instance->toInertiaProp($request);

        $this->assertCount(1, $payload['data']);
        $this->assertSame('met-001', $payload['data'][0]['cells']['metric_uid']);
        $this->assertSame('login', $payload['data'][0]['cells']['event_type']);

        $this->artisan('tabula:doctor', [
            '--strict' => true,
            '--path' => [$this->tempBase.'/app/Tables'],
        ])->assertExitCode(0);
    }

    public function test_make_table_delegates_schema_flags_and_from_table_alias(): void
    {
        $this->artisan('make:table', [
            'name' => 'DelegatedOrdersTable',
            '--table' => 'scf_orders',
            '--with-filters' => true,
        ])->assertExitCode(0);

        $delegatedFile = $this->tempBase.'/app/Tables/DelegatedOrdersTable.php';
        $this->assertFileExists($delegatedFile);
        $this->assertStringContainsString("MoneyColumn::make('amount_cents', 'Amount')", (string) file_get_contents($delegatedFile));

        $this->artisan('make:table', [
            'name' => 'FromTableOrdersTable',
            '--from-table' => 'scf_orders',
            '--no-model' => true,
            '--with-filters' => true,
            '--with-actions' => true,
        ])->assertExitCode(0);

        $fromTableFile = $this->tempBase.'/app/Tables/FromTableOrdersTable.php';
        $this->assertFileExists($fromTableFile);
        $fromTableContents = (string) file_get_contents($fromTableFile);
        $this->assertStringContainsString('QueryBuilderDataSource::make(', $fromTableContents);
        $this->assertStringContainsString("SelectFilter::make('customer_id', 'Customer Id')->optionsFromQuery()->searchable()", $fromTableContents);
        $this->assertStringContainsString('// FK to scf_customers.id detected', $fromTableContents);
        $this->assertPassesPint($fromTableFile);

        $this->artisan('make:table', [
            'name' => 'ScfOrdersTable',
            '--with-filters' => true,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('Tabula Schema Generator — Table: scf_orders')
            ->assertExitCode(0);

        $this->artisan('make:table', [
            'name' => 'ModelSchemaTable',
            '--model' => ScfOrder::class,
            '--with-filters' => true,
        ])->assertExitCode(0);

        $modelSchemaFile = $this->tempBase.'/app/Tables/ModelSchemaTable.php';
        $this->assertFileExists($modelSchemaFile);
        $this->assertStringContainsString("SelectFilter::make('status', 'Status')", (string) file_get_contents($modelSchemaFile));

        // Fails cleanly when table cannot be inferred.
        $this->artisan('make:table', [
            'name' => 'NonExistentSomethingTable',
            '--with-filters' => true,
        ])->assertExitCode(1);
    }

    public function test_dry_run_force_page_optional_value_no_relations_interactive_custom_stub_and_errors(): void
    {
        // --dry-run creates nothing on disk.
        $this->artisan('tabula:generate', [
            'table' => 'scf_orders',
            '--name' => 'DryRunOrdersTable',
            '--dry-run' => true,
            '--route' => true,
            '--page' => null,
        ])
            ->expectsOutputToContain('--- Preview:')
            ->expectsOutputToContain("->withPage('DryRunOrders/Index')")
            ->expectsOutputToContain('<DataTable :initial="props.table" />')
            ->assertExitCode(0);

        $this->assertFileDoesNotExist($this->tempBase.'/app/Tables/DryRunOrdersTable.php');

        // Normal write + collision guard + --force overwrite + --no-relations.
        $this->artisan('tabula:generate', [
            'table' => 'scf_orders',
            '--name' => 'NoRelOrdersTable',
            '--no-relations' => true,
        ])->assertExitCode(0);

        $noRelFile = $this->tempBase.'/app/Tables/NoRelOrdersTable.php';
        $this->assertFileExists($noRelFile);
        $this->assertStringContainsString("NumberColumn::make('customer_id', 'Customer Id')", (string) file_get_contents($noRelFile));
        $this->assertStringNotContainsString('SortByRelation', (string) file_get_contents($noRelFile));

        // Fails without --force.
        $this->artisan('tabula:generate', [
            'table' => 'scf_orders',
            '--name' => 'NoRelOrdersTable',
        ])->assertExitCode(1);

        // --dry-run still succeeds when target already exists!
        $this->artisan('tabula:generate', [
            'table' => 'scf_orders',
            '--name' => 'NoRelOrdersTable',
            '--dry-run' => true,
        ])->assertExitCode(0);

        // Overwrites with --force.
        $this->artisan('tabula:generate', [
            'table' => 'scf_orders',
            '--name' => 'NoRelOrdersTable',
            '--force' => true,
        ])->assertExitCode(0);

        // Sub-namespace --page without value preserves subdir prefix.
        $this->artisan('tabula:generate', [
            'table' => 'scf_orders',
            '--name' => 'Admin/OrdersTable',
            '--route' => true,
            '--page' => null,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain("->withPage('Admin/Orders/Index')")
            ->assertExitCode(0);

        // --interactive falls back gracefully under --no-interaction.
        $this->artisan('tabula:generate', [
            'table' => 'scf_orders',
            '--name' => 'NonInteractiveFallbackTable',
            '--interactive' => true,
            '--no-interaction' => true,
        ])->assertExitCode(0);
        $this->assertFileExists($this->tempBase.'/app/Tables/NonInteractiveFallbackTable.php');

        // Interactive answers override class name and options.
        $this->artisan('tabula:generate', [
            'table' => 'scf_orders',
            '--interactive' => true,
        ])
            ->expectsQuestion('Table class name', 'InteractivePickedTable')
            ->expectsConfirmation('Include discovered BelongsTo relation columns?', 'yes')
            ->expectsConfirmation('Include HasMany CountColumn aggregates?', 'no')
            ->expectsQuestion('Columns to exclude (comma-separated, leave blank for none)', 'notes')
            ->expectsConfirmation('Include sensitive column [api_key] wrapped in MaskedTextCell?', 'no')
            ->expectsConfirmation('Generate starter filters (--with-filters)?', 'yes')
            ->expectsConfirmation('Generate starter actions (--with-actions)?', 'no')
            ->expectsConfirmation('Print Route::table() snippet (--route)?', 'no')
            ->expectsConfirmation('Print Vue 3 <DataTable> page snippet (--page)?', 'no')
            ->expectsConfirmation('Write generated table to ['.$this->tempBase.'/app/Tables/InteractivePickedTable.php]?', 'yes')
            ->assertExitCode(0);

        $interactiveFile = $this->tempBase.'/app/Tables/InteractivePickedTable.php';
        $this->assertFileExists($interactiveFile);
        $this->assertStringNotContainsString("'notes'", (string) file_get_contents($interactiveFile));
        $this->assertStringContainsString('public function filters(): array', (string) file_get_contents($interactiveFile));

        // Custom stubs/tabula/table-generated.stub override.
        $this->files->ensureDirectoryExists($this->tempBase.'/stubs/tabula');
        $this->files->put(
            $this->tempBase.'/stubs/tabula/table-generated.stub',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{ namespace }};\n\n// Custom Stub Banner\n{{ imports }}\nfinal class {{ class }} extends AbstractTable\n{\n{{ body }}\n}\n",
        );

        $this->artisan('tabula:generate', [
            'table' => 'scf_orders',
            '--name' => 'CustomStubOrdersTable',
        ])->assertExitCode(0);
        $this->assertStringContainsString('// Custom Stub Banner', (string) file_get_contents($this->tempBase.'/app/Tables/CustomStubOrdersTable.php'));

        // Error handling: non-existent table, invalid identifier, invalid connection.
        $this->artisan('tabula:generate', ['table' => 'non_existent_table'])
            ->expectsOutputToContain('Available tables:')
            ->assertExitCode(1);

        $this->artisan('tabula:generate', ['table' => 'orders; DROP TABLE users'])
            ->assertExitCode(1);

        $this->artisan('tabula:generate', ['table' => 'scf_orders', '--connection' => 'unknown_db'])
            ->assertExitCode(1);
    }

    private function seedSchemaAndFixtureModels(): void
    {
        Schema::dropAllTables();

        Schema::create('scf_customers', static function (Blueprint $table): void {
            $table->id();
            $table->string('name')->index();
            $table->string('email');
            $table->timestamps();
        });

        Schema::create('scf_orders', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('scf_customers')->cascadeOnDelete();
            $table->string('order_number')->index();
            $table->string('status')->index();
            $table->integer('amount_cents')->index();
            $table->string('currency')->default('USD');
            $table->boolean('is_priority')->default(false)->index();
            $table->timestamp('ordered_at')->nullable()->index();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->string('api_key')->nullable();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->timestamp('created_at')->nullable()->index();
            $table->timestamp('updated_at')->nullable()->index();
            $table->softDeletes();
        });

        Schema::create('scf_order_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('scf_order_id')->constrained('scf_orders')->cascadeOnDelete();
            $table->string('sku');
            $table->timestamps();
        });

        $enumPath = $this->tempBase.'/app/Enums/ScfOrderStatus.php';
        $this->files->put($enumPath, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Enums;

enum ScfOrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
}
PHP
        );

        $customerPath = $this->tempBase.'/app/Models/ScfCustomer.php';
        $this->files->put($customerPath, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ScfCustomer extends Model
{
    protected $table = 'scf_customers';

    protected $guarded = [];
}
PHP
        );

        $itemPath = $this->tempBase.'/app/Models/ScfOrderItem.php';
        $this->files->put($itemPath, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ScfOrderItem extends Model
{
    protected $table = 'scf_order_items';

    protected $guarded = [];
}
PHP
        );

        $orderPath = $this->tempBase.'/app/Models/ScfOrder.php';
        $this->files->put($orderPath, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ScfOrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

final class ScfOrder extends Model
{
    use SoftDeletes;

    protected $table = 'scf_orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => ScfOrderStatus::class,
            'is_priority' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(ScfCustomer::class, 'customer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ScfOrderItem::class, 'scf_order_id');
    }
}
PHP
        );

        if (! enum_exists(ScfOrderStatus::class)) {
            require_once $enumPath;
        }
        if (! class_exists(ScfCustomer::class)) {
            require_once $customerPath;
        }
        if (! class_exists(ScfOrderItem::class)) {
            require_once $itemPath;
        }
        if (! class_exists(ScfOrder::class)) {
            require_once $orderPath;
        }
    }

    private function assertPassesPint(string $filePath): void
    {
        $pintBin = dirname(__DIR__, 2).'/vendor/bin/pint';

        if (! file_exists($pintBin)) {
            $this->markTestSkipped('Laravel Pint binary not installed.');
        }

        $process = new Process([$pintBin, '--test', $filePath], dirname(__DIR__, 2));
        $process->run();

        $this->assertSame(
            0,
            $process->getExitCode(),
            "Generated file [{$filePath}] failed Pint check:\n".$process->getOutput()."\n".$process->getErrorOutput(),
        );
    }
}
