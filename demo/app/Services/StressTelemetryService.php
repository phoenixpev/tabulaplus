<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Stringable;
use Tabula\AbstractTable;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\TableConfig;
use Throwable;
use WeakMap;

/**
 * Captures per-connection SQL queries, read-only EXPLAIN plans, timing waterfalls, and latency percentiles.
 */
final class StressTelemetryService
{
    public const string PLAN_COVERING_INDEX = 'COVERING_INDEX';

    public const string PLAN_INDEX_SEEK = 'INDEX_SEEK';

    public const string PLAN_TEMP_BTREE = 'TEMP_BTREE';

    public const string PLAN_FULL_SCAN = 'FULL_SCAN';

    /** @var array<string, int> */
    private const array PLAN_SEVERITY = [
        self::PLAN_COVERING_INDEX => 0,
        self::PLAN_INDEX_SEEK => 1,
        self::PLAN_TEMP_BTREE => 2,
        self::PLAN_FULL_SCAN => 3,
    ];

    /** @var list<string> */
    private const array SCALE_RELATIONAL_TABLES = [
        'stress_shipment_legs',
        'stress_shipment_tag',
        'stress_customs_declarations',
        'stress_audit_notes',
        'stress_organizations',
    ];

    private const int MAX_BINDING_STRING_LENGTH = 120;

    private const int MAX_BINDINGS_COUNT = 50;

    private const string SQLITE_FTS_INDEX_SCAN_PATTERN = '/\bVIRTUAL TABLE INDEX\s+\d+:M/i';

    /** @var WeakMap<object, bool>|null */
    private static ?WeakMap $registeredDispatchers = null;

    /**
     * @var list<array{
     *     connection: string,
     *     queries: list<array{sql: string, bindings: list<mixed>, time_ms: float}>,
     * }>
     */
    private static array $activeStack = [];

    public function __construct(
        private readonly TableQueryEngine $engine,
        private readonly TablePayloadSerializer $serializer,
    ) {}

    /**
     * Profile an arbitrary callable while capturing SQL and EXPLAIN plans on the target connection.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return array{
     *     result: T,
     *     telemetry: array{
     *         wall_ms: float,
     *         sql_total_ms: float,
     *         query_count: int,
     *         memory_peak_mb: float,
     *         worst_plan: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN',
     *         primary_plan: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN',
     *         waterfall: array{
     *             validate_ms: float,
     *             query_ms: float,
     *             count_ms: float,
     *             hydrate_ms: float,
     *             serialize_ms: float,
     *             total_ms: float,
     *         },
     *         queries: list<array{
     *             sql: string,
     *             bindings: list<string|int|float|bool|null>,
     *             time_ms: float,
     *             plan_badge: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN',
     *             plan_lines: list<string>,
     *             plan_scope: 'primary'|'relational'|'catalog',
     *             uses_index: bool,
     *         }>,
     *     },
     * }
     */
    public function profileCallable(callable $fn, string $connection = 'stress'): array
    {
        $conn = DB::connection($connection);
        $this->registerListener($conn);

        $frameIndex = $this->pushCaptureFrame($connection);
        $startedAt = hrtime(true);

        try {
            $result = $fn();
        } finally {
            $wallMs = (hrtime(true) - $startedAt) / 1_000_000;
            $capturedQueries = $this->popCaptureFrame($frameIndex);
        }

        $analyzed = $this->analyzeQueries($conn, $capturedQueries);
        $sqlTotalMs = $this->sumQueryTimes($analyzed['queries']);
        $roundedWallMs = round($wallMs, 3);
        $boundedQueryMs = min($roundedWallMs, $sqlTotalMs);
        $hydrateMs = round(max(0.0, $roundedWallMs - $boundedQueryMs), 3);

        return [
            'result' => $result,
            'telemetry' => [
                'wall_ms' => $roundedWallMs,
                'sql_total_ms' => $sqlTotalMs,
                'query_count' => count($analyzed['queries']),
                'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
                'worst_plan' => $analyzed['worst_plan'],
                'primary_plan' => $analyzed['primary_plan'],
                'waterfall' => [
                    'validate_ms' => 0.0,
                    'query_ms' => round($boundedQueryMs, 3),
                    'count_ms' => 0.0,
                    'hydrate_ms' => $hydrateMs,
                    'serialize_ms' => 0.0,
                    'total_ms' => $roundedWallMs,
                ],
                'queries' => $analyzed['queries'],
            ],
        ];
    }

