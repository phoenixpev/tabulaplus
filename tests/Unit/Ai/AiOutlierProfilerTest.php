<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiOutlierProfiler;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiColumnDistribution;
use Tabula\Ai\DTO\AiColumnProfileSpec;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Query\SqlOutlierProfileCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\TableGuardrails;
use Tabula\Summaries\Count;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiOutlierProfilerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_ai_config_outlier_investigation_defaults_clamps_and_cache_ttl_precedence(): void
    {
        $default = AiConfig::make();
        $this->assertFalse($default->allowsOutlierInvestigation());
        $this->assertFalse($default->isCapabilityEnabled('outlier_investigation'));
        $this->assertSame(12, $default->getOutlierMaxProfiledColumns());
        $this->assertSame(3, $default->getOutlierMaxCards());
        $this->assertSame(10000, $default->getOutlierRowScanCap());
        $this->assertSame(2.5, $default->getOutlierSigmaThreshold());
        $this->assertSame(3000, $default->getOutlierMaxExecutionMs());
        $this->assertSame(120, $default->getOutlierCacheTtlSeconds());

        // Clamping checks
        $clamped = AiConfig::make()
            ->outlierInvestigation(true)
            ->outlierMaxProfiledColumns(999)
            ->outlierMaxCards(99)
            ->outlierRowScanCap(20)
            ->outlierSigmaThreshold(10.0)
            ->outlierMaxExecutionMs(50);

        $this->assertTrue($clamped->allowsOutlierInvestigation());
        $this->assertTrue($clamped->isCapabilityEnabled('outlier_investigation'));
        $this->assertSame(20, $clamped->getOutlierMaxProfiledColumns());
        $this->assertSame(5, $clamped->getOutlierMaxCards());
        $this->assertSame(100, $clamped->getOutlierRowScanCap());
        $this->assertSame(5.0, $clamped->getOutlierSigmaThreshold());
        $this->assertSame(250, $clamped->getOutlierMaxExecutionMs());

        $upperClamped = AiConfig::make()
            ->outlierMaxProfiledColumns(0)
            ->outlierMaxCards(0)
            ->outlierRowScanCap(999999)
            ->outlierSigmaThreshold(0.5)
            ->outlierMaxExecutionMs(99999);

        $this->assertSame(1, $upperClamped->getOutlierMaxProfiledColumns());
        $this->assertSame(1, $upperClamped->getOutlierMaxCards());
        $this->assertSame(50000, $upperClamped->getOutlierRowScanCap());
        $this->assertSame(1.5, $upperClamped->getOutlierSigmaThreshold());
        $this->assertSame(15000, $upperClamped->getOutlierMaxExecutionMs());
        $this->assertNull(AiConfig::make()->outlierMaxExecutionMs(null)->getOutlierMaxExecutionMs());

        // Cache TTL precedence: explicit outlier TTL -> explicit general TTL -> config default
        $generalTtl = AiConfig::make()->cacheTtlSeconds(450);
        $this->assertSame(450, $generalTtl->getOutlierCacheTtlSeconds());
        $explicitOutlierTtl = AiConfig::make()->cacheTtlSeconds(450)->outlierCacheTtlSeconds(60);
        $this->assertSame(60, $explicitOutlierTtl->getOutlierCacheTtlSeconds());
    }

    public function test_four_layer_sensitive_column_stripping_zero_pii_strings_enum_other_and_fingerprint(): void
    {
        $now = CarbonImmutable::now('UTC');

        for ($i = 1; $i <= 12; $i++) {
            Order::create([
                'order_number' => $i === 1 ? 'SECRET_ORDER_JOHN_DOE' : ($i === 2 ? '   ' : "ORD-{$i}"),
                'status' => $i <= 8 ? 'paid' : ($i <= 10 ? 'refunded' : 'weird_legacy_state'),
                'amount_cents' => $i === 12 ? 950000 : ($i * 1000),
                'currency' => 'USD',
                'is_priority' => $i % 2 === 0,
                'ordered_at' => $now->subDays(15 - $i),
                'shipped_at' => $i <= 6 ? $now->subDays(5) : null,
                'due_at' => $i === 11 ? $now->addDays(30) : $now->subDays(2),
                'notes' => $i === 1 ? 'VIP_RAW_PII_NOTE_DO_NOT_LEAK' : ($i === 2 ? '' : "note {$i}"),
                'internal_secret' => "tok_sensitive_{$i}",
            ]);
        }

        $table = new ProfilerSensitiveTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $aiConfig);

        $request = Request::create('/orders');
        $validator = new TableRequestValidator;
        $state = $validator->validateQueryStateArray($table, $config, ['tab' => 'paid_or_all'], $request);
        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $profiler = new AiOutlierProfiler(new TableQueryEngine, $sanitizer);

        $profile = $profiler->profile($table, $config, $aiConfig, $state, $schema, $request);

        $this->assertSame(12, $profile->totalRows);
        $this->assertSame(12, $profile->profiledRows);
        $this->assertSame('sql', $profile->profileSource);
        $this->assertFalse($profile->truncated);

        $byKey = [];
        foreach ($profile->columns as $col) {
            $byKey[$col->key] = $col;
        }

        // Sensitive / hidden / excluded / relation columns are completely absent
        $this->assertArrayNotHasKey('internal_secret', $byKey);
        $this->assertArrayNotHasKey('hidden_notes', $byKey);
        $this->assertArrayNotHasKey('excluded_col', $byKey);

        // String column never exposes min, max, or enumCounts even with allowRowSample(true)
        $this->assertArrayHasKey('notes', $byKey);
        $this->assertSame('string', $byKey['notes']->kind);
        $this->assertNull($byKey['notes']->min);
        $this->assertNull($byKey['notes']->max);
        $this->assertSame([], $byKey['notes']->enumCounts);
        $this->assertSame(1, $byKey['notes']->emptyStringCount);

        $this->assertArrayHasKey('order_number', $byKey);
        $this->assertNull($byKey['order_number']->min);
        $this->assertNull($byKey['order_number']->max);
        $this->assertSame(1, $byKey['order_number']->emptyStringCount);

        $serialized = json_encode($profile->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('VIP_RAW_PII_NOTE_DO_NOT_LEAK', $serialized);
        $this->assertStringNotContainsString('SECRET_ORDER_JOHN_DOE', $serialized);
        $this->assertStringNotContainsString('tok_sensitive_', $serialized);
        $this->assertStringNotContainsString('weird_legacy_state', $serialized);

        // Money column & filter multiplier metadata
        $amountDist = $byKey['amount_cents'];
        $this->assertSame('money', $amountDist->kind);
        $this->assertSame(1000, $amountDist->min);
        $this->assertSame(950000, $amountDist->max);
        $this->assertGreaterThanOrEqual(1, $amountDist->highOutlierCount);
        $this->assertSame([
            'filter_key' => 'amount',
            'filter_type' => 'number_range',
            'filter_multiplier' => 100,
            'in_cents' => true,
            'currency' => 'USD',
            'supports_null_filter' => true,
        ], $amountDist->filterMeta);

        // Date future_count
        $dueDist = $byKey['due_at'];
        $this->assertSame('date', $dueDist->kind);
        $this->assertSame(1, $dueDist->futureCount);

        // Enum aggregates non-allowlisted values under __other__
        $statusDist = $byKey['status'];
        $this->assertSame('enum', $statusDist->kind);
        $this->assertSame(8, $statusDist->enumCounts['paid'] ?? null);
        $this->assertSame(2, $statusDist->enumCounts['refunded'] ?? null);
        $this->assertSame(2, $statusDist->enumCounts['__other__'] ?? null);

        // Cross-column null anomalies detect missing shipped_at for refunded/paid rows
        $this->assertNotEmpty($profile->crossColumnNullAnomalies);
        $firstAnomaly = $profile->crossColumnNullAnomalies[0];
        $this->assertSame('status', $firstAnomaly['enum_column']);
        $this->assertSame('shipped_at', $firstAnomaly['target_column']);
        $this->assertGreaterThan(0, $firstAnomaly['missing_count']);

        // Deterministic fingerprint changes when row distribution changes
        $fp1 = $profile->fingerprint();
        $this->assertSame($fp1, $profile->fingerprint());
        Order::where('amount_cents', 950000)->update(['amount_cents' => 999000]);
        $profile2 = $profiler->profile($table, $config, $aiConfig, $state, $schema, $request);
        $this->assertNotSame($fp1, $profile2->fingerprint());
    }

    public function test_statistical_parity_across_eloquent_query_builder_and_collection_sources(): void
    {
        $now = CarbonImmutable::now('UTC');

        $dataset = [
            ['order_number' => 'P-01', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD', 'is_priority' => true, 'ordered_at' => $now->subDays(20), 'shipped_at' => $now->subDays(18), 'notes' => 'ok'],
            ['order_number' => 'P-02', 'status' => 'paid', 'amount_cents' => 1200, 'currency' => 'USD', 'is_priority' => false, 'ordered_at' => $now->subDays(19), 'shipped_at' => $now->subDays(17), 'notes' => ''],
            ['order_number' => 'P-03', 'status' => 'paid', 'amount_cents' => 1500, 'currency' => 'USD', 'is_priority' => false, 'ordered_at' => $now->subDays(18), 'shipped_at' => null, 'notes' => null],
            ['order_number' => 'P-04', 'status' => 'paid', 'amount_cents' => 1800, 'currency' => 'USD', 'is_priority' => true, 'ordered_at' => $now->subDays(17), 'shipped_at' => $now->subDays(16), 'notes' => 'alpha'],
            ['order_number' => 'P-05', 'status' => 'paid', 'amount_cents' => 2000, 'currency' => 'USD', 'is_priority' => false, 'ordered_at' => $now->subDays(16), 'shipped_at' => null, 'notes' => 'beta'],
            ['order_number' => 'P-06', 'status' => 'refunded', 'amount_cents' => 2200, 'currency' => 'USD', 'is_priority' => false, 'ordered_at' => $now->subDays(15), 'shipped_at' => null, 'notes' => ''],
            ['order_number' => 'P-07', 'status' => 'refunded', 'amount_cents' => 2500, 'currency' => 'USD', 'is_priority' => true, 'ordered_at' => $now->subDays(14), 'shipped_at' => $now->subDays(10), 'notes' => 'gamma'],
            ['order_number' => 'P-08', 'status' => 'paid', 'amount_cents' => 2800, 'currency' => 'USD', 'is_priority' => false, 'ordered_at' => $now->subDays(13), 'shipped_at' => $now->subDays(11), 'notes' => 'delta'],
            ['order_number' => 'P-09', 'status' => 'paid', 'amount_cents' => 3000, 'currency' => 'USD', 'is_priority' => false, 'ordered_at' => $now->subDays(12), 'shipped_at' => $now->subDays(9), 'notes' => null],
            ['order_number' => 'P-10', 'status' => 'paid', 'amount_cents' => 3200, 'currency' => 'USD', 'is_priority' => false, 'ordered_at' => $now->subDays(11), 'shipped_at' => $now->subDays(8), 'notes' => 'eps'],
            ['order_number' => 'P-11', 'status' => 'pending', 'amount_cents' => 0, 'currency' => 'USD', 'is_priority' => false, 'ordered_at' => $now->subDays(10), 'shipped_at' => $now->addDays(15), 'notes' => 'zero'],
            ['order_number' => 'P-12', 'status' => 'paid', 'amount_cents' => 25000, 'currency' => 'USD', 'is_priority' => true, 'ordered_at' => $now->subDays(9), 'shipped_at' => $now->addDays(5), 'notes' => 'spike'],
            // Filtered-out EUR row & tabbed-out row to ensure active filters/tabs match across all 3 DataSources
            ['order_number' => 'P-13', 'status' => 'paid', 'amount_cents' => 999999, 'currency' => 'EUR', 'is_priority' => false, 'ordered_at' => $now->subDays(1), 'shipped_at' => null, 'notes' => 'eur'],
        ];

        foreach ($dataset as $row) {
            Order::create($row);
        }

        $eloquentTable = new ParityEloquentTable;
        $qbTable = new ParityQueryBuilderTable;
        $colTable = new ParityCollectionTable($dataset);

        $request = Request::create('/orders');
        $validator = new TableRequestValidator;
        $sanitizer = new AiSchemaSanitizer;
        $profiler = new AiOutlierProfiler(new TableQueryEngine, $sanitizer);

        $profiles = [];

        foreach (['eloquent' => $eloquentTable, 'qb' => $qbTable, 'collection' => $colTable] as $key => $table) {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();
            $this->assertInstanceOf(AiConfig::class, $aiConfig);

            $state = $validator->validateQueryStateArray($table, $config, [
                'filters' => ['currency' => 'USD'],
                'tab' => 'active_currency',
            ], $request);
            $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
            $profiles[$key] = $profiler->profile($table, $config, $aiConfig, $state, $schema, $request);
        }

        $base = $profiles['eloquent'];
        $this->assertSame(12, $base->totalRows);

        foreach (['qb', 'collection'] as $otherKey) {
            $other = $profiles[$otherKey];
            $this->assertSame($base->totalRows, $other->totalRows, "{$otherKey} totalRows mismatch");
            $this->assertSame($base->profiledRows, $other->profiledRows, "{$otherKey} profiledRows mismatch");
            $this->assertCount(count($base->columns), $other->columns, "{$otherKey} column count mismatch");

            $otherByKey = [];
            foreach ($other->columns as $col) {
                $otherByKey[$col->key] = $col;
            }

            foreach ($base->columns as $baseCol) {
                $otherCol = $otherByKey[$baseCol->key];
                $this->assertSame($baseCol->kind, $otherCol->kind);
                $this->assertSame($baseCol->nonNullCount, $otherCol->nonNullCount);
                $this->assertSame($baseCol->nullCount, $otherCol->nullCount);
                $this->assertEqualsWithDelta($baseCol->nullRate, $otherCol->nullRate, 1e-4);
                $this->assertSame($baseCol->zeroCount, $otherCol->zeroCount);
                $this->assertSame($baseCol->negativeCount, $otherCol->negativeCount);
                $this->assertSame($baseCol->emptyStringCount, $otherCol->emptyStringCount);
                $this->assertSame($baseCol->futureCount, $otherCol->futureCount);
                $this->assertSame($baseCol->highOutlierCount, $otherCol->highOutlierCount);
                $this->assertSame($baseCol->lowOutlierCount, $otherCol->lowOutlierCount);
                $this->assertSame($baseCol->enumCounts, $otherCol->enumCounts);

                foreach (['avg', 'stddev', 'p05', 'p25', 'p50', 'p75', 'p95', 'upperFence', 'lowerFence'] as $metric) {
                    if ($baseCol->{$metric} === null) {
                        $this->assertNull($otherCol->{$metric}, "{$otherKey}.{$baseCol->key}.{$metric} should be null");
                    } else {
                        $this->assertEqualsWithDelta(
                            (float) $baseCol->{$metric},
                            (float) $otherCol->{$metric},
                            1e-4,
                            "{$otherKey}.{$baseCol->key}.{$metric} parity mismatch",
                        );
                    }
                }
            }

            $this->assertSame($base->crossColumnNullAnomalies, $other->crossColumnNullAnomalies, "{$otherKey} crossColumnNullAnomalies mismatch");
        }
    }

    public function test_stddev_fallback_above_row_scan_cap_empty_dataset_and_aggregates_only_fallback(): void
    {
        for ($i = 1; $i <= 105; $i++) {
            Order::create([
                'order_number' => "CAP-{$i}",
                'status' => 'paid',
                'amount_cents' => $i === 105 ? 500000 : 1000,
                'currency' => 'USD',
            ]);
        }

        $cappedTable = new ParityEloquentTable(rowScanCap: 100);
        $config = $cappedTable->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $aiConfig);

        $request = Request::create('/orders');
        $validator = new TableRequestValidator;
        $state = $validator->validateQueryStateArray($cappedTable, $config, [], $request);
        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($cappedTable, $config, $aiConfig, $request);
        $profiler = new AiOutlierProfiler(new TableQueryEngine, $sanitizer);

        $profile = $profiler->profile($cappedTable, $config, $aiConfig, $state, $schema, $request);
        $this->assertTrue($profile->truncated);
        $this->assertSame(105, $profile->totalRows);

        $amountDist = array_values(array_filter(
            $profile->columns,
            static fn (AiColumnDistribution $c): bool => $c->key === 'amount_cents',
        ))[0];

        $this->assertSame('stddev_fallback', $amountDist->quantileMethod);
        $this->assertNull($amountDist->p50);
        $this->assertNotNull($amountDist->upperFence);
        $this->assertSame(1, $amountDist->highOutlierCount);

        // Empty scoped dataset short-circuits Passes 2 & 3
        $emptyState = $validator->validateQueryStateArray($cappedTable, $config, ['filters' => ['status' => 'refunded']], $request);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $emptyProfile = $profiler->profile($cappedTable, $config, $aiConfig, $emptyState, $schema, $request);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(0, $emptyProfile->totalRows);
        $this->assertFalse($emptyProfile->truncated);
        $this->assertCount(1, $queries);

        // Custom DataSource without SupportsOutlierProfiling falls back cleanly to aggregates_only
        $fallbackTable = new AggregatesOnlyCustomSourceTable;
        $fConfig = $fallbackTable->resolveConfig();
        $fAiConfig = $fConfig->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $fAiConfig);
        $fState = $validator->validateQueryStateArray($fallbackTable, $fConfig, [], $request);
        $fSchema = $sanitizer->buildSchema($fallbackTable, $fConfig, $fAiConfig, $request);
        $fProfile = $profiler->profile($fallbackTable, $fConfig, $fAiConfig, $fState, $fSchema, $request);

        $this->assertSame('aggregates_only', $fProfile->profileSource);
        $this->assertSame(3, $fProfile->totalRows);
        $this->assertNotNull($fProfile->aggregates);
        $this->assertSame([], $fProfile->columns);

        // Effective max execution timeout uses min(tableGuardrailMs, aiOutlierMaxExecutionMs)
        $gConfig = (new TableConfig)->guardrails(static fn (TableGuardrails $g) => $g->maxExecutionMs(1800));
        $gAiConfig = AiConfig::make()->outlierMaxExecutionMs(900);
        $this->assertSame(900, $profiler->resolveEffectiveMaxExecutionMs($gConfig, $gAiConfig));
        $this->assertSame(1800, $profiler->resolveEffectiveMaxExecutionMs($gConfig, AiConfig::make()->outlierMaxExecutionMs(5000)));
    }

    public function test_profiler_skips_virtual_value_closures_action_buttons_and_tag_lists_on_sql_while_preserving_json_path_and_select_raw(): void
    {
        Order::create([
            'order_number' => 'VIRT-1',
            'status' => 'paid',
            'amount_cents' => 2500,
            'currency' => 'USD',
            'metadata' => ['tier' => 'enterprise', 'score' => 95],
        ]);
        Order::create([
            'order_number' => 'VIRT-2',
            'status' => 'paid',
            'amount_cents' => 5000,
            'currency' => 'USD',
            'metadata' => ['tier' => 'pro', 'score' => 50],
        ]);

        $request = Request::create('/orders');
        $validator = new TableRequestValidator;
        $sanitizer = new AiSchemaSanitizer;
        $profiler = new AiOutlierProfiler(new TableQueryEngine, $sanitizer);

        foreach ([new VirtualColumnsEloquentTable, new VirtualColumnsQueryBuilderTable] as $table) {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();
            $this->assertInstanceOf(AiConfig::class, $aiConfig);

            $state = $validator->validateQueryStateArray($table, $config, [], $request);
            $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
            $profile = $profiler->profile($table, $config, $aiConfig, $state, $schema, $request);

            $keys = array_map(static fn (AiColumnDistribution $c): string => $c->key, $profile->columns);
            $this->assertSame(2, $profile->totalRows);
            $this->assertNotContains('virtual_flag', $keys);
            $this->assertNotContains('fulfillment_pct', $keys);
            $this->assertNotContains('actions', $keys);
            $this->assertNotContains('tags', $keys);
            $this->assertContains('order_number', $keys);
            $this->assertContains('tier', $keys);
            $this->assertContains('double_cents', $keys);

            $byKey = [];
            foreach ($profile->columns as $col) {
                $byKey[$col->key] = $col;
            }
            $this->assertSame(5000, $byKey['double_cents']->min);
            $this->assertSame(10000, $byKey['double_cents']->max);
            $this->assertSame(2, $byKey['tier']->nonNullCount);
        }
    }

    public function test_subquery_wrapped_distinct_joins_aliased_attributes_json_path_and_groupby_having(): void
    {
        $o1 = Order::create([
            'order_number' => 'SUBW-1',
            'status' => 'paid',
            'amount_cents' => 1000,
            'currency' => 'USD',
            'metadata' => ['score' => 10, 'tier' => 'core'],
        ]);
        $o2 = Order::create([
            'order_number' => 'SUBW-2',
            'status' => 'paid',
            'amount_cents' => 3000,
            'currency' => 'USD',
            'metadata' => ['score' => 20, 'tier' => 'pro'],
        ]);
        $o3 = Order::create([
            'order_number' => 'SUBW-3',
            'status' => 'refunded',
            'amount_cents' => 5000,
            'currency' => 'USD',
            'metadata' => ['score' => 90, 'tier' => 'enterprise'],
        ]);

        // Multiple items on o1 & o2 so an un-deduplicated join would yield 5 rows instead of 3
        OrderItem::create(['order_id' => $o1->id, 'sku' => 'A1', 'qty' => 1]);
        OrderItem::create(['order_id' => $o1->id, 'sku' => 'A2', 'qty' => 2]);
        OrderItem::create(['order_id' => $o2->id, 'sku' => 'B1', 'qty' => 1]);
        OrderItem::create(['order_id' => $o2->id, 'sku' => 'B2', 'qty' => 3]);
        OrderItem::create(['order_id' => $o3->id, 'sku' => 'C1', 'qty' => 1]);

        $request = Request::create('/orders');
        $validator = new TableRequestValidator;
        $sanitizer = new AiSchemaSanitizer;
        $profiler = new AiOutlierProfiler(new TableQueryEngine, $sanitizer);

        // 1. DISTINCT + join sharing id/created_at + key !== attribute + jsonPath + ComputedColumn::selectRaw
        $joinedDistinctTable = new DistinctJoinedOrdersTable;
        $jdConfig = $joinedDistinctTable->resolveConfig();
        $jdAi = $jdConfig->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $jdAi);
        $jdState = $validator->validateQueryStateArray($joinedDistinctTable, $jdConfig, [], $request);
        $jdSchema = $sanitizer->buildSchema($joinedDistinctTable, $jdConfig, $jdAi, $request);
        $jdProfile = $profiler->profile($joinedDistinctTable, $jdConfig, $jdAi, $jdState, $jdSchema, $request);

        $this->assertSame(3, $jdProfile->totalRows);
        $jdByKey = [];
        foreach ($jdProfile->columns as $col) {
            $jdByKey[$col->key] = $col;
        }
        $this->assertArrayHasKey('order_total', $jdByKey);
        $this->assertSame(1000, $jdByKey['order_total']->min);
        $this->assertSame(5000, $jdByKey['order_total']->max);
        $this->assertArrayHasKey('json_score', $jdByKey);
        $this->assertEquals(90, $jdByKey['json_score']->max);
        $this->assertArrayNotHasKey('double_amt', $jdByKey); // skipped safely when joined DISTINCT

        // 2. DISTINCT without joins preserves ComputedColumn::selectRaw safely
        $simpleDistinctTable = new DistinctSimpleOrdersTable;
        $sdConfig = $simpleDistinctTable->resolveConfig();
        $sdAi = $sdConfig->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $sdAi);
        $sdState = $validator->validateQueryStateArray($simpleDistinctTable, $sdConfig, [], $request);
        $sdSchema = $sanitizer->buildSchema($simpleDistinctTable, $sdConfig, $sdAi, $request);
        $sdProfile = $profiler->profile($simpleDistinctTable, $sdConfig, $sdAi, $sdState, $sdSchema, $request);

        $this->assertSame(3, $sdProfile->totalRows);
        $sdByKey = [];
        foreach ($sdProfile->columns as $col) {
            $sdByKey[$col->key] = $col;
        }
        $this->assertArrayHasKey('double_amt', $sdByKey);
        $this->assertSame(10000, $sdByKey['double_amt']->max);

        // 3. GROUP BY + HAVING with projected selectRaw aliases and unprojected table columns
        $groupedTable = new GroupedHavingOrdersTable;
        $gConfig = $groupedTable->resolveConfig();
        $gAi = $gConfig->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $gAi);
        $gState = $validator->validateQueryStateArray($groupedTable, $gConfig, [], $request);
        $gSchema = $sanitizer->buildSchema($groupedTable, $gConfig, $gAi, $request);
        $gProfile = $profiler->profile($groupedTable, $gConfig, $gAi, $gState, $gSchema, $request);

        $this->assertSame(2, $gProfile->totalRows);
        $gByKey = [];
        foreach ($gProfile->columns as $col) {
            $gByKey[$col->key] = $col;
        }
        $this->assertArrayHasKey('status', $gByKey);
        $this->assertArrayHasKey('total_cents', $gByKey);
        $this->assertArrayHasKey('order_count', $gByKey);
        $this->assertArrayNotHasKey('notes', $gByKey); // unprojected column omitted safely
        $this->assertSame(4000, $gByKey['total_cents']->min);
        $this->assertSame(5000, $gByKey['total_cents']->max);
        $this->assertSame(2, $gByKey['order_count']->max);
    }

    public function test_pgsql_pass1_casts_string_columns_to_text_before_trim_and_compiles_wrapped_json_path(): void
    {
        $capturedSql = [];

        $pgsqlConn = new class($capturedSql) extends Connection
        {
            /** @var array<int, string> */
            private array $log;

            /**
             * @param  array<int, string>  $log
             */
            public function __construct(array &$log)
            {
                parent::__construct(static fn () => null);
                $this->log = &$log;
                $this->setQueryGrammar(new PostgresGrammar($this));
                $this->setPostProcessor(new PostgresProcessor);
            }

            public function getDriverName(): string
            {
                return 'pgsql';
            }

            /**
             * @param  array<int|string, mixed>  $bindings
             * @param  array<int|string, mixed>  $fetchUsing
             * @return array<int, object>
             */
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $this->log[] = $query;

                return [(object) ['tabula_prof_total' => 0]];
            }
        };

        $table = new DistinctJoinedOrdersTable;
        $config = $table->resolveConfig();
        $request = Request::create('/orders');
        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: (new TableRequestValidator)->validateQueryStateArray($table, $config, [], $request),
            request: $request,
            visibleColumns: [],
            visibleFilters: [],
            endpoint: 'ai_investigate',
        );

        $pgQuery = $pgsqlConn->query()
            ->from('orders')
            ->join('order_items', 'orders.id', '=', 'order_items.order_id')
            ->distinct();

        $specs = [
            new AiColumnProfileSpec(key: 'id', label: 'ID', attribute: 'id', jsonPath: null, kind: 'string'),
            new AiColumnProfileSpec(key: 'tier', label: 'Tier', attribute: 'metadata->tier', jsonPath: 'metadata->tier', kind: 'string'),
        ];

        SqlOutlierProfileCompiler::compileAndExecute(
            query: $pgQuery,
            context: $context,
            columnSpecs: $specs,
            crossNullPairs: [],
            rowScanCap: 1000,
            sigmaThreshold: 2.5,
        );

        $this->assertNotEmpty($capturedSql);
        $sql = $capturedSql[0];
        $this->assertStringContainsString('TRIM(CAST("tabula_prof_src"."id" AS TEXT)) = \'\'', $sql);
        $this->assertStringContainsString('TRIM(CAST(("tabula_prof_src"."metadata"->>\'tier\') AS TEXT)) = \'\'', $sql);
        $this->assertStringContainsString('select distinct "orders".* from "orders"', strtolower($sql));
    }
}

