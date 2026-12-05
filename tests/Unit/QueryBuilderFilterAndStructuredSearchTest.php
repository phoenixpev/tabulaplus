<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\DateColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Search\SearchConfig;
use Tabula\Search\StructuredSearchParser;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class QueryBuilderFilterAndStructuredSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_query_builder_filter_executes_nested_and_or_trees_all_operators_json_paths_and_relations(): void
    {
        $vip = Customer::create(['name' => 'Alice VIP', 'email' => 'alice@example.com']);
        $regular = Customer::create(['name' => 'Bob Regular', 'email' => 'bob@example.com']);

        Order::create([
            'customer_id' => $vip->id,
            'order_number' => 'ORD-100_SPECIAL',
            'status' => 'pending',
            'amount_cents' => 25000,
            'is_priority' => true,
            'ordered_at' => '2026-11-10 12:00:00',
            'notes' => '100% rush',
            'metadata' => ['tier' => 'gold'],
        ]);
        Order::create([
            'customer_id' => $regular->id,
            'order_number' => 'ORD-200',
            'status' => 'completed',
            'amount_cents' => 7500,
            'is_priority' => false,
            'ordered_at' => '2026-11-01 12:00:00',
            'notes' => null,
            'metadata' => ['tier' => 'silver'],
        ]);
        Order::create([
            'customer_id' => $regular->id,
            'order_number' => 'ORD-300',
            'status' => 'cancelled',
            'amount_cents' => 50000,
            'is_priority' => true,
            'ordered_at' => '2026-10-15 12:00:00',
            'notes' => '',
            'metadata' => ['tier' => 'bronze'],
        ]);

        $table = new RuleAndStructuredSearchOrdersTable;
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        // Nested OR inside root AND: (is_priority == true AND (tier == 'gold' OR amount >= $400))
        // Remember amount_cents RuleField has multiplier(100), so 400 -> 40000 cents!
        $req = Request::create('/orders', 'GET', [
            'filters' => [
                'rules' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'is_priority', 'operator' => 'is_true'],
                        [
                            'combinator' => 'or',
                            'rules' => [
                                ['field' => 'tier', 'operator' => 'equals', 'value' => 'gold'],
                                ['field' => 'amount_cents', 'operator' => 'gte', 'value' => 400],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $state = $validator->validate($table, $config, $req);
        $exec = $engine->execute($table, $config, $state, $req);
        $this->assertSame(['ORD-100_SPECIAL', 'ORD-300'], $exec->result->rows->pluck('order_number')->all());

        // Test LIKE wildcard escaping ('%') + is_empty / is_not_empty + enum in / date between + relation field.
        $wildcardReq = Request::create('/orders', 'GET', [
            'filters' => [
                'rules' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'notes', 'operator' => 'contains', 'value' => '100%'],
                        ['field' => 'customer_name', 'operator' => 'starts_with', 'value' => 'Alice'],
                        ['field' => 'status', 'operator' => 'in', 'value' => ['pending', 'completed']],
                        ['field' => 'ordered_at', 'operator' => 'between', 'value' => ['from' => '2026-11-01', 'to' => '2026-11-15']],
                    ],
                ],
            ],
        ]);
        $wildcardExec = $engine->execute($table, $config, $validator->validate($table, $config, $wildcardReq), $wildcardReq);
        $this->assertSame(['ORD-100_SPECIAL'], $wildcardExec->result->rows->pluck('order_number')->all());

        // Test is_empty on text finds both NULL and '' notes (ORD-200 and ORD-300).
        $emptyNotesReq = Request::create('/orders', 'GET', [
            'filters' => [
                'rules' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'notes', 'operator' => 'is_empty'],
                    ],
                ],
            ],
        ]);
        $emptyExec = $engine->execute($table, $config, $validator->validate($table, $config, $emptyNotesReq), $emptyNotesReq);
        $this->assertSame(['ORD-200', 'ORD-300'], $emptyExec->result->rows->pluck('order_number')->all());
    }

    public function test_query_builder_filter_rejects_excessive_depth_too_many_rules_unknown_fields_and_bad_operators(): void
    {
        $table = new RuleAndStructuredSearchOrdersTable;
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);

        // Depth 3 exceeds maxDepth(2).
        $tooDeep = Request::create('/orders', 'GET', [
            'filters' => [
                'rules' => [
                    'combinator' => 'and',
                    'rules' => [
                        [
                            'combinator' => 'or',
                            'rules' => [
                                [
                                    'combinator' => 'and',
                                    'rules' => [
                                        ['field' => 'order_number', 'operator' => 'contains', 'value' => 'ORD'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        try {
            $validator->validate($table, $config, $tooDeep);
            $this->fail('Expected ValidationException for nesting depth > maxDepth.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('filters.rules', $e->errors());
        }

        // Unknown field returns 422.
        try {
            $validator->validate($table, $config, Request::create('/orders', 'GET', [
                'filters' => [
                    'rules' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'internal_secret', 'operator' => 'contains', 'value' => 'TAX'],
                        ],
                    ],
                ],
            ]));
            $this->fail('Expected ValidationException for unknown RuleField.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('filters.rules', $e->errors());
        }

        // Invalid operator for boolean field ('contains' not allowed on boolean) returns 422.
        try {
            $validator->validate($table, $config, Request::create('/orders', 'GET', [
                'filters' => [
                    'rules' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'is_priority', 'operator' => 'contains', 'value' => '1'],
                        ],
                    ],
                ],
            ]));
            $this->fail('Expected ValidationException for invalid operator.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('filters.rules', $e->errors());
        }

        // More rules than maxRules(3) in CustomMaxRules -> test > 15 on default maxRules(15).
        $sixteenRules = array_fill(0, 16, ['field' => 'order_number', 'operator' => 'contains', 'value' => 'ORD']);

        try {
            $validator->validate($table, $config, Request::create('/orders', 'GET', [
                'filters' => [
                    'rules' => [
                        'combinator' => 'and',
                        'rules' => $sixteenRules,
                    ],
                ],
            ]));
            $this->fail('Expected ValidationException for exceeding maxRules(15).');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('filters.rules', $e->errors());
        }
    }

    public function test_structured_search_parses_allowlisted_tokens_and_falls_back_safely_on_unrecognized_tokens(): void
    {
        Order::create([
            'order_number' => 'ORD-ALPHA',
            'status' => 'pending',
            'amount_cents' => 80000,
            'is_priority' => true,
            'ordered_at' => '2026-11-15 10:00:00',
            'notes' => 'Contains secret_column:foo text fallback',
        ]);
        Order::create([
            'order_number' => 'ORD-BETA',
            'status' => 'cancelled',
            'amount_cents' => 95000,
            'is_priority' => true,
            'ordered_at' => '2026-11-20 10:00:00',
            'notes' => 'Cancelled high value',
        ]);
        Order::create([
            'order_number' => 'ORD-GAMMA',
            'status' => 'pending',
            'amount_cents' => 20000,
            'is_priority' => false,
            'ordered_at' => '2026-10-01 10:00:00',
            'notes' => 'Low value order',
        ]);

        $table = new RuleAndStructuredSearchOrdersTable;
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        // Structured token query combining enum, negation, numeric > comparison, date >=, and quoted free text.
        $req = Request::create('/orders', 'GET', [
            'search' => 'status:pending -status:cancelled amount_cents:>50000 ordered_at:>=2026-11-01 "secret_column:foo"',
        ]);

        $state = $validator->validate($table, $config, $req);
        $exec = $engine->execute($table, $config, $state, $req);

        $this->assertCount(1, $exec->result->rows);
        $this->assertSame('ORD-ALPHA', $exec->result->rows->first()->order_number);

        // Parser unit verification: hidden/unknown fields fall into free_text, never structured tokens.
        $parser = new StructuredSearchParser;
        $parsed = $parser->parse(
            'status:pending secret_hidden:xyz internal_secret:999 "ORD-ALPHA"',
            [$table->columns()[0]],
            [$table->filters()[0]],
        );

        $this->assertCount(1, $parsed['tokens']);
        $this->assertSame('status', $parsed['tokens'][0]['field']);
        $this->assertStringContainsString('secret_hidden:xyz', $parsed['free_text']);
        $this->assertStringContainsString('internal_secret:999', $parsed['free_text']);
    }

    public function test_query_builder_filter_boolean_json_path_works_on_eloquent_and_query_builder(): void
    {
        Order::create(['order_number' => 'QB-BOOL-1', 'metadata' => ['is_vip' => true, 'score' => 50]]);
        Order::create(['order_number' => 'QB-BOOL-2', 'metadata' => ['is_vip' => false, 'score' => 10]]);

        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        $eloquentTable = new RuleAndStructuredSearchOrdersTable;
        $qbTable = new QueryBuilderJsonBooleanTable;

        foreach ([$eloquentTable, $qbTable] as $table) {
            $config = $table->resolveConfig();
            $req = Request::create('/orders', 'GET', [
                'filters' => [
                    'rules' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'is_vip', 'operator' => 'is_true'],
                            ['field' => 'score', 'operator' => 'gte', 'value' => 25],
                        ],
                    ],
                ],
            ]);

            $state = $validator->validate($table, $config, $req);
            $exec = $engine->execute($table, $config, $state, $req);

            $this->assertCount(1, $exec->result->rows);
            $this->assertSame('QB-BOOL-1', $exec->result->rows->first()->order_number);
        }
    }
}

final class RuleAndStructuredSearchOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->with('customer');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable()->sortable(),
            TextColumn::make('status')->searchable(),
            NumberColumn::make('amount_cents')->searchable()->sortable(),
            DateColumn::make('ordered_at')->sortable(),
            TextColumn::make('notes')->searchable(),
            TextColumn::make('secret_hidden')->searchable()->visible(false),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options([
                'pending' => 'Pending',
                'completed' => 'Completed',
                'cancelled' => 'Cancelled',
            ]),
            BooleanFilter::make('is_priority'),
            DateRangeFilter::make('ordered_at'),
            QueryBuilderFilter::make('rules', 'Advanced Rules')
                ->maxDepth(2)
                ->maxRules(15)
                ->fields([
                    RuleField::text('order_number', 'Order #'),
                    RuleField::text('notes', 'Notes'),
                    RuleField::text('customer_name', 'Customer')->column('customer.name'),
                    RuleField::text('tier', 'Tier')->jsonPath('metadata->tier'),
                    RuleField::number('score', 'Score')->jsonPath('metadata->score'),
                    RuleField::boolean('is_vip', 'VIP')->jsonPath('metadata->is_vip'),
                    RuleField::number('amount_cents', 'Amount ($)')->multiplier(100),
                    RuleField::enum('status', 'Status', ['pending' => 'Pending', 'completed' => 'Completed', 'cancelled' => 'Cancelled']),
                    RuleField::date('ordered_at', 'Order Date'),
                    RuleField::boolean('is_priority', 'Priority'),
                ]),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::auto()->structured(true);
    }
}

final class QueryBuilderJsonBooleanTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return QueryBuilderDataSource::make(DB::table('orders'));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function filters(): array
    {
        return [
            QueryBuilderFilter::make('rules', 'Rules')->fields([
                RuleField::boolean('is_vip', 'VIP')->jsonPath('metadata->is_vip'),
                RuleField::number('score', 'Score')->jsonPath('metadata->score'),
            ]),
        ];
    }
}