    /**
     * Profile a full Tabula execute + serialize cycle for the given table and query state.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     payload: array<string, mixed>,
     *     telemetry: array{
     *         wall_ms: float,
     *         sql_total_ms: float,
     *         query_count: int,
     *         memory_peak_mb: float,
     *         worst_plan: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN',
     *         primary_plan: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN',
     *         waterfall: array{
     *             validate_ms: float,
     *             query_ms: float,
     *             count_ms: float,
     *             hydrate_ms: float,
     *             serialize_ms: float,
     *             total_ms: float,
     *         },
     *         queries: list<array{
     *             sql: string,
     *             bindings: list<string|int|float|bool|null>,
     *             time_ms: float,
     *             plan_badge: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN',
     *             plan_lines: list<string>,
     *             plan_scope: 'primary'|'relational'|'catalog',
     *             uses_index: bool,
     *         }>,
     *     },
     * }
     */
    public function profileTable(
        AbstractTable $table,
        TableQueryState $state,
        ?Request $request = null,
        ?TableConfig $config = null,
        bool $includeSchema = false,
        float $validateMs = 0.0,
    ): array {
        $resolvedRequest = $request ?? Request::create('/', 'GET');
        $resolvedConfig = $config ?? $table->resolveConfig();

        $probeQuery = $table->query();
        TableQueryEngine::applyReadConnectionToBuilder($probeQuery, $resolvedConfig, $resolvedRequest, $table);
        $connectionName = $probeQuery->getConnection()->getName() ?? 'stress';

        $conn = DB::connection($connectionName);
        $this->registerListener($conn);

        $frameIndex = $this->pushCaptureFrame($connectionName);
        $startedAt = hrtime(true);
        $executeMs = 0.0;
        $serializeMs = 0.0;
        $countMs = 0.0;

        try {
            $execStarted = hrtime(true);
            $execution = $this->engine->execute($table, $resolvedConfig, $state, $resolvedRequest, ['endpoint' => 'get']);
            $executeMs = (hrtime(true) - $execStarted) / 1_000_000;

            $serStarted = hrtime(true);
            $payload = $this->serializer->serialize(
                $table,
                $resolvedConfig,
                $state,
                $execution,
                $resolvedRequest,
                includeSchema: $includeSchema,
            );
            $serializeMs = (hrtime(true) - $serStarted) / 1_000_000;

            $debug = is_array($execution->debug) ? $execution->debug : ($payload['debug'] ?? null);

            if (is_array($debug) && is_array($debug['aggregate_timings'] ?? null)) {
                $rawCountMs = $debug['aggregate_timings']['count_ms'] ?? 0.0;
                $countMs = is_numeric($rawCountMs) ? max(0.0, (float) $rawCountMs) : 0.0;
            }
        } finally {
            $wallMs = (hrtime(true) - $startedAt) / 1_000_000;
            $capturedQueries = $this->popCaptureFrame($frameIndex);
        }

        $analyzed = $this->analyzeQueries($conn, $capturedQueries);
        $sqlTotalMs = $this->sumQueryTimes($analyzed['queries']);
        $waterfall = $this->buildWaterfall(
            validateMs: max(0.0, $validateMs),
            executeMs: $executeMs,
            serializeMs: $serializeMs,
            countMs: $countMs,
            sqlTotalMs: $sqlTotalMs,
            wallMs: $wallMs,
            queries: $analyzed['queries'],
        );

        return [
            'payload' => $payload,
            'telemetry' => [
                'wall_ms' => round($wallMs + max(0.0, $validateMs), 3),
                'sql_total_ms' => $sqlTotalMs,
                'query_count' => count($analyzed['queries']),
                'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
                'worst_plan' => $analyzed['worst_plan'],
                'primary_plan' => $analyzed['primary_plan'],
                'waterfall' => $waterfall,
                'queries' => $analyzed['queries'],
            ],
        ];
    }

    /**
     * Compute min/max and linearly interpolated percentiles (p50, p90, p95, p99) rounded to 3 decimals.
     *
     * @param  array<int|string, int|float>  $samples
     * @return array{p50: float, p90: float, p95: float, p99: float, min: float, max: float}
     */
    public function percentiles(array $samples): array
    {
        if ($samples === []) {
            return [
                'p50' => 0.0,
                'p90' => 0.0,
                'p95' => 0.0,
                'p99' => 0.0,
                'min' => 0.0,
                'max' => 0.0,
            ];
        }

        $values = array_values(array_map('floatval', $samples));
        sort($values, SORT_NUMERIC);

        return [
            'p50' => $this->interpolateQuantile($values, 0.50),
            'p90' => $this->interpolateQuantile($values, 0.90),
            'p95' => $this->interpolateQuantile($values, 0.95),
            'p99' => $this->interpolateQuantile($values, 0.99),
            'min' => round($values[0], 3),
            'max' => round($values[count($values) - 1], 3),
        ];
    }

