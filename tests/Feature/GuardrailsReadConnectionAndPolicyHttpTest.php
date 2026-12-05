<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tabula\AbstractTable;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\CreateAction;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\EditAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportStatusManager;
use Tabula\Filters\SelectFilter;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Jobs\ImportTableRowsJob;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;
use Tabula\Security\ResolvesTableRowKeys;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\TableGuardrails;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class GuardrailsReadConnectionAndPolicyHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_guardrails_enforces_max_filter_count_and_max_search_terms_over_http(): void
    {
        Order::create(['order_number' => 'ORD-G1', 'status' => 'pending']);

        Route::table('/guarded-orders', GuardedHttpOrdersTable::class)->name('guarded.orders');

        // maxFilterCount = 1 allows 1 active filter, rejects 2 active filters with 422.
        $this->getJson('/guarded-orders?filters[status]=pending')
            ->assertOk();

        $this->getJson('/guarded-orders?filters[status]=pending&filters[currency]=USD')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['filters']);

        // maxSearchTerms = 2 rejects 3 search words with 422.
        $this->getJson('/guarded-orders?search=one+two+three')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['search']);
    }

    public function test_read_connection_routing_and_x_tabula_fresh_and_sticky_write_session(): void
    {
        $replicaFile = sys_get_temp_dir().'/tabula_replica_'.uniqid('', true).'.sqlite';
        touch($replicaFile);

        config()->set('database.connections.read_replica', [
            'driver' => 'sqlite',
            'database' => $replicaFile,
            'prefix' => '',
        ]);

        try {
            $primaryOrder = Order::create(['order_number' => 'ORD-PRIMARY', 'status' => 'pending', 'notes' => 'primary']);

            // Mirror table schema onto read_replica connection with intentionally lagging row state.
            DB::connection('read_replica')->statement(
                'CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, team_id INTEGER NULL, customer_id INTEGER NULL, order_number TEXT, status TEXT, amount_cents INTEGER DEFAULT 0, currency TEXT DEFAULT "USD", is_priority INTEGER DEFAULT 0, ordered_at TEXT NULL, shipped_at TEXT NULL, due_at TEXT NULL, notes TEXT NULL, internal_secret TEXT NULL, metadata TEXT NULL, deleted_at TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL)'
            );
            DB::connection('read_replica')->table('orders')->insert([
                'id' => $primaryOrder->id,
                'order_number' => 'ORD-REPLICA-LAGGING',
                'status' => 'pending',
                'amount_cents' => 100,
                'currency' => 'USD',
            ]);

            Route::table('/replicated-orders', ReplicatedOrdersTable::class)->name('replicated.orders');

            // Standard GET reads from read_replica.
            $readRes = $this->getJson('/replicated-orders');
            $readRes->assertOk()
                ->assertJsonPath('data.0.cells.order_number', 'ORD-REPLICA-LAGGING');

            $rowKey = (string) $readRes->json('data.0._key');

            // X-Tabula-Fresh: 1 bypasses replica and reads primary write DB.
            $this->getJson('/replicated-orders', ['X-Tabula-Fresh' => '1'])
                ->assertOk()
                ->assertJsonPath('data.0.cells.order_number', 'ORD-PRIMARY');

            // After POST /set mutation, sticky session forces write DB without needing header!
            $this->postJson('/replicated-orders/set', [
                'operation' => 'component_interaction',
                'row_key' => $rowKey,
                'column' => 'notes',
                'interaction' => 'update',
                'payload' => ['value' => 'updated-on-primary'],
            ])->assertOk();

            $this->assertSame('updated-on-primary', $primaryOrder->fresh()->notes);

            $this->getJson('/replicated-orders')
                ->assertOk()
                ->assertJsonPath('data.0.cells.order_number', 'ORD-PRIMARY');
        } finally {
            DB::purge('read_replica');

            if (file_exists($replicaFile)) {
                @unlink($replicaFile);
            }
        }
    }

    public function test_use_policy_enforces_abilities_and_explicit_overrides_across_http_endpoints(): void
    {
        $order = Order::create(['order_number' => 'ORD-P1', 'status' => 'pending', 'amount_cents' => 100]);

        Route::table('/policy-orders', PolicyBoundOrdersTable::class)->name('policy.orders');

        // Guest (role = null) blocked on viewAny -> 403.
        $this->getJson('/policy-orders')->assertStatus(403);

        // Viewer can viewAny & export (explicit override), cannot create, edit, delete, or view locked detail.
        $viewer = new GenericUser(['id' => 1, 'role' => 'viewer']);
        $this->actingAs($viewer);

        $viewerRes = $this->getJson('/policy-orders');
        $viewerRes->assertOk()
            ->assertJsonCount(0, 'schema.header_actions')
            ->assertJsonPath('schema.quick_create', null)
            ->assertJsonPath('schema.capabilities.exports', true)
            ->assertJsonPath('data.0._actions', ['explicit_allowed'])
            ->assertJsonPath('data.0._expandable', true);

        $rowKey = (string) $viewerRes->json('data.0._key');

        // Viewer denied on EditAction & POST /set interaction -> 403.
        $this->postJson('/policy-orders/action', [
            'scope' => 'row',
            'action' => 'edit',
            'row_key' => $rowKey,
            'input' => ['notes' => 'hack'],
        ])->assertStatus(403);

        $this->postJson('/policy-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'hack'],
        ])->assertStatus(403);

        // Editor allowed to edit via policy 'update' & create via policy 'create'.
        $editor = new GenericUser(['id' => 2, 'role' => 'editor']);
        $this->actingAs($editor);

        $editorRes = $this->getJson('/policy-orders');
        $editorRes->assertOk()
            ->assertJsonPath('schema.header_actions.0.key', 'create')
            ->assertJsonPath('data.0._actions', ['edit', 'explicit_allowed']);

        $this->postJson('/policy-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'approved'],
        ])->assertOk()->assertJsonPath('row.cells.notes', 'approved');
    }

    public function test_policy_resolver_enforces_update_ability_on_reorder_and_row_locks(): void
    {
        $openA = Order::create(['order_number' => 'POL-ORD-1', 'status' => 'pending', 'amount_cents' => 1]);
        $openB = Order::create(['order_number' => 'POL-ORD-2', 'status' => 'pending', 'amount_cents' => 2]);
        $locked = Order::create(['order_number' => 'POL-ORD-LOCK', 'status' => 'locked', 'amount_cents' => 3]);

        Route::table('/policy-lock-reorder', PolicyLockAndReorderTable::class)->name('policy.lock_reorder');
        Route::table('/policy-schema-reorder', PolicySchemaReorderTable::class)->name('policy.schema_reorder');

        $viewer = new GenericUser(['id' => 1, 'name' => 'Viewer', 'role' => 'viewer']);
        $editor = new GenericUser(['id' => 2, 'name' => 'Editor', 'role' => 'editor']);

        // Schema-level policy update($user) disables capabilities.reorderable for viewer.
        $this->actingAs($viewer)->getJson('/policy-schema-reorder')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.reorderable', false);
        $this->actingAs($editor)->getJson('/policy-schema-reorder')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.reorderable', true);

        // Fetch row keys as viewer & editor.
        $viewerList = $this->actingAs($viewer)->getJson('/policy-lock-reorder')->assertOk();
        $viewerKey1 = (string) $viewerList->json('data.0._key');
        $viewerKey2 = (string) $viewerList->json('data.1._key');

        // Viewer denied (403) on acquire_lock, heartbeat_lock, and reorder.
        $this->actingAs($viewer)->postJson('/policy-lock-reorder/set', [
            'operation' => 'acquire_lock',
            'row_key' => $viewerKey1,
        ])->assertStatus(403);

        $this->actingAs($viewer)->postJson('/policy-lock-reorder/set', [
            'operation' => 'heartbeat_lock',
            'row_key' => $viewerKey1,
        ])->assertStatus(403);

        $this->actingAs($viewer)->postJson('/policy-lock-reorder/set', [
            'operation' => 'reorder',
            'ordered_keys' => [$viewerKey2, $viewerKey1],
        ])->assertStatus(403);

        $editorList = $this->actingAs($editor)->getJson('/policy-lock-reorder')->assertOk();
        $this->assertTrue($editorList->json('schema.capabilities.reorderable'));
        $editorKey1 = (string) $editorList->json('data.0._key');
        $editorKey2 = (string) $editorList->json('data.1._key');
        $editorLockedKey = (string) $editorList->json('data.2._key');

        // Editor denied (403) on acquire_lock & heartbeat_lock for policy-locked row.
        $this->actingAs($editor)->postJson('/policy-lock-reorder/set', [
            'operation' => 'acquire_lock',
            'row_key' => $editorLockedKey,
        ])->assertStatus(403);

        $this->actingAs($editor)->postJson('/policy-lock-reorder/set', [
            'operation' => 'heartbeat_lock',
            'row_key' => $editorLockedKey,
        ])->assertStatus(403);

        // Editor allowed (200) on acquire_lock & heartbeat_lock for unlocked row.
        $this->actingAs($editor)->postJson('/policy-lock-reorder/set', [
            'operation' => 'acquire_lock',
            'row_key' => $editorKey1,
        ])->assertOk()->assertJsonPath('acquired', true);

        $this->actingAs($editor)->postJson('/policy-lock-reorder/set', [
            'operation' => 'heartbeat_lock',
            'row_key' => $editorKey1,
        ])->assertOk()->assertJsonPath('ok', true);

        // Editor denied (403) when reorder includes a policy-locked target row.
        $this->actingAs($editor)->postJson('/policy-lock-reorder/set', [
            'operation' => 'reorder',
            'ordered_keys' => [$editorLockedKey, $editorKey1],
        ])->assertStatus(403);

        // Editor allowed (200) when all reordered rows pass policy update.
        $this->actingAs($editor)->postJson('/policy-lock-reorder/set', [
            'operation' => 'reorder',
            'ordered_keys' => [$editorKey2, $editorKey1],
        ])->assertOk()->assertJsonPath('count', 2);

        $this->assertSame(1, $openB->fresh()->amount_cents);
        $this->assertSame(2, $openA->fresh()->amount_cents);
        $this->assertSame(3, $locked->fresh()->amount_cents);
    }

    public function test_queued_jobs_and_resolves_table_row_keys_enforce_policy_resolver(): void
    {
        Storage::fake('local');
        config()->set('tabula.exports.disk', 'local');

        $open = Order::create(['order_number' => 'ORD-JOB-OPEN', 'status' => 'pending', 'amount_cents' => 100]);
        $locked = Order::create(['order_number' => 'ORD-JOB-LOCK', 'status' => 'locked', 'amount_cents' => 200]);

        $table = new JobPolicyOrdersTable;
        $config = $table->resolveConfig();
        $state = new TableQueryState(now: '2026-12-05T00:00:00Z', timezone: 'UTC');

        $guestReq = Request::create('/job-orders', 'POST');
        $editorReq = Request::create('/job-orders', 'POST');
        $editorReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2, 'role' => 'editor']));

        $engine = $this->app->make(TableQueryEngine::class);
        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $executor = $this->app->make(ActionExecutor::class);
        $exportManager = $this->app->make(ExportManager::class);
        $statusManager = $this->app->make(ExportStatusManager::class);
        $routeRegistry = $this->app->make(TableRouteRegistry::class);
        $previewService = $this->app->make(ImportPreviewService::class);
        $importExecutor = $this->app->make(ImportExecutor::class);

        // 1. RunBulkActionJob denies unauthorized guest via PolicyResolver::authorizeTable().
        $guestCtx = TableExecutionContext::capture($table, $config, $state, $guestReq, 'guest:1');
        RunBulkActionJob::writeBatchState('batch-deny', ['batch_id' => 'batch-deny', 'status' => 'pending', 'table_name' => $table->name(), 'owner_id' => 'guest:1']);
        $deniedBulkJob = new RunBulkActionJob(
            batchId: 'batch-deny',
            executionContext: $guestCtx,
            actionKey: 'policy_update_bulk',
            selectAllMatching: false,
            rawIds: [$open->id],
            excludedIds: [],
            cohort: null,
            validatedInput: [],
            totalRows: 1,
        );

        try {
            $deniedBulkJob->handle($engine, $encoders, $executor);
            $this->fail('Expected AuthorizationException for unauthorized RunBulkActionJob.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // 2. RunBulkActionJob filters out locked rows via filterEligibleChunk(..., table: $table, config: $config).
        $editorCtx = TableExecutionContext::capture($table, $config, $state, $editorReq, 'user:2');
        RunBulkActionJob::writeBatchState('batch-filter', ['batch_id' => 'batch-filter', 'status' => 'pending', 'table_name' => $table->name(), 'owner_id' => 'user:2']);
        $filteredBulkJob = new RunBulkActionJob(
            batchId: 'batch-filter',
            executionContext: $editorCtx,
            actionKey: 'policy_update_bulk',
            selectAllMatching: false,
            rawIds: [$open->id, $locked->id],
            excludedIds: [],
            cohort: null,
            validatedInput: [],
            totalRows: 2,
        );
        $filteredBulkJob->handle($engine, $encoders, $executor);

        $this->assertSame('processed', $open->fresh()->status);
        $this->assertSame('locked', $locked->fresh()->status);

        // 3. GenerateTableExportJob enforces PolicyResolver::authorizeTable() and authorizeExport().
        $statusManager->put('exp-deny', ['export_id' => 'exp-deny', 'status' => 'pending', 'table_name' => $table->name(), 'owner_id' => 'user:2']);
        $deniedExportJob = new GenerateTableExportJob(
            exportId: 'exp-deny',
            executionContext: $editorCtx,
            format: 'csv',
            scope: 'filtered',
            columnKeys: ['order_number'],
        );

        try {
            $deniedExportJob->handle($exportManager, $statusManager, $engine, $routeRegistry);
            $this->fail('Expected AuthorizationException for GenerateTableExportJob when export policy denies.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // 4. ImportTableRowsJob enforces PolicyResolver::authorizeTable() and authorizeImport().
        $previewService->writeMetadata($previewService->disk(), 'imp-deny', [
            'import_id' => 'imp-deny',
            'status' => 'pending',
            'valid_rows_payload' => [['order_number' => 'ORD-IMP-1']],
        ]);
        $deniedImportJob = new ImportTableRowsJob(
            importId: 'imp-deny',
            executionContext: $editorCtx,
            mapping: ['order_number' => 'order_number'],
        );

        try {
            $deniedImportJob->handle($previewService, $importExecutor);
            $this->fail('Expected AuthorizationException for ImportTableRowsJob when import policy denies.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // 5. ResolvesTableRowKeys enforces PolicyResolver::authorizeTable().
        $encodedOpenKey = $encoders->encoder($config->getRowKeyEncoder())->encode(
            $open->id,
            $encoders->tableScope($table),
            $encoders->routeScope($table),
            $encoders->actorScope($guestReq),
        );

        $resolver = new class
        {
            use ResolvesTableRowKeys;

            public function callResolve(Request $req, string $key): mixed
            {
                return $this->resolveTableRowKeys($req, JobPolicyOrdersTable::class, [$key]);
            }
        };

        try {
            $resolver->callResolve($guestReq, $encodedOpenKey);
            $this->fail('Expected AuthorizationException from ResolvesTableRowKeys for guest.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $encodedForEditor = $encoders->encoder($config->getRowKeyEncoder())->encode(
            $open->id,
            $encoders->tableScope($table),
            $encoders->routeScope($table),
            $encoders->actorScope($editorReq),
        );
        $resolved = $resolver->callResolve($editorReq, $encodedForEditor);
        $this->assertCount(1, $resolved);
    }
}

final class GuardedHttpOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->guardrails(static function (TableGuardrails $guard): void {
            $guard->maxFilterCount(1)->maxSearchTerms(2);
        });
    }
}

final class ReplicatedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('notes')->component(EditableTextCell::make()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->connection('read_replica', forceWriteAfterMutation: true);
    }
}

final class PolicyBoundOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('notes')->component(EditableTextCell::make()),
        ];
    }

    public function headerActions(): array
    {
        return [
            CreateAction::make()->handle(static fn (): ActionResult => ActionResult::success('Created')),
        ];
    }

    public function rowActions(): array
    {
        return [
            EditAction::make(),
            DeleteAction::make(),
            BulkAction::make('explicit_allowed')
                ->authorize(true)
                ->handle(static fn (): ActionResult => ActionResult::success()),
        ];
    }

    public function quickCreate(): QuickCreateConfig
    {
        return QuickCreateConfig::make()->fields([]);
    }

    public function export(): ExportConfig
    {
        return ExportConfig::make()->authorize(true);
    }

    public function rowComponent(): ExpandableRow
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail, Order $order): void {
            $detail->heading($order->order_number);
        });
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(HttpOrderPolicy::class);
    }
}

