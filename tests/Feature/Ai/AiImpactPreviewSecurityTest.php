<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiImpactPreviewResolver;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Exceptions\TableQueryTimeoutException;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiImpactPreviewSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        Cache::flush();
    }

    public function test_masked_column_predicates_and_excluded_columns_redact_with_zero_queries(): void
    {
        Order::create([
            'order_number' => 'ORD-1',
            'status' => 'pending',
            'internal_secret' => 'TOP-SECRET-1234',
            'metadata' => ['ssn' => '999-88-7777'],
        ]);

        $resolver = app(AiImpactPreviewResolver::class);
        $table = new ImpactPreviewMaskedTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);
        $request = Request::create('/ip-masked', 'POST');

        $queries = [];
        DB::listen(static function ($q) use (&$queries): void {
            $queries[] = $q->sql;
        });

        // 1. Hand-crafted filter on MaskedTextCell column key -> redacted, 0 DB queries.
        $byKey = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: ['secret_col' => 'TOP-SECRET-1234']), new TableQueryState, 'h1', $request);
        $this->assertSame('redacted', $byKey->status->value);
        $this->assertSame('sensitive_predicate', $byKey->unavailableReason);
        $this->assertNull($byKey->matchedCount);
        $this->assertSame([], $queries);

        // 2. Filter key is masked column attribute (`internal_secret`) -> redacted, 0 queries.
        $byAttr = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: ['internal_secret' => '1234']), new TableQueryState, 'h1', $request);
        $this->assertSame('redacted', $byAttr->status->value);
        $this->assertSame('sensitive_predicate', $byAttr->unavailableReason);
        $this->assertSame([], $queries);

        // 3. Filter key is JSON path into masked column (`metadata->ssn` and `metadata.ssn`) -> redacted, 0 queries.
        $byJsonArrow = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: ['metadata->ssn' => '999']), new TableQueryState, 'h1', $request);
        $this->assertSame('redacted', $byJsonArrow->status->value);
        $byJsonDot = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: ['metadata.ssn' => '999']), new TableQueryState, 'h1', $request);
        $this->assertSame('redacted', $byJsonDot->status->value);
        $this->assertSame([], $queries);

        // 4. Malformed JSON path in filter key -> fails closed (redacted, 0 queries).
        $byMalformed = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: ['metadata->bad..path!' => 'x']), new TableQueryState, 'h1', $request);
        $this->assertSame('redacted', $byMalformed->status->value);
        $this->assertSame([], $queries);

        // 5. Non-empty search on masked table -> redacted, 0 queries.
        $bySearch = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(search: 'TOP-SECRET'), new TableQueryState, 'h1', $request);
        $this->assertSame('redacted', $bySearch->status->value);
        $this->assertSame('sensitive_predicate', $bySearch->unavailableReason);
        $this->assertSame([], $queries);

        // 6. Filter key in AiConfig::excludeColumns() -> redacted, 0 queries.
        $byExcluded = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: ['notes' => 'secret']), new TableQueryState, 'h1', $request);
        $this->assertSame('redacted', $byExcluded->status->value);
        $this->assertSame([], $queries);

        // 7. Zero secret leakage in serialized payload.
        $json = json_encode($byKey->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('TOP-SECRET-1234', $json);
        $this->assertStringNotContainsString('999-88-7777', $json);
        $this->assertStringNotContainsString('secret_col', $json);
        $this->assertStringNotContainsString('internal_secret', $json);
        $this->assertArrayNotHasKey('rows', $byKey->toArray());
        $this->assertArrayNotHasKey('values', $byKey->toArray());
        $this->assertArrayNotHasKey('samples', $byKey->toArray());

        // 8. Non-empty search on table WITHOUT masked columns -> counted (ready).
        $unmaskedTable = new ImpactPreviewUnmaskedTable;
        $unmaskedConfig = $unmaskedTable->resolveConfig();
        $unmaskedAi = $unmaskedConfig->getAiConfig();
        $this->assertNotNull($unmaskedAi);

        $countedSearch = $resolver->forQuery($unmaskedTable, $unmaskedConfig, $unmaskedAi, new TableQueryState(search: 'ORD-1'), new TableQueryState, 'h2', $request);
        $this->assertSame('ready', $countedSearch->status->value);
        $this->assertSame(1, $countedSearch->matchedCount);
    }

    public function test_tenant_scoping_isolates_counts_between_actors(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        Order::create(['team_id' => $teamA->id, 'order_number' => 'A1', 'status' => 'pending']);
        Order::create(['team_id' => $teamA->id, 'order_number' => 'A2', 'status' => 'paid']);
        Order::create(['team_id' => $teamB->id, 'order_number' => 'B1', 'status' => 'pending']);
        Order::create(['team_id' => $teamB->id, 'order_number' => 'B2', 'status' => 'pending']);
        Order::create(['team_id' => $teamB->id, 'order_number' => 'B3', 'status' => 'pending']);

        Route::table('/ip-tenant', ImpactPreviewTenantScopedTable::class)->name('ip.tenant');
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Pending orders',
        ]);

        $userA = new GenericUser(['id' => 1, 'team_id' => $teamA->id]);
        $userB = new GenericUser(['id' => 2, 'team_id' => $teamB->id]);

        $this->actingAs($userA)->postJson('/ip-tenant/ai/query', ['prompt' => 'pending'])
            ->assertOk()
            ->assertJsonPath('impact_preview.matched_count', 1)
            ->assertJsonPath('impact_preview.total_count', 2)
            ->assertJsonPath('impact_preview.delta_vs_current', -1);

        $this->actingAs($userB)->postJson('/ip-tenant/ai/query', ['prompt' => 'pending'])
            ->assertOk()
            ->assertJsonPath('impact_preview.matched_count', 3)
            ->assertJsonPath('impact_preview.total_count', 3)
            ->assertJsonPath('impact_preview.delta_vs_current', 0);
    }

    public function test_impact_preview_endpoint_authorization_sanitizer_and_gating(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'internal_secret' => 'SECRET-VAL']);

        Route::table('/ip-masked', ImpactPreviewMaskedTable::class)->name('ip.masked');
        Route::table('/ip-cf-off', ImpactPreviewNoFormattingTable::class)->name('ip.cf_off');
        Route::table('/ip-cf-unauth', ImpactPreviewUnauthorizedFormattingTable::class)->name('ip.cf_unauth');

        // 1. dryRunPreview on + conditional_formatting off -> 404.
        $this->postJson('/ip-cf-off/ai/impact-preview', [
            'kind' => 'conditional_formatting',
            'rules' => [$this->validRowRule('status', 'equals', 'pending')],
        ])->assertStatus(404)->assertJsonPath('code', 'not_found');

        // 2. Unauthorized actor -> 403 and 0 queries.
        $queries = [];
        DB::listen(static function ($q) use (&$queries): void {
            $queries[] = $q->sql;
        });

        $this->postJson('/ip-cf-unauth/ai/impact-preview', [
            'kind' => 'conditional_formatting',
            'rules' => [$this->validRowRule('status', 'equals', 'pending')],
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');
        $this->assertSame([], $queries);

        // 3. Rule targeting MaskedTextCell column -> 422 from sanitizer (never a count).
        $this->postJson('/ip-masked/ai/impact-preview', [
            'kind' => 'conditional_formatting',
            'rules' => [$this->validRowRule('secret_col', 'contains', 'SECRET')],
        ])->assertStatus(422);

        // 4. Forged/unknown rule operator -> 422.
        $this->postJson('/ip-masked/ai/impact-preview', [
            'kind' => 'conditional_formatting',
            'rules' => [$this->validRowRule('status', 'sql_inject', 'pending')],
        ])->assertStatus(422);

        // 5. Prototype pollution keys -> 422.
        $badRule = $this->validRowRule('status', 'equals', 'pending');
        $badRule['__proto__'] = ['polluted' => true];
        $this->postJson('/ip-masked/ai/impact-preview', [
            'kind' => 'conditional_formatting',
            'rules' => [$badRule],
        ])->assertStatus(422);
    }

    public function test_timeout_and_custom_datasource_degrade_gracefully_without_failing_proposal(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending']);

        Route::table('/ip-timeout', ImpactPreviewTimeoutTable::class)->name('ip.timeout');
        Route::table('/ip-custom-ds', ImpactPreviewCustomDataSourceTable::class)->name('ip.custom_ds');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Pending orders',
        ]);

        // 1. TableQueryTimeoutException -> HTTP 200 with status: 'timeout', proposal intact.
        $timeoutRes = $this->postJson('/ip-timeout/ai/query', ['prompt' => 'pending'])->assertOk();
        $timeoutRes->assertJsonPath('patch.filters.status', 'pending')
            ->assertJsonPath('impact_preview.kind', 'query')
            ->assertJsonPath('impact_preview.status', 'timeout')
            ->assertJsonPath('impact_preview.matched_count', null)
            ->assertJsonPath('impact_preview.unavailable_reason', 'timeout');

        // 2. Custom DataSource -> HTTP 200 with status: 'unavailable', reason: 'data_source_unsupported'.
        $fake->respondWithQuery([
            'proposed_state' => ['search' => 'ORD-1'],
            'explanation' => 'Search ORD-1',
        ]);

        $dsRes = $this->postJson('/ip-custom-ds/ai/query', ['prompt' => 'ORD-1'])->assertOk();
        $dsRes->assertJsonPath('impact_preview.kind', 'query')
            ->assertJsonPath('impact_preview.status', 'unavailable')
            ->assertJsonPath('impact_preview.matched_count', null)
            ->assertJsonPath('impact_preview.unavailable_reason', 'data_source_unsupported');

        $this->postJson('/ip-custom-ds/ai/impact-preview', [
            'kind' => 'conditional_formatting',
            'rules' => [$this->validRowRule('status', 'equals', 'pending')],
        ])
            ->assertOk()
            ->assertJsonPath('impact_preview.kind', 'conditional_formatting')
            ->assertJsonPath('impact_preview.status', 'unavailable')
            ->assertJsonPath('impact_preview.unavailable_reason', 'data_source_unsupported');
    }

    public function test_query_builder_filter_aliased_targets_and_inverse_json_parent_redact_with_zero_queries(): void
    {
        Order::create([
            'order_number' => 'ORD-1',
            'status' => 'pending',
            'internal_secret' => 'TOP-SECRET-1234',
            'notes' => 'secret-note',
            'metadata' => ['ssn' => '999-88-7777'],
        ]);
        Order::create([
            'order_number' => 'ORD-2',
            'status' => 'paid',
            'internal_secret' => 'OTHER',
            'notes' => 'public',
            'metadata' => ['ssn' => '000-00-0000'],
        ]);

        $resolver = app(AiImpactPreviewResolver::class);
        $table = new ImpactPreviewAliasedAndQueryBuilderTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);
        $request = Request::create('/ip-aliased', 'POST');

        $queries = [];
        DB::listen(static function ($q) use (&$queries): void {
            $queries[] = $q->sql;
        });

        // 1. QueryBuilderFilter targeting aliased secret column -> redacted, 0 queries.
        $qbSecret = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: [
            'qb' => [
                'combinator' => 'and',
                'rules' => [[
                    'field' => 'aliased_secret',
                    'operator' => 'equals',
                    'value' => 'TOP-SECRET-1234',
                ]],
            ],
        ]), new TableQueryState, 'h_qb1', $request);
        $this->assertSame('redacted', $qbSecret->status->value);
        $this->assertSame([], $queries);

        // 2. QueryBuilderFilter nested group targeting aliased JSON path on masked column -> redacted, 0 queries.
        $qbNestedJson = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: [
            'qb' => [
                'combinator' => 'and',
                'rules' => [[
                    'combinator' => 'or',
                    'rules' => [[
                        'field' => 'aliased_ssn',
                        'operator' => 'equals',
                        'value' => '999-88-7777',
                    ]],
                ]],
            ],
        ]), new TableQueryState, 'h_qb2', $request);
        $this->assertSame('redacted', $qbNestedJson->status->value);
        $this->assertSame([], $queries);

        // 3. QueryBuilderFilter targeting excluded column alias -> redacted, 0 queries.
        $qbExcluded = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: [
            'qb' => [
                'combinator' => 'and',
                'rules' => [[
                    'field' => 'notes_rule',
                    'operator' => 'equals',
                    'value' => 'secret-note',
                ]],
            ],
        ]), new TableQueryState, 'h_qb3', $request);
        $this->assertSame('redacted', $qbExcluded->status->value);
        $this->assertSame([], $queries);

        // 4. QueryBuilderFilter with unknown field or malformed tree -> fails closed (redacted, 0 queries).
        $qbUnknown = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: [
            'qb' => [
                'combinator' => 'and',
                'rules' => [[
                    'field' => 'does_not_exist',
                    'operator' => 'equals',
                    'value' => 'x',
                ]],
            ],
        ]), new TableQueryState, 'h_qb4', $request);
        $this->assertSame('redacted', $qbUnknown->status->value);
        $this->assertSame([], $queries);

        $qbMalformed = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: [
            'qb' => 'not-an-array',
        ]), new TableQueryState, 'h_qb5', $request);
        $this->assertSame('redacted', $qbMalformed->status->value);
        $this->assertSame([], $queries);

        // 5. Aliased SelectFilter (column & jsonPath) -> redacted, 0 queries.
        $aliasFilter = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: ['alias_secret_filter' => 'TOP-SECRET-1234']), new TableQueryState, 'h_af1', $request);
        $this->assertSame('redacted', $aliasFilter->status->value);
        $aliasJsonFilter = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: ['alias_ssn_filter' => '999-88-7777']), new TableQueryState, 'h_af2', $request);
        $this->assertSame('redacted', $aliasJsonFilter->status->value);
        $this->assertSame([], $queries);

        // 6. Aliased TableTab (matchColumn & jsonPath) -> redacted, 0 queries.
        $aliasTab = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(tab: 'alias_secret_tab'), new TableQueryState, 'h_at1', $request);
        $this->assertSame('redacted', $aliasTab->status->value);
        $aliasJsonTab = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(tab: 'alias_ssn_tab'), new TableQueryState, 'h_at2', $request);
        $this->assertSame('redacted', $aliasJsonTab->status->value);
        $this->assertSame([], $queries);

        // 7. Aliased RowGroup (column & jsonPath) -> redacted, 0 queries.
        $aliasGroup = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(groupBy: 'alias_secret_group'), new TableQueryState, 'h_ag1', $request);
        $this->assertSame('redacted', $aliasGroup->status->value);
        $aliasJsonGroup = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(groupBy: 'alias_ssn_group'), new TableQueryState, 'h_ag2', $request);
        $this->assertSame('redacted', $aliasJsonGroup->status->value);
        $this->assertSame([], $queries);

        // 8. Inverse JSON parent column protection: `metadata->ssn` masked -> filtering parent `metadata` redacts with 0 queries.
        $parentDirect = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: ['metadata' => '999']), new TableQueryState, 'h_jp1', $request);
        $this->assertSame('redacted', $parentDirect->status->value);
        $parentAliased = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(filters: ['meta_blob_filter' => '999']), new TableQueryState, 'h_jp2', $request);
        $this->assertSame('redacted', $parentAliased->status->value);
        $this->assertSame([], $queries);

        // Inverse JSON parent protection also works when nested path is excluded via AiConfig::excludeColumns().
        $excludedJsonTable = new ImpactPreviewExcludedNestedJsonTable;
        $excludedJsonConfig = $excludedJsonTable->resolveConfig();
        $excludedJsonAi = $excludedJsonConfig->getAiConfig();
        $this->assertNotNull($excludedJsonAi);

        $excludedParent = $resolver->forQuery($excludedJsonTable, $excludedJsonConfig, $excludedJsonAi, new TableQueryState(filters: ['metadata' => '999']), new TableQueryState, 'h_jp3', $request);
        $this->assertSame('redacted', $excludedParent->status->value);
        $this->assertSame([], $queries);

        // Non-matching prefix `meta` does NOT falsely redact when only `metadata->ssn` is protected.
        $nonMatchingPrefix = $resolver->forQuery($excludedJsonTable, $excludedJsonConfig, $excludedJsonAi, new TableQueryState(filters: ['meta' => 'ok']), new TableQueryState, 'h_jp4', $request);
        $this->assertSame('ready', $nonMatchingPrefix->status->value);

        // 9. Safe QueryBuilderFilter rule, safe tab, and safe groupBy all succeed (`ready`).
        $safeQb = $resolver->forQuery($table, $config, $aiConfig, new TableQueryState(
            filters: [
                'qb' => [
                    'combinator' => 'and',
                    'rules' => [[
                        'field' => 'status',
                        'operator' => 'equals',
                        'value' => 'pending',
                    ]],
                ],
            ],
            tab: 'safe_tab',
            groupBy: 'safe_group',
        ), new TableQueryState, 'h_safe', $request);
        $this->assertSame('ready', $safeQb->status->value);
        $this->assertSame(1, $safeQb->matchedCount);
    }

    public function test_belongs_to_dot_relation_formatting_counts_and_before_query_timeout(): void
    {
        $acme = Customer::create(['name' => 'Acme Corp', 'email' => 'ops@acme.test', 'country' => 'US']);
        $beta = Customer::create(['name' => 'Beta Inc', 'email' => 'ops@beta.test', 'country' => 'CA']);

        Order::create(['customer_id' => $acme->id, 'order_number' => 'ORD-1', 'status' => 'pending']);
        Order::create(['customer_id' => $beta->id, 'order_number' => 'ORD-2', 'status' => 'paid']);

        $resolver = app(AiImpactPreviewResolver::class);
        $table = new ImpactPreviewBelongsToFormattingTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);
        $request = Request::create('/ip-belongs-to', 'POST');

        $preview = $resolver->forConditionalFormatting(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            validatedRules: [$this->validRowRule('customer_name', 'equals', 'Acme Corp')],
            state: new TableQueryState,
            request: $request,
        );

        $this->assertSame('ready', $preview->status->value);
        $this->assertSame(1, $preview->matchedCount);
        $this->assertSame(2, $preview->totalCount);
        $this->assertSame(-1, $preview->deltaVsCurrent);

        // Timeout inside beforeQuery() during forConditionalFormatting() degrades to status: 'timeout'.
        $timeoutTable = new ImpactPreviewTimeoutTable;
        $timeoutConfig = $timeoutTable->resolveConfig();
        $timeoutAi = $timeoutConfig->getAiConfig();
        $this->assertNotNull($timeoutAi);

        $timeoutPreview = $resolver->forConditionalFormatting(
            table: $timeoutTable,
            config: $timeoutConfig,
            aiConfig: $timeoutAi,
            validatedRules: [$this->validRowRule('status', 'equals', 'pending')],
            state: new TableQueryState,
            request: Request::create('/ip-timeout', 'POST'),
        );

        $this->assertSame('timeout', $timeoutPreview->status->value);
        $this->assertSame('timeout', $timeoutPreview->unavailableReason);
    }

    /**
     * @return array<string, mixed>
     */
    private function validRowRule(string $field, string $operator, mixed $value): array
    {
        return [
            'id' => 'cf_rule_1',
            'name' => 'Test Rule',
            'enabled' => true,
            'priority' => 0,
            'scope' => 'row',
            'condition' => [
                'combinator' => 'and',
                'rules' => [[
                    'field' => $field,
                    'operator' => $operator,
                    'value_type' => 'literal',
                    'value' => $value,
                ]],
            ],
            'style' => ['tone' => 'warning'],
        ];
    }
}