    /**
     * Classify an array of SQLite EXPLAIN QUERY PLAN detail strings into a canonical plan badge.
     *
     * @param  list<string>  $planLines
     * @return array{plan_badge: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN', uses_index: bool}
     */
    public function classifySqlitePlan(array $planLines): array
    {
        $coroutineNames = [];

        foreach ($planLines as $line) {
            if (preg_match('/^\s*(?:CO-ROUTINE|MATERIALIZE)\s+([^\s(]+)/i', $line, $match) === 1) {
                $coroutineNames[strtolower(trim($match[1], "\"'`"))] = true;
            }
        }

        $hasTempBtree = false;
        $hasSearch = false;
        $hasCoveringIndex = false;
        $hasNonCoveringSearch = false;
        $hasBaseScan = false;
        $hasNonConstantLine = false;

        foreach ($planLines as $line) {
            $trimmed = trim($line);

            if ($trimmed === '') {
                continue;
            }

            if (stripos($trimmed, 'USE TEMP B-TREE') !== false) {
                $hasTempBtree = true;
                $hasNonConstantLine = true;

                continue;
            }

            if (preg_match('/\bSEARCH\b/i', $trimmed) === 1) {
                $hasSearch = true;
                $hasNonConstantLine = true;

                if (stripos($trimmed, 'COVERING INDEX') !== false) {
                    $hasCoveringIndex = true;
                } else {
                    $hasNonCoveringSearch = true;
                }

                continue;
            }

            if (preg_match('/^\s*SCAN\s+(.+)$/i', $trimmed, $scanMatch) === 1) {
                $rest = trim($scanMatch[1]);

                if (stripos($rest, 'CONSTANT ROW') === 0) {
                    continue;
                }

                $hasNonConstantLine = true;

                if (preg_match(self::SQLITE_FTS_INDEX_SCAN_PATTERN, $rest) === 1) {
                    $hasSearch = true;
                    $hasNonCoveringSearch = true;

                    continue;
                }

                if (preg_match('/^([^\s(]+)/', $rest, $targetMatch) === 1) {
                    $target = strtolower(trim($targetMatch[1], "\"'`"));

                    if ($target === 'stress_shipments') {
                        $hasBaseScan = true;

                        continue;
                    }

                    if ((isset($coroutineNames[$target]) || $target === 'subquery') && $this->linesContainSearch($planLines)) {
                        continue;
                    }
                }

                $hasBaseScan = true;
            }
        }

        $usesIndex = $hasSearch && ! $hasBaseScan;

        if ($hasBaseScan) {
            return ['plan_badge' => self::PLAN_FULL_SCAN, 'uses_index' => $usesIndex];
        }

        if ($hasTempBtree) {
            return ['plan_badge' => self::PLAN_TEMP_BTREE, 'uses_index' => $usesIndex];
        }

        if ($hasSearch && $hasCoveringIndex && ! $hasNonCoveringSearch) {
            return ['plan_badge' => self::PLAN_COVERING_INDEX, 'uses_index' => true];
        }

        if ($hasSearch) {
            return ['plan_badge' => self::PLAN_INDEX_SEEK, 'uses_index' => true];
        }

        if (! $hasNonConstantLine && $planLines !== []) {
            return ['plan_badge' => self::PLAN_COVERING_INDEX, 'uses_index' => true];
        }

        return ['plan_badge' => self::PLAN_FULL_SCAN, 'uses_index' => false];
    }

    /**
     * Register a single WeakMap-guarded QueryExecuted listener on the connection dispatcher.
     */
    private function registerListener(ConnectionInterface $conn): void
    {
        $dispatcher = $conn instanceof Connection ? $conn->getEventDispatcher() : null;

        if ($dispatcher === null) {
            $container = Container::getInstance();

            if ($container->bound('events')) {
                $dispatcher = $container->make('events');
            }
        }

        if (! is_object($dispatcher) || ! method_exists($dispatcher, 'listen')) {
            return;
        }

        self::$registeredDispatchers ??= new WeakMap;

        if (isset(self::$registeredDispatchers[$dispatcher])) {
            return;
        }

        self::$registeredDispatchers[$dispatcher] = true;

        $dispatcher->listen(QueryExecuted::class, static function (QueryExecuted $event): void {
            foreach (self::$activeStack as $idx => $frame) {
                if ($event->connectionName === $frame['connection']) {
                    self::$activeStack[$idx]['queries'][] = [
                        'sql' => $event->sql,
                        'bindings' => array_values($event->bindings),
                        'time_ms' => (float) $event->time,
                    ];
                }
            }
        });
    }

    private function pushCaptureFrame(string $connection): int
    {
        self::$activeStack[] = [
            'connection' => $connection,
            'queries' => [],
        ];

        return array_key_last(self::$activeStack);
    }

