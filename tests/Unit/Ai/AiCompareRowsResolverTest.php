<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Actions\CompareRowsAction;
use Tabula\Ai\AiCompareRowsResolver;
use Tabula\Ai\AiCompareRowsSettingsResolver;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiCompareRowsRule;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchConfig;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiCompareRowsResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    private function makeTenantTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query()->with(['customer']);
            }

            public function beforeQuery(Builder $query, TableQueryContext $context): void
            {
                $teamId = (int) ($context->request->user()?->team_id ?? 0);
                $query->where('team_id', $teamId);
            }

            public function configure(TableConfig $config): void
            {
                $config->allowMultiSort(true);
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['order_number', 'notes']);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('internal_secret', 'Secret')
                        ->component(MaskedTextCell::make()),
                    TextColumn::make('hidden_col', 'Hidden')->visible(false),
                    TextColumn::make('excluded_col', 'Excluded'),
                    TextColumn::make('order_number', 'Order #')->sortable()->searchable(),
                    TextColumn::make('customer_name', 'Customer')->attribute('customer.name'),
                    TextColumn::make('status', 'Status')->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable()->inCents(),
                    BooleanColumn::make('is_priority', 'Priority'),
                    DateColumn::make('ordered_at', 'Ordered'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                ];
            }

            public function bulkActions(): array
            {
                return [
                    CompareRowsAction::make()->minRows(2)->maxRows(4),
                ];
            }
        };
    }

    public function test_ranked_resolution_executes_bounded_limit_with_zero_count_queries_enforces_tenancy_and_masks_secrets(): void
    {
        config()->set('tabula.security.bind_row_keys_to_user', true);

        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);
        $cust = Customer::create(['name' => "Acme\x00Corp", 'email' => 'ops@acme.test']);

        Order::create(['team_id' => $teamA->id, 'customer_id' => $cust->id, 'order_number' => 'ORD-A1', 'status' => 'pending', 'amount_cents' => 15000, 'is_priority' => true, 'ordered_at' => '2026-12-01 10:00:00', 'internal_secret' => 'SECRET-A1111']);
        Order::create(['team_id' => $teamA->id, 'customer_id' => $cust->id, 'order_number' => 'ORD-A2', 'status' => 'pending', 'amount_cents' => 42000, 'is_priority' => false, 'ordered_at' => '2026-12-02 10:00:00', 'internal_secret' => 'SECRET-A2222']);
        Order::create(['team_id' => $teamA->id, 'customer_id' => $cust->id, 'order_number' => 'ORD-A3', 'status' => 'pending', 'amount_cents' => 31000, 'is_priority' => true, 'ordered_at' => '2026-12-03 10:00:00', 'internal_secret' => 'SECRET-A3333']);
        Order::create(['team_id' => $teamA->id, 'customer_id' => $cust->id, 'order_number' => 'ORD-A4', 'status' => 'pending', 'amount_cents' => 5000, 'is_priority' => false, 'ordered_at' => '2026-12-04 10:00:00', 'internal_secret' => 'SECRET-A4444']);
        // Higher value row in Team B MUST never leak into Team A's comparison.
        Order::create(['team_id' => $teamB->id, 'customer_id' => $cust->id, 'order_number' => 'ORD-B99', 'status' => 'pending', 'amount_cents' => 999900, 'internal_secret' => 'SECRET-B9999']);

        $table = $this->makeTenantTable();
        $config = $table->resolveConfig();
        // Include a MaskedTextCell key in compareRowSummaryColumns (max 3) to verify defense-in-depth stripping.
        $aiConfig = AiConfig::make()
            ->query(true)
            ->compareRows(true)
            ->excludeColumns(['excluded_col'])
            ->compareRowSummaryColumns(['internal_secret', 'order_number', 'amount_cents']);

        $userA = new GenericUser(['id' => 11, 'team_id' => $teamA->id]);
        $requestA = Request::create('/orders/ai/query', 'POST');
        $requestA->setUserResolver(static fn (): GenericUser => $userA);

        $settings = (new AiCompareRowsSettingsResolver)->resolve($table, $config, $requestA);
        $this->assertNotNull($settings);

        $rule = new AiCompareRowsRule(
            filterState: ['status' => 'pending'],
            search: null,
            searchTerms: [],
            sort: [['column' => 'amount_cents', 'direction' => 'desc']],
            tab: null,
            filterPresets: [],
            dateStart: null,
            dateEnd: null,
            datePeriod: null,
            limit: 3,
            requestedLimit: 3,
            minRows: 2,
            maxRows: 4,
            clamped: false,
            highlightDifferencesOnly: true,
            focusColumns: ['order_number', 'amount_cents'],
            ruleChips: [],
        );

        /** @var AiCompareRowsResolver $resolver */
        $resolver = $this->app->make(AiCompareRowsResolver::class);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $proposal = $resolver->resolve($table, $config, $aiConfig, $settings, $rule, $requestA);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Zero COUNT(*) queries and bounded LIMIT 4 (limit + 1) probe on Simple pagination.
        foreach ($queries as $q) {
            $sqlLower = strtolower((string) ($q['query'] ?? ''));
            $this->assertStringNotContainsString('count(', $sqlLower, 'Compare resolver must never execute COUNT(*).');
        }
        $selectSql = implode("\n", array_map(static fn (array $q): string => (string) ($q['query'] ?? ''), $queries));
        $this->assertStringContainsString('limit 4', strtolower($selectSql));

        $this->assertSame('ready', $proposal->status);
        $this->assertTrue($proposal->hasMoreMatches);
        $this->assertCount(3, $proposal->rows);
        $this->assertSame(['ORD-A2', 'ORD-A3', 'ORD-A1'], array_map(static fn ($item): string => $item->primaryLabel, $proposal->rows));

        // Preview cells NEVER include MaskedTextCell, hidden, or excluded columns; money & boolean formatted cleanly.
        $firstItem = $proposal->rows[0];
        $summaryKeys = array_column($firstItem->summaryCells, 'key');
        $this->assertNotContains('internal_secret', $summaryKeys);
        $this->assertNotContains('hidden_col', $summaryKeys);
        $this->assertNotContains('excluded_col', $summaryKeys);
        $this->assertSame([
            ['key' => 'amount_cents', 'label' => 'Amount', 'value' => '$420.00'],
        ], $firstItem->summaryCells);

        // Full serialized row matches TablePayloadSerializer masking and omits hidden column.
        $serializedCells = $firstItem->row['cells'];
        $this->assertSame('••••••••2222', $serializedCells['internal_secret']);
        $this->assertArrayNotHasKey('hidden_col', $serializedCells);
        $this->assertSame($firstItem->key, $firstItem->row['_key']);

        $payloadRow = $this->app->make(TablePayloadSerializer::class)->serializeRowModels(
            table: $table,
            config: $config,
            state: (new TableQueryState),
            models: [Order::where('order_number', 'ORD-A2')->firstOrFail()],
            request: $requestA,
        )[0];
        $this->assertSame($payloadRow['cells']['internal_secret'], $serializedCells['internal_secret']);

        // HMAC-SIV key is actor-scoped & table-scoped.
        $keyManager = $this->app->make(RowKeyEncoderManager::class);
        $encoder = $keyManager->encoder('encrypted');
        $actorScopeA = $keyManager->actorScope($requestA);
        $this->assertSame(
            Order::where('order_number', 'ORD-A2')->firstOrFail()->id,
            $encoder->decode($firstItem->key, $keyManager->tableScope($table), $keyManager->routeScope($table), $actorScopeA),
        );

        $requestOther = Request::create('/orders/ai/query', 'POST');
        $requestOther->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 999, 'team_id' => $teamB->id]));
        $this->expectException(InvalidRowKeyException::class);
        $encoder->decode($firstItem->key, $keyManager->tableScope($table), $keyManager->routeScope($table), $keyManager->actorScope($requestOther));
    }

    public function test_named_search_terms_preserve_order_dedup_handle_missing_and_fallback_when_null(): void
    {
        $team = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $otherTeam = Team::create(['name' => 'Other', 'slug' => 'other']);

        $first = Order::create(['team_id' => $team->id, 'order_number' => 'ORD-2026-0042', 'status' => 'paid', 'amount_cents' => 1200]);
        $second = Order::create(['team_id' => $team->id, 'order_number' => 'ORD-2026-0081', 'status' => 'pending', 'amount_cents' => 2400]);
        $firstDupAmbiguous = Order::create(['team_id' => $team->id, 'order_number' => 'ORD-2026-0042-REV2', 'status' => 'paid', 'amount_cents' => 900]);
        Order::create(['team_id' => $otherTeam->id, 'order_number' => 'ORD-OTHER-TEAM', 'status' => 'paid', 'amount_cents' => 5000]);

        $table = $this->makeTenantTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->compareRows(true)->excludeColumns(['excluded_col']);

        $request = Request::create('/orders/ai/query', 'POST');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 5, 'team_id' => $team->id]));

        $settings = (new AiCompareRowsSettingsResolver)->resolve($table, $config, $request);
        $this->assertNotNull($settings);

        /** @var AiCompareRowsResolver $resolver */
        $resolver = $this->app->make(AiCompareRowsResolver::class);

        $rule = new AiCompareRowsRule(
            filterState: [],
            search: null,
            searchTerms: ['ORD-2026-0081', 'ORD-2026-0042', 'ORD-OTHER-TEAM'],
            sort: [],
            tab: null,
            filterPresets: [],
            dateStart: null,
            dateEnd: null,
            datePeriod: null,
            limit: 3,
            requestedLimit: 3,
            minRows: 2,
            maxRows: 4,
            clamped: false,
            highlightDifferencesOnly: false,
            focusColumns: [],
            ruleChips: [],
        );

        $proposal = $resolver->resolve($table, $config, $aiConfig, $settings, $rule, $request);
        $this->assertSame('ready', $proposal->status);
        $this->assertSame(2, $proposal->matchedCount);
        $this->assertTrue($proposal->hasMoreMatches);
        $this->assertSame(['ORD-2026-0081', 'ORD-2026-0042'], array_map(static fn ($r): string => $r->primaryLabel, $proposal->rows));
        $this->assertSame(['ORD-2026-0081', 'ORD-2026-0042'], array_map(static fn ($r): ?string => $r->matchedTerm, $proposal->rows));
        $this->assertContains("Multiple rows matched 'ORD-2026-0042'; selected the top match.", $proposal->resolutionNotes);
        $this->assertContains("No authorized row matched 'ORD-OTHER-TEAM'.", $proposal->resolutionNotes);

        // Fewer than minRows returns status='insufficient_rows' with rows: [].
        $insufficientRule = new AiCompareRowsRule(
            filterState: [],
            search: null,
            searchTerms: ['ORD-2026-0081', 'ORD-OTHER-TEAM'],
            sort: [],
            tab: null,
            filterPresets: [],
            dateStart: null,
            dateEnd: null,
            datePeriod: null,
            limit: 2,
            requestedLimit: 2,
            minRows: 2,
            maxRows: 4,
            clamped: false,
            highlightDifferencesOnly: false,
            focusColumns: [],
            ruleChips: [],
        );
        $insufficient = $resolver->resolve($table, $config, $aiConfig, $settings, $insufficientRule, $request);
        $this->assertSame('insufficient_rows', $insufficient->status);
        $this->assertSame([], $insufficient->rows);
        $this->assertSame(1, $insufficient->matchedCount);
        $this->assertStringContainsString('Found only 1 matching row', (string) $insufficient->error);
        $this->assertSame(['No authorized row matched \'ORD-OTHER-TEAM\'.'], $insufficient->resolutionNotes);

        // When all safe summary columns are null, primary_label uses 'Row #N' and never leaks raw auto-increment ID.
        Order::query()->forceDelete();
        $idFirst = Order::create(['id' => 987, 'team_id' => $team->id, 'order_number' => '', 'status' => '', 'amount_cents' => 0, 'internal_secret' => 'SECRET-987']);
        Order::create(['id' => 988, 'team_id' => $team->id, 'order_number' => '', 'status' => '', 'amount_cents' => 0, 'internal_secret' => 'SECRET-988']);

        $nullLabelTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query()->orderBy('id');
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
                    TextColumn::make('notes'),
                ];
            }

            public function bulkActions(): array
            {
                return [CompareRowsAction::make()];
            }
        };

        $nullCfg = $nullLabelTable->resolveConfig();
        $nullSettings = (new AiCompareRowsSettingsResolver)->resolve($nullLabelTable, $nullCfg, $request);
        $this->assertNotNull($nullSettings);
        $rankedRule = new AiCompareRowsRule([], null, [], [], null, [], null, null, null, 2, 2, 2, 4, false, false, [], []);
        $nullResolved = $resolver->resolve($nullLabelTable, $nullCfg, $aiConfig, $nullSettings, $rankedRule, $request);

        $this->assertSame('Row #1', $nullResolved->rows[0]->primaryLabel);
        $this->assertSame('Row #2', $nullResolved->rows[1]->primaryLabel);
        $this->assertStringNotContainsString((string) $idFirst->id, $nullResolved->rows[0]->primaryLabel);
        $this->assertStringNotContainsString('SECRET-987', $nullResolved->rows[0]->primaryLabel);
    }
}
