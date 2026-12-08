<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use PDOException;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Actions\BulkAction;
use Tabula\Actions\BulkEditAction;
use Tabula\Actions\CreateAction;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\EditAction;
use Tabula\Actions\EmptyState;
use Tabula\Actions\HeaderAction;
use Tabula\Actions\OpenDetailAction;
use Tabula\Actions\RowAction;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\TextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\PaginationMode;
use Tabula\Events\TableQueryExecuted;
use Tabula\Exceptions\TableQueryTimeoutException;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\Filter;
use Tabula\Filters\SelectFilter;
use Tabula\Imports\ImportConfig;
use Tabula\Observability\Pulse\TablePerformanceRecorder;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\PolicyResolver;
use Tabula\Security\TableGuardrails;
use Tabula\TableConfig;
use Tabula\TableContext;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class GuardrailsObservabilityAndPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_guardrails_executes_driver_specific_timeout_statements_and_maps_timeouts_to_504(): void
    {
        $pgConn = new class
        {
            /** @var list<string> */
            public array $statements = [];

            public function getDriverName(): string
            {
                return 'pgsql';
            }

            public function transactionLevel(): int
            {
                return 1;
            }

            public function transaction(callable $callback): mixed
            {
                return $callback();
            }

            public function statement(string $sql): bool
            {
                $this->statements[] = $sql;

                return true;
            }
        };

        $guardrails = TableGuardrails::make()
            ->maxExecutionMs(2500)
            ->maxFilterCount(5)
            ->maxSearchTerms(4)
            ->throttle('30,1');

        $mockPg = $this->createStub(ConnectionInterface::class);
        $connProxy = new class($pgConn) extends Connection
        {
            public function __construct(public object $inner) {}

            public function getDriverName(): string
            {
                return 'pgsql';
            }

            public function transactionLevel(): int
            {
                return 1;
            }

            public function transaction(\Closure $callback, $attempts = 1): mixed
            {
                return $callback();
            }

            public function statement($query, $bindings = []): bool
            {
                return $this->inner->statement((string) $query);
            }
        };
        unset($mockPg);

        $res = $guardrails->runWithTimeout($connProxy, static fn (): string => 'ok', 'OrdersTable');
        $this->assertSame('ok', $res);
        $this->assertSame([
            'SET TRANSACTION READ ONLY',
            'SET LOCAL statement_timeout = 2500',
        ], $pgConn->statements);

        // MySQL / MariaDB SQL hints and session timeout.
        $this->assertSame(
            'select /*+ MAX_EXECUTION_TIME(1500) */ * from orders',
            TableGuardrails::mysqlSelectHintSql('select * from orders', 1500),
        );

        // Simulated PG 57014 QueryException maps to TableQueryTimeoutException (504 query_timeout).
        $failingConn = new class extends Connection
        {
            public function __construct() {}

            public function getDriverName(): string
            {
                return 'pgsql';
            }

            public function transactionLevel(): int
            {
                return 1;
            }

            public function transaction(\Closure $callback, $attempts = 1): mixed
            {
                return $callback();
            }

            public function statement($query, $bindings = []): bool
            {
                return true;
            }
        };

        try {
            $guardrails->runWithTimeout($failingConn, static function (): never {
                $pdo = new PDOException('canceling statement due to statement timeout');
                throw new QueryException('pgsql', 'SELECT * FROM orders', [], $pdo);
            }, 'OrdersTable');
            $this->fail('Expected TableQueryTimeoutException.');
        } catch (TableQueryTimeoutException $e) {
            $rendered = $e->render(Request::create('/orders'));
            $this->assertSame(504, $rendered->getStatusCode());
            $data = json_decode((string) $rendered->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('query_timeout', $data['code']);
        }
    }

    public function test_slow_table_logger_and_pulse_recorder_handle_events(): void
    {
        config()->set('tabula.observability.slow_threshold_ms', 100);
        config()->set('tabula.observability.pulse', true);

        Log::spy();

        $fastEvent = new TableQueryExecuted(
            tableClass: 'OrdersTable',
            tableName: 'orders',
            endpoint: 'get',
            durationMs: 25.0,
            queryCount: 2,
            rowCount: 10,
            aggregateTimings: ['rows_ms' => 20.0],
            paginationMode: PaginationMode::Offset,
        );
        event($fastEvent);
        Log::shouldNotHaveReceived('warning');

        $slowEvent = new TableQueryExecuted(
            tableClass: 'OrdersTable',
            tableName: 'orders',
            endpoint: 'get',
            durationMs: 250.5,
            queryCount: 8,
            rowCount: 10,
            aggregateTimings: ['rows_ms' => 200.0],
            paginationMode: PaginationMode::Offset,
        );
        event($slowEvent);
        Log::shouldHaveReceived('warning')->once();

        // Pulse recorder delegates without hard Pulse dependency.
        $recorded = [];
        $fakePulse = new class($recorded)
        {
            public function __construct(public array &$recorded) {}

            public function record(string $type, string $key, int $value, int $timestamp): object
            {
                $this->recorded[] = compact('type', 'key', 'value', 'timestamp');

                return new class
                {
                    public function max(): self
                    {
                        return $this;
                    }

                    public function avg(): self
                    {
                        return $this;
                    }

                    public function count(): self
                    {
                        return $this;
                    }
                };
            }
        };

        $recorder = new TablePerformanceRecorder($fakePulse);
        $recorder->handle($slowEvent);
        $this->assertCount(1, $recorded);
        $this->assertSame('tabula_query', $recorded[0]['type']);
        $this->assertSame('OrdersTable', $recorded[0]['key']);
        $this->assertSame(251, $recorded[0]['value']);
    }

    public function test_policy_resolver_memoizes_per_request_and_honors_explicit_overrides(): void
    {
        Gate::policy(Order::class, UnitOrderPolicy::class);
        UnitOrderPolicy::$callCount = 0;

        $table = new class extends AbstractTable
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
                $config->usePolicy();
            }
        };

        $config = $table->resolveConfig();
        $req1 = Request::create('/orders');
        $order = Order::create(['order_number' => 'ORD-POL', 'amount_cents' => 500, 'status' => 'pending']);

        // Repeated checks on same Request hit WeakMap memoization (1 call per ability/model).
        $this->assertTrue(PolicyResolver::authorizeTable($table, $config, $req1));
        $this->assertTrue(PolicyResolver::authorizeTable($table, $config, $req1));
        $this->assertSame(1, UnitOrderPolicy::$callCount);

        $editAction = EditAction::make();
        $deleteAction = DeleteAction::make();
        $createAction = CreateAction::make();
        $openDetail = OpenDetailAction::make();

        $this->assertTrue(PolicyResolver::authorizeAction($createAction, $table, $config, $req1));
        $this->assertTrue(PolicyResolver::authorizeAction($editAction, $table, $config, $req1, $order));
        $this->assertFalse(PolicyResolver::authorizeAction($deleteAction, $table, $config, $req1, $order));
        $this->assertTrue(PolicyResolver::authorizeAction($openDetail, $table, $config, $req1, $order));

        // Explicit authorize() on DeleteAction overrides policy denial (wait: ->authorize(false) denies even if policy allows; ->authorize(true) on explicit skips policy).
        $explicitDelete = DeleteAction::make()->authorize(true);
        $this->assertTrue(PolicyResolver::authorizeAction($explicitDelete, $table, $config, $req1, $order));

        $expandable = ExpandableRow::make();
        $this->assertTrue(PolicyResolver::authorizeExpandableRow($expandable, $table, $config, $req1, $order));
        $blockedOrder = Order::create(['order_number' => 'ORD-NOPE', 'amount_cents' => 100, 'status' => 'locked']);
        $this->assertFalse(PolicyResolver::authorizeExpandableRow($expandable, $table, $config, $req1, $blockedOrder));

        // Different Request instance triggers fresh policy evaluation.
        $req2 = Request::create('/orders');
        $beforeCalls = UnitOrderPolicy::$callCount;
        $this->assertTrue(PolicyResolver::authorizeTable($table, $config, $req2));
        $this->assertGreaterThan($beforeCalls, UnitOrderPolicy::$callCount);
    }

    public function test_macroable_is_supported_on_all_fluent_builder_classes(): void
    {
        Column::macro('tagMacro', fn (): static => $this->meta(['macro' => 'col']));
        Filter::macro('filterMacro', fn (): static => $this->meta(['macro' => 'filter']));
        RowAction::macro('rowMacro', fn (): static => $this->meta(['macro' => 'row']));
        BulkAction::macro('bulkMacro', fn (): static => $this->meta(['macro' => 'bulk']));
        HeaderAction::macro('headerMacro', fn (): static => $this->meta(['macro' => 'header']));
        CellComponent::macro('cellMacro', fn (): static => $this);
        TableConfig::macro('configMacro', fn (): static => $this->defaultPerPage(25));

        $col = TextColumn::make('name')->tagMacro();
        $filter = SelectFilter::make('status')->filterMacro();
        $row = RowAction::make('r')->rowMacro();
        $bulk = BulkAction::make('b')->bulkMacro();
        $header = HeaderAction::make('h')->headerMacro();
        $cell = TextCell::make()->cellMacro();
        $cfg = TableConfig::make()->configMacro();

        $this->assertSame(['macro' => 'col'], $col->getMeta());
        $this->assertSame(['macro' => 'filter'], $filter->getMeta());
        $this->assertSame(25, $cfg->getDefaultPerPage());
        $this->assertInstanceOf(RowAction::class, $row);
        $this->assertInstanceOf(BulkAction::class, $bulk);
        $this->assertInstanceOf(HeaderAction::class, $header);
        $this->assertInstanceOf(CellComponent::class, $cell);
    }

    public function test_policy_resolver_handles_custom_datasource_fail_closed_before_export_import_and_empty_state(): void
    {
        $ds = new class implements DataSource
        {
            public function capabilities(): DataSourceCapabilities
            {
                return DataSourceCapabilities::all();
            }

            public function execute(object $context): DataSourceResult
            {
                return DataSourceResult::offset(collect([
                    ['id' => 1, 'name' => 'Allowed'],
                    ['id' => 2, 'name' => 'Blocked'],
                ]), 2, 1, 10);
            }

            public function findRow(string $rowKey, object $context): mixed
            {
                return null;
            }

            public function cursor(object $context): iterable
            {
                return [];
            }

            public function summarize(object $context, array $summaries): array
            {
                return [];
            }

            public function groupCounts(object $context, object $group, array $summaries): array
            {
                return [];
            }

            public function tabCounts(object $context, array $tabs): array
            {
                return [];
            }

            public function chartSeries(object $context, array $charts): array
            {
                return [];
            }

            public function distinctOptions(object $context, string $column, string $search, int $limit): array
            {
                return [];
            }
        };

        // 1. Custom DataSource with explicit policy class executes policy and isolates per-row memoization.
        $dsTableWithPolicy = new class($ds) extends AbstractTable
        {
            public function __construct(private readonly DataSource $ds) {}

            public function dataSource(): ?DataSource
            {
                return $this->ds;
            }

            public function columns(): array
            {
                return [TextColumn::make('name')];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(DataSourceRowPolicy::class);
            }
        };

        $req = Request::create('/ds');
        $req->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 10, 'blocked' => false]));
        $dsCfg = $dsTableWithPolicy->resolveConfig();

        $this->assertTrue(PolicyResolver::authorizeTable($dsTableWithPolicy, $dsCfg, $req));
        $this->assertTrue(PolicyResolver::authorizeAction(EditAction::make(), $dsTableWithPolicy, $dsCfg, $req, ['id' => 1, 'locked' => false]));
        $this->assertFalse(PolicyResolver::authorizeAction(EditAction::make(), $dsTableWithPolicy, $dsCfg, $req, ['id' => 2, 'locked' => true]));
        // Typed array $row param when $row === null fails closed cleanly instead of throwing TypeError.
        $this->assertFalse(PolicyResolver::allows($req, $dsCfg, $dsTableWithPolicy, 'update', null));

        // 2. Custom DataSource with usePolicy() and NO explicit policy class fails closed!
        $dsNoPolicy = new class($ds) extends AbstractTable
        {
            public function __construct(private readonly DataSource $ds) {}

            public function dataSource(): ?DataSource
            {
                return $this->ds;
            }

            public function columns(): array
            {
                return [TextColumn::make('name')];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy();
            }
        };
        $dsNoCfg = $dsNoPolicy->resolveConfig();
        $this->assertFalse(PolicyResolver::authorizeTable($dsNoPolicy, $dsNoCfg, $req));
        $this->assertFalse(PolicyResolver::authorizeActionForSchema(EditAction::make(), $dsNoPolicy, $dsNoCfg, $req));
        $this->assertFalse(PolicyResolver::authorizeExport(ExportConfig::make(), $dsNoPolicy, $dsNoCfg, $req));
        $this->assertFalse(PolicyResolver::authorizeImport(ImportConfig::make(), $dsNoPolicy, $dsNoCfg, $req));

        // 3. Throwing query() with usePolicy() fails closed (never returns true!).
        $throwingTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                throw new RuntimeException('DB offline');
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy();
            }
        };
        $throwingCfg = $throwingTable->resolveConfig();
        $this->assertFalse(PolicyResolver::authorizeTable($throwingTable, $throwingCfg, $req));
        $this->assertFalse(PolicyResolver::authorizeActionForSchema(EditAction::make(), $throwingTable, $throwingCfg, $req));

        // 4. Policy::before() executes BEFORE optional missing export/import fallback.
        $beforeDenyTable = new class extends AbstractTable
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
                $config->usePolicy(BeforeDenyingExportImportPolicy::class);
            }
        };
        $beforeCfg = $beforeDenyTable->resolveConfig();
        $blockedUserReq = Request::create('/orders');
        $blockedUserReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 99, 'deny_all' => true]));
        $allowedUserReq = Request::create('/orders');
        $allowedUserReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 100, 'deny_all' => false]));

        $this->assertFalse(PolicyResolver::authorizeExport(ExportConfig::make(), $beforeDenyTable, $beforeCfg, $blockedUserReq));
        $this->assertFalse(PolicyResolver::authorizeImport(ImportConfig::make(), $beforeDenyTable, $beforeCfg, $blockedUserReq));
        $this->assertTrue(PolicyResolver::authorizeExport(ExportConfig::make(), $beforeDenyTable, $beforeCfg, $allowedUserReq));
        $this->assertTrue(PolicyResolver::authorizeImport(ImportConfig::make(), $beforeDenyTable, $beforeCfg, $allowedUserReq));

        // 5. EmptyState::toSchema() delegates action authorization to PolicyResolver::authorizeActionForSchema().
        $emptyTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function emptyState(): ?EmptyState
            {
                return EmptyState::make()->action(CreateAction::make());
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(BeforeDenyingExportImportPolicy::class);
            }
        };
        $emptyCfg = $emptyTable->resolveConfig();
        $state = new TableQueryState(now: '2026-12-05T00:00:00Z', timezone: 'UTC');
        $engine = $this->app->make(TableQueryEngine::class);
        $serializer = $this->app->make(TablePayloadSerializer::class);

        $deniedPayload = $serializer->serialize(
            $emptyTable,
            $emptyCfg,
            $state,
            $engine->execute($emptyTable, $emptyCfg, $state, $allowedUserReq),
            $allowedUserReq,
        );
        $this->assertNull($deniedPayload['schema']['empty_state']['action']);

        $allowedCreateReq = Request::create('/orders');
        $allowedCreateReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 101, 'deny_all' => false, 'can_create' => true]));
        $allowedPayload = $serializer->serialize(
            $emptyTable,
            $emptyCfg,
            $state,
            $engine->execute($emptyTable, $emptyCfg, $state, $allowedCreateReq),
            $allowedCreateReq,
        );
        $this->assertSame('create', $allowedPayload['schema']['empty_state']['action']['key']);
    }

    public function test_cache_reads_and_writes_stay_outside_postgresql_read_only_timeout_transaction(): void
    {
        Order::create(['order_number' => 'ORD-PG-1', 'status' => 'pending']);
        Order::create(['order_number' => 'ORD-PG-2', 'status' => 'completed']);

        $inReadOnlyTx = false;
        $cacheOps = [];

        $innerStore = new ArrayStore;
        $guardedStore = new class($innerStore, $inReadOnlyTx, $cacheOps) extends ArrayStore
        {
            /** @param  list<array{op: string, in_tx: bool}>  $cacheOps */
            public function __construct(
                private readonly ArrayStore $inner,
                private bool &$inReadOnlyTx,
                private array &$cacheOps,
            ) {
                parent::__construct();
            }

            public function get($key): mixed
            {
                $this->cacheOps[] = ['op' => 'get', 'in_tx' => $this->inReadOnlyTx];

                if ($this->inReadOnlyTx) {
                    throw new RuntimeException('Cache::get() executed inside PostgreSQL SET TRANSACTION READ ONLY!');
                }

                return $this->inner->get($key);
            }

            public function put($key, $value, $seconds): bool
            {
                $this->cacheOps[] = ['op' => 'put', 'in_tx' => $this->inReadOnlyTx];

                if ($this->inReadOnlyTx) {
                    throw new RuntimeException('Cache::put() executed inside PostgreSQL SET TRANSACTION READ ONLY!');
                }

                return $this->inner->put($key, $value, $seconds);
            }
        };

        Cache::extend('pg_ro_guard', static fn (): Repository => new Repository($guardedStore));
        $previousStore = config('cache.default');
        config()->set('cache.stores.pg_ro_guard', ['driver' => 'pg_ro_guard']);
        config()->set('cache.default', 'pg_ro_guard');
        Cache::forgetDriver('pg_ro_guard');

        try {
            $sqliteConn = DB::connection();
            $pgStatements = [];
            $pgProxyConn = new class($sqliteConn->getPdo(), $sqliteConn->getDatabaseName(), $sqliteConn->getTablePrefix(), $sqliteConn->getConfig(), $inReadOnlyTx, $pgStatements) extends SQLiteConnection
            {
                /** @param  list<string>  $pgStatements */
                public function __construct(
                    \PDO|\Closure $pdo,
                    string $database,
                    string $tablePrefix,
                    array $config,
                    private bool &$inReadOnlyTx,
                    private array &$pgStatements,
                ) {
                    parent::__construct($pdo, $database, $tablePrefix, $config);
                }

                public function getDriverName(): string
                {
                    return 'pgsql';
                }

                public function transactionLevel(): int
                {
                    return 1;
                }

                public function transaction(\Closure $callback, $attempts = 1): mixed
                {
                    $this->inReadOnlyTx = true;

                    try {
                        return $callback();
                    } finally {
                        $this->inReadOnlyTx = false;
                    }
                }

                public function statement($query, $bindings = []): bool
                {
                    $sql = (string) $query;
                    $this->pgStatements[] = $sql;

                    if (str_starts_with($sql, 'SET TRANSACTION READ ONLY') || str_starts_with($sql, 'SET LOCAL statement_timeout')) {
                        return true;
                    }

                    return parent::statement($query, $bindings);
                }
            };

            $table = new class($pgProxyConn) extends AbstractTable
            {
                public function __construct(private readonly ConnectionInterface $conn) {}

                public function query(): Builder
                {
                    $model = new class extends Model
                    {
                        protected $table = 'orders';

                        public static ?ConnectionInterface $proxyConn = null;

                        public function getConnection(): ConnectionInterface
                        {
                            return self::$proxyConn ?? parent::getConnection();
                        }
                    };
                    $model::$proxyConn = $this->conn;

                    return $model->newQuery();
                }

                public function columns(): array
                {
                    return [TextColumn::make('order_number')];
                }

                public function tabs(): array
                {
                    return [
                        TableTab::make('pending', 'Pending')->matchesValue('status', 'pending')->cacheCountsSeconds(60),
                        TableTab::make('completed', 'Completed')->matchesValue('status', 'completed')->cacheCountsSeconds(60),
                    ];
                }

                public function configure(TableConfig $config): void
                {
                    $config
                        ->countStrategy(CountStrategy::Cached, cacheTtl: 60)
                        ->guardrails(static fn (TableGuardrails $g) => $g->maxExecutionMs(2000));
                }
            };

            $engine = $this->app->make(TableQueryEngine::class);
            $config = $table->resolveConfig();
            $req = Request::create('/orders');

            // 1. Cache MISS: get() BEFORE read-only tx, SQL inside tx, put() AFTER read-only tx.
            $first = $engine->execute($table, $config, new TableQueryState(page: 1, perPage: 10), $req);
            $this->assertSame(2, $first->result->total);
            $this->assertSame(['pending' => 1, 'completed' => 1], $first->tabCounts);
            $this->assertContains('SET TRANSACTION READ ONLY', $pgStatements);
            $this->assertContains('SET LOCAL statement_timeout = 2000', $pgStatements);

            $opsOnMiss = $cacheOps;
            $this->assertNotEmpty($opsOnMiss);

            foreach ($opsOnMiss as $op) {
                $this->assertFalse($op['in_tx'], "Cache {$op['op']} ran inside READ ONLY tx on miss!");
            }

            $this->assertContains('get', array_column($opsOnMiss, 'op'));
            $this->assertContains('put', array_column($opsOnMiss, 'op'));

            // 2. Cache HIT: get() BEFORE read-only tx, ZERO put() inside or after tx!
            $cacheOps = [];
            $second = $engine->execute($table, $config, new TableQueryState(page: 1, perPage: 10), $req);
            $this->assertSame(2, $second->result->total);
            $this->assertSame(['pending' => 1, 'completed' => 1], $second->tabCounts);

            foreach ($cacheOps as $op) {
                $this->assertFalse($op['in_tx'], "Cache {$op['op']} ran inside READ ONLY tx on hit!");
            }

            $this->assertSame(['get', 'get'], array_column($cacheOps, 'op'));
        } finally {
            config()->set('cache.default', $previousStore);
        }
    }

    public function test_policy_resolver_schema_level_evaluates_before_hook_for_two_parameter_methods(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function rowActions(): array
            {
                return [
                    EditAction::make(),
                    DeleteAction::make(),
                ];
            }

            public function bulkActions(): array
            {
                return [
                    BulkEditAction::make(),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(SchemaBeforePolicy::class);
            }
        };

        $config = $table->resolveConfig();
        $state = new TableQueryState(now: '2026-12-05T00:00:00Z', timezone: 'UTC');
        $engine = $this->app->make(TableQueryEngine::class);
        $serializer = $this->app->make(TablePayloadSerializer::class);

        $edit = EditAction::make();
        $delete = DeleteAction::make();
        $bulkEdit = BulkEditAction::make();

        // 1. before() returning false hides 2-param actions from schema and denies table-level bulk checks.
        $deniedReq = Request::create('/orders');
        $deniedReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'mode' => 'deny']));

        $this->assertFalse(PolicyResolver::authorizeActionForSchema($edit, $table, $config, $deniedReq));
        $this->assertFalse(PolicyResolver::authorizeActionForSchema($delete, $table, $config, $deniedReq));
        $this->assertFalse(PolicyResolver::authorizeActionForSchema($bulkEdit, $table, $config, $deniedReq));
        $this->assertFalse(PolicyResolver::authorizeAction($bulkEdit, $table, $config, $deniedReq));

        $deniedPayload = $serializer->serialize(
            $table,
            $config,
            $state,
            $engine->execute($table, $config, $state, $deniedReq),
            $deniedReq,
        );
        $this->assertSame([], $deniedPayload['schema']['row_actions']);
        $this->assertSame([], $deniedPayload['schema']['bulk_actions']);

        // 2. before() returning null defers 2-param checks to per-row evaluation (does not pollute allows(..., null)).
        $deferReq = Request::create('/orders');
        $deferReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2, 'mode' => 'defer']));

        $this->assertTrue(PolicyResolver::authorizeActionForSchema($edit, $table, $config, $deferReq));
        $this->assertTrue(PolicyResolver::authorizeActionForSchema($delete, $table, $config, $deferReq));
        $this->assertTrue(PolicyResolver::authorizeActionForSchema($bulkEdit, $table, $config, $deferReq));
        $this->assertTrue(PolicyResolver::authorizeAction($bulkEdit, $table, $config, $deferReq));
        $this->assertFalse(PolicyResolver::allows($deferReq, $config, $table, 'update', null));

        $deferPayload = $serializer->serialize(
            $table,
            $config,
            $state,
            $engine->execute($table, $config, $state, $deferReq),
            $deferReq,
        );
        $this->assertSame(['edit', 'delete'], array_column($deferPayload['schema']['row_actions'], 'key'));
        $this->assertSame(['bulk_edit'], array_column($deferPayload['schema']['bulk_actions'], 'key'));

        // 3. before() returning true allows 2-param schema-level and table-level checks.
        $allowReq = Request::create('/orders');
        $allowReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 3, 'mode' => 'allow']));

        $this->assertTrue(PolicyResolver::authorizeActionForSchema($edit, $table, $config, $allowReq));
        $this->assertTrue(PolicyResolver::authorizeActionForSchema($delete, $table, $config, $allowReq));
        $this->assertTrue(PolicyResolver::authorizeActionForSchema($bulkEdit, $table, $config, $allowReq));
        $this->assertTrue(PolicyResolver::authorizeAction($bulkEdit, $table, $config, $allowReq));
    }

    public function test_policy_resolver_caches_reflection_and_isolates_request_instances_and_table_clones(): void
    {
        Spec02UnitTrackingPolicy::$constructions = 0;

        $table = new class extends AbstractTable
        {
            public int $queryCalls = 0;

            public function query(): Builder
            {
                $this->queryCalls++;

                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(Spec02UnitTrackingPolicy::class);
            }
        };

        $config = $table->resolveConfig();
        $allowUser = new GenericUser(['id' => 1, 'allow' => true]);
        $denyUser = new GenericUser(['id' => 2, 'allow' => false]);

        $req1 = Request::create('/orders');
        $req1->setUserResolver(static fn (): GenericUser => $allowUser);

        $orders = [];

        for ($i = 1; $i <= 5; $i++) {
            $orders[] = Order::create(['order_number' => "ORD-WEAK-{$i}", 'amount_cents' => 100]);
        }

        $this->assertTrue(PolicyResolver::authorizeTable($table, $config, $req1));

        foreach ($orders as $order) {
            $this->assertTrue(PolicyResolver::allows($req1, $config, $table, 'update', $order));
        }

        $this->assertSame(1, Spec02UnitTrackingPolicy::$constructions);
        $this->assertSame(1, $table->queryCalls);

        // Fresh Request gets its own policy instance (Octane isolation).
        $req2 = Request::create('/orders');
        $req2->setUserResolver(static fn (): GenericUser => $denyUser);
        $this->assertFalse(PolicyResolver::authorizeTable($table, $config, $req2));
        $this->assertSame(2, Spec02UnitTrackingPolicy::$constructions);

        // withContext() clone gets its own isolated WeakMap entry in resolveModelClass().
        $clone = $table->withContext(TableContext::empty()->withRouteParams(['team' => 'acme']));
        $clone->queryCalls = 0;
        $req3 = Request::create('/orders');
        $req3->setUserResolver(static fn (): GenericUser => $allowUser);
        $this->assertTrue(PolicyResolver::authorizeTable($clone, $config, $req3));
        $this->assertSame(1, $clone->queryCalls);
    }
}

