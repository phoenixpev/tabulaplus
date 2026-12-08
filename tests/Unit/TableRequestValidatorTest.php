<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Enums\DatePreset;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\HasRelationFilter;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableRequestValidator;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\TestCase;

final class TableRequestValidatorTest extends TestCase
{
    public function test_validates_single_sort_shorthand_multi_sort_and_url_param_prefix(): void
    {
        $validator = $this->app->make(TableRequestValidator::class);
        $table = $this->makeTable();
        $config = $table->resolveConfig();

        // Single-sort flat shorthand (?sort=order_number&direction=desc).
        $req = Request::create('/orders', 'GET', [
            'page' => '2',
            'per_page' => '25',
            'search' => '  alice  ',
            'sort' => 'order_number',
            'direction' => 'DESC',
            'filters' => [
                'status' => 'pending',
                'is_priority' => 'true',
                'tags' => ['a', 'b'],
                'ordered_at' => ['preset' => DatePreset::Last7Days->value],
                'amount_cents' => ['min' => '10', 'max' => '100'],
                'items_rel' => ['op' => 'gte', 'count' => '2'],
            ],
        ]);

        $state = $validator->validate($table, $config, $req);
        $this->assertSame(2, $state->page);
        $this->assertSame(25, $state->perPage);
        $this->assertSame('alice', $state->search);
        $this->assertCount(1, $state->sort);
        $this->assertSame('order_number', $state->sort[0]->column);
        $this->assertSame('desc', $state->sort[0]->direction);
        $this->assertTrue($state->filters['is_priority']);
        $this->assertSame(['a', 'b'], $state->filters['tags']);

        // Prefixed multi-table isolation ignores sibling table & host params.
        $prefixedTable = $table->withUrlPrefix('orders');
        $prefixedConfig = $prefixedTable->resolveConfig();
        $multiReq = Request::create('/dashboard', 'GET', [
            'tab' => 'overview',
            'invoices' => ['page' => '9', 'search' => 'invoice-only'],
            'orders' => [
                'page' => '3',
                'per_page' => '50',
                'search' => 'order-hit',
                'filters' => ['status' => 'completed'],
            ],
        ]);

        $prefixedState = $validator->validate($prefixedTable, $prefixedConfig, $multiReq);
        $this->assertSame(3, $prefixedState->page);
        $this->assertSame(50, $prefixedState->perPage);
        $this->assertSame('order-hit', $prefixedState->search);
        $this->assertSame('completed', $prefixedState->filters['status']);
    }

