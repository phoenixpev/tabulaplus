<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\DataSourceResult;
use Tabula\Enums\Aggregate;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Query\TableExecutionResult;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiSchemaSanitizerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_strips_masked_cells_excluded_fields_unauthorized_items_and_protects_async_filters(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['order_number'])->structured()->maxLength(120);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable()->searchable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable()->unit('cents'),
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make())->sortable(),
                    TextColumn::make('margin_notes', 'Margin Notes')->sortable(),
                    TextColumn::make('admin_only')->visible(fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin')->sortable(),
                    BooleanColumn::make('is_priority'),
                    DateColumn::make('ordered_at'),
                ];
            }

            public function filters(): array
            {
                $manyOptions = [];
                for ($i = 1; $i <= 12; $i++) {
                    $manyOptions["opt_{$i}"] = "Option {$i}";
                }

                return [
                    SelectFilter::make('status')->options($manyOptions),
                    SelectFilter::make('customer_id')
                        ->dependsOn('status', static fn (Builder $q): Builder => $q)
                        ->asyncOptions(static function (): Builder {
                            throw new \RuntimeException('Async SelectFilter query must NEVER execute during schema sanitization.');
                        })
                        ->multiple(),
                    BooleanFilter::make('is_priority'),
                    SelectFilter::make('secret_filter')->column('internal_secret')->options(['a' => 'A']),
                    SelectFilter::make('secret_json_filter')->jsonPath('metadata.secret_code')->options(['x' => 'X']),
                    SelectFilter::make('excluded_filter')->options(['y' => 'Y']),
                    SelectFilter::make('admin_filter')->options(['z' => 'Z'])->visible(fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
                    NumberRangeFilter::make('amount_cents')->min(0)->max(100000),
                    DateRangeFilter::make('ordered_at'),
                    QueryBuilderFilter::make('advanced')->fields([
                        RuleField::text('order_number'),
                        RuleField::text('internal_secret'),
                    ]),
                    QueryBuilderFilter::make('secret_only_qb')->fields([
                        RuleField::text('secret_code')->column('internal_secret'),
                    ]),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All Orders'),
                    TableTab::make('secret_tab', 'Secret')->matchesValue('internal_secret', 'top'),
                    TableTab::make('admin_tab', 'Admin')->authorize(fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('status', 'Status'),
                    RowGroup::make('internal_secret', 'Secret Group'),
                ];
            }

            public function charts(): array
            {
                return [
                    ChartSeries::make('by_status')->groupBy('status'),
                    ChartSeries::make('by_secret')->groupBy('internal_secret')->aggregate(Aggregate::Sum, 'amount_cents'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->maxEnumOptions(5)
            ->excludeColumns(['margin_notes'])
            ->excludeFilters(['excluded_filter'])
            ->systemContext('Amounts are stored in cents.');

        $viewerRequest = Request::create('/orders');
        $viewerRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'viewer']));

        $adminRequest = Request::create('/orders');
        $adminRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2, 'role' => 'admin']));

        DB::enableQueryLog();
        DB::flushQueryLog();

        $sanitizer = new AiSchemaSanitizer;
        $viewerSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $viewerRequest);
        $adminSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $adminRequest);

        // Async SelectFilter must trigger zero SQL queries.
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        $viewerColKeys = array_column($viewerSchema->columns, 'key');
        $this->assertContains('order_number', $viewerColKeys);
        $this->assertNotContains('internal_secret', $viewerColKeys);
        $this->assertNotContains('margin_notes', $viewerColKeys);
        $this->assertNotContains('admin_only', $viewerColKeys);
        $this->assertNotContains('internal_secret', $viewerSchema->sortableColumns);
        $this->assertNotContains('margin_notes', $viewerSchema->sortableColumns);

        $adminColKeys = array_column($adminSchema->columns, 'key');
        $this->assertContains('admin_only', $adminColKeys);
        $this->assertNotSame($viewerSchema->schemaHash, $adminSchema->schemaHash);

        $viewerFiltersByKey = [];
        foreach ($viewerSchema->filters as $f) {
            $viewerFiltersByKey[$f['key']] = $f;
        }

        $this->assertArrayHasKey('status', $viewerFiltersByKey);
        $this->assertCount(5, $viewerFiltersByKey['status']['options']);
        $this->assertSame([
            'key' => 'customer_id',
            'label' => 'Customer Id',
            'type' => 'async_select',
            'multiple' => true,
            'depends_on' => 'status',
        ], $viewerFiltersByKey['customer_id']);

        $this->assertArrayNotHasKey('secret_filter', $viewerFiltersByKey);
        $this->assertArrayNotHasKey('excluded_filter', $viewerFiltersByKey);
        $this->assertArrayNotHasKey('admin_filter', $viewerFiltersByKey);
        $this->assertArrayNotHasKey('secret_only_qb', $viewerFiltersByKey);
        $this->assertCount(1, $viewerFiltersByKey['advanced']['fields']);
        $this->assertSame('order_number', $viewerFiltersByKey['advanced']['fields'][0]['key']);

        $viewerTabKeys = array_column($viewerSchema->tabs, 'key');
        $this->assertSame(['all'], $viewerTabKeys);

        $viewerGroupKeys = array_column($viewerSchema->groupByOptions, 'key');
        $this->assertSame(['status'], $viewerGroupKeys);

        // Draft 2020-12 JSON schema output check.
        $jsonSchema = $viewerSchema->toOutputJsonSchema();
        $this->assertSame('https://json-schema.org/draft/2020-12/schema', $jsonSchema['$schema']);
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], $jsonSchema['required']);
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], array_keys($jsonSchema['properties']));

        $proposedStateSchema = $jsonSchema['properties']['proposed_state'];
        $this->assertIsString($proposedStateSchema['description'] ?? null);
        $this->assertNotSame('', trim((string) $proposedStateSchema['description']));

        $proposedStateProps = $proposedStateSchema['properties'];
        foreach (['filters', 'sort', 'tab', 'group_by', 'mode', 'per_page'] as $describedProp) {
            $this->assertIsString($proposedStateProps[$describedProp]['description'] ?? null, "Missing description on proposed_state.{$describedProp}");
            $this->assertNotSame('', trim((string) $proposedStateProps[$describedProp]['description']));
        }

        $filterProps = $proposedStateProps['filters']['properties'];
        $this->assertArrayHasKey('status', $filterProps);
        $this->assertArrayHasKey('customer_id', $filterProps);
        $this->assertArrayNotHasKey('secret_filter', $filterProps);
        $this->assertSame(['order_number', 'amount_cents'], $proposedStateProps['sort']['items']['properties']['column']['enum']);
    }

    public function test_aggregate_snapshot_and_sample_row_redaction_enforce_privacy_ceilings(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    MoneyColumn::make('amount_cents'),
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
                    TextColumn::make('notes'),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All'),
                    TableTab::make('secret_tab', 'Secret')->matchesValue('internal_secret', 's1'),
                ];
            }

            public function charts(): array
            {
                return [
                    ChartSeries::make('by_status')->groupBy('status'),
                    ChartSeries::make('by_secret')->groupBy('internal_secret'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $request = Request::create('/orders');
        $state = new TableQueryState(groupBy: 'status', now: '2026-12-08T00:00:00Z', timezone: 'UTC');

        $rows = new Collection([
            ['id' => 1, 'order_number' => 'ORD-1', 'amount_cents' => 100, 'internal_secret' => 'SECRET-1', 'notes' => str_repeat('A', 200)],
            ['id' => 2, 'order_number' => 'ORD-2', 'amount_cents' => 200, 'internal_secret' => 'SECRET-2', 'notes' => "Line\x00Break"],
            ['id' => 3, 'order_number' => 'ORD-3', 'amount_cents' => 300, 'internal_secret' => 'SECRET-3', 'notes' => 'Normal'],
        ]);

        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $table->columns(),
            visibleFilters: [],
            endpoint: 'ai_summarize',
        );

        $execution = new TableExecutionResult(
            result: new DataSourceResult(rows: $rows, mode: PaginationMode::Offset, total: 3),
            context: $context,
            summaries: [
                'amount_cents' => [['key' => 'sum', 'label' => 'Sum', 'value' => 600, 'scope' => 'filtered']],
                'internal_secret' => [['key' => 'count', 'label' => 'Count', 'value' => 3, 'scope' => 'filtered']],
            ],
            groups: [
                [
                    'key' => 'paid',
                    'label' => 'Paid',
                    'count' => 2,
                    'summaries' => ['amount_cents' => [], 'internal_secret' => ['leak']],
                    'subtotals' => ['amount_cents' => 300, 'internal_secret' => 999],
                    'rows' => [['id' => 1, 'internal_secret' => 'SECRET-1']],
                ],
            ],
            charts: [
                'by_status' => ['labels' => ['Paid'], 'values' => [2]],
                'by_secret' => ['labels' => ['SECRET'], 'values' => [3]],
            ],
            tabCounts: [
                'all' => 3,
                'secret_tab' => 1,
            ],
        );

        $sanitizer = new AiSchemaSanitizer;
        $defaultAi = AiConfig::make()->summarize();

        $snapshot = $sanitizer->buildAggregateSnapshot($table, $config, $defaultAi, $execution, $request);
        $this->assertSame(3, $snapshot->totalRows);
        $this->assertArrayHasKey('amount_cents', $snapshot->summaries);
        $this->assertArrayNotHasKey('internal_secret', $snapshot->summaries);
        $this->assertArrayNotHasKey('rows', $snapshot->groups[0]);
        $this->assertArrayNotHasKey('internal_secret', $snapshot->groups[0]['summaries']);
        $this->assertArrayNotHasKey('internal_secret', $snapshot->groups[0]['subtotals']);
        $this->assertArrayHasKey('by_status', $snapshot->charts);
        $this->assertArrayNotHasKey('by_secret', $snapshot->charts);
        $this->assertSame(['all' => 3], $snapshot->tabCounts);
        $this->assertSame([], $sanitizer->extractRedactedSampleRows($table, $config, $defaultAi, $execution, $request));

        // Explicit row sample opt-in enforces maxRows, truncation, and post-redactor sensitive/internal stripping.
        $sampleAi = AiConfig::make()
            ->summarize()
            ->allowRowSample(true, maxRows: 2)
            ->excludeColumns(['amount_cents'])
            ->redactSampleRow(static function (array $row): array {
                $row['_internal'] = 'must-be-stripped';
                $row['internal_secret'] = 'reinjected-must-be-stripped';

                return $row;
            });

        $samples = $sanitizer->extractRedactedSampleRows($table, $config, $sampleAi, $execution, $request);
        $this->assertCount(2, $samples);
        $this->assertArrayNotHasKey('internal_secret', $samples[0]);
        $this->assertArrayNotHasKey('amount_cents', $samples[0]);
        $this->assertArrayNotHasKey('_internal', $samples[0]);
        $this->assertSame(120, mb_strlen((string) $samples[0]['notes']));
        $this->assertSame('LineBreak', $samples[1]['notes']);
    }

    public function test_import_assist_sanitizer_excludes_values_by_default_and_scrubs_pii_when_opted_in(): void
    {
        $importConfig = ImportConfig::make()->columns([
            ImportColumn::make('email')->required()->rules(['required', 'email']),
            ImportColumn::make('token')->rules(['string']),
        ]);

        $headers = [];
        for ($i = 1; $i <= 105; $i++) {
            $headers[] = $i === 1 ? "Email\x00".str_repeat('X', 150) : "col_{$i}";
        }

        $metadata = [
            'headers' => ['email_col', 'secret_col', ...array_slice($headers, 0, 100)],
            'detected_mapping' => ['email' => 'email_col'],
            'raw_rows' => [
                ['email_col' => 'alice@example.com', 'secret_col' => 'Bearer abcdef1234567890xyz'],
                ['email_col' => 'bob@example.com', 'secret_col' => '123-45-6789'],
                ['email_col' => 'carol@example.com', 'secret_col' => '4111-1111-1111-1111'],
            ],
        ];

        $sanitizer = new AiSchemaSanitizer;
        $request = Request::create('/import-assist');

        $defaultInput = $sanitizer->buildImportAssistRequest('orders', $importConfig, AiConfig::make()->importAssist(), $metadata, $request);
        $this->assertCount(100, $defaultInput->headers);
        $this->assertSame(128, mb_strlen($defaultInput->headers[2]));
        $this->assertStringNotContainsString("\x00", $defaultInput->headers[2]);
        $this->assertSame([], $defaultInput->sampleValuesByHeader);

        $sampleAi = AiConfig::make()->importAssist()->allowImportSampleValues(true, maxValuesPerHeader: 3);
        $optedInInput = $sanitizer->buildImportAssistRequest('orders', $importConfig, $sampleAi, $metadata, $request);

        $this->assertSame([
            '[REDACTED_EMAIL]',
        ], $optedInInput->sampleValuesByHeader['email_col']);
        $this->assertSame([
            '[REDACTED_TOKEN]',
            '[REDACTED_SSN]',
            '[REDACTED_CARD]',
        ], $optedInInput->sampleValuesByHeader['secret_col']);
    }

    public function test_octane_weakmap_isolates_distinct_requests_and_flushes_cleanly(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('vip_note')->visible(fn (Request $r): bool => ($r->user()?->role ?? null) === 'vip'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make();
        $sanitizer = new AiSchemaSanitizer;

        $reqGuest = Request::create('/orders');
        $reqVip = Request::create('/orders');
        $reqVip->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 9, 'role' => 'vip']));

        $guestSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $reqGuest);
        $vipSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $reqVip);

        $this->assertCount(1, $guestSchema->columns);
        $this->assertCount(2, $vipSchema->columns);
        $this->assertNotSame($guestSchema->schemaHash, $vipSchema->schemaHash);

        AiSchemaSanitizer::flushRequestCache($reqGuest);
        AiSchemaSanitizer::flushRequestCache();

        // Empty filters MUST encode as a JSON object ({}) rather than array ([]), and TableConfig::ai(Closure/false) toggles cleanly.
        $json = json_encode($guestSchema->toOutputJsonSchema(), JSON_THROW_ON_ERROR);
        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $filtersSchema = $decoded->properties->proposed_state->properties->filters;
        $this->assertInstanceOf(stdClass::class, $filtersSchema->properties);
        $this->assertSame([], (array) $filtersSchema->properties);
        $this->assertStringContainsString('"additionalProperties":false,"properties":{}', json_encode($filtersSchema, JSON_THROW_ON_ERROR));

        $closureConfig = TableConfig::make()->ai(static function (AiConfig $ai): void {
            $ai->query(true)->summarize()->importAssist(false);
        });
        $this->assertNotNull($closureConfig->getAiConfig());
        $this->assertTrue($closureConfig->getAiConfig()->allowsSummarize());
        $this->assertFalse($closureConfig->getAiConfig()->allowsImportAssist());
        $closureConfig->ai(false);
        $this->assertNull($closureConfig->getAiConfig());
    }

    public function test_builds_row_pinning_schema_only_when_dual_gated_and_isolates_schema_hash(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                ];
            }
        };

        $sanitizer = new AiSchemaSanitizer;
        $request = Request::create('/orders');

        $noPinConfig = TableConfig::make();
        $pinTableConfig = TableConfig::make()->allowRowPinning();

        $queryOnlyAi = AiConfig::make()->query(true)->pinRows(false);
        $dualPinAi = AiConfig::make()->query(true)->pinRows(true, maxRows: 7);
        $pinOnlyAi = AiConfig::make()->query(false)->pinRows(true, maxRows: 5);

        // Missing allowRowPinning() -> fail-closed.
        $failClosedSchema = $sanitizer->buildSchema($table, $noPinConfig, $dualPinAi, $request);
        $this->assertFalse($failClosedSchema->pinRowsEnabled);
        $this->assertSame(0, $failClosedSchema->maxPinRows);
        $this->assertArrayNotHasKey('pin_rows_enabled', $failClosedSchema->toArray());
        $this->assertArrayNotHasKey('row_pinning', $failClosedSchema->toOutputJsonSchema()['properties']);

        // query + pinRows enabled -> nullable row_pinning property, optional in root required.
        $dualSchema = $sanitizer->buildSchema($table, $pinTableConfig, $dualPinAi, $request);
        $this->assertTrue($dualSchema->pinRowsEnabled);
        $this->assertSame(7, $dualSchema->maxPinRows);
        $this->assertTrue($dualSchema->queryEnabled);
        $this->assertNotSame($failClosedSchema->schemaHash, $dualSchema->schemaHash);

        $dualJson = $dualSchema->toOutputJsonSchema();
        $this->assertArrayHasKey('row_pinning', $dualJson['properties']);
        $this->assertSame(['object', 'null'], $dualJson['properties']['row_pinning']['type']);
        $this->assertSame(7, $dualJson['properties']['row_pinning']['properties']['limit']['maximum']);
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], $dualJson['required']);

        // pin-only (query=false, pinRows=true) -> locks proposed_state to empty object and marks row_pinning required.
        $pinOnlySchema = $sanitizer->buildSchema($table, $pinTableConfig, $pinOnlyAi, $request);
        $this->assertTrue($pinOnlySchema->pinRowsEnabled);
        $this->assertFalse($pinOnlySchema->queryEnabled);
        $this->assertSame(5, $pinOnlySchema->maxPinRows);
        $this->assertNotSame($dualSchema->schemaHash, $pinOnlySchema->schemaHash);

        $pinOnlyJson = $pinOnlySchema->toOutputJsonSchema();
        $this->assertSame(['explanation', 'proposed_state', 'row_pinning', 'confidence', 'ambiguities'], $pinOnlyJson['required']);
        $this->assertInstanceOf(stdClass::class, $pinOnlyJson['properties']['proposed_state']['properties']);

        $queryOnlySchema = $sanitizer->buildSchema($table, $pinTableConfig, $queryOnlyAi, $request);
        $this->assertFalse($queryOnlySchema->pinRowsEnabled);
    }
}