enum ProfilerStatus: string
{
    case Paid = 'paid';
    case Refunded = 'refunded';
}

final class ProfilerSensitiveTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->outlierInvestigation(true)
                ->allowRowSample(true, maxRows: 5)
                ->excludeColumns(['excluded_col'])
                ->excludeFilters(['excluded_filter']),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currency('USD')->inCents(true),
            EnumColumn::make('status')->enum(ProfilerStatus::class),
            DateColumn::make('due_at'),
            DateColumn::make('shipped_at'),
            BooleanColumn::make('is_priority'),
            TextColumn::make('notes'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
            TextColumn::make('hidden_notes')->attribute('notes')->visible(false),
            TextColumn::make('excluded_col')->attribute('currency'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(ProfilerStatus::class),
            NumberRangeFilter::make('amount')->column('amount_cents')->multiplier(100),
            QueryBuilderFilter::make('rules')->fields([
                RuleField::number('amount_cents')->multiplier(100),
                RuleField::date('due_at'),
                RuleField::date('shipped_at'),
            ]),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('paid_or_all', 'All'),
        ];
    }
}

class ParityEloquentTable extends AbstractTable
{
    public function __construct(
        private readonly int $rowScanCap = 10000,
    ) {}

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->outlierInvestigation(true)
                ->outlierRowScanCap($this->rowScanCap),
        );
    }

    public function columns(): array
    {
        return [
            MoneyColumn::make('amount_cents')->currency('USD')->inCents(true),
            EnumColumn::make('status')->enum(ProfilerStatus::class),
            DateColumn::make('shipped_at'),
            BooleanColumn::make('is_priority'),
            TextColumn::make('notes'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
            SelectFilter::make('status')->options(ProfilerStatus::class),
            NumberRangeFilter::make('amount')->column('amount_cents')->multiplier(100),
            BooleanFilter::make('is_priority'),
            DateRangeFilter::make('shipped_at'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('active_currency', 'Active')->query(
                static fn (Builder $q): Builder => $q->where('order_number', 'like', 'P-%'),
            ),
        ];
    }
}

final class ParityQueryBuilderTable extends AbstractTable
{
    public function dataSource(): DataSource
    {
        return QueryBuilderDataSource::make(DB::table('orders')->whereNull('deleted_at'));
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return (new ParityEloquentTable)->columns();
    }

    public function filters(): array
    {
        return (new ParityEloquentTable)->filters();
    }

    public function tabs(): array
    {
        return [
            TableTab::make('active_currency', 'Active')->query(
                static fn (\Illuminate\Database\Query\Builder $q): \Illuminate\Database\Query\Builder => $q->where('order_number', 'like', 'P-%'),
            ),
        ];
    }
}

final class ParityCollectionTable extends AbstractTable
{
    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function __construct(
        private readonly array $rows,
    ) {}

    public function dataSource(): DataSource
    {
        return CollectionDataSource::make($this->rows, keyColumn: 'order_number');
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return (new ParityEloquentTable)->columns();
    }

    public function filters(): array
    {
        return (new ParityEloquentTable)->filters();
    }

    public function tabs(): array
    {
        return [
            TableTab::make('active_currency', 'Active')->query(
                static fn (mixed $row): bool => str_starts_with((string) ($row['order_number'] ?? ''), 'P-'),
            ),
        ];
    }
}

final class AggregatesOnlyCustomSourceTable extends AbstractTable
{
    public function dataSource(): DataSource
    {
        return new class implements DataSource
        {
            public function capabilities(): DataSourceCapabilities
            {
                return new DataSourceCapabilities(summaries: true);
            }

            public function execute(object $context): DataSourceResult
            {
                $rows = collect([
                    ['id' => 1, 'amount_cents' => 100],
                    ['id' => 2, 'amount_cents' => 200],
                    ['id' => 3, 'amount_cents' => 9000],
                ]);

                return new DataSourceResult(
                    rows: $rows,
                    mode: PaginationMode::None,
                    currentPage: 1,
                    perPage: 10,
                    total: 3,
                    totalIsEstimate: false,
                    totalCapped: false,
                    lastPage: 1,
                    from: 1,
                    to: 3,
                    nextCursor: null,
                    prevCursor: null,
                    hasMore: false,
                    hasPrevious: false,
                );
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
                return ['amount_cents' => ['sum' => 9300, 'count' => 3]];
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
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return [
            NumberColumn::make('amount_cents')->summarize([
                Sum::make(),
                Count::make(),
            ]),
        ];
    }
}

final class VirtualColumnsEloquentTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            BooleanColumn::make('virtual_flag')->value(static fn (Order $o): bool => $o->amount_cents > 100),
            NumberColumn::make('fulfillment_pct')->value(static fn (): int => 50),
            TextColumn::make('actions')->component(ActionButtonCell::make()->label('Approve')),
            Column::make('tags')->component(TagListCell::make()),
            TextColumn::make('tier')->jsonPath('metadata->tier')->value(static fn (Order $o): string => (string) ($o->metadata['tier'] ?? '')),
            ComputedColumn::make('double_cents')->selectRaw('amount_cents * 2 as double_cents')->component(NumberCell::make()),
        ];
    }
}

