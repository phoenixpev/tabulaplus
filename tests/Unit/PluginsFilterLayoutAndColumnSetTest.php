<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\RestoreAction;
use Tabula\Columns\ColumnSet;
use Tabula\Columns\DateColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\TablePlugin;
use Tabula\Enums\FilterLayout;
use Tabula\Filters\TrashedFilter;
use Tabula\Plugins\SoftDeletesPlugin;
use Tabula\Plugins\TimestampsPlugin;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class PluginsFilterLayoutAndColumnSetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_soft_deletes_and_timestamps_plugins_compose_without_duplicating_keys(): void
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
                    // Pre-existing created_at should not be duplicated by TimestampsPlugin.
                    DateColumn::make('created_at', 'Ordered Created'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->use(
                    new SoftDeletesPlugin,
                    new TimestampsPlugin,
                );
            }
        };

        $config = $table->resolveConfig();
        $request = Request::create('/orders');
        $builder = TableBuilder::resolve($table, $config, $request);

        $columnKeys = array_map(static fn ($col): string => $col->getKey(), $builder->columns());
        $this->assertSame(['order_number', 'created_at', 'updated_at'], $columnKeys);
        $this->assertSame('Ordered Created', $builder->columns()[1]->getLabel());

        $filterKeys = array_map(static fn ($filter): string => $filter->getKey(), $builder->filters());
        $this->assertSame(['trashed'], $filterKeys);
        $this->assertInstanceOf(TrashedFilter::class, $builder->filters()[0]);

        $rowActionKeys = array_map(static fn ($action): string => $action->getKey(), $builder->rowActions());
        $this->assertSame(['restore', 'force_delete'], $rowActionKeys);
        $this->assertInstanceOf(RestoreAction::class, $builder->rowActions()[0]);
        $this->assertInstanceOf(ForceDeleteAction::class, $builder->rowActions()[1]);

        $bulkActionKeys = array_map(static fn ($action): string => $action->getKey(), $builder->bulkActions());
        $this->assertSame(['restore', 'force_delete'], $bulkActionKeys);
    }

    public function test_global_config_plugins_filter_layout_and_column_sets_serialize_to_schema(): void
    {
        Order::create(['order_number' => 'ORD-PLG-1']);

        $globalPlugin = new class implements TablePlugin
        {
            public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void
            {
                $builder->addColumn(TextColumn::make('plugin_col', 'Plugin Col'));
                $builder->addColumnSet(ColumnSet::make('plugin_set', 'Plugin Set', ['order_number', 'plugin_col']));
            }
        };

        config()->set('tabula.plugins', [$globalPlugin]);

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
                    TextColumn::make('amount_cents'),
                    TextColumn::make('secret_col')->visible(static fn (Request $req): bool => $req->query('admin') === '1'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->filterLayout(FilterLayout::Sidebar)
                    ->columnSets([
                        ColumnSet::make('finance', 'Finance', ['order_number', 'amount_cents', 'secret_col']),
                        ColumnSet::make('admin_only', 'Admin Only', ['secret_col'])
                            ->visible(static fn (Request $req): bool => $req->query('admin') === '1'),
                    ]);
            }
        };

        $config = $table->resolveConfig();
        $state = new TableQueryState(now: '2026-12-05T00:00:00Z', timezone: 'UTC');

        $guestReq = Request::create('/orders');
        $execution = $this->app->make(TableQueryEngine::class)->execute($table, $config, $state, $guestReq);
        $payload = $this->app->make(TablePayloadSerializer::class)->serialize($table, $config, $state, $execution, $guestReq);

        $this->assertSame('sidebar', $payload['schema']['filter_layout']);
        $this->assertCount(2, $payload['schema']['column_sets']);
        $this->assertSame('finance', $payload['schema']['column_sets'][0]['key']);
        // secret_col is hidden for non-admin, so pruned from ColumnSet columns, and admin_only set is omitted!
        $this->assertSame(['order_number', 'amount_cents'], $payload['schema']['column_sets'][0]['columns']);
        $this->assertSame('plugin_set', $payload['schema']['column_sets'][1]['key']);
        $this->assertSame(['order_number', 'plugin_col'], $payload['schema']['column_sets'][1]['columns']);

        // Admin request sees secret_col and admin_only column set.
        $adminReq = Request::create('/orders', 'GET', ['admin' => '1']);
        $adminExecution = $this->app->make(TableQueryEngine::class)->execute($table, $config, $state, $adminReq);
        $adminPayload = $this->app->make(TablePayloadSerializer::class)->serialize($table, $config, $state, $adminExecution, $adminReq);
        $this->assertCount(3, $adminPayload['schema']['column_sets']);
        $this->assertSame(['order_number', 'amount_cents', 'secret_col'], $adminPayload['schema']['column_sets'][0]['columns']);
    }
}
