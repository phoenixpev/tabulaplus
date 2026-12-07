<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\RowAction;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\PaginationMode;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\Security\TableGuardrails;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableSecurityFuzzTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_user_states_table.php.stub',
            'create_tabula_shareable_snapshots_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }

        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);
    }

    public function test_adversarial_fuzz_blast_never_500s_leaks_sql_or_corrupts_database(): void
    {
        $alpha = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $beta = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $o1 = Order::create([
            'team_id' => $alpha->id,
            'order_number' => 'FUZZ-1',
            'status' => 'pending',
            'amount_cents' => 1000,
            'currency' => 'USD',
            'notes' => 'Protected record',
            'metadata' => ['tier' => 'gold'],
        ]);
        $o2 = Order::create([
            'team_id' => $alpha->id,
            'order_number' => 'FUZZ-2',
            'status' => 'completed',
            'amount_cents' => 2000,
            'currency' => 'USD',
            'notes' => 'Second record',
            'metadata' => ['tier' => 'silver'],
        ]);
        $betaOrder = Order::create([
            'team_id' => $beta->id,
            'order_number' => 'BETA-ONLY',
            'status' => 'pending',
            'amount_cents' => 500,
            'notes' => 'Other tenant',
        ]);

        Route::model('team', Team::class);
        Route::table('/fuzz/{team}/orders', SecurityFuzzOrdersTable::class)
            ->name('fuzz.orders')
            ->scopeBindings();
        Route::table('/fuzz-cursor/{team}/orders', CursorFuzzOrdersTable::class)
            ->name('fuzz.cursor')
            ->scopeBindings()
            ->withPage('Orders/Fuzz');
        Route::table('/fuzz-lenient/{team}/orders', LenientSecurityFuzzOrdersTable::class)
            ->name('fuzz.lenient')
            ->scopeBindings();

        $user = new GenericUser(['id' => 55, 'name' => 'FuzzTester', 'role' => 'admin']);
        $this->actingAs($user);

        // Baseline snapshot of DB records & valid keys.
        $alphaList = $this->getJson('/fuzz/alpha/orders')->assertOk();
        $alphaKey = (string) $alphaList->json('data.0._key');
        $betaKey = (string) $this->getJson('/fuzz/beta/orders')->assertOk()->json('data.0._key');

        // 1. 50 sort clauses (exceeding maxSortColumns = 3).
        $fiftySorts = [];
        for ($i = 0; $i < 50; $i++) {
            $fiftySorts[] = [
                'column' => $i % 2 === 0 ? 'order_number' : 'amount_cents',
                'direction' => $i % 2 === 0 ? 'asc' : 'desc',
            ];
        }
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?'.http_build_query(['sort' => $fiftySorts])),
            [422],
        );

        // 2. Deeply nested & oversized QueryBuilderFilter + exceeding TableGuardrails::maxFilterCount (2).
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?'.http_build_query([
                'filters' => [
                    'status' => 'pending',
                    'currency' => 'USD',
                    'is_priority' => 'true',
                ],
            ])),
            [422],
        );

        $deepRules = [
            'combinator' => 'and',
            'rules' => [[
                'combinator' => 'or',
                'rules' => [[
                    'combinator' => 'and',
                    'rules' => [[
                        'field' => 'status',
                        'operator' => 'equals',
                        'value' => 'pending',
                    ]],
                ]],
            ]],
        ];
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?'.http_build_query(['filters' => ['rules' => $deepRules]])),
            [422],
        );

        $manyRules = [
            'combinator' => 'and',
            'rules' => array_fill(0, 10, ['field' => 'status', 'operator' => 'equals', 'value' => 'pending']),
        ];
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?'.http_build_query(['filters' => ['rules' => $manyRules]])),
            [422],
        );

        // Hostile non-scalar nested arrays in QueryBuilderFilter leaves & top-level params.
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?'.http_build_query([
                'filters' => [
                    'rules' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => ['nested'], 'operator' => 'equals', 'value' => 'x'],
                        ],
                    ],
                ],
            ])),
            [422],
        );
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?'.http_build_query([
                'filters' => [
                    'rules' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'ordered_at', 'operator' => 'between', 'value' => ['2026-01-01', ['nested']]],
                        ],
                    ],
                ],
            ])),
            [422],
        );
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?'.http_build_query([
                'include' => [['nested']],
            ])),
            [200, 422],
        );

        // 3. Tampered / malformed / cross-tenant encrypted _key tokens on /set, /row/{rowKey}/details, /action.
        foreach (['tb1_tampered', 'not-encrypted-at-all', 'tb1_@@@INVALID@@@', $betaKey] as $badRowKey) {
            $this->assertSafeRejection(
                $this->postJson('/fuzz/alpha/orders/set', [
                    'operation' => 'component_interaction',
                    'row_key' => $badRowKey,
                    'column' => 'notes',
                    'interaction' => 'update',
                    'payload' => ['value' => 'pwned'],
                ]),
                [403],
            );

            $this->assertSafeRejection(
                $this->getJson('/fuzz/alpha/orders/row/'.rawurlencode($badRowKey).'/details'),
                [403],
            );

            $this->assertSafeRejection(
                $this->postJson('/fuzz/alpha/orders/action', [
                    'scope' => 'row',
                    'action' => 'touch',
                    'row_key' => $badRowKey,
                ]),
                [403],
            );

            $this->assertSafeRejection(
                $this->postJson('/fuzz/alpha/orders/action', [
                    'scope' => 'bulk',
                    'action' => 'bulk_touch',
                    'select_all_matching' => false,
                    'keys' => [$badRowKey],
                ]),
                [403],
            );

            $this->assertSafeRejection(
                $this->postJson('/fuzz/alpha/orders/export', [
                    'format' => 'csv',
                    'scope' => 'selected',
                    'columns' => ['order_number'],
                    'keys' => [$badRowKey],
                    'excluded_keys' => [],
                    'query' => [],
                ]),
                [403],
            );
        }

        // Non-scalar nested arrays in action & selection_summary keys / excluded_keys / action metadata.
        $this->assertSafeRejection(
            $this->postJson('/fuzz/alpha/orders/action', [
                'scope' => ['nested'],
                'action' => 'bulk_touch',
                'keys' => [$alphaKey],
            ]),
            [422],
        );
        $this->assertSafeRejection(
            $this->postJson('/fuzz/alpha/orders/action', [
                'scope' => 'bulk',
                'action' => 'bulk_touch',
                'keys' => [['nested' => 'array']],
            ]),
            [422],
        );
        $this->assertSafeRejection(
            $this->postJson('/fuzz/alpha/orders/set', [
                'operation' => 'selection_summary',
                'select_all_matching' => false,
                'keys' => [['nested']],
            ]),
            [422],
        );
        $this->assertSafeRejection(
            $this->postJson('/fuzz/alpha/orders/export', [
                'format' => 'csv',
                'scope' => 'selected',
                'columns' => [['nested']],
                'keys' => [['nested']],
                'excluded_keys' => [],
                'query' => ['sort' => $fiftySorts],
            ]),
            [422],
        );
        $this->assertSafeRejection(
            $this->jsonPostRaw('/fuzz/alpha/orders/export', json_encode([
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => ['filters' => ['__proto__' => 'bad']],
            ], JSON_THROW_ON_ERROR)),
            [422],
        );

        // 4. Malformed / tampered cursor tokens.
        $nonBoolCursor = rtrim(strtr(base64_encode(json_encode([
            'id' => 1,
            '_pointsToNextItems' => ['bad'],
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $wrongColCursor = (new Cursor(['non_existent_column' => 123]))->encode();

        foreach (['!!!not_a_cursor!!!', $nonBoolCursor, $wrongColCursor] as $badCursor) {
            $this->assertSafeRejection(
                $this->getJson('/fuzz-cursor/alpha/orders/data?cursor='.rawurlencode($badCursor)),
                [422],
            );

            // Web Inertia page visit recovers cleanly instead of crashing.
            $webFallback = $this->get('/fuzz-cursor/alpha/orders?cursor='.rawurlencode($badCursor), [
                'X-Inertia' => 'true',
            ]);
            $webFallback->assertOk();
            $this->assertNoSensitiveLeak($webFallback);
        }

        $this->assertSafeRejection(
            $this->getJson('/fuzz-cursor/alpha/orders/data?cursor[]=array_param'),
            [422],
        );

        // 5. SQL-injection strings in search, sort column names, filter keys, and JSON paths.
        $sqliPayloads = [
            "'; DROP TABLE orders; --",
            "1' OR '1'='1",
            'order_number); DELETE FROM orders WHERE 1=1;--',
            "metadata->tier' UNION SELECT sqlite_version()--",
        ];

        foreach ($sqliPayloads as $sqli) {
            // Search SQLi is parameterized safely (200 with 0 matches or 422), never errors or mutates.
            $searchRes = $this->getJson('/fuzz/alpha/orders?search='.rawurlencode($sqli));
            $this->assertSafeRejection($searchRes, [200, 422]);

            // Sort column SQLi -> strict 422.
            $sortRes = $this->getJson('/fuzz/alpha/orders?'.http_build_query([
                'sort' => [['column' => $sqli, 'direction' => 'asc']],
            ]));
            $this->assertSafeRejection($sortRes, [422]);

            // Filter key & JSON path SQLi -> strict 422.
            $filterRes = $this->getJson('/fuzz/alpha/orders?'.http_build_query([
                'filters' => [$sqli => 'pending'],
            ]));
            $this->assertSafeRejection($filterRes, [422]);
        }

        // JSON path SQLi inside structured search / QueryBuilderFilter.
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?search='.rawurlencode("tier:' OR 1=1--")),
            [200, 422],
        );
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?'.http_build_query([
                'filters' => [
                    'rules' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => "metadata->'tier'; DROP TABLE orders;--", 'operator' => 'equals', 'value' => 'gold'],
                        ],
                    ],
                ],
            ])),
            [422],
        );

        // 6. Prototype-pollution keys (__proto__, constructor, prototype) in filters & view/state/preferences/snapshot payloads.
        foreach (['__proto__', 'constructor', 'prototype'] as $protoKey) {
            // URL raw query string preserves __proto__ on filters and filter_presets.
            $this->assertSafeRejection(
                $this->getJson("/fuzz/alpha/orders?filters[{$protoKey}]=polluted"),
                [422],
            );
            $this->assertSafeRejection(
                $this->getJson("/fuzz-lenient/alpha/orders?filters[{$protoKey}]=polluted"),
                [422],
            );
            $this->assertSafeRejection(
                $this->getJson("/fuzz/alpha/orders?filter_presets[{$protoKey}]=polluted"),
                [422],
            );

            // JSON payloads with prototype-pollution keys sent over raw JSON body.
            $this->assertSafeRejection(
                $this->jsonPostRaw('/fuzz/alpha/orders/set', json_encode([
                    'operation' => 'save_view',
                    'name' => 'Proto View',
                    'state' => [
                        'filters' => [$protoKey => ['admin' => true]],
                    ],
                ], JSON_THROW_ON_ERROR)),
                [422],
            );
            $this->assertSafeRejection(
                $this->jsonPostRaw('/fuzz/alpha/orders/set', json_encode([
                    'operation' => 'persist_state',
                    'state' => [
                        $protoKey => ['polluted' => true],
                    ],
                ], JSON_THROW_ON_ERROR)),
                [422],
            );
            $this->assertSafeRejection(
                $this->jsonPostRaw('/fuzz/alpha/orders/set', json_encode([
                    'operation' => 'save_preferences',
                    'columns' => [
                        'visible' => ['order_number'],
                        'order' => ['order_number'],
                        'widths' => [$protoKey => 999],
                    ],
                ], JSON_THROW_ON_ERROR)),
                [422],
            );
        }

        // 7. Overflowing & negative page numbers.
        foreach (['9223372036854775807', '1e20', '-5', '0'] as $badPage) {
            $this->assertSafeRejection(
                $this->getJson('/fuzz/alpha/orders?page='.rawurlencode($badPage)),
                [422],
            );
        }
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?page[]=1'),
            [422],
        );

        // 8. Search exceeding maxSearchTerms (4) & search maxLength (64).
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?search='.rawurlencode('one two three four five')),
            [422],
        );
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?search='.str_repeat('a', 65)),
            [422],
        );

        // 8b. Non-string array params on async SelectFilter must reject cleanly with 422 (never 500).
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?filters[async_col][]=evil'),
            [422],
        );
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?'.http_build_query([
                'filters' => ['async_col' => ['nested' => ['evil']]],
            ])),
            [422],
        );
        $this->getJson('/fuzz/alpha/orders?filters[async_col]=FUZZ-1')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertSafeRejection(
            $this->getJson('/fuzz/alpha/orders?filters[async_col]=NONEXISTENT'),
            [422],
        );

        // 9. Database integrity verification after full adversarial storm.
        $this->assertSame(3, Order::count());
        $this->assertSame('FUZZ-1', $o1->fresh()->order_number);
        $this->assertSame('Protected record', $o1->fresh()->notes);
        $this->assertSame('FUZZ-2', $o2->fresh()->order_number);
        $this->assertSame('BETA-ONLY', $betaOrder->fresh()->order_number);
    }

    private function jsonPostRaw(string $uri, string $rawJson): TestResponse
    {
        return $this->call(
            'POST',
            $uri,
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            $rawJson,
        );
    }

    /**
     * @param  list<int>  $allowedStatuses
     */
    private function assertSafeRejection(TestResponse $response, array $allowedStatuses): void
    {
        $status = $response->getStatusCode();
        $this->assertNotSame(500, $status, 'Adversarial request triggered HTTP 500: '.$response->getContent());
        $this->assertContains(
            $status,
            $allowedStatuses,
            "Unexpected status {$status}: ".$response->getContent(),
        );
        $this->assertNoSensitiveLeak($response);
    }

    private function assertNoSensitiveLeak(TestResponse $response): void
    {
        $content = (string) $response->getContent();

        foreach (['SQLSTATE', 'QueryException', 'ErrorException', 'Stack trace', '.php', '/src/'] as $marker) {
            $this->assertFalse(
                stripos($content, $marker) !== false,
                "Response leaked sensitive marker [{$marker}]: {$content}",
            );
        }
    }
}

