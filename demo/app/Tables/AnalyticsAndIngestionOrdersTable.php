<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\SummaryScope;
use Tabula\Enums\ZeroBaselineBehavior;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\Ingestion\ImportIngestionConfig;
use Tabula\Imports\Profiles\ImportMappingProfileConfig;
use Tabula\Imports\Profiles\ImportMappingProfilePreset;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;

/**
 * Showcases FEAT-40 (Inline Row Attachments on JSON column), FEAT-41 (Period-over-Period Comparison
 * with Summaries, Groups & Sparklines), and FEAT-42 (Saved Import Mapping Profiles & Automated Ingestion).
 */
final class AnalyticsAndIngestionOrdersTable extends AbstractDemoOrderTable
{
    public function name(): string
    {
        return 'analytics_ingestion_orders';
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
            ->inertiaPropName('analyticsIngestionTable')
            ->routeNamePrefix('demo.analytics_and_ingestion')
            ->urlParamPrefix('analytics_ingest')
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

    public function import(): ?ImportConfig
    {
        $canImport = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true
            || $request->attributes->get('tabula.actor_id') === 'system:analytics-ingestion';
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;
        $isSignedIn = static fn (Request $request): bool => $request->user() !== null;

        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->detectEncodingAndDelimiter(true)
            ->withTemplateExampleRow(true)
            ->authorize($canImport)
            ->upsertBy(['order_number'])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()
                    ->driver('database')
                    ->allowPersonal(true)
                    ->allowTeamSharing(true)
                    ->allowCustomTransforms(true)
                    ->allowDefaultValues(true)
                    ->allowMatchModeOverride(true)
                    ->allowDryRunBreakdown(true)
                    ->autoApplyThreshold(0.85)
                    ->authorizeView($isSignedIn)
                    ->authorizeManage($canMutate)
                    ->authorizeShare($canMutate),
            )
            ->presetMappingProfile(
                ImportMappingProfilePreset::make('erp_orders_csv', 'ERP Orders Standard CSV')
                    ->description('Preset mapping ERP export headers with trim & uppercase transforms and Upsert matching.')
                    ->isDefault(true)
                    ->mapping([
                        'order_number' => 'ERP Order #',
                        'customer_name' => 'Account Name',
                        'customer_email' => 'Billing Email',
                        'category' => 'Product Line',
                        'status' => 'Fulfillment State',
                        'items_count' => 'Unit Qty',
                        'amount_cents' => 'Gross Cents',
                        'currency' => 'ISO Currency',
                        'notes' => 'Memo',
                    ])
                    ->headerAliases([
                        'order_number' => ['Order Ref', 'Order ID'],
                        'customer_name' => ['Client Name'],
                        'customer_email' => ['Client Email'],
                    ])
                    ->transforms([
                        'order_number' => [
                            ['type' => 'trim'],
                            ['type' => 'uppercase'],
                        ],
                        'currency' => [
                            ['type' => 'trim'],
                            ['type' => 'uppercase'],
                        ],
                    ])
                    ->columnDefaults([
                        'currency' => 'USD',
                        'status' => OrderStatus::Pending->value,
                    ])
                    ->matchMode(ImportMatchMode::Upsert),
            )
            ->automatedIngestion(
                ImportIngestionConfig::make('analytics_orders_erp_dropin')
                    ->driver('filesystem')
                    ->disk('local')
                    ->prefixes(
                        inbox: 'tabula/demo-ingestion/inbox',
                        processing: 'tabula/demo-ingestion/processing',
                        processed: 'tabula/demo-ingestion/processed',
                        failed: 'tabula/demo-ingestion/failed',
                    )
                    ->patterns(['*.csv', '*.xlsx'])
                    ->minFileAgeSeconds(0)
                    ->maxFilesPerRun(25)
                    ->profileId('preset:erp_orders_csv')
                    ->autoMatchProfiles(true)
                    ->skipInvalidRows(false)
                    ->deduplicateByChecksum(true)
                    ->asSystemActor('system:analytics-ingestion'),
            )
            ->columns([
                ImportColumn::make('order_number', 'Order Number')
                    ->aliases(['ERP Order #', 'Order Ref', 'Order ID'])
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_string($v) ? trim($v) : $v)
                    ->rules(['required', 'string', 'max:32'])
                    ->unique('orders', 'order_number')
                    ->example('ORD-ERP-9001'),

                ImportColumn::make('customer_name', 'Customer Name')
                    ->aliases(['Account Name', 'Client Name'])
                    ->required()
                    ->rules(['required', 'string', 'max:120'])
                    ->example('Ada Lovelace'),

                ImportColumn::make('customer_email', 'Customer Email')
                    ->aliases(['Billing Email', 'Client Email'])
                    ->required()
                    ->rules(['required', 'email', 'max:190'])
                    ->example('ada@analytical-engine.test'),

                ImportColumn::make('category', 'Category')
                    ->aliases(['Product Line'])
                    ->default(OrderCategory::Software->value)
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_string($v) ? strtolower(trim($v)) : $v)
                    ->rules(['required', 'string', Rule::in(OrderCategory::values())])
                    ->example(OrderCategory::Software->value),

                ImportColumn::make('status', 'Status')
                    ->aliases(['Fulfillment State'])
                    ->default(OrderStatus::Pending->value)
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_string($v) ? strtolower(trim($v)) : $v)
                    ->rules(['required', 'string', Rule::in(OrderStatus::values())])
                    ->example(OrderStatus::Pending->value),

                ImportColumn::make('items_count', 'Items Count')
                    ->aliases(['Unit Qty', 'Qty'])
                    ->default(1)
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v)
                    ->rules(['required', 'integer', 'min:1', 'max:1000'])
                    ->example(3),

                ImportColumn::make('amount_cents', 'Amount Cents')
                    ->aliases(['Gross Cents', 'Total Cents'])
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v)
                    ->rules(['required', 'integer', 'min:100'])
                    ->example(45000),

                ImportColumn::make('currency', 'Currency')
                    ->aliases(['ISO Currency'])
                    ->default('USD')
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_string($v) ? strtoupper(trim($v)) : $v)
                    ->rules(['required', 'string', Rule::in(['USD', 'EUR', 'JPY', 'KWD'])])
                    ->example('USD'),

                ImportColumn::make('notes', 'Notes')
                    ->aliases(['Memo'])
                    ->nullable()
                    ->rules(['nullable', 'string', 'max:500'])
                    ->example('Imported via ERP ingestion pipeline'),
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
                        'channel' => 'erp-ingestion',
                    ],
                    'sort_order' => ((int) Order::withTrashed()->max('sort_order')) + 1,
                ]);
            });
    }
}