final class Spec02UnitTrackingPolicy
{
    public static int $constructions = 0;

    public function __construct()
    {
        self::$constructions++;
    }

    public function before(?GenericUser $user, string $ability): ?bool
    {
        return ($user->allow ?? false) === false ? false : null;
    }

    public function viewAny(?GenericUser $user = null): bool
    {
        return ($user->allow ?? false) === true;
    }

    public function update(?GenericUser $user, Order $order): bool
    {
        return ($user->allow ?? false) === true;
    }
}

final class UnitOrderPolicy
{
    public static int $callCount = 0;

    public function viewAny(mixed $user = null): bool
    {
        self::$callCount++;

        return true;
    }

    public function view(mixed $user, Order $order): bool
    {
        return $order->status !== 'locked';
    }

    public function create(mixed $user = null): bool
    {
        return true;
    }

    public function update(mixed $user, Order $order): bool
    {
        return true;
    }

    public function delete(mixed $user, Order $order): bool
    {
        return false;
    }
}

final class DataSourceRowPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return $user !== null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function update(?GenericUser $user, array $row): bool
    {
        return $user !== null && ($row['locked'] ?? false) === false;
    }
}

final class BeforeDenyingExportImportPolicy
{
    public function before(?GenericUser $user, string $ability): ?bool
    {
        if (($user->deny_all ?? false) === true) {
            return false;
        }

        return null;
    }

    public function viewAny(?GenericUser $user = null): bool
    {
        return true;
    }

    public function create(?GenericUser $user = null): bool
    {
        return ($user->can_create ?? false) === true;
    }
}

final class SchemaBeforePolicy
{
    public function before(?GenericUser $user, string $ability): ?bool
    {
        return match ($user?->mode ?? 'defer') {
            'deny' => false,
            'allow' => true,
            default => null,
        };
    }

    public function viewAny(?GenericUser $user = null): bool
    {
        return true;
    }

    public function update(?GenericUser $user, Order $order): bool
    {
        return true;
    }

    public function delete(?GenericUser $user, Order $order): bool
    {
        return false;
    }
}