final class HttpOrderPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return $user !== null;
    }

    public function view(?GenericUser $user, Order $order): bool
    {
        return $user !== null && $order->status !== 'locked';
    }

    public function create(?GenericUser $user = null): bool
    {
        return $user !== null && $user->role === 'editor';
    }

    public function update(?GenericUser $user, Order $order): bool
    {
        return $user !== null && $user->role === 'editor';
    }

    public function delete(?GenericUser $user, Order $order): bool
    {
        return false;
    }
}

final class JobPolicyOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('policy_update_bulk', 'Policy Update')
                ->policyAbility('update')
                ->handle(static function (Collection $orders): ActionResult {
                    Order::whereKey($orders->modelKeys())->update(['status' => 'processed']);

                    return ActionResult::success();
                }),
        ];
    }

    public function export(): ExportConfig
    {
        return ExportConfig::make();
    }

    public function import(): ImportConfig
    {
        return ImportConfig::make();
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(JobOrderPolicy::class);
    }
}

final class JobOrderPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return $user !== null;
    }

    public function update(?GenericUser $user, Order $order): bool
    {
        return $user !== null && (int) $user->getAuthIdentifier() === 2 && $order->status !== 'locked';
    }

    public function export(?GenericUser $user = null): bool
    {
        return false;
    }

    public function import(?GenericUser $user = null): bool
    {
        return false;
    }
}

final class PolicyLockAndReorderTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('amount_cents');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('notes')->component(EditableTextCell::make()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(LockAndReorderPolicy::class)
            ->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: true)
            ->reorderable('amount_cents');
    }
}

final class LockAndReorderPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return $user !== null;
    }

    public function update(?GenericUser $user, Order $order): bool
    {
        return $user !== null && ($user->role ?? null) === 'editor' && $order->status !== 'locked';
    }
}

final class PolicySchemaReorderTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(SchemaReorderPolicy::class)
            ->reorderable('amount_cents');
    }
}

final class SchemaReorderPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return $user !== null;
    }

    public function update(?GenericUser $user = null): bool
    {
        return $user !== null && ($user->role ?? null) === 'editor';
    }
}
