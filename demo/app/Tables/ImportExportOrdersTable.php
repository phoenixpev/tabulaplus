<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Team;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Tabula\Columns\DateColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\NullsPosition;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\Ingestion\ImportIngestionConfig;
use Tabula\Imports\Profiles\ImportMappingProfileConfig;
use Tabula\Imports\Profiles\ImportMappingProfilePreset;
use Tabula\TableConfig;

/**
 * Showcase table for CSV/XLSX exports with XlsxLookupSheets, tenant-scoped imports,
 * mapping profiles (personal/shared + preset matching), and automated filesystem ingestion.
 */
final class ImportExportOrdersTable extends AbstractDemoOrderTable
{
    public const string TABLE_NAME = 'import_export_orders';

    public const SESSION_EXPORT_MODE_KEY = 'tabula_demo.views_io.export_mode';

    /** @var list<string> */
    public const ALLOWED_EXPORT_MODES = ['auto', 'queued'];

    public function name(): string
    {
        return self::TABLE_NAME;
    }

    public function resolveExportMode(?Request $request = null): ExecutionMode
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $fromQuery = $resolvedRequest?->query('export_mode');

        if (is_string($fromQuery) && in_array($fromQuery, self::ALLOWED_EXPORT_MODES, true)) {
            if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
                $resolvedRequest->session()->put(self::SESSION_EXPORT_MODE_KEY, $fromQuery);
            }

            return $fromQuery === 'queued' ? ExecutionMode::Queued : ExecutionMode::Auto;
        }

        if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
            $stored = $resolvedRequest->session()->get(self::SESSION_EXPORT_MODE_KEY);

            if (is_string($stored) && in_array($stored, self::ALLOWED_EXPORT_MODES, true)) {
                return $stored === 'queued' ? ExecutionMode::Queued : ExecutionMode::Auto;
            }
        }

        return ExecutionMode::Auto;
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $config
            ->urlParamPrefix('import_export')
            ->inertiaPropName('importExportTable')
            ->routeNamePrefix('demo.import-export')
            ->allowColumnResizing(true)
            ->allowColumnOrdering(true);
    }

    public function columns(): array
    {
        return [
            ...$this->orderIdentityColumns(),
            $this->orderCategoryColumn(),
            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->unindexedOk()
                ->alignRight(),
            $this->orderAmountColumn(),
            TextColumn::make('currency', 'Currency')
                ->sortable(),
            DateColumn::make('shipped_at', 'Shipped')
                ->sortable()
                ->unindexedOk()
                ->nulls(NullsPosition::Last)
                ->format('date'),
            $this->orderOrderedAtColumn()->defaultSort('desc'),
            TextColumn::make('notes', 'Notes')
                ->sortable()
                ->unindexedOk()
                ->component(TruncatedTextCell::make()->maxLength(36)->expandable(true)),
        ];
    }

    public function filters(): array
    {
        return [
            ...$this->orderStatusCategoryFilters(),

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
        $request = $this->resolveCurrentRequest();

        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode($this->resolveExportMode($request))
            ->queueThreshold(100)
            ->withMetadataHeader(true)
            ->includeRelationLookups(true)
            ->lookupSheets([
                XlsxLookupSheet::fromQuery(
                    columnKey: 'customer_name',
                    sheetName: 'Ref_Customers',
                    query: Customer::query()->orderBy('name'),
                    valueColumn: 'name',
                    labelColumn: 'email',
                    valueHeader: 'Customer',
                    labelHeader: 'Email',
                ),
                XlsxLookupSheet::make(
                    columnKey: 'currency',
                    sheetName: 'Ref_Currencies',
                    options: [
                        'USD' => 'US Dollar',
                        'EUR' => 'Euro',
                        'JPY' => 'Japanese Yen',
                        'KWD' => 'Kuwaiti Dinar',
                    ],
                    valueHeader: 'Code',
                    labelHeader: 'Currency',
                ),
            ])
            ->watermark(static fn (Request $request): string => sprintf(
                'Exported by %s (%s) at %s',
                $request->user()?->name ?? 'Guest Visitor',
                $request->user()?->role?->value ?? 'guest',
                now()->toIso8601String(),
            ))
            ->filename('tabula-orders-import-export')
            ->authorize(true);
    }

    public function import(): ?ImportConfig
    {
        $canImport = fn (Request $request): bool => $this->canMutate($request)
            || $request->attributes->get('tabula.actor_id') === 'system:analytics-ingestion';
        $canMutate = fn (Request $request): bool => $this->canMutate($request);
        $isSignedIn = static fn (Request $request): bool => $request->user() !== null;

        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->detectEncodingAndDelimiter(true)
            ->withTemplateExampleRow(true)
            ->includeRelationLookups(true)
            ->lookupSheets([
                XlsxLookupSheet::fromQuery(
                    columnKey: 'team_slug',
                    sheetName: 'Ref_Teams',
                    query: Team::query()->orderBy('name'),
                    valueColumn: 'slug',
                    labelColumn: 'name',
                    valueHeader: 'Slug',
                    labelHeader: 'Team',
                ),
                XlsxLookupSheet::fromQuery(
                    columnKey: 'customer_name',
                    sheetName: 'Ref_Customers',
                    query: Customer::query()->orderBy('name'),
                    valueColumn: 'name',
                    labelColumn: 'email',
                    valueHeader: 'Customer',
                    labelHeader: 'Email',
                ),
            ])
            ->authorize($canImport)
            ->fillScope(static fn (Request $request): array => [
                'team_id' => $request->user()?->team_id ?? Team::query()->orderBy('id')->value('id'),
            ])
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
                    ->aliases(['order_no', 'order #', 'ERP Order #', 'Order Ref', 'Order ID'])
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
                    ->unique('orders', 'order_number')
                    ->example('ORD-2026-9001'),

                ImportColumn::make('customer_name', 'Customer Name')
                    ->aliases(['customer', 'Account Name', 'Client Name'])
                    ->required()
                    ->rules(['required', 'string', 'max:120'])
                    ->example('Ada Lovelace'),

                ImportColumn::make('customer_email', 'Customer Email')
                    ->aliases(['email', 'Billing Email', 'Client Email'])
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
                    ->aliases(['items', 'qty', 'Unit Qty', 'Qty'])
                    ->default(1)
                    ->required()
                    ->transform(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v)
                    ->rules(['required', 'integer', 'min:1', 'max:1000'])
                    ->example(3),

                ImportColumn::make('amount_cents', 'Amount Cents')
                    ->aliases(['amount', 'total_cents', 'Gross Cents', 'Total Cents'])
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
                    ->example('Imported operational batch'),

                ImportColumn::make('team_slug', 'Team Slug')
                    ->nullable()
                    ->belongsTo(Team::class, 'slug', 'team_id')
                    ->rules(['nullable', 'string', 'max:64'])
                    ->example('north-america'),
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
                        'channel' => $request->attributes->get('tabula.actor_id') === 'system:analytics-ingestion'
                            ? 'erp-ingestion'
                            : 'csv-import',
                    ],
                    'sort_order' => ((int) Order::withTrashed()->max('sort_order')) + 1,
                ]);
            });
    }
}