    /**
     * @return list<array{sql: string, bindings: list<mixed>, time_ms: float}>
     */
    private function popCaptureFrame(int $frameIndex): array
    {
        $frame = self::$activeStack[$frameIndex] ?? ['queries' => []];
        unset(self::$activeStack[$frameIndex]);

        return $frame['queries'];
    }

    /**
     * @param  list<array{sql: string, bindings: list<mixed>, time_ms: float}>  $capturedQueries
     * @return array{
     *     worst_plan: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN',
     *     primary_plan: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN',
     *     queries: list<array{
     *         sql: string,
     *         bindings: list<string|int|float|bool|null>,
     *         time_ms: float,
     *         plan_badge: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN',
     *         plan_lines: list<string>,
     *         plan_scope: 'primary'|'relational'|'catalog',
     *         uses_index: bool,
     *     }>,
     * }
     */
    private function analyzeQueries(ConnectionInterface $conn, array $capturedQueries): array
    {
        $analyzed = [];
        $scalePlans = [];
        $primaryPlans = [];
        $allPlans = [];

        foreach ($capturedQueries as $entry) {
            $sql = $entry['sql'];
            $rawBindings = $entry['bindings'];
            $timeMs = round($entry['time_ms'], 3);
            $explained = $this->explainQuery($conn, $sql, $rawBindings);

            $analyzed[] = [
                'sql' => $sql,
                'bindings' => $this->truncateBindings($rawBindings),
                'time_ms' => $timeMs,
                'plan_badge' => $explained['plan_badge'],
                'plan_lines' => $explained['plan_lines'],
                'plan_scope' => $explained['plan_scope'],
                'uses_index' => $explained['uses_index'],
            ];

            $allPlans[] = $explained['plan_badge'];

            if ($explained['plan_scope'] === 'primary') {
                $primaryPlans[] = $explained['plan_badge'];
                $scalePlans[] = $explained['plan_badge'];
            } elseif ($explained['plan_scope'] === 'relational') {
                $scalePlans[] = $explained['plan_badge'];
            }
        }

        $worstPlan = $this->pickWorstPlan($scalePlans !== [] ? $scalePlans : $allPlans);
        $primaryPlan = $this->pickWorstPlan(
            $primaryPlans !== [] ? $primaryPlans : ($scalePlans !== [] ? $scalePlans : $allPlans),
        );

        return [
            'worst_plan' => $worstPlan,
            'primary_plan' => $primaryPlan,
            'queries' => $analyzed,
        ];
    }