final class SecurityFuzzOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config
            ->preferenceDriver('database')
            ->allowSavedViews(true)
            ->allowMultiSort(true, maxColumns: 3)
            ->allowRowSelection()
            ->guardrails(static function (TableGuardrails $guardrails): void {
                $guardrails
                    ->maxFilterCount(2)
                    ->maxSearchTerms(4);
            });
    }

    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : 0;

        return Order::query()->where('team_id', $teamId)->orderBy('id');
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'notes', 'metadata->tier'])
            ->structured(true)
            ->maxLength(64);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
            TextColumn::make('amount_cents')->sortable(),
            TextColumn::make('currency')->sortable(),
            Column::make('notes')->component(
                EditableTextCell::make()->rules(['required', 'string', 'max:120']),
            ),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
            SelectFilter::make('async_col')->column('order_number')->optionsFromQuery(),
            BooleanFilter::make('is_priority'),
            QueryBuilderFilter::make('rules', 'Rules')
                ->maxDepth(2)
                ->maxRules(5)
                ->fields([
                    RuleField::text('status', 'Status'),
                    RuleField::date('ordered_at', 'Ordered At'),
                    RuleField::text('tier', 'Tier')->jsonPath('metadata->tier'),
                ]),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()->detail(static fn (Order $order): RowDetail => RowDetail::make($order)->heading($order->order_number));
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('touch', 'Touch')->handle(static function (Order $order): ActionResult {
                return ActionResult::success('Touched '.$order->order_number);
            }),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('bulk_touch', 'Bulk Touch')->handle(static function (Collection $rows): ActionResult {
                return ActionResult::success('Touched '.$rows->count());
            }),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->mode(ExecutionMode::Sync)
            ->formats(['csv']);
    }
}

final class CursorFuzzOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->paginationMode(PaginationMode::Cursor);
    }

    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : 0;

        return Order::query()->where('team_id', $teamId)->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }
}

final class LenientSecurityFuzzOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->strictApiValidation(false);
    }

    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : 0;

        return Order::query()->where('team_id', $teamId)->orderBy('id');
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
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
        ];
    }
}