    public function test_strict_api_validation_vs_lenient_stripping_and_hidden_column_rejection(): void
    {
        $validator = $this->app->make(TableRequestValidator::class);
        $table = $this->makeTable();
        $config = $table->resolveConfig();

        // Unknown filter key fails with 422 ValidationException when strict_api_validation is true.
        try {
            $validator->validate($table, $config, Request::create('/orders', 'GET', [
                'filters' => ['unknown_filter' => 'abc'],
            ]));
            $this->fail('Expected ValidationException for unknown filter.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('filters.unknown_filter', $e->errors());
        }

        // Hidden sortable column cannot be sorted.
        try {
            $validator->validate($table, $config, Request::create('/orders', 'GET', [
                'sort' => 'secret_col',
                'direction' => 'asc',
            ]));
            $this->fail('Expected ValidationException for hidden sort column.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('sort.0.column', $e->errors());
        }

        // Inverted date range and inverted number range fail validation.
        try {
            $validator->validate($table, $config, Request::create('/orders', 'GET', [
                'filters' => [
                    'ordered_at' => ['from' => '2026-12-10', 'to' => '2026-12-01'],
                    'amount_cents' => ['min' => 50, 'max' => 10],
                ],
            ]));
            $this->fail('Expected ValidationException for invalid ranges.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('filters.ordered_at', $e->errors());
            $this->assertArrayHasKey('filters.amount_cents', $e->errors());
        }

        // strictApiValidation(false) strips unknown filter keys cleanly.
        $lenientConfig = $table->resolveConfig()->strictApiValidation(false);
        $state = $validator->validate($table, $lenientConfig, Request::create('/orders', 'GET', [
            'filters' => ['unknown_filter' => 'abc', 'status' => 'pending'],
        ]));
        $this->assertArrayNotHasKey('unknown_filter', $state->filters);
        $this->assertSame('pending', $state->filters['status']);

        // Numeric and zero string filter keys are matched accurately via O(1) lookup.
        $numericFilterTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function filters(): array
            {
                return [SelectFilter::make('0')->options(['a' => 'A'])];
            }
        };
        $numCfg = $numericFilterTable->resolveConfig();
        $numState = $validator->validate($numericFilterTable, $numCfg, Request::create('/orders', 'GET', [
            'filters' => ['0' => 'a'],
        ]));
        $this->assertSame('a', $numState->filters['0']);

        try {
            $validator->validate($numericFilterTable, $numCfg, Request::create('/orders', 'GET', [
                'filters' => ['00' => 'a', '1' => 'a'],
            ]));
            $this->fail('Expected ValidationException for unknown numeric filter keys.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('filters.00', $e->errors());
            $this->assertArrayHasKey('filters.1', $e->errors());
        }
    }

    public function test_invalid_web_query_behavior_supports_fallback_redirect_and_fail(): void
    {
        $validator = $this->app->make(TableRequestValidator::class);
        $table = $this->makeTable();
        $config = $table->resolveConfig();

        $badWebRequest = Request::create('/orders', 'GET', [
            'utm_source' => 'newsletter',
            'page' => 'not-a-number',
            'per_page' => '25',
            'filters' => [
                'status' => 'bogus',
                'is_priority' => 'true',
            ],
        ]);

        // 1. 'fallback' drops invalid params while preserving valid params.
        config()->set('tabula.defaults.invalid_web_query_behavior', 'fallback');
        $fallbackState = $validator->validate($table, $config, $badWebRequest, isWebPageVisit: true);
        $this->assertSame(1, $fallbackState->page);
        $this->assertSame(25, $fallbackState->perPage);
        $this->assertNull($fallbackState->filters['status']);
        $this->assertTrue($fallbackState->filters['is_priority']);

        // 2. 'redirect' throws HttpResponseException to clean URL preserving valid & unrelated params.
        config()->set('tabula.defaults.invalid_web_query_behavior', 'redirect');
        try {
            $validator->validate($table, $config, $badWebRequest, isWebPageVisit: true);
            $this->fail('Expected HttpResponseException redirect.');
        } catch (HttpResponseException $e) {
            $response = $e->getResponse();
            $this->assertSame(302, $response->getStatusCode());
            $location = (string) $response->headers->get('Location');
            $this->assertStringContainsString('utm_source=newsletter', $location);
            $this->assertStringContainsString('per_page=25', $location);
            $this->assertStringNotContainsString('not-a-number', $location);
            $this->assertStringNotContainsString('bogus', $location);
        }

        // 3. 'fail' throws ValidationException.
        config()->set('tabula.defaults.invalid_web_query_behavior', 'fail');
        $this->expectException(ValidationException::class);
        $validator->validate($table, $config, $badWebRequest, isWebPageVisit: true);
    }

    private function makeTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable(),
                    TextColumn::make('status')->sortable(),
                    TextColumn::make('secret_col')->sortable()->visible(false),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
                    MultiSelectFilter::make('tags')->options(['a' => 'A', 'b' => 'B']),
                    BooleanFilter::make('is_priority'),
                    DateRangeFilter::make('ordered_at'),
                    NumberRangeFilter::make('amount_cents'),
                    HasRelationFilter::make('items_rel')->relation('items'),
                ];
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::auto()->maxLength(50);
            }

            public function configure(TableConfig $config): void
            {
                $config->perPageOptions([10, 25, 50])->defaultPerPage(10);
            }
        };
    }
}
