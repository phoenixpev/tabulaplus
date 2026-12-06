<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\Team;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\ColumnSet;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\FilterLayout;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Views\PresetView;

/**
 * Showcase table for ColumnSets, Preset/Saved/Locked Views, ShareableSnapshots, switchable FilterLayouts, CSV Export, and tenant-scoped Import.
 *
 * @extends AbstractTable<Order>
 */
final class ViewsAndIoOrdersTable extends AbstractTable
{
    public const SESSION_KEY = 'tabula_demo.filter_layout';

    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query()->with(['team', 'customer']);
    }

    public function resolveFilterLayout(?Request $request = null): FilterLayout
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $raw = $resolvedRequest?->query('filter_layout');
        $fromQuery = is_string($raw) ? FilterLayout::tryFrom($raw) : null;

        if ($fromQuery !== null) {
            if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
                $resolvedRequest->session()->put(self::SESSION_KEY, $fromQuery->value);
            }

            return $fromQuery;
        }

        if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
            $stored = $resolvedRequest->session()->get(self::SESSION_KEY);
            $fromSession = is_string($stored) ? FilterLayout::tryFrom($stored) : null;

            if ($fromSession !== null) {
                return $fromSession;
            }
        }

        return FilterLayout::Toolbar;
    }

    public function configure(TableConfig $config): void
    {
        $request = $this->resolveCurrentRequest();

        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('orders')
            ->inertiaPropName('viewsOrdersTable')
            ->routeNamePrefix('demo.views-and-io')
            ->allowGuestMutations()
            ->filterLayout($this->resolveFilterLayout($request))
            ->allowSavedViews(enabled: true, allowShared: true)
            ->preferenceDriver('database')
            ->manageLockedViews(static fn (Request $req): bool => $req->user()?->role === UserRole::Admin)
            ->shareableSnapshots(enabled: true, ttlDays: 30)
            ->allowColumnResizing(true)
            ->allowColumnOrdering(true)
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email', 'notes'])
            ->placeholder('Search orders by #, customer, or notes...');
    }

    public function columnSets(): array
    {
        return [
            ColumnSet::make('operations', 'Operations', [
                'order_number',
                'customer_name',
                'status',
                'category',
                'items_count',
                'ordered_at',
            ]),

            ColumnSet::make('finance', 'Finance', [
                'order_number',
                'customer_name',
                'status',
                'amount_cents',
                'currency',
                'ordered_at',
            ]),

            ColumnSet::make('fulfillment', 'Fulfillment', [
                'order_number',
                'customer_name',
                'items_count',
                'shipped_at',
                'ordered_at',
                'notes',
            ]),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('active_pipeline', 'Active Pipeline')
                ->group('Team Workflows')
                ->filters(['status' => OrderStatus::Processing->value])
                ->sort([['column' => 'ordered_at', 'direction' => 'desc']])
                ->pinned(true)
                ->default(true),

            PresetView::make('high_value_usd', 'High-Value USD')
                ->group('Finance')
                ->filters([
                    'currency' => 'USD',
                    'amount_cents' => ['min' => 1000],
                ])
                ->sort([['column' => 'amount_cents', 'direction' => 'desc']]),

            PresetView::make('unshipped_backlog', 'Unshipped Backlog')
                ->group('Fulfillment')
                ->filters(['is_shipped' => 'false'])
                ->sort([['column' => 'ordered_at', 'direction' => 'asc']]),
        ];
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

            BadgeColumn::make('status', 'Status')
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

            TextColumn::make('category', 'Category')
                ->sortable()
                ->component(EnumCell::make()->enum(OrderCategory::class)),

            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->unindexedOk()
                ->alignRight(),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true),

            TextColumn::make('currency', 'Currency')
                ->sortable(),

            DateColumn::make('shipped_at', 'Shipped')
                ->sortable()
                ->unindexedOk()
                ->nulls(NullsPosition::Last)
                ->format('date'),

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc')
                ->format('date'),

            TextColumn::make('notes', 'Notes')
                ->sortable()
                ->unindexedOk()
                ->component(TruncatedTextCell::make()->maxLength(36)->expandable(true)),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')
                ->options(OrderStatus::options()),

            SelectFilter::make('category', 'Category')
                ->options(OrderCategory::options()),

            SelectFilter::make('currency', 'Currency')
                ->options([
                    'USD' => 'USD',
                    'EUR' => 'EUR',
                    'JPY' => 'JPY',
                    'KWD' => 'KWD',
                ]),

            BooleanFilter::make('is_shipped', 'Shipped')
                ->trueQuery(static function (Builder $query): void {
                    $query->whereNotNull($query->getModel()->qualifyColumn('shipped_at'));
                })
                ->falseQuery(static function (Builder $query): void {
                    $query->whereNull($query->getModel()->qualifyColumn('shipped_at'));
                }),

            NumberRangeFilter::make('amount_cents', 'Amount ($)')
                ->multiplier(100),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Auto)
            ->queueThreshold(100)
            ->withMetadataHeader(true)
            ->watermark(static fn (Request $request): string => sprintf(
                'Exported by %s (%s) at %s',
                $request->user()?->name ?? 'Guest Visitor',
                $request->user()?->role?->value ?? 'guest',
                now()->toIso8601String(),
            ))
            ->filename('tabula-orders-views-io')
            ->authorize(true);
    }

    public function import(): ?ImportConfig
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->detectEncodingAndDelimiter(true)
            ->withTemplateExampleRow(true)
            ->authorize($canMutate)
            ->fillScope(static fn (Request $request): array => [
                'team_id' => $request->user()?->team_id ?? Team::query()->orderBy('id')->value('id'),
            ])
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order Number')
                    ->aliases(['order_no', 'order #'])
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_string($v) ? trim($v) : $v)
                    ->rules([
                        'required',
                        'string',
                        'max:32',
                        function (string $attribute, mixed $value, Closure $fail): void {
                            if (! is_string($value) || trim($value) === '') {
                                return;
                            }

                            $request = $this->resolveCurrentRequest();
                            $actorTeamId = $request?->user()?->team_id ?? Team::query()->orderBy('id')->value('id');
                            $existing = Order::withTrashed()
                                ->where('order_number', trim($value))
                                ->first();

                            if (
                                $existing instanceof Order
                                && $existing->team_id !== null
                                && $actorTeamId !== null
                                && (int) $existing->team_id !== (int) $actorTeamId
                            ) {
                                $fail('Order number belongs to another team.');
                            }
                        },
                    ])
                    ->example('ORD-2026-9001'),

                ImportColumn::make('customer_name', 'Customer Name')
                    ->aliases(['customer'])
                    ->required()
                    ->rules(['required', 'string', 'max:120'])
                    ->example('Ada Lovelace'),

                ImportColumn::make('customer_email', 'Customer Email')
                    ->aliases(['email'])
                    ->required()
                    ->rules(['required', 'email', 'max:190'])
                    ->example('ada@analytical-engine.test'),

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
                    ->aliases(['items', 'qty'])
                    ->default(1)
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v)
                    ->rules(['required', 'integer', 'min:1', 'max:1000'])
                    ->example(3),

                ImportColumn::make('amount_cents', 'Amount Cents')
                    ->aliases(['amount', 'total_cents'])
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v)
                    ->rules(['required', 'integer', 'min:100'])
                    ->example(45000),

                ImportColumn::make('currency', 'Currency')
                    ->default('USD')
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_string($v) ? strtoupper(trim($v)) : $v)
                    ->rules(['required', 'string', Rule::in(['USD', 'EUR', 'JPY', 'KWD'])])
                    ->example('USD'),

                ImportColumn::make('notes', 'Notes')
                    ->nullable()
                    ->rules(['nullable', 'string', 'max:500'])
                    ->example('Imported operational batch'),
            ])
            ->handleRow(static function (array $attributes, Request $request, ?Order $existing): void {
                $orderNumber = trim((string) $attributes['order_number']);
                $actorTeamId = $attributes['team_id'] ?? $request->user()?->team_id ?? Team::query()->orderBy('id')->value('id');
                $target = $existing ?? Order::withTrashed()->where('order_number', $orderNumber)->first();

                if ($target instanceof Order) {
                    if ($target->team_id !== null && $actorTeamId !== null && (int) $target->team_id !== (int) $actorTeamId) {
                        throw ValidationException::withMessages([
                            'order_number' => ['Order number belongs to another team.'],
                        ]);
                    }

                    if ($target->trashed()) {
                        $target->restore();
                    }

                    $payload = [
                        'customer_name' => (string) $attributes['customer_name'],
                        'customer_email' => (string) $attributes['customer_email'],
                        'category' => (string) $attributes['category'],
                        'status' => (string) $attributes['status'],
                        'items_count' => (int) $attributes['items_count'],
                        'amount_cents' => (int) $attributes['amount_cents'],
                        'currency' => (string) ($attributes['currency'] ?? 'USD'),
                        'notes' => $attributes['notes'] ?? null,
                    ];

                    if ($target->team_id === null) {
                        $payload['team_id'] = $actorTeamId;
                    }

                    $target->forceFill($payload)->save();

                    return;
                }

                Order::query()->create([
                    'team_id' => $actorTeamId,
                    'order_number' => $orderNumber,
                    'customer_name' => (string) $attributes['customer_name'],
                    'customer_email' => (string) $attributes['customer_email'],
                    'category' => (string) $attributes['category'],
                    'status' => (string) $attributes['status'],
                    'items_count' => (int) $attributes['items_count'],
                    'amount_cents' => (int) $attributes['amount_cents'],
                    'currency' => (string) ($attributes['currency'] ?? 'USD'),
                    'ordered_at' => now()->toImmutable(),
                    'notes' => $attributes['notes'] ?? null,
                    'metadata' => [
                        'priority_tier' => 'standard',
                        'channel' => 'csv-import',
                    ],
                    'sort_order' => ((int) Order::withTrashed()->max('sort_order')) + 1,
                ]);
            });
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