    /**
     * @param  list<mixed>  $rawBindings
     * @return array{
     *     plan_badge: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN',
     *     plan_lines: list<string>,
     *     plan_scope: 'primary'|'relational'|'catalog',
     *     uses_index: bool,
     * }
     */
    private function explainQuery(ConnectionInterface $conn, string $sql, array $rawBindings): array
    {
        $driver = $conn instanceof Connection ? $conn->getDriverName() : 'sqlite';
        $allowBackslashEscape = in_array($driver, ['mysql', 'mariadb'], true);

        $strippedForTables = $this->stripLiteralsAndComments(
            sql: $sql,
            stripIdentifiers: false,
            allowBackslashEscape: $allowBackslashEscape,
            driver: $driver,
        );
        $scope = $this->detectPlanScope($strippedForTables);

        if ($this->isSystemCatalogQuery($strippedForTables)) {
            return [
                'plan_badge' => self::PLAN_INDEX_SEEK,
                'plan_lines' => ['[schema/catalog introspection skipped]'],
                'plan_scope' => 'catalog',
                'uses_index' => true,
            ];
        }

        $cleanSql = $this->extractSafeReadOnlySelect(
            sql: $sql,
            allowBackslashEscape: $allowBackslashEscape,
            driver: $driver,
        );

        if ($cleanSql === null) {
            return [
                'plan_badge' => self::PLAN_INDEX_SEEK,
                'plan_lines' => ['[non-SELECT or unsafe statement skipped]'],
                'plan_scope' => $scope,
                'uses_index' => false,
            ];
        }

        try {
            if ($driver === 'pgsql') {
                return [...$this->explainPostgres($conn, $cleanSql, $rawBindings), 'plan_scope' => $scope];
            }

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                return [...$this->explainMysql($conn, $cleanSql, $rawBindings), 'plan_scope' => $scope];
            }

            /** @var list<object{detail?: string}> $rows */
            $rows = $conn->select("EXPLAIN QUERY PLAN {$cleanSql}", $rawBindings);
            $planLines = array_values(array_map(
                static fn (object $row): string => (string) ($row->detail ?? ''),
                $rows,
            ));

            $classified = $this->classifySqlitePlan($planLines);

            return [
                'plan_badge' => $classified['plan_badge'],
                'plan_lines' => $planLines,
                'plan_scope' => $scope,
                'uses_index' => $classified['uses_index'],
            ];
        } catch (Throwable $e) {
            return [
                'plan_badge' => self::PLAN_FULL_SCAN,
                'plan_lines' => ['[EXPLAIN unavailable: '.$e->getMessage().']'],
                'plan_scope' => $scope,
                'uses_index' => false,
            ];
        }
    }

    /**
     * @param  list<mixed>  $rawBindings
     * @return array{plan_badge: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN', plan_lines: list<string>, uses_index: bool}
     */
    private function explainPostgres(ConnectionInterface $conn, string $cleanSql, array $rawBindings): array
    {
        /** @var list<object> $rows */
        $rows = $conn->select("EXPLAIN (FORMAT JSON) {$cleanSql}", $rawBindings);
        $rawJson = null;

        if ($rows !== []) {
            $first = (array) $rows[0];
            $rawJson = $first['QUERY PLAN'] ?? reset($first);
        }

        if (! is_string($rawJson)) {
            return [
                'plan_badge' => self::PLAN_INDEX_SEEK,
                'plan_lines' => ['[PostgreSQL plan unavailable]'],
                'uses_index' => true,
            ];
        }

        /** @var mixed $decoded */
        $decoded = json_decode($rawJson, true);
        $planLines = [];
        $flags = [
            'seq_scan' => false,
            'sort' => false,
            'index_only' => false,
            'index_scan' => false,
        ];

        if (is_array($decoded) && isset($decoded[0]['Plan']) && is_array($decoded[0]['Plan'])) {
            $this->walkPostgresPlanNode($decoded[0]['Plan'], $planLines, $flags);
        }

        if ($flags['seq_scan']) {
            return [
                'plan_badge' => self::PLAN_FULL_SCAN,
                'plan_lines' => $planLines,
                'uses_index' => $flags['index_scan'] || $flags['index_only'],
            ];
        }

        if ($flags['sort']) {
            return [
                'plan_badge' => self::PLAN_TEMP_BTREE,
                'plan_lines' => $planLines,
                'uses_index' => $flags['index_scan'] || $flags['index_only'],
            ];
        }

        if ($flags['index_only'] && ! $flags['index_scan']) {
            return [
                'plan_badge' => self::PLAN_COVERING_INDEX,
                'plan_lines' => $planLines,
                'uses_index' => true,
            ];
        }

        if ($flags['index_scan'] || $flags['index_only']) {
            return [
                'plan_badge' => self::PLAN_INDEX_SEEK,
                'plan_lines' => $planLines,
                'uses_index' => true,
            ];
        }

        return [
            'plan_badge' => self::PLAN_INDEX_SEEK,
            'plan_lines' => $planLines,
            'uses_index' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<string>  $planLines
     * @param  array{seq_scan: bool, sort: bool, index_only: bool, index_scan: bool}  $flags
     */
    private function walkPostgresPlanNode(array $node, array &$planLines, array &$flags): void
    {
        $nodeType = (string) ($node['Node Type'] ?? 'Unknown');
        $relation = isset($node['Relation Name']) ? ' on '.(string) $node['Relation Name'] : '';
        $index = isset($node['Index Name']) ? ' using '.(string) $node['Index Name'] : '';
        $planLines[] = $nodeType.$relation.$index;

        if ($nodeType === 'Seq Scan') {
            $flags['seq_scan'] = true;
        } elseif ($nodeType === 'Sort') {
            $flags['sort'] = true;
        } elseif ($nodeType === 'Index Only Scan') {
            $flags['index_only'] = true;
        } elseif (in_array($nodeType, ['Index Scan', 'Bitmap Index Scan', 'Bitmap Heap Scan'], true)) {
            $flags['index_scan'] = true;
        }

        if (isset($node['Plans']) && is_array($node['Plans'])) {
            foreach ($node['Plans'] as $child) {
                if (is_array($child)) {
                    $this->walkPostgresPlanNode($child, $planLines, $flags);
                }
            }
        }
    }

    /**
     * @param  list<mixed>  $rawBindings
     * @return array{plan_badge: 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN', plan_lines: list<string>, uses_index: bool}
     */
    private function explainMysql(ConnectionInterface $conn, string $cleanSql, array $rawBindings): array
    {
        /** @var list<object> $rows */
        $rows = $conn->select("EXPLAIN {$cleanSql}", $rawBindings);
        $planLines = [];
        $hasFullScan = false;
        $hasTempSort = false;
        $hasIndexOnly = false;
        $hasIndexSeek = false;

        foreach ($rows as $row) {
            $data = (array) $row;
            $table = (string) ($data['table'] ?? '');
            $type = strtoupper((string) ($data['type'] ?? ''));
            $key = (string) ($data['key'] ?? '');
            $extra = (string) ($data['Extra'] ?? ($data['extra'] ?? ''));

            $planLines[] = sprintf('table=%s type=%s key=%s extra=%s', $table, $type, $key !== '' ? $key : 'NULL', $extra);

            if ($type === 'ALL' || ($type === 'INDEX' && stripos($extra, 'Using index') === false)) {
                $hasFullScan = true;
            } elseif (in_array($type, ['REF', 'EQ_REF', 'RANGE', 'CONST', 'SYSTEM', 'INDEX_MERGE', 'REF_OR_NULL'], true) || $key !== '') {
                $hasIndexSeek = true;
            }

            if (stripos($extra, 'Using filesort') !== false || stripos($extra, 'Using temporary') !== false) {
                $hasTempSort = true;
            } elseif (stripos($extra, 'Using index') !== false && $type !== 'ALL') {
                $hasIndexOnly = true;
            }
        }

        $usesIndex = ($hasIndexSeek || $hasIndexOnly) && ! $hasFullScan;

        if ($hasFullScan) {
            return ['plan_badge' => self::PLAN_FULL_SCAN, 'plan_lines' => $planLines, 'uses_index' => $usesIndex];
        }

        if ($hasTempSort) {
            return ['plan_badge' => self::PLAN_TEMP_BTREE, 'plan_lines' => $planLines, 'uses_index' => $usesIndex];
        }

        if ($hasIndexOnly && ! $hasIndexSeek) {
            return ['plan_badge' => self::PLAN_COVERING_INDEX, 'plan_lines' => $planLines, 'uses_index' => true];
        }

        return ['plan_badge' => self::PLAN_INDEX_SEEK, 'plan_lines' => $planLines, 'uses_index' => true];
    }

    /**
     * @param  list<string>  $planLines
     */
    private function linesContainSearch(array $planLines): bool
    {
        foreach ($planLines as $line) {
            if (preg_match('/\bSEARCH\b/i', $line) === 1 || preg_match(self::SQLITE_FTS_INDEX_SCAN_PATTERN, $line) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isSystemCatalogQuery(string $strippedSql): bool
    {
        return preg_match('/\b(pragma_table_[A-Za-z0-9_]*|sqlite_master|sqlite_schema|sqlite_temp_master|sqlite_stat\d*|pg_catalog|pg_class|information_schema)\b/i', $strippedSql) === 1;
    }

    /**
     * @return 'primary'|'relational'|'catalog'
     */
    private function detectPlanScope(string $strippedSql): string
    {
        if (preg_match('/\bstress_shipments\b/i', $strippedSql) === 1) {
            return 'primary';
        }

        foreach (self::SCALE_RELATIONAL_TABLES as $table) {
            if (preg_match('/\b'.preg_quote($table, '/').'\b/i', $strippedSql) === 1) {
                return 'relational';
            }
        }

        return 'catalog';
    }

    private function extractSafeReadOnlySelect(
        string $sql,
        bool $allowBackslashEscape = false,
        string $driver = 'sqlite',
    ): ?string {
        $trimmed = trim($sql);

        if ($trimmed === '') {
            return null;
        }

        $trimmed = rtrim($trimmed, "; \t\n\r\0\x0B");
        $parsed = $this->parseAndStripLiteralsAndComments(
            sql: $trimmed,
            stripIdentifiers: true,
            allowBackslashEscape: $allowBackslashEscape,
            driver: $driver,
        );

        if ($parsed['unclosed']) {
            return null;
        }

        $stripped = trim($parsed['sql']);

        if ($stripped === '' || str_contains($stripped, ';')) {
            return null;
        }

        if (preg_match('/^(SELECT|WITH)\b/i', $stripped) !== 1) {
            return null;
        }

        $forbiddenPattern = '/\b(INSERT|UPDATE|DELETE|REPLACE|UPSERT|CREATE|DROP|ALTER|TRUNCATE|ATTACH|DETACH|PRAGMA|VACUUM|REINDEX|ANALYZE|GRANT|REVOKE|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|MERGE|CALL|EXEC|EXECUTE)\b/i';

        if (preg_match($forbiddenPattern, $stripped) === 1) {
            return null;
        }

        return $trimmed;
    }

    private function stripLiteralsAndComments(
        string $sql,
        bool $stripIdentifiers,
        bool $allowBackslashEscape = false,
        string $driver = 'sqlite',
    ): string {
        return $this->parseAndStripLiteralsAndComments(
            sql: $sql,
            stripIdentifiers: $stripIdentifiers,
            allowBackslashEscape: $allowBackslashEscape,
            driver: $driver,
        )['sql'];
    }

    /**
     * @return array{sql: string, unclosed: bool}
     */
    private function parseAndStripLiteralsAndComments(
        string $sql,
        bool $stripIdentifiers,
        bool $allowBackslashEscape = false,
        string $driver = 'sqlite',
    ): array {
        $len = strlen($sql);
        $out = '';
        $i = 0;
        $unclosed = false;
        $isMysqlFamily = in_array($driver, ['mysql', 'mariadb'], true);

        while ($i < $len) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            if ($ch === '-' && $next === '-') {
                $i += 2;
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                $out .= ' ';

                continue;
            }

            if ($isMysqlFamily && $ch === '#') {
                $i++;
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                $out .= ' ';

                continue;
            }

            if ($ch === '/' && $next === '*') {
                $i += 2;
                $closed = false;

                while ($i + 1 < $len) {
                    if ($sql[$i] === '*' && $sql[$i + 1] === '/') {
                        $i += 2;
                        $closed = true;

                        break;
                    }
                    $i++;
                }

                if (! $closed) {
                    $i = $len;
                    $unclosed = true;
                }

                $out .= ' ';

                continue;
            }

            // PostgreSQL C-style escape string E'...' / e'...' (when not part of an identifier).
            if ($driver === 'pgsql' && ($ch === 'E' || $ch === 'e') && $next === "'") {
                $prev = $i > 0 ? $sql[$i - 1] : '';
                $isIdentifierPrefix = $prev !== '' && (ctype_alnum($prev) || $prev === '_' || $prev === '$');

                if (! $isIdentifierPrefix) {
                    $i++;
                    [$i, $closed] = $this->consumeSingleQuotedLiteral($sql, $i, $len, allowBackslashEscape: true);

                    if (! $closed) {
                        $unclosed = true;
                    }

                    $out .= "''";

                    continue;
                }
            }

            // PostgreSQL dollar-quoted string $tag$...$tag$.
            if ($driver === 'pgsql' && $ch === '$' && preg_match('/\G\$(?:[A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $dqMatch, 0, $i) === 1) {
                $tag = $dqMatch[0];
                $tagLen = strlen($tag);
                $endPos = strpos($sql, $tag, $i + $tagLen);

                if ($endPos === false) {
                    $i = $len;
                    $unclosed = true;
                } else {
                    $i = $endPos + $tagLen;
                }

                $out .= "''";

                continue;
            }

            if ($ch === "'") {
                [$i, $closed] = $this->consumeSingleQuotedLiteral($sql, $i, $len, allowBackslashEscape: $allowBackslashEscape);

                if (! $closed) {
                    $unclosed = true;
                }

                $out .= "''";

                continue;
            }

            if ($ch === '"' || $ch === '`') {
                $quote = $ch;
                $i++;
                $ident = '';
                $closed = false;
                $escapeIdentBackslash = $allowBackslashEscape && $quote === '"';

                while ($i < $len) {
                    if ($escapeIdentBackslash && $sql[$i] === '\\') {
                        if ($i + 1 >= $len) {
                            $i = $len;

                            break;
                        }
                        $ident .= $sql[$i].$sql[$i + 1];
                        $i += 2;

                        continue;
                    }

                    if ($sql[$i] === $quote) {
                        if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                            $ident .= $quote;
                            $i += 2;

                            continue;
                        }
                        $i++;
                        $closed = true;

                        break;
                    }
                    $ident .= $sql[$i];
                    $i++;
                }

                if (! $closed) {
                    $unclosed = true;
                }

                $out .= $stripIdentifiers ? '""' : " {$ident} ";

                continue;
            }

            $out .= $ch;
            $i++;
        }

        return ['sql' => $out, 'unclosed' => $unclosed];
    }

    /**
     * @return array{0: int, 1: bool}
     */
    private function consumeSingleQuotedLiteral(
        string $sql,
        int $startIndex,
        int $len,
        bool $allowBackslashEscape,
    ): array {
        $i = $startIndex + 1;
        $closed = false;

        while ($i < $len) {
            if ($allowBackslashEscape && $sql[$i] === '\\') {
                if ($i + 1 >= $len) {
                    $i = $len;

                    break;
                }
                $i += 2;

                continue;
            }

            if ($sql[$i] === "'") {
                if ($i + 1 < $len && $sql[$i + 1] === "'") {
                    $i += 2;

                    continue;
                }
                $i++;
                $closed = true;

                break;
            }

            $i++;
        }

        return [$i, $closed];
    }

    /**
     * @param  list<mixed>  $bindings
     * @return list<string|int|float|bool|null>
     */
    private function truncateBindings(array $bindings): array
    {
        $truncated = [];
        $total = count($bindings);
        $slice = $total > self::MAX_BINDINGS_COUNT
            ? array_slice($bindings, 0, self::MAX_BINDINGS_COUNT)
            : $bindings;

        foreach ($slice as $value) {
            if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
                $truncated[] = $value;

                continue;
            }

            if ($value instanceof DateTimeInterface) {
                $truncated[] = $value->format('Y-m-d H:i:s');

                continue;
            }

            if (is_string($value) || $value instanceof Stringable) {
                $str = (string) $value;
                if (! mb_check_encoding($str, 'UTF-8')) {
                    $str = '[binary '.strlen($str).' bytes]';
                } elseif (mb_strlen($str) > self::MAX_BINDING_STRING_LENGTH) {
                    $str = mb_substr($str, 0, self::MAX_BINDING_STRING_LENGTH - 3).'...';
                }
                $truncated[] = $str;

                continue;
            }

            $encoded = json_encode($value);
            $str = is_string($encoded) ? $encoded : '['.get_debug_type($value).']';
            $truncated[] = mb_strlen($str) > self::MAX_BINDING_STRING_LENGTH
                ? mb_substr($str, 0, self::MAX_BINDING_STRING_LENGTH - 3).'...'
                : $str;
        }

        if ($total > self::MAX_BINDINGS_COUNT) {
            $truncated[] = sprintf('... (+%d more)', $total - self::MAX_BINDINGS_COUNT);
        }

        return $truncated;
    }

    /**
     * @param  list<'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN'>  $plans
     * @return 'COVERING_INDEX'|'INDEX_SEEK'|'TEMP_BTREE'|'FULL_SCAN'
     */
    private function pickWorstPlan(array $plans): string
    {
        if ($plans === []) {
            return self::PLAN_INDEX_SEEK;
        }

        $worst = self::PLAN_COVERING_INDEX;
        $worstScore = -1;

        foreach ($plans as $plan) {
            $score = self::PLAN_SEVERITY[$plan] ?? 1;

            if ($score > $worstScore) {
                $worst = $plan;
                $worstScore = $score;
            }
        }

        return $worst;
    }

    /**
     * @param  list<array{sql: string, time_ms: float}>  $queries
     */
    private function sumQueryTimes(array $queries): float
    {
        $total = 0.0;

        foreach ($queries as $query) {
            $total += $query['time_ms'];
        }

        return round($total, 3);
    }

    /**
     * @param  list<array{sql: string, time_ms: float}>  $queries
     * @return array{
     *     validate_ms: float,
     *     query_ms: float,
     *     count_ms: float,
     *     hydrate_ms: float,
     *     serialize_ms: float,
     *     total_ms: float,
     * }
     */
    private function buildWaterfall(
        float $validateMs,
        float $executeMs,
        float $serializeMs,
        float $countMs,
        float $sqlTotalMs,
        float $wallMs,
        array $queries,
    ): array {
        $boundedCountMs = min($executeMs, $countMs);

        $countSqlMs = 0.0;

        foreach ($queries as $query) {
            if (preg_match('/\b(count\(\*\)|tabula_count_cap|pg_class|information_schema\.TABLES)\b/i', $query['sql']) === 1) {
                $countSqlMs += $query['time_ms'];
            }
        }

        $nonCountSqlMs = $boundedCountMs > 0.0
            ? max(0.0, $sqlTotalMs - ($countSqlMs > 0.0 ? $countSqlMs : $boundedCountMs))
            : $sqlTotalMs;

        $queryMs = min($nonCountSqlMs, max(0.0, $executeMs - $boundedCountMs));
        $hydrateMs = max(0.0, $executeMs - $boundedCountMs - $queryMs);

        return [
            'validate_ms' => round($validateMs, 3),
            'query_ms' => round($queryMs, 3),
            'count_ms' => round($boundedCountMs, 3),
            'hydrate_ms' => round($hydrateMs, 3),
            'serialize_ms' => round($serializeMs, 3),
            'total_ms' => round($wallMs + $validateMs, 3),
        ];
    }

    /**
     * @param  list<float>  $sortedValues
     */
    private function interpolateQuantile(array $sortedValues, float $quantile): float
    {
        $count = count($sortedValues);

        if ($count === 1) {
            return round($sortedValues[0], 3);
        }

        $pos = $quantile * ($count - 1);
        $lower = (int) floor($pos);
        $upper = (int) ceil($pos);
        $fraction = $pos - $lower;
        $interpolated = $sortedValues[$lower] + (($sortedValues[$upper] - $sortedValues[$lower]) * $fraction);

        return round($interpolated, 3);
    }
}
