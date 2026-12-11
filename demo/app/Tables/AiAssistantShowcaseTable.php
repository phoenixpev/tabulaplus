<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\CompareRowsAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Actions\RowAction;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiTokenBudgetConfig;
use Tabula\Ai\Prompts\AiPromptParameter;
use Tabula\Ai\Prompts\AiPromptTemplate;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertMetric;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\DetailStat;
use Tabula\Details\RowDetail;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;
use Tabula\Enums\DatePreset;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\SummaryScope;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Formulas\DatabaseFormulaColumnProvider;
use Tabula\Formulas\FormulaColumnsConfig;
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
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\GanttView;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\TableView;

/**
 * FEAT-09 AI Assistant showcase table demonstrating NL query, aggregate executive summary,
 * AI import mapping assist, Cmd/Ctrl+K command palette, and PII stripping on MaskedTextCell.
 */
final class AiAssistantShowcaseTable extends AbstractDemoOrderTable
{
    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query()->with(['team', 'customer', 'items', 'tags']);
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $isSignedIn = static fn (Request $request): bool => $request->user() !== null;
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        $config
            ->inertiaPropName('aiAssistantTable')
            ->routeNamePrefix('demo.ai-assistant')
            ->commandPalette(true)
            ->allowRowSelection(true, allowSelectAllMatching: true)
            ->allowRowPinning(true)
            ->allowBatchCellEditing(true, transactional: true, maxChangesPerBatch: 100)
            ->allowConditionalFormatting(true, authorize: $isSignedIn)
            ->allowSavedViews(true, allowShared: true)
            ->allowRowComparison(true, minRows: 2, maxRows: 4, columns: ['order_number', 'customer_name', 'category', 'status', 'amount_cents', 'items_count'])
            ->shareableSnapshots(true)
            ->formulaColumns(static function (FormulaColumnsConfig $formulas) use ($canMutate): void {
                $formulas
                    ->provider(DatabaseFormulaColumnProvider::class)
                    ->requireTenantScope(false)
                    ->allowSqlCompilation(true)
                    ->authorizeManage($canMutate);
            })
            ->ai(static function (AiConfig $ai) use ($isSignedIn, $canMutate): void {
                $ai
                    ->driver('gemini')
                    ->query(true)
                    ->summarize(true)
                    ->importAssist(true)
                    ->columnVisibility(true)
                    ->pinRows(true, 10)
                    ->actions(true)
                    ->bulkActions(true)
                    ->batchEdits(true, 100, false)
                    ->conditionalFormatting(true)
                    ->intentRouting(true, maxCapabilities: 2)
                    ->twoStageSchemas(true)
                    ->savedViews(true)
                    ->formulaColumns(true)
                    ->exportPrefill(true)
                    ->schedulePrefill(true)
                    ->alertPrefill(true)
                    ->quickCreate(true)
                    ->compareRows(true)
                    ->viewNavigation(true)
                    ->multiTurn(true, 5)
                    ->outlierInvestigation(true)
                    ->columnLayout(true)
                    ->rowDrillDown(true)
                    ->rowDrillDownLinkBus(true)
                    ->rowDrillDownDetailTabs(['overview', 'items', 'approval'])
                    ->rowDrillDownSubTables(['items'])
                    ->approvalTriage(true, GovernanceApprovalsTable::approvalChain())
                    ->approvalTriageAmountColumn('amount_cents', 100, 'currency', 'USD')
                    ->approvalTriageHighValueThresholds(['USD' => 2500.0, 'EUR' => 2200.0], 2500.0)
                    ->approvalTriageDueSoonHours(24)
                    ->diagnostics(true)
                    ->whatIfSimulation(true)
                    ->copyableBrief(true)
                    ->briefTitle('Executive Order Intelligence Brief')
                    ->promptLibrary(true)
                    ->allowSavedPrompts(true)
                    ->allowSharedPrompts(true)
                    ->promptLibraryStore('database')
                    ->prompts([
                        AiPromptTemplate::make('status_threshold', 'High-Value Status Sweep')
                            ->description('Filter orders by lifecycle status and minimum dollar threshold')
                            ->category('Triage')
                            ->target('query')
                            ->template('Show {status} orders over ${min_amount} sorted by amount descending')
                            ->parameters([
                                AiPromptParameter::enum('status', 'Status', OrderStatus::values())->default(OrderStatus::Pending->value),
                                AiPromptParameter::number('min_amount', 'Minimum USD')->default(500)->min(100),
                            ])
                            ->pinned(),
                        AiPromptTemplate::make('category_brief', 'Category Risk Brief')
                            ->description('Summarize orders inside a category')
                            ->category('Reporting')
                            ->target('summarize')
                            ->template('Summarize {category} orders for executive leadership')
                            ->parameters([
                                AiPromptParameter::enum('category', 'Category', OrderCategory::values())->default(OrderCategory::Software->value),
                            ]),
                    ])
                    ->chartComposer(true)
                    ->compoundProposals(true)
                    ->transientHighlights(true)
                    ->unitGrounding(true)
                    ->valueHints(true, maxValues: 12, ttlSeconds: 900, minOccurrences: 2)
                    ->clarificationChips(true, confidenceThreshold: 0.6)
                    ->dryRunPreview(true, maxScanRows: 5000)
                    ->modelTier('query', 'routing')
                    ->modelTier('summarize', 'fast')
                    ->modelTier('what_if_simulation', 'reasoning')
                    ->modelTier('outlier_investigation', 'reasoning')
                    ->multiLanguage(true, 'match_prompt')
                    ->allowedResponseLocales(['en', 'es', 'fr', 'de', 'ar', 'pt-BR'])
                    ->enumSynonyms([
                        'status' => [
                            'pending' => ['awaiting', 'pendiente', 'en espera'],
                            'processing' => ['in progress', 'en proceso', 'en cours'],
                            'completed' => ['fulfilled', 'completado', 'abgeschlossen'],
                            'cancelled' => ['voided', 'cancelado', 'annule'],
                        ],
                        'category' => [
                            'electronics' => ['hardware', 'electronica'],
                            'software' => ['saas', 'licencias', 'logiciel'],
                        ],
                    ])
                    ->voiceInput(true, false, 30)
                    ->tokenBudget(
                        AiTokenBudgetConfig::make(true)
                            ->userDaily(250_000)
                            ->userMonthly(2_000_000)
                            ->tenantDaily(1_000_000)
                            ->tenantMonthly(10_000_000)
                            ->warningThreshold(80)
                            ->store('database')
                            ->missingTenantBehavior('skip')
                            ->weighted(1.0, 1.0, 1.0, 0.25),
                    )
                    ->tenantResolver(static fn (Request $request): string => $request->user()?->team_id ? 'team:'.$request->user()->team_id : 'demo-public')
                    ->authorize(static fn (): bool => true)
                    ->authorizeActions($canMutate)
                    ->authorizeBulkActions($canMutate)
                    ->authorizeBatchEdits($canMutate)
                    ->authorizeConditionalFormatting($isSignedIn)
                    ->authorizeIntentRouting($isSignedIn)
                    ->authorizeCompoundProposals($isSignedIn)
                    ->authorizeSavedViews($isSignedIn)
                    ->authorizeFormulaColumns($canMutate)
                    ->authorizeQuickCreate($canMutate)
                    ->authorizeExportPrefill($isSignedIn)
                    ->authorizeSchedulePrefill($isSignedIn)
                    ->authorizeAlertPrefill($isSignedIn)
                    ->authorizeApprovalTriage($isSignedIn)
                    ->authorizeManagePrompts($isSignedIn)
                    ->authorizeSharePrompts($canMutate)
                    ->allowRowSample(false)
                    ->excludeColumns(['customer_name'])
                    ->excludeQuickCreateFields(['customer_name', 'customer_email'])
                    ->mergeMode('merge')
                    ->systemContext('Order amounts in the amount_cents filter are expressed in major currency units (e.g. 500 for $500) due to multiplier 100.')
                    ->batchEditExamplePrompts([
                        'Set notes to Priority Q4 check on top 3 pending orders',
                    ])
                    ->formattingExamplePrompts([
                        'Highlight pending orders over $3,000 with an amber badge',
                    ])
                    ->formulaExamplePrompts([
                        'Add a formula column showing order revenue minus 15% tax',
                    ])
                    ->whatIfSimulationExamplePrompts([
                        'What if we apply an 8% loyalty discount to completed software orders?',
                    ])
                    ->quickCreateExampleSnippets([
                        'New order ORD-2026-9901 for Acme Labs (ops@acme.test), software, pending, 3 items, $1,250',
                    ])
                    ->examplePrompts([
                        'Show pending USD orders over $500 sorted by amount descending',
                        'Highlight pending orders over $3,000 with an amber badge',
                        'Completed software orders from last 30 days grouped by currency',
                        'Cancelled orders in EUR sorted by order date newest first',
                    ]);
            });
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email', 'notes'])
            ->placeholder('Search order #, customer, email, or notes...');
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()
            ->mode(ExpandMode::Lazy)
            ->allowMultiple(true)
            ->detail(static function (RowDetail $detail, Order $order): void {
                $detail
                    ->heading("Order {$order->order_number}")
                    ->stats([
                        DetailStat::make('Amount', '$'.number_format($order->amount_cents / 100, 2)),
                        DetailStat::make('Line Items', $order->items->count()),
                        DetailStat::make('Tags', $order->tags->count()),
                    ])
                    ->tabs([
                        'overview' => static function (RowDetail $tab) use ($order): void {
                            $tab->keyValue([
                                'Customer' => $order->customer_name,
                                'Email' => $order->customer_email,
                                'Team' => $order->team?->name ?? 'Unassigned',
                                'Category' => $order->category->label(),
                                'Status' => $order->status->label(),
                                'Notes' => $order->notes ?? '—',
                            ], heading: 'Order Overview');
                        },
                    ])
                    ->subTable('items', OrderLineItemsTable::class, heading: 'Order Line Items')
                    ->approvalTrail(
                        chain: GovernanceApprovalsTable::approvalChain(),
                        heading: 'Approval Workflow Trail',
                        key: 'approval',
                        showPendingStages: true,
                        showSla: true,
                    );
            });
    }

    public function columns(): array
    {
        return [
            ...$this->orderIdentityColumns(),

            TextColumn::make('tax_id', 'Customer Tax ID')
                ->attribute('customer.tax_id')
                ->with(['customer'])
                ->sensitive()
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
                ->alignRight()
                ->component(
                    EditableNumberCell::make()
                        ->min(1)
                        ->max(999)
                        ->authorize(static fn (Request $request): bool => $request->user()?->role?->canMutate() === true),
                ),

            TextColumn::make('notes', 'Ops Notes')
                ->searchable()
                ->component(
                    EditableTextCell::make()
                        ->placeholder('Add ops note...')
                        ->nullable()
                        ->rules(['nullable', 'string', 'max:500'])
                        ->authorize(static fn (Request $request): bool => $request->user()?->role?->canMutate() === true),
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

    public function rowActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            RowAction::make('mark_processing', 'Mark Processing')
                ->icon('play')
                ->eligibleWhen(static fn (Order $order): bool => $order->status === OrderStatus::Pending, 'Only pending orders can move to Processing.')
                ->aiCallable()
                ->aiDescription('Moves eligible pending orders into active processing status.')
                ->authorize($canMutate)
                ->handle(static function (Order $order): ActionResult {
                    $order->update(['status' => OrderStatus::Processing]);

                    return ActionResult::success("Moved {$order->order_number} to Processing.");
                }),
        ];
    }

    public function bulkActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            CompareRowsAction::make('compare', 'Compare Orders')
                ->minRows(2)
                ->maxRows(4)
                ->columns(['order_number', 'customer_name', 'category', 'status', 'amount_cents', 'items_count']),

            BulkAction::make('bulk_flag_priority', 'Flag Priority Follow-up')
                ->icon('flag')
                ->confirm('Flag Selected Orders', 'Appends VIP follow-up marker to selected order notes.', 'Flag Selected')
                ->aiCallable()
                ->aiDescription('Appends an AI Priority Follow-up marker to selected order notes.')
                ->authorize($canMutate)
                ->handle(static function (Collection $orders): ActionResult {
                    foreach ($orders as $order) {
                        $order->update([
                            'notes' => trim(($order->notes ? $order->notes.' | ' : '').'AI Priority Follow-up'),
                        ]);
                    }

                    return ActionResult::success("Flagged {$orders->count()} order(s) for follow-up.");
                }),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()
            ->triggerLabel('Quick Add Order')
            ->authorize(static fn (Request $request): bool => $request->user()?->role?->canMutate() === true)
            ->fields([
                QuickCreateField::text('order_number', 'Order #')->required()->rules(['required', 'string', 'max:32', Rule::unique('orders', 'order_number')]),
                QuickCreateField::text('customer_name', 'Customer Name')->required()->rules(['required', 'string', 'max:120']),
                QuickCreateField::text('customer_email', 'Customer Email')->required()->rules(['required', 'email', 'max:160']),
                QuickCreateField::select('category', 'Category')->options(OrderCategory::options())->default(OrderCategory::Software->value)->required(),
                QuickCreateField::select('status', 'Status')->options(OrderStatus::options())->default(OrderStatus::Pending->value)->required(),
                QuickCreateField::number('items_count', 'Items')->default(1)->min(1)->max(999)->required(),
                QuickCreateField::money('amount_cents', 'Amount', 'USD', inMinorUnits: true)->default(25000)->required(),
            ])
            ->createUsing(static function (array $data): Order {
                return Order::create([
                    'team_id' => Team::query()->orderBy('id')->value('id'),
                    'order_number' => (string) $data['order_number'],
                    'customer_name' => (string) $data['customer_name'],
                    'customer_email' => (string) $data['customer_email'],
                    'category' => OrderCategory::from((string) $data['category']),
                    'status' => OrderStatus::from((string) $data['status']),
                    'items_count' => (int) ($data['items_count'] ?? 1),
                    'amount_cents' => (int) ($data['amount_cents'] ?? 25000),
                    'currency' => 'USD',
                    'ordered_at' => CarbonImmutable::now('UTC'),
                    'sort_order' => ((int) Order::withTrashed()->max('sort_order')) + 1,
                ]);
            });
    }

    public function viewModes(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            TableView::make()->default(),

            GridView::make()
                ->titleColumn('order_number')
                ->subtitleColumn('customer_name')
                ->badgeColumn('status')
                ->metaColumns(['amount_cents', 'category']),

            KanbanView::make()
                ->groupBy('status', OrderStatus::class)
                ->cardTitle('order_number')
                ->cardSubtitle('customer_name')
                ->cardMeta(['amount_cents', 'category'])
                ->authorizeMove($canMutate)
                ->onMove(static function (Order $order, string $targetValue): ComponentInteractionResult {
                    $order->update(['status' => OrderStatus::from($targetValue)]);

                    return ComponentInteractionResult::updated($order->fresh(['team', 'customer', 'items', 'tags']));
                }),

            CalendarView::make()
                ->dateColumn('ordered_at')
                ->titleColumn('order_number')
                ->toneColumn('status'),

            GanttView::make()
                ->startDateColumn('ordered_at')
                ->endDateColumn('shipped_at')
                ->titleColumn('order_number')
                ->subtitleColumn('customer_name')
                ->resourceColumn('team_id', 'team.name')
                ->defaultPeriod('week'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->authorize(static fn (Request $request): bool => $request->user() !== null)
            ->allowColumnSelection(true)
            ->allowScopeSelection(true)
            ->selfServiceSchedules(
                ScheduledReportConfig::make()
                    ->authorize(static fn (Request $request): bool => $request->user() !== null)
                    ->allowTeamRecipients(true)
                    ->allowedRecipientDomains(['tabula.test'])
                    ->allowRunNow(true)
                    ->channels(['mail', 'notification']),
            );
    }

    public function alerts(): ?AlertConfig
    {
        return AlertConfig::make()
            ->authorize(static fn (Request $request): bool => $request->user() !== null)
            ->allowTeamRecipients(true)
            ->allowedRecipientDomains(['tabula.test'])
            ->metrics([
                AlertMetric::rowCount('Orders Count'),
                AlertMetric::sum('amount_cents', 'Revenue Volume')->format('money', 'USD', 100),
                AlertMetric::avg('amount_cents', 'Avg Order Value')->format('money', 'USD', 100),
            ])
            ->channels(['mail', 'notification']);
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
