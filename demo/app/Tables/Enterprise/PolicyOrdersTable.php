<?php

declare(strict_types=1);

namespace App\Tables\Enterprise;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Team;
use App\Policies\OrderPolicy;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\CreateAction;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\EditAction;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\RestoreAction;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\DetailStat;
use Tabula\Details\RowDetail;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Query\TableQueryContext;
use Tabula\Search\SearchConfig;
use Tabula\Security\TableGuardrails;
use Tabula\TableConfig;

/**
 * Policy-driven enterprise Orders table showcasing OrderPolicy, keyboard nav, guardrails, lifecycle hooks, and row-key encoders.
 *
 * @extends AbstractTable<Order>
 */
final class PolicyOrdersTable extends AbstractTable
{
    public const string HOOK_TELEMETRY_CACHE_KEY = 'tabula:demo:hook_telemetry';

    private const string HOOK_REQUEST_ATTR = 'tabula.enterprise.hooks';

    public function resolveEncoderMode(?Request $request = null): string
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();

        return $resolvedRequest?->query('encoder') === 'plain' ? 'plain' : 'encrypted';
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(OrderPolicy::class)
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('ent_policy')
            ->inertiaPropName('policyTable')
            ->routeNamePrefix('demo.enterprise')
            ->rowKeyEncoder($this->resolveEncoderMode())
            ->keyboardNavigation(true)
            ->commandPalette(true)
            ->allowMultiSort(true, maxColumns: 3)
            ->allowRowSelection(true)
            ->guardrails(static function (TableGuardrails $guardrails): void {
                $guardrails
                    ->maxExecutionMs(5000)
                    ->maxFilterCount(12)
                    ->maxSearchTerms(6)
                    ->throttle('120,1');
            })
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10)
            ->debug(true);
    }

    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query()->with(['customer', 'team']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('customer_name', 'Customer')
                ->sortable()
                ->searchable(),

            EnumColumn::make('status', 'Status')
                ->sortable()
                ->component(
                    EnumCell::make()
                        ->enum(OrderStatus::class)
                        ->colors([
                            'pending' => 'warning',
                            'processing' => 'info',
                            'completed' => 'success',
                            'cancelled' => 'danger',
                        ]),
                ),

            EnumColumn::make('category', 'Category')
                ->enum(OrderCategory::class)
                ->sortable(),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true),

            NumberColumn::make('items_count', 'Items')
                ->alignRight(),

            BooleanColumn::make('is_priority', 'VIP')
                ->jsonPath('metadata->priority_tier')
                ->sortable()
                ->value(static fn (Order $order): bool => ($order->metadata['priority_tier'] ?? 'standard') === 'vip')
                ->component(
                    ToggleCell::make()
                        ->onLabel('VIP')
                        ->offLabel('Std')
                        ->saveUsing(static function (Order $order, bool $isVip): ComponentInteractionResult {
                            $metadata = is_array($order->metadata) ? $order->metadata : [];
                            $metadata['priority_tier'] = $isVip ? 'vip' : 'standard';
                            $order->forceFill(['metadata' => $metadata])->save();

                            return ComponentInteractionResult::updated($order->fresh(['customer', 'team']) ?? $order)
                                ->message($isVip ? "Promoted {$order->order_number} to VIP." : "Set {$order->order_number} to Standard.");
                        }),
                ),

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc')
                ->format('date'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')
                ->options(OrderStatus::class),

            SelectFilter::make('category', 'Category')
                ->options(OrderCategory::class),

            BooleanFilter::make('is_priority', 'Priority')
                ->trueQuery(static function (Builder $query): void {
                    $qualified = $query->getModel()->qualifyColumn('metadata');
                    $query->where("{$qualified}->priority_tier", 'vip');
                })
                ->falseQuery(static function (Builder $query): void {
                    $qualified = $query->getModel()->qualifyColumn('metadata');
                    $query->where(static function (Builder $nested) use ($qualified): void {
                        $nested->whereNull($qualified)
                            ->orWhereNull("{$qualified}->priority_tier")
                            ->orWhere("{$qualified}->priority_tier", '!=', 'vip');
                    });
                }),

            TrashedFilter::make('trashed', 'Lifecycle'),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email'])
            ->placeholder('Search orders (max 6 terms guardrail)...');
    }

    public function headerActions(): array
    {
        return [
            CreateAction::make('create', 'New Order')
                ->fields([
                    ActionField::text('order_number', 'Order #')
                        ->placeholder('ORD-2026-9901')
                        ->required()
                        ->rules(['required', 'string', 'max:32', 'unique:orders,order_number']),

                    ActionField::text('customer_name', 'Customer Name')
                        ->required()
                        ->rules(['required', 'string', 'max:120']),

                    ActionField::text('customer_email', 'Customer Email')
                        ->required()
                        ->rules(['required', 'email', 'max:190']),

                    ActionField::select('category', 'Category', OrderCategory::class)
                        ->default(OrderCategory::Software->value)
                        ->required(),

                    ActionField::select('status', 'Status', OrderStatus::class)
                        ->default(OrderStatus::Pending->value)
                        ->required(),

                    ActionField::number('items_count', 'Items Count')
                        ->default(1)
                        ->min(1)
                        ->max(500)
                        ->required()
                        ->rules(['required', 'integer', 'min:1', 'max:500']),

                    ActionField::number('amount_cents', 'Amount (cents)')
                        ->default(25000)
                        ->min(100)
                        ->required()
                        ->rules(['required', 'integer', 'min:100']),

                    ActionField::select('currency', 'Currency', [
                        'USD' => 'USD',
                        'EUR' => 'EUR',
                        'GBP' => 'GBP',
                        'JPY' => 'JPY',
                    ])->default('USD')->required(),
                ])
                ->createUsing(static function (array $input, Request $request): Order {
                    $teamId = $request->user()?->team_id ?? Team::query()->orderBy('id')->value('id');
                    $nextSort = ((int) Order::withTrashed()->max('sort_order')) + 1;

                    /** @var Order $order */
                    $order = Order::query()->create([
                        'team_id' => $teamId,
                        'order_number' => (string) $input['order_number'],
                        'customer_name' => (string) $input['customer_name'],
                        'customer_email' => (string) $input['customer_email'],
                        'category' => (string) $input['category'],
                        'status' => (string) $input['status'],
                        'items_count' => (int) $input['items_count'],
                        'amount_cents' => (int) $input['amount_cents'],
                        'currency' => (string) ($input['currency'] ?? 'USD'),
                        'ordered_at' => now()->toImmutable(),
                        'metadata' => [
                            'priority_tier' => 'standard',
                            'channel' => 'enterprise-policy',
                        ],
                        'sort_order' => $nextSort,
                    ]);

                    return $order->fresh(['customer', 'team']) ?? $order;
                }),
        ];
    }

    public function rowActions(): array
    {
        return [
            EditAction::make('edit', 'Edit')
                ->fields([
                    ActionField::text('customer_name', 'Customer Name')
                        ->required()
                        ->rules(['required', 'string', 'max:120']),

                    ActionField::select('status', 'Status', OrderStatus::class)
                        ->required(),

                    ActionField::number('amount_cents', 'Amount (cents)')
                        ->min(100)
                        ->required()
                        ->rules(['required', 'integer', 'min:100']),

                    ActionField::textarea('notes', 'Notes')
                        ->nullable()
                        ->rules(['nullable', 'string', 'max:500']),
                ])
                ->saveUsing(static function (Order $order, array $input): ActionResult {
                    $order->forceFill($input)->save();

                    return ActionResult::success('Record updated.')
                        ->refreshRow($order->fresh(['customer', 'team']) ?? $order);
                }),

            DeleteAction::make('delete', 'Delete')
                ->undoable(true, 30),

            RestoreAction::make('restore', 'Restore'),

            ForceDeleteAction::make('force_delete', 'Force Delete'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            DeleteAction::make('bulk_delete', 'Delete Selected')
                ->undoable(true, 30),

            RestoreAction::make('bulk_restore', 'Restore Selected'),
        ];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()
            ->mode(ExpandMode::Lazy)
            ->presentation(DetailPresentation::Inline)
            ->detail(static function (RowDetail $detail, Order $order): void {
                $metadata = is_array($order->metadata) ? $order->metadata : [];

                $detail
                    ->heading("Policy Order {$order->order_number}")
                    ->stats([
                        DetailStat::make('Amount', sprintf('%s %.2f', $order->currency, $order->amount_cents / 100))
                            ->tone('info'),
                        DetailStat::make('Items', $order->items_count),
                        DetailStat::make('Status', $order->status->label()),
                    ])
                    ->keyValue([
                        'Customer' => $order->customer_name,
                        'Email' => $order->customer_email,
                        'Team' => $order->team?->name ?? 'Unassigned',
                        'Priority Tier' => (string) ($metadata['priority_tier'] ?? 'standard'),
                        'Ordered At' => $order->ordered_at?->toIso8601String() ?? '—',
                        'Notes' => $order->notes ?? '—',
                    ], heading: 'Policy & Row Metadata');
            });
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->filename('enterprise-orders');
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->detectEncodingAndDelimiter(true)
            ->withTemplateExampleRow(true)
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order Number')
                    ->required()
                    ->rules(['required', 'string', 'max:32'])
                    ->example('ORD-2026-9902'),

                ImportColumn::make('customer_name', 'Customer Name')
                    ->required()
                    ->rules(['required', 'string', 'max:120'])
                    ->example('Grace Hopper'),

                ImportColumn::make('customer_email', 'Customer Email')
                    ->required()
                    ->rules(['required', 'email', 'max:190'])
                    ->example('grace@cobol.test'),

                ImportColumn::make('category', 'Category')
                    ->default(OrderCategory::Software->value)
                    ->required()
                    ->rules(['required', 'string', Rule::in(OrderCategory::values())])
                    ->example(OrderCategory::Software->value),

                ImportColumn::make('status', 'Status')
                    ->default(OrderStatus::Pending->value)
                    ->required()
                    ->rules(['required', 'string', Rule::in(OrderStatus::values())])
                    ->example(OrderStatus::Pending->value),

                ImportColumn::make('items_count', 'Items Count')
                    ->default(1)
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v)
                    ->rules(['required', 'integer', 'min:1', 'max:1000'])
                    ->example(2),

                ImportColumn::make('amount_cents', 'Amount Cents')
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v)
                    ->rules(['required', 'integer', 'min:100'])
                    ->example(35000),

                ImportColumn::make('currency', 'Currency')
                    ->default('USD')
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_string($v) ? strtoupper(trim($v)) : $v)
                    ->rules(['required', 'string', Rule::in(['USD', 'EUR', 'GBP', 'JPY', 'KWD'])])
                    ->example('USD'),
            ])
            ->handleRow(static function (array $attributes, Request $request, ?Order $existing): void {
                $orderNumber = trim((string) $attributes['order_number']);
                $teamId = $request->user()?->team_id ?? Team::query()->orderBy('id')->value('id');
                $target = $existing ?? Order::withTrashed()->where('order_number', $orderNumber)->first();

                if ($target instanceof Order) {
                    if ($target->trashed()) {
                        $target->restore();
                    }

                    $target->forceFill([
                        'customer_name' => (string) $attributes['customer_name'],
                        'customer_email' => (string) $attributes['customer_email'],
                        'category' => (string) $attributes['category'],
                        'status' => (string) $attributes['status'],
                        'items_count' => (int) $attributes['items_count'],
                        'amount_cents' => (int) $attributes['amount_cents'],
                        'currency' => (string) ($attributes['currency'] ?? 'USD'),
                    ])->save();

                    return;
                }

                Order::query()->create([
                    'team_id' => $teamId,
                    'order_number' => $orderNumber,
                    'customer_name' => (string) $attributes['customer_name'],
                    'customer_email' => (string) $attributes['customer_email'],
                    'category' => (string) $attributes['category'],
                    'status' => (string) $attributes['status'],
                    'items_count' => (int) $attributes['items_count'],
                    'amount_cents' => (int) $attributes['amount_cents'],
                    'currency' => (string) ($attributes['currency'] ?? 'USD'),
                    'ordered_at' => now()->toImmutable(),
                    'metadata' => [
                        'priority_tier' => 'standard',
                        'channel' => 'enterprise-import',
                    ],
                    'sort_order' => ((int) Order::withTrashed()->max('sort_order')) + 1,
                ]);
            });
    }

    /**
     * @param  Builder<Order>  $query
     */
    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        $activeFilters = count($context->state->filters);

        $telemetry = [
            'hooks_executed' => ['beforeQuery'],
            'last_run_at' => now()->toIso8601String(),
            'last_endpoint' => $context->endpoint,
            'before_query_filters' => $activeFilters,
            'page_row_count' => 0,
            'page_total_cents' => 0,
            'updatable_rows_in_page' => 0,
            'request_hooks' => [
                [
                    'hook' => 'beforeQuery',
                    'detail' => sprintf(
                        'Endpoint [%s] prepared query with %d active filter(s)',
                        $context->endpoint,
                        $activeFilters,
                    ),
                ],
            ],
        ];

        $this->persistHookTelemetry($context->request, $telemetry);
    }

    /**
     * @param  Collection<int, Order>  $pageModels
     * @return array<string, mixed>
     */
    public function afterPaginate(Collection $pageModels, TableQueryContext $context): array
    {
        $rowCount = $pageModels->count();
        $totalCents = (int) $pageModels->sum(static fn (Order $order): int => (int) $order->amount_cents);

        $telemetry = $this->readRequestTelemetry($context->request);
        $telemetry['page_row_count'] = $rowCount;
        $telemetry['page_total_cents'] = $totalCents;
        $telemetry = $this->appendHookTrace(
            $telemetry,
            'afterPaginate',
            sprintf('Hydrated %d page row(s) totaling %d cents', $rowCount, $totalCents),
        );

        $this->persistHookTelemetry($context->request, $telemetry);

        return [
            'page_row_count' => $rowCount,
            'page_total_cents' => $totalCents,
        ];
    }

    /**
     * @param  Collection<int, Order>  $pageModels
     */
    public function authorizeMany(Collection $pageModels, Request $request): void
    {
        $updatableCount = 0;
        $gate = Gate::forUser($request->user());

        foreach ($pageModels as $order) {
            if ($gate->allows('update', $order)) {
                $updatableCount++;
            }
        }

        $telemetry = $this->readRequestTelemetry($request);
        $telemetry['updatable_rows_in_page'] = $updatableCount;
        $telemetry = $this->appendHookTrace(
            $telemetry,
            'authorizeMany',
            sprintf('Batch-checked update ability across %d/%d page row(s)', $updatableCount, $pageModels->count()),
        );

        $this->persistHookTelemetry($request, $telemetry);
    }

    /**
     * @param  array<string, mixed>  $serializedRow
     * @param  Order  $row
     * @return array<string, mixed>
     */
    public function transformRow(array $serializedRow, mixed $row, TableQueryContext $context): array
    {
        if ($context->endpoint !== 'set') {
            $telemetry = $this->readRequestTelemetry($context->request);

            if (! in_array('transformRow', $telemetry['hooks_executed'], true)) {
                $telemetry = $this->appendHookTrace(
                    $telemetry,
                    'transformRow',
                    sprintf('Annotated row meta.lifecycle_hooks (encoder: %s)', $context->config->getRowKeyEncoder()),
                );
                $this->persistHookTelemetry($context->request, $telemetry);
            }
        }

        $meta = is_array($serializedRow['meta'] ?? null) ? $serializedRow['meta'] : [];
        $meta['lifecycle_hooks'] = [
            'beforeQuery' => true,
            'afterPaginate' => true,
            'authorizeMany' => true,
            'transformRow' => true,
            'page_row_count' => (int) $context->pageData('page_row_count', 0),
            'page_total_cents' => (int) $context->pageData('page_total_cents', 0),
            'encoder_mode' => $context->config->getRowKeyEncoder(),
        ];
        $serializedRow['meta'] = $meta;

        return $serializedRow;
    }

    /**
     * Return the latest lifecycle hook telemetry snapshot for the current request or cache.
     *
     * @return array{
     *     hooks_executed: list<string>,
     *     last_run_at: string|null,
     *     last_endpoint: string|null,
     *     before_query_filters: int,
     *     page_row_count: int,
     *     page_total_cents: int,
     *     updatable_rows_in_page: int,
     *     request_hooks: list<array{hook: string, detail: string}>,
     * }
     */
    public static function hookTelemetry(?Request $request = null): array
    {
        $fromRequest = $request?->attributes->get(self::HOOK_REQUEST_ATTR);

        if (is_array($fromRequest)) {
            return $fromRequest;
        }

        $fromCache = Cache::get(self::HOOK_TELEMETRY_CACHE_KEY);

        if (is_array($fromCache)) {
            return $fromCache;
        }

        return self::defaultTelemetry();
    }

    /**
     * @return array{
     *     hooks_executed: list<string>,
     *     last_run_at: string|null,
     *     last_endpoint: string|null,
     *     before_query_filters: int,
     *     page_row_count: int,
     *     page_total_cents: int,
     *     updatable_rows_in_page: int,
     *     request_hooks: list<array{hook: string, detail: string}>,
     * }
     */
    private static function defaultTelemetry(): array
    {
        return [
            'hooks_executed' => [],
            'last_run_at' => null,
            'last_endpoint' => null,
            'before_query_filters' => 0,
            'page_row_count' => 0,
            'page_total_cents' => 0,
            'updatable_rows_in_page' => 0,
            'request_hooks' => [],
        ];
    }

    /**
     * @return array{
     *     hooks_executed: list<string>,
     *     last_run_at: string|null,
     *     last_endpoint: string|null,
     *     before_query_filters: int,
     *     page_row_count: int,
     *     page_total_cents: int,
     *     updatable_rows_in_page: int,
     *     request_hooks: list<array{hook: string, detail: string}>,
     * }
     */
    private function readRequestTelemetry(Request $request): array
    {
        $existing = $request->attributes->get(self::HOOK_REQUEST_ATTR);

        return is_array($existing) ? $existing : self::defaultTelemetry();
    }

    /**
     * @param  array{
     *     hooks_executed: list<string>,
     *     last_run_at: string|null,
     *     last_endpoint: string|null,
     *     before_query_filters: int,
     *     page_row_count: int,
     *     page_total_cents: int,
     *     updatable_rows_in_page: int,
     *     request_hooks: list<array{hook: string, detail: string}>,
     * }  $telemetry
     * @return array{
     *     hooks_executed: list<string>,
     *     last_run_at: string|null,
     *     last_endpoint: string|null,
     *     before_query_filters: int,
     *     page_row_count: int,
     *     page_total_cents: int,
     *     updatable_rows_in_page: int,
     *     request_hooks: list<array{hook: string, detail: string}>,
     * }
     */
    private function appendHookTrace(array $telemetry, string $hook, string $detail): array
    {
        if (! in_array($hook, $telemetry['hooks_executed'], true)) {
            $telemetry['hooks_executed'][] = $hook;
        }

        $telemetry['request_hooks'] = array_values(array_filter(
            $telemetry['request_hooks'],
            static fn (array $entry): bool => $entry['hook'] !== $hook,
        ));
        $telemetry['request_hooks'][] = [
            'hook' => $hook,
            'detail' => $detail,
        ];

        return $telemetry;
    }

    /**
     * @param  array<string, mixed>  $telemetry
     */
    private function persistHookTelemetry(Request $request, array $telemetry): void
    {
        $request->attributes->set(self::HOOK_REQUEST_ATTR, $telemetry);
        Cache::put(self::HOOK_TELEMETRY_CACHE_KEY, $telemetry, now()->addHours(6));
    }

    private function resolveCurrentRequest(): ?Request
    {
        $container = Container::getInstance();

        if (! $container->bound('request')) {
            return null;
        }

        $request = $container->make('request');

        return $request instanceof Request ? $request : null;
    }
}