final class ImpactPreviewMaskedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
            TextColumn::make('notes'),
            TextColumn::make('secret_col')->attribute('internal_secret')->component(MaskedTextCell::make()),
            TextColumn::make('ssn_json')->jsonPath('metadata->ssn')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
            CallbackFilter::make('notes')->query(static fn (Builder $q, mixed $val): Builder => $q->where('notes', '=', $val)),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowConditionalFormatting(true);
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->conditionalFormatting(true)
                ->excludeColumns(['notes'])
                ->dryRunPreview(true),
        );
    }
}

final class ImpactPreviewUnmaskedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->dryRunPreview(true));
    }
}

final class ImpactPreviewTenantScopedTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = request()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->dryRunPreview(true, cacheTtlSeconds: 60));
    }
}

final class ImpactPreviewNoFormattingTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('status')];
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->conditionalFormatting(false)->dryRunPreview(true));
    }
}

final class ImpactPreviewUnauthorizedFormattingTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('status')];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowConditionalFormatting(true);
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->conditionalFormatting(true)
                ->authorizeConditionalFormatting(false)
                ->dryRunPreview(true),
        );
    }
}

final class ImpactPreviewTimeoutTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        if ($context->endpoint === 'ai_impact_preview') {
            throw new TableQueryTimeoutException(tableClass: self::class, timeoutMs: 1);
        }
    }

    public function columns(): array
    {
        return [TextColumn::make('status')];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->dryRunPreview(true, maxExecutionMs: 100));
    }
}

final class ImpactPreviewCustomDataSourceTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make([
            ['id' => 1, 'order_number' => 'ORD-1', 'status' => 'pending'],
        ]);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowConditionalFormatting(true);
        $config->ai(AiConfig::make()->query(true)->conditionalFormatting(true)->dryRunPreview(true));
    }
}

final class ImpactPreviewAliasedAndQueryBuilderTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('notes'),
            TextColumn::make('secret_col')->attribute('internal_secret')->component(MaskedTextCell::make()),
            TextColumn::make('ssn_json')->jsonPath('metadata->ssn')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('alias_secret_filter')->column('internal_secret'),
            SelectFilter::make('alias_ssn_filter')->jsonPath('metadata->ssn'),
            CallbackFilter::make('meta_blob_filter')->column('metadata')->query(static fn (Builder $q, mixed $val): Builder => $q->where('metadata', 'like', "%{$val}%")),
            QueryBuilderFilter::make('qb')->fields([
                RuleField::text('status'),
                RuleField::text('aliased_secret')->column('internal_secret'),
                RuleField::text('aliased_ssn')->jsonPath('metadata->ssn'),
                RuleField::text('notes_rule')->column('notes'),
            ]),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('safe_tab')->matchesValue('status', 'pending'),
            TableTab::make('alias_secret_tab')->matchesValue('internal_secret', 'TOP-SECRET-1234'),
            TableTab::make('alias_ssn_tab')->matchesValue('metadata->ssn', '999-88-7777'),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('safe_group')->column('status'),
            RowGroup::make('alias_secret_group')->column('internal_secret'),
            RowGroup::make('alias_ssn_group')->jsonPath('metadata->ssn'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->excludeColumns(['notes'])
                ->dryRunPreview(true),
        );
    }
}

final class ImpactPreviewExcludedNestedJsonTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('ssn_json')->jsonPath('metadata->ssn'),
        ];
    }

    public function filters(): array
    {
        return [
            CallbackFilter::make('meta')->query(static fn (Builder $q): Builder => $q),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->excludeColumns(['metadata->ssn'])
                ->dryRunPreview(true),
        );
    }
}

final class ImpactPreviewBelongsToFormattingTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('customer_name')->attribute('customer.name'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowConditionalFormatting(true);
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->conditionalFormatting(true)
                ->dryRunPreview(true),
        );
    }
}