final class VirtualColumnsQueryBuilderTable extends AbstractTable
{
    public function dataSource(): DataSource
    {
        return QueryBuilderDataSource::make(DB::table('orders')->whereNull('deleted_at'));
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            BooleanColumn::make('virtual_flag')->value(static fn (object $o): bool => ((int) ($o->amount_cents ?? 0)) > 100),
            NumberColumn::make('fulfillment_pct')->value(static fn (): int => 50),
            TextColumn::make('actions')->component(ActionButtonCell::make()->label('Approve')),
            Column::make('tags')->component(TagListCell::make()),
            TextColumn::make('tier')->jsonPath('metadata->tier')->value(static function (object $o): string {
                $decoded = is_string($o->metadata ?? null) ? json_decode($o->metadata, true) : [];

                return is_array($decoded) ? (string) ($decoded['tier'] ?? '') : '';
            }),
            ComputedColumn::make('double_cents')->selectRaw('amount_cents * 2 as double_cents')->component(NumberCell::make()),
        ];
    }
}

final class DistinctJoinedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()
            ->join('order_items', 'orders.id', '=', 'order_items.order_id')
            ->distinct();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('order_total')->attribute('amount_cents')->currency('USD')->inCents(true),
            NumberColumn::make('json_score')->jsonPath('metadata->score'),
            ComputedColumn::make('double_amt')->selectRaw('orders.amount_cents * 2 as double_amt')->component(NumberCell::make()),
        ];
    }
}

final class DistinctSimpleOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->distinct();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            ComputedColumn::make('double_amt')->selectRaw('amount_cents * 2 as double_amt')->component(NumberCell::make()),
        ];
    }
}

final class GroupedHavingOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()
            ->select(['status'])
            ->selectRaw('SUM(amount_cents) as total_cents, COUNT(*) as order_count')
            ->groupBy('status')
            ->havingRaw('COUNT(*) >= 1');
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return [
            EnumColumn::make('status')->enum(ProfilerStatus::class),
            MoneyColumn::make('total_cents')->currency('USD')->inCents(true),
            ComputedColumn::make('order_count')->selectRaw('COUNT(*) as order_count')->component(NumberCell::make()),
            TextColumn::make('notes'),
        ];
    }
}
