<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiRowPinResolver;
use Tabula\Ai\DTO\AiRowPinRule;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryState;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Sorting\SortClause;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiRowPinResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    private function makeOrdersTable(?int $teamId = null, ?array $summaryColumns = null): AbstractTable
    {
        return new class($teamId, $summaryColumns) extends AbstractTable
        {
            /**
             * @param  list<string>|null  $summaryColumns
             */
            public function __construct(
                private readonly ?int $teamId,
                private readonly ?array $summaryColumns,
            ) {}

            public function query(): Builder
            {
                $q = Order::query();

                if ($this->teamId !== null) {
                    $q->where('team_id', $this->teamId);
                }

                return $q;
            }

            public function configure(TableConfig $config): void
            {
                $ai = AiConfig::make()
                    ->query(true)
                    ->pinRows(true, maxRows: 10)
                    ->excludeColumns(['notes']);

                if ($this->summaryColumns !== null) {
                    $ai->pinRowSummaryColumns($this->summaryColumns);
                }

                $config->allowRowPinning()->ai($ai);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
                    TextColumn::make('hidden_col', 'Hidden')->visible(false),
                    TextColumn::make('notes', 'Notes'),
                    TextColumn::make('act_btn', 'Action')->component(ActionButtonCell::make()->label('Run')),
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    TextColumn::make('status', 'Status')->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                    TextColumn::make('currency', 'Currency'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options([
                        'paid' => 'Paid',
                        'pending' => 'Pending',
                    ]),
                ];
            }
        };
    }

    public function test_pin_resolution_executes_bounded_simple_query_without_count_and_strips_sensitive_preview_labels(): void
    {
        $teamA = Team::create(['name' => 'Team A', 'slug' => 'team-a']);
        $teamB = Team::create(['name' => 'Team B', 'slug' => 'team-b']);

        for ($i = 1; $i <= 8; $i++) {
            Order::create([
                'team_id' => $teamA->id,
                'order_number' => "ORD-A{$i}",
                'status' => 'paid',
                'amount_cents' => $i * 1000,
                'currency' => 'USD',
                'notes' => "EXCLUDED_NOTE_{$i}",
                'internal_secret' => "SECRET_SSN_{$i}",
            ]);
        }

        Order::create([
            'team_id' => $teamB->id,
            'order_number' => 'ORD-B999',
            'status' => 'paid',
            'amount_cents' => 999999,
            'currency' => 'USD',
            'internal_secret' => 'SECRET_B',
        ]);

        // Even if developer mistakenly lists MaskedTextCell / hidden / excluded columns, resolver MUST strip them!
        $table = $this->makeOrdersTable(
            teamId: $teamA->id,
            summaryColumns: ['internal_secret', 'hidden_col', 'notes', 'order_number', 'status', 'amount_cents'],
        );
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);
        $request = Request::create('/orders/ai/query', 'POST');

        $rule = new AiRowPinRule(
            unpin: false,
            unpinAll: false,
            position: 'top',
            limit: 5,
            requestedLimit: 5,
            clamped: false,
            rulePatch: [
                'filter_state' => ['status' => 'paid'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
            ],
            validatedQueryState: new TableQueryState(
                page: 1,
                perPage: 5,
                sort: [new SortClause('amount_cents', 'desc')],
                filters: ['status' => 'paid'],
            ),
            ruleChips: [],
        );

        /** @var AiRowPinResolver $resolver */
        $resolver = $this->app->make(AiRowPinResolver::class);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $proposal = $resolver->resolve($table, $config, $aiConfig, $rule, $request);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $sqlStrings = array_map(static fn (array $q): string => strtolower((string) ($q['query'] ?? '')), $queries);

        foreach ($sqlStrings as $sql) {
            $this->assertStringNotContainsString('count(', $sql, 'Row pin resolver must never run COUNT(*) queries.');
        }

        $this->assertNotEmpty($sqlStrings);
        $this->assertStringContainsString('limit 6', $sqlStrings[0]);

        $this->assertSame(5, $proposal->matchedCount);
        $this->assertTrue($proposal->hasMoreMatches);
        $this->assertSame(10, $proposal->maxRows);
        $this->assertCount(5, $proposal->rows);

        $first = $proposal->rows[0];
        $this->assertStringStartsWith('tb1_', $first->key);
        $this->assertSame('ORD-A8', $first->primaryLabel);
        $this->assertNull($first->currentPin);
        $this->assertIsArray($first->row);
        $this->assertSame($first->key, $first->row['_key']);

        $summaryKeys = array_column($first->summaryCells, 'key');
        $this->assertSame(['status', 'amount_cents'], $summaryKeys);
        $this->assertNotContains('internal_secret', $summaryKeys);
        $this->assertNotContains('hidden_col', $summaryKeys);
        $this->assertNotContains('notes', $summaryKeys);

        foreach ($proposal->rows as $item) {
            $previewJson = json_encode([
                'primary_label' => $item->primaryLabel,
                'summary_cells' => $item->summaryCells,
            ], JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('SECRET_SSN', $previewJson);
            $this->assertStringNotContainsString('EXCLUDED_NOTE', $previewJson);
        }

        $serialized = json_encode($proposal->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('SECRET_SSN', $serialized);
        $this->assertStringNotContainsString('ORD-B999', $serialized);
    }

    public function test_primary_label_falls_back_to_index_and_never_raw_primary_key_when_no_safe_columns_have_values(): void
    {
        Order::create([
            'order_number' => '',
            'status' => '',
            'amount_cents' => 0,
            'internal_secret' => 'TOP-SECRET-99',
        ]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->allowRowPinning()->ai(
                    AiConfig::make()
                        ->pinRows(true)
                        ->pinRowSummaryColumns(['internal_secret']),
                );
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
                    TextColumn::make('notes')->value(static fn (): ?string => null),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);
        $request = Request::create('/orders/ai/query', 'POST');

        $rule = new AiRowPinRule(
            unpin: false,
            unpinAll: false,
            position: 'top',
            limit: 5,
            requestedLimit: 5,
            clamped: false,
            rulePatch: ['sort' => [['column' => 'id', 'direction' => 'asc']]],
            validatedQueryState: new TableQueryState(page: 1, perPage: 5),
            ruleChips: [],
        );

        /** @var AiRowPinResolver $resolver */
        $resolver = $this->app->make(AiRowPinResolver::class);
        $proposal = $resolver->resolve($table, $config, $aiConfig, $rule, $request);

        $this->assertCount(1, $proposal->rows);
        $this->assertSame('Row #1', $proposal->rows[0]->primaryLabel);
        $this->assertSame([], $proposal->rows[0]->summaryCells);
    }

    public function test_unpin_decodes_tokens_drops_forged_and_cross_actor_tokens_and_filters_by_band_and_criteria(): void
    {
        config()->set('tabula.security.bind_row_keys_to_user', true);

        $teamA = Team::create(['name' => 'Team A', 'slug' => 'team-a']);
        $teamB = Team::create(['name' => 'Team B', 'slug' => 'team-b']);

        $paidTop = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-PAID-TOP', 'status' => 'paid', 'amount_cents' => 3000]);
        $pendingTop = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-PEND-TOP', 'status' => 'pending', 'amount_cents' => 2000]);
        $paidBottom = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-PAID-BOT', 'status' => 'paid', 'amount_cents' => 1000]);
        $unpinnedPaid = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-UNPINNED', 'status' => 'paid', 'amount_cents' => 5000]);
        $tenantBOrder = Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-TENANT-B', 'status' => 'paid', 'amount_cents' => 9000]);

        $actor1 = new GenericUser(['id' => 10]);
        $actor2 = new GenericUser(['id' => 20]);

        $req1 = Request::create('/orders/ai/query', 'POST');
        $req1->setUserResolver(static fn (): GenericUser => $actor1);
        $req2 = Request::create('/orders/ai/query', 'POST');
        $req2->setUserResolver(static fn (): GenericUser => $actor2);

        $table = $this->makeOrdersTable(teamId: $teamA->id);
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);

        /** @var RowKeyEncoderManager $encoders */
        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $encoder = $encoders->encoder($config->getRowKeyEncoder());
        $tScope = $encoders->tableScope($table);
        $rScope = $encoders->routeScope($table);
        $a1Scope = $encoders->actorScope($req1);
        $a2Scope = $encoders->actorScope($req2);

        $tokPaidTop = $encoder->encode($paidTop->id, $tScope, $rScope, $a1Scope);
        $tokPendingTop = $encoder->encode($pendingTop->id, $tScope, $rScope, $a1Scope);
        $tokPaidBottom = $encoder->encode($paidBottom->id, $tScope, $rScope, $a1Scope);
        $tokTenantB = $encoder->encode($tenantBOrder->id, $tScope, $rScope, $a1Scope);
        $tokActor2 = $encoder->encode($unpinnedPaid->id, $tScope, $rScope, $a2Scope);
        $tokTampered = 'tb1_tampered_invalid_token_xyz';

        /** @var AiRowPinResolver $resolver */
        $resolver = $this->app->make(AiRowPinResolver::class);

        // 1) Empty pinned_rows triggers 0 SQL queries.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $emptyRes = $resolver->resolve(
            $table,
            $config,
            $aiConfig,
            new AiRowPinRule(true, true, null, 10, 10, false, [], new TableQueryState, []),
            $req1,
            ['top' => [], 'bottom' => []],
        );
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame(0, $emptyRes->matchedCount);

        // 2) Unpin paid orders across both bands, ignoring tampered, cross-actor, and cross-tenant tokens.
        $filteredUnpin = $resolver->resolve(
            $table,
            $config,
            $aiConfig,
            new AiRowPinRule(
                unpin: true,
                unpinAll: false,
                position: null,
                limit: 10,
                requestedLimit: 10,
                clamped: false,
                rulePatch: ['filter_state' => ['status' => 'paid']],
                validatedQueryState: new TableQueryState(page: 1, perPage: 10, filters: ['status' => 'paid']),
                ruleChips: [],
            ),
            $req1,
            [
                'top' => [$tokPaidTop, $tokPendingTop, $tokTampered, $tokActor2],
                'bottom' => [$tokPaidBottom, $tokTenantB],
            ],
        );

        $this->assertSame(2, $filteredUnpin->matchedCount);
        $keys = array_map(static fn ($item): string => $item->key, $filteredUnpin->rows);
        $this->assertSame([$tokPaidTop, $tokPaidBottom], $keys);
        $this->assertSame('top', $filteredUnpin->rows[0]->currentPin);
        $this->assertSame('bottom', $filteredUnpin->rows[1]->currentPin);
        $this->assertNull($filteredUnpin->rows[0]->row);

        // 3) Unpin all in bottom band only returns bottom rows.
        $bottomUnpin = $resolver->resolve(
            $table,
            $config,
            $aiConfig,
            new AiRowPinRule(true, true, 'bottom', 10, 10, false, [], new TableQueryState, []),
            $req1,
            [
                'top' => [$tokPaidTop, $tokPendingTop],
                'bottom' => [$tokPaidBottom],
            ],
        );

        $this->assertSame(1, $bottomUnpin->matchedCount);
        $this->assertSame($tokPaidBottom, $bottomUnpin->rows[0]->key);
        $this->assertSame('bottom', $bottomUnpin->rows[0]->currentPin);
    }

    public function test_unpin_custom_datasource_cursor_fallback(): void
    {
        $dsTable = new class extends AbstractTable
        {
            public function dataSource(): DataSource
            {
                return new class implements DataSource
                {
                    public function capabilities(): DataSourceCapabilities
                    {
                        return new DataSourceCapabilities(cursorPagination: false);
                    }

                    public function execute(object $context): DataSourceResult
                    {
                        return new DataSourceResult(new Collection, PaginationMode::Offset);
                    }

                    public function findRow(string $rowKey, object $context): mixed
                    {
                        return null;
                    }

                    public function cursor(object $context): iterable
                    {
                        return [
                            ['id' => 1, 'order_number' => 'EXT-1'],
                            ['id' => 2, 'order_number' => 'EXT-2'],
                            ['id' => 3, 'order_number' => 'EXT-3'],
                        ];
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
            }

            public function configure(TableConfig $config): void
            {
                $config->allowRowPinning()->ai(AiConfig::make()->pinRows(true));
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }
        };

        $config = $dsTable->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);
        $request = Request::create('/ext/ai/query', 'POST');

        /** @var RowKeyEncoderManager $encoders */
        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $encoder = $encoders->encoder($config->getRowKeyEncoder());
        $tok2 = $encoder->encode(2, $encoders->tableScope($dsTable), $encoders->routeScope($dsTable), $encoders->actorScope($request));

        /** @var AiRowPinResolver $resolver */
        $resolver = $this->app->make(AiRowPinResolver::class);
        $proposal = $resolver->resolve(
            $dsTable,
            $config,
            $aiConfig,
            new AiRowPinRule(true, true, null, 10, 10, false, [], new TableQueryState, []),
            $request,
            ['top' => [$tok2], 'bottom' => []],
        );

        $this->assertSame(1, $proposal->matchedCount);
        $this->assertSame($tok2, $proposal->rows[0]->key);
        $this->assertSame('EXT-2', $proposal->rows[0]->primaryLabel);
        $this->assertNull($proposal->rows[0]->row);
    }
}
