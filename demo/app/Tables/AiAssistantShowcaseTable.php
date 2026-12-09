<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Team;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Tabula\Ai\AiConfig;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;
use Tabula\Enums\DatePreset;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\SummaryScope;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Search\SearchConfig;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;

/**
 * FEAT-09 AI Assistant showcase table demonstrating NL query, aggregate executive summary,
 * AI import mapping assist, Cmd/Ctrl+K command palette, and PII stripping on MaskedTextCell.
 */
final class AiAssistantShowcaseTable extends AbstractDemoOrderTable
{
    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $config
            ->inertiaPropName('aiAssistantTable')
            ->routeNamePrefix('demo.ai-assistant')
            ->commandPalette(true)
            ->ai(static function (AiConfig $ai): void {
                $ai
                    ->driver('gemini')
                    ->query(true)
                    ->summarize(true)
                    ->importAssist(true)
                    ->authorize(static fn (): bool => true)
                    ->systemContext('Order amounts in the amount_cents filter are expressed in major currency units (e.g. 500 for $500) due to multiplier 100.')
                    ->examplePrompts([
                        'Show pending USD orders over $500 sorted by amount descending',
                        'Completed software orders from last 30 days grouped by currency',
                        'Cancelled orders in EUR sorted by order date newest first',
                        'Group all orders by status and sort by amount descending',
                    ]);
            });
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email', 'notes'])
            ->placeholder('Search order #, customer, email, or notes...');
    }

    public function columns(): array
    {
        return [
            ...$this->orderIdentityColumns(),

            TextColumn::make('tax_id', 'Customer Tax ID')
                ->attribute('customer.tax_id')
                ->with(['customer'])
                ->component(
                    MaskedTextCell::make()
                        ->monospace(true)
                        ->revealable(
                            authorize: fn (Request $request): bool => $this->canMutate($request),
                            autoHideSeconds: 15,
                            auditEvent: true,
                        )
                        ->copyable(false),
                ),

            EnumColumn::make('category', 'Category')
                ->sortable()
                ->component(
                    EnumCell::make()
                        ->enum(OrderCategory::class)
                        ->colors([
                            'electronics' => 'info',
                            'software' => 'success',
                            'furniture' => 'warning',
                            'services' => 'neutral',
                        ]),
                ),

            TextColumn::make('currency', 'Currency')
                ->sortable(),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true)
                ->summarize([
                    Sum::make('Filtered Total')->groupByCurrency(),
                    Average::make('Average')->scope(SummaryScope::Both),
                    Min::make('Minimum')->scope(SummaryScope::Both),
                    Max::make('Maximum')->scope(SummaryScope::Both),
                    Count::make('Orders')->scope(SummaryScope::Both),
                ]),

            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->unindexedOk()
                ->alignRight(),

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

            NumberRangeFilter::make('amount_cents', 'Amount ($)')
                ->multiplier(100),

            DateRangeFilter::make('ordered_at', 'Order Date')
                ->withPresets([
                    DatePreset::Last7Days,
                    DatePreset::Last30Days,
                    DatePreset::ThisMonth,
                    DatePreset::LastMonth,
                    DatePreset::YearToDate,
                ]),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All Orders')
                ->default(true)
                ->withCounts(true),

            TableTab::make('pending', 'Pending')
                ->matchesValue('status', OrderStatus::Pending)
                ->badgeTone('warning')
                ->withCounts(true),

            TableTab::make('processing', 'Processing')
                ->matchesValue('status', OrderStatus::Processing)
                ->badgeTone('info')
                ->withCounts(true),

            TableTab::make('completed', 'Completed')
                ->matchesValue('status', OrderStatus::Completed)
                ->badgeTone('success')
                ->withCounts(true),

            TableTab::make('cancelled', 'Cancelled')
                ->matchesValue('status', OrderStatus::Cancelled)
                ->badgeTone('danger')
                ->withCounts(true),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status')
                ->enum(OrderStatus::class),

            RowGroup::make('category', 'Category')
                ->enum(OrderCategory::class),

            RowGroup::make('currency', 'Currency'),

            RowGroup::date('ordered_at', 'Order Month', DateBucket::Month, key: 'ordered_month')
                ->direction('desc'),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('orders_by_status', 'Orders by Status')
                ->type(ChartType::Donut)
                ->groupByEnum('status', OrderStatus::class)
                ->aggregate(Aggregate::Count),

            ChartSeries::make('revenue_by_category', 'Revenue by Category')
                ->type(ChartType::Bar)
                ->groupByEnum('category', OrderCategory::class)
                ->aggregate(Aggregate::Sum, 'amount_cents')
                ->formatAsMoney('USD'),

            ChartSeries::make('monthly_order_volume', 'Monthly Order Volume')
                ->type(ChartType::Line)
                ->groupByDate('ordered_at', DateBucket::Month)
                ->aggregate(Aggregate::Count),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->detectEncodingAndDelimiter(true)
            ->withTemplateExampleRow(true)
            ->authorize(true)
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order Number')
                    ->aliases(['order_no', 'order #'])
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_string($v) ? trim($v) : $v)
                    ->rules(['required', 'string', 'max:32'])
                    ->unique('orders', 'order_number')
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
                    ->transform(static fn (mixed $v): mixed => is_string($v) ? strtolower(trim($v)) : $v)
                    ->rules(['required', 'string', Rule::in(OrderCategory::values())])
                    ->example(OrderCategory::Software->value),

                ImportColumn::make('status', 'Status')
                    ->default(OrderStatus::Pending->value)
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_string($v) ? strtolower(trim($v)) : $v)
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
                    ->example('Imported via AI Assistant showcase'),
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
                        'team_id' => $target->team_id ?? $teamId,
                        'customer_name' => (string) $attributes['customer_name'],
                        'customer_email' => (string) $attributes['customer_email'],
                        'category' => (string) $attributes['category'],
                        'status' => (string) $attributes['status'],
                        'items_count' => (int) $attributes['items_count'],
                        'amount_cents' => (int) $attributes['amount_cents'],
                        'currency' => (string) ($attributes['currency'] ?? 'USD'),
                        'notes' => $attributes['notes'] ?? null,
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
                    'notes' => $attributes['notes'] ?? null,
                    'metadata' => [
                        'priority_tier' => 'standard',
                        'channel' => 'ai-import',
                    ],
                    'sort_order' => ((int) Order::withTrashed()->max('sort_order')) + 1,
                ]);
            });
    }
}
