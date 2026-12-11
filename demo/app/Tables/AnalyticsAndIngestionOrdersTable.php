<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\Attachments\AttachmentConfig;
use Tabula\Columns\AttachmentColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Comparison\PeriodComparisonConfig;
use Tabula\Components\Cells\EnumCell;
use Tabula\Enums\ComparisonFormat;
use Tabula\Enums\ComparisonMode;
use Tabula\Enums\ComparisonPolarity;
use Tabula\Enums\DateBucket;
use Tabula\Enums\DatePreset;
use Tabula\Enums\SummaryScope;
use Tabula\Enums\ZeroBaselineBehavior;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;

/**
 * Showcases FEAT-40 (Inline Row Attachments on JSON column) and FEAT-41 (Period-over-Period Comparison
 * with Summaries, Groups & Sparklines).
 */
final class AnalyticsAndIngestionOrdersTable extends AbstractDemoOrderTable
{
    public const string TABLE_NAME = 'analytics_orders';

    public function name(): string
    {
        return self::TABLE_NAME;
    }

    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query()->with(['customer', 'team']);
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $config
            ->inertiaPropName('analyticsTable')
            ->routeNamePrefix('demo.analytics')
            ->urlParamPrefix('analytics')
            ->allowGuestMutations(false)
            ->attachments(static function (AttachmentConfig $attachments): void {
                $attachments
                    ->enabled(true)
                    ->allowUpload(true)
                    ->allowDelete(true)
                    ->allowDownload(true)
                    ->disk('local')
                    ->directory('tabula/demo-attachments')
                    ->visibility('private')
                    ->maxFileSizeKb(5120)
                    ->maxFilesPerRow(10);
            })
            ->periodComparison(static function (PeriodComparisonConfig $cmp): void {
                $cmp
                    ->dateColumn('ordered_at')
                    ->dateFilterKey('ordered_at')
                    ->allowedModes([
                        ComparisonMode::PreviousPeriod,
                        ComparisonMode::MonthOverMonth,
                        ComparisonMode::QuarterOverQuarter,
                        ComparisonMode::YearOverYear,
                        ComparisonMode::Custom,
                    ])
                    ->defaultMode(ComparisonMode::Off)
                    ->defaultPolarity(ComparisonPolarity::HigherIsBetter)
                    ->defaultFormat(ComparisonFormat::DeltaAndPercent)
                    ->zeroBaselineBehavior(ZeroBaselineBehavior::Na)
                    ->compareSummaries(true)
                    ->compareGroups(true)
                    ->sparklineBuckets(7)
                    ->authorize(true);
            });
    }

    public function columns(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            ...$this->orderIdentityColumns(),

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
                    Sum::make('Filtered Total')
                        ->groupByCurrency()
                        ->comparison(true, ComparisonPolarity::HigherIsBetter, sparkline: true),
                    Average::make('Average')
                        ->scope(SummaryScope::Both)
                        ->comparison(true, ComparisonPolarity::HigherIsBetter, sparkline: true),
                    Count::make('Orders')
                        ->scope(SummaryScope::Both)
                        ->comparison(true, ComparisonPolarity::HigherIsBetter, sparkline: true),
                ]),

            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->unindexedOk()
                ->alignRight()
                ->summarize([
                    Sum::make('Total Units')->comparison(true, ComparisonPolarity::HigherIsBetter, sparkline: true),
                    Average::make('Avg Units')->comparison(true, ComparisonPolarity::HigherIsBetter),
                ]),

            AttachmentColumn::make('documents', 'Documents')
                ->jsonColumn('documents')
                ->disk('local')
                ->directory('tabula/demo-attachments')
                ->visibility('private')
                ->multiple(true)
                ->maxFiles(10)
                ->maxFileSizeKb(5120)
                ->acceptedMimes([
                    'application/pdf',
                    'text/plain',
                    'text/csv',
                    'image/png',
                    'image/jpeg',
                    'image/webp',
                ])
                ->allowUpload(true)
                ->authorizeUpload($canMutate)
                ->allowDelete(true)
                ->authorizeDelete($canMutate)
                ->allowDownload(true)
                ->allowPreview(true)
                ->showThumbnails(true)
                ->maxInlineThumbnails(3)
                ->emptyText('No files'),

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
}
