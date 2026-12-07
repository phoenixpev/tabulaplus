<?php

declare(strict_types=1);

namespace App\Tables;

use App\Models\Stress\StressAuditNote;
use App\Models\Stress\StressCarrier;
use App\Models\Stress\StressOrganization;
use App\Models\Stress\StressShipment;
use App\Models\Stress\StressShipmentLeg;
use App\Models\Stress\StressTag;
use App\Models\Stress\StressWarehouse;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\ClipboardAction;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\EmptyState;
use Tabula\Actions\FilterByRowAction;
use Tabula\Actions\OpenDetailAction;
use Tabula\Actions\RestoreAction;
use Tabula\Actions\RowAction;
use Tabula\Actions\TransitionAction;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\Column;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\DetailStat;
use Tabula\Details\RowDetail;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\PinPosition;
use Tabula\Enums\SearchMode;
use Tabula\Enums\TabCountMode;
use Tabula\Enums\TransportMode;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Search\SearchConfig;
use Tabula\Security\TableGuardrails;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Views\PresetView;
use Throwable;

/**
 * High-scale stress-test table targeting 1,050,000+ shipments across 10 relational tables on the 'stress' connection.
 *
 * @extends AbstractTable<StressShipment>
 */
final class StressShipmentsTable extends AbstractTable
{
    public const string SESSION_PAGINATION_KEY = 'tabula_demo.stress.pagination_mode';

    public const string SESSION_COUNT_STRATEGY_KEY = 'tabula_demo.stress.count_strategy';

    /** @var list<'cursor'|'simple'|'offset'> */
    public const array ALLOWED_PAGINATION_MODES = ['cursor', 'simple', 'offset'];

    /** @var list<'capped'|'estimated'|'cached'|'exact'> */
    public const array ALLOWED_COUNT_STRATEGIES = ['capped', 'estimated', 'cached', 'exact'];

    /** @var array<string, string> */
    private const array STATUS_LABELS = [
        'draft' => 'Draft',
        'manifested' => 'Manifested',
        'in_transit' => 'In Transit',
        'customs_hold' => 'Customs Hold',
        'out_for_delivery' => 'Out for Delivery',
        'delivered' => 'Delivered',
        'exception' => 'Exception',
        'cancelled' => 'Cancelled',
    ];

    /** @var array<string, string> */
    private const array STATUS_COLORS = [
        'draft' => 'neutral',
        'manifested' => 'info',
        'in_transit' => 'info',
        'customs_hold' => 'warning',
        'out_for_delivery' => 'info',
        'delivered' => 'success',
        'exception' => 'danger',
        'cancelled' => 'muted',
    ];

    /** @var array<string, string> */
    private const array PRIORITY_LABELS = [
        'economy' => 'Economy',
        'standard' => 'Standard',
        'express' => 'Express',
        'critical' => 'Critical',
    ];

    /** @var array<string, string> */
    private const array PRIORITY_COLORS = [
        'economy' => 'muted',
        'standard' => 'neutral',
        'express' => 'warning',
        'critical' => 'danger',
    ];

    /** @var array<string, string> */
    private const array SERVICE_TIER_LABELS = [
        'standard' => 'Standard',
        'cold_chain' => 'Cold Chain',
        'hazmat' => 'Hazmat',
        'oversized' => 'Oversized',
        'white_glove' => 'White Glove',
    ];

    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * Resolve live runtime pagination and count-strategy options (query param -> session -> default).
     *
     * @return array{
     *     pagination_mode: 'cursor'|'simple'|'offset',
     *     count_strategy: 'capped'|'estimated'|'cached'|'exact',
     *     allowed_pagination_modes: list<'cursor'|'simple'|'offset'>,
     *     allowed_count_strategies: list<'capped'|'estimated'|'cached'|'exact'>,
     * }
     */
    public function showcaseOptions(?Request $request = null, bool $includeQuery = true): array
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $querySource = $includeQuery ? $resolvedRequest : null;

        /** @var 'cursor'|'simple'|'offset' $paginationMode */
        $paginationMode = $this->resolveAllowlistedOption(
            $querySource,
            $resolvedRequest,
            'pagination_mode',
            self::SESSION_PAGINATION_KEY,
            self::ALLOWED_PAGINATION_MODES,
            'cursor',
        );

        /** @var 'capped'|'estimated'|'cached'|'exact' $countStrategy */
        $countStrategy = $this->resolveAllowlistedOption(
            $querySource,
            $resolvedRequest,
            'count_strategy',
            self::SESSION_COUNT_STRATEGY_KEY,
            self::ALLOWED_COUNT_STRATEGIES,
            'capped',
        );

        return [
            'pagination_mode' => $paginationMode,
            'count_strategy' => $countStrategy,
            'allowed_pagination_modes' => self::ALLOWED_PAGINATION_MODES,
            'allowed_count_strategies' => self::ALLOWED_COUNT_STRATEGIES,
        ];
    }

    public function configure(TableConfig $config): void
    {
        $options = $this->showcaseOptions();

        $config
            ->paginationMode(PaginationMode::from($options['pagination_mode']))
            ->countStrategy(CountStrategy::from($options['count_strategy']), cap: 50000, cacheTtl: 60)
            ->tabCounts(TabCountMode::None)
            ->perPageOptions([15, 25, 50, 100])
            ->defaultPerPage(25)
            ->maxPage(null)
            ->clampOutOfRangePage(true)
            ->topScrollbar(true)
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('stress')
            ->routeNamePrefix('demo.stress-test.shipments')
            ->inertiaPropName('stressTable')
            ->allowGuestMutations()
            ->allowMultiSort(true, maxColumns: 3)
            ->allowColumnVisibility(true)
            ->allowColumnOrdering(true)
            ->allowColumnPinning(true)
            ->allowColumnResizing(true)
            ->contextMenu(true)
            ->keyboardNavigation(true)
            ->allowRowSelection(true, allowSelectAllMatching: true)
            ->debug(true)
            ->guardrails(static function (TableGuardrails $guardrails): void {
                $guardrails
                    ->maxExecutionMs(5000)
                    ->maxFilterCount(8)
                    ->maxSearchTerms(4);
            });
    }

    /**
     * @return Builder<StressShipment>
     */
    public function query(): Builder
    {
        return StressShipment::query()
            ->with(['organization.region', 'warehouse', 'carrier', 'customsDeclaration', 'tags'])
            ->withCount(['legs', 'auditNotes']);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['reference_code'])
            ->mode(SearchMode::StartsWith)
            ->placeholder('Prefix search reference (e.g. SHP-0999)...')
            ->query(static function (Builder $query, string $term): void {
                $escaped = strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']);
                $qualified = $query->getModel()->qualifyColumn('reference_code');
                $wrapped = $query->getQuery()->getGrammar()->wrap($qualified);
                $driver = $query->getConnection()->getDriverName();

                if ($driver === 'pgsql') {
                    $query->whereRaw("LOWER({$wrapped}) LIKE LOWER(?) ESCAPE '!'", ["{$escaped}%"]);

                    return;
                }

                // Uses stress_shipments_ref_nocase_idx on SQLite and stress_shipments_active_ref_id_idx on MySQL.
                $query->whereRaw("{$wrapped} LIKE ? ESCAPE '!'", ["{$escaped}%"]);
            });
    }

    public function columns(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            NumberColumn::make('id', 'ID')
                ->sortable()
                ->defaultSort('desc')
                ->decimals(0)
                ->pinnable()
                ->width('96px'),

            TextColumn::make('reference_code', 'Reference')
                ->sortable()
                ->searchable()
                ->pinnable()
                ->defaultPin(PinPosition::Left)
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('organization_name', 'Organization')
                ->attribute('organization.name')
                ->pinnable(),

            TextColumn::make('region_code', 'Region')
                ->attribute('organization.region.code')
                ->pinnable()
                ->component(BadgeCell::make()->defaultTone('info')),

            TextColumn::make('warehouse_code', 'Warehouse')
                ->attribute('warehouse.code')
                ->pinnable()
                ->component(CodeCell::make()->copyable(false)),

            TextColumn::make('carrier_id', 'Carrier')
                ->attribute('carrier_id')
                ->pinnable()
                ->component(
                    SelectCell::make()
                        ->saveForeignKey('carrier')
                        ->options(static fn (): array => self::safeCarrierOptions())
                        ->authorize($canMutate),
                ),

            BadgeColumn::make('status', 'Status')
                ->sortable()
                ->pinnable()
                ->component(
                    SelectCell::make()
                        ->options(self::STATUS_LABELS)
                        ->colors(self::STATUS_COLORS)
                        ->authorize($canMutate),
                ),

            BadgeColumn::make('priority', 'Priority')
                ->sortable()
                ->pinnable()
                ->component(
                    SelectCell::make()
                        ->options(self::PRIORITY_LABELS)
                        ->colors(self::PRIORITY_COLORS)
                        ->authorize($canMutate),
                ),

            MoneyColumn::make('declared_value_cents', 'Declared Value')
                ->currency('USD')
                ->inCents(true)
                ->pinnable()
                ->sortable(),

            NumberColumn::make('risk_score', 'Risk')
                ->sortable()
                ->decimals(0)
                ->pinnable()
                ->component(
                    EditableNumberCell::make()
                        ->min(0)
                        ->max(100)
                        ->step(1)
                        ->authorize($canMutate),
                ),

            Column::make('tags', 'Tags')
                ->component(
                    TagListCell::make()
                        ->labelAttribute('name')
                        ->valueAttribute('slug')
                        ->maxVisible(2)
                        ->colors(self::safeTagColors()),
                ),

            Column::make('is_insured', 'Insured')
                ->component(
                    ToggleCell::make()
                        ->onLabel('Insured')
                        ->offLabel('Uninsured')
                        ->authorize($canMutate),
                ),

            BadgeColumn::make('customs_status', 'Customs')
                ->attribute('customsDeclaration.clearance_status')
                ->component(
                    BadgeCell::make()
                        ->colors([
                            'pending' => 'warning',
                            'cleared' => 'success',
                            'held' => 'danger',
                            'inspected' => 'info',
                        ])
                        ->defaultTone('neutral'),
                ),

            NumberColumn::make('legs_count', 'Legs')
                ->decimals(0)
                ->suffix(' legs'),

            NumberColumn::make('audit_notes_count', 'Notes')
                ->decimals(0)
                ->hiddenByDefault(),

            DateColumn::make('dispatched_at', 'Dispatched')
                ->sortable()
                ->pinnable()
                ->nulls(NullsPosition::Last)
                ->coalesce('9999-12-31 23:59:59')
                ->format('datetime'),

            TextColumn::make('incoterms', 'Incoterms')
                ->jsonPath('metadata->incoterms')
                ->hiddenByDefault(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')
                ->options(self::STATUS_LABELS),

            SelectFilter::make('priority', 'Priority')
                ->options(self::PRIORITY_LABELS),

            SelectFilter::make('service_tier', 'Service Tier')
                ->options(self::SERVICE_TIER_LABELS),

            SelectFilter::make('organization_id', 'Organization')
                ->searchable()
                ->asyncOptions(
                    baseQuery: static fn (): Builder => StressOrganization::query()->orderBy('name'),
                    searchUsing: static function (Builder $query, string $search): void {
                        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                        $pattern = "%{$escaped}%";
                        $query->where(static function (Builder $nested) use ($pattern): void {
                            $nested->where('name', 'like', $pattern)
                                ->orWhere('code', 'like', $pattern);
                        });
                    },
                    valueKey: 'id',
                    labelKey: 'name',
                ),

            SelectFilter::make('warehouse_id', 'Warehouse')
                ->searchable()
                ->asyncOptions(
                    baseQuery: static fn (): Builder => StressWarehouse::query()->orderBy('code'),
                    searchUsing: static function (Builder $query, string $search): void {
                        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                        $pattern = "%{$escaped}%";
                        $query->where(static function (Builder $nested) use ($pattern): void {
                            $nested->where('code', 'like', $pattern)
                                ->orWhere('name', 'like', $pattern)
                                ->orWhere('city', 'like', $pattern);
                        });
                    },
                    valueKey: 'id',
                    labelKey: 'name',
                ),

            SelectFilter::make('carrier_id', 'Carrier')
                ->searchable()
                ->options(static fn (): array => self::safeCarrierOptions()),

            MultiSelectFilter::make('tags', 'Tags')
                ->searchable()
                ->options(static fn (): array => self::safeTagOptions())
                ->query(static function (Builder $query, array $values): void {
                    $query->whereHas('tags', static function (Builder $tagQuery) use ($values): void {
                        $tagQuery->whereIn('stress_tags.slug', $values);
                    });
                }),

            NumberRangeFilter::make('risk_score', 'Risk Score')
                ->min(0)
                ->max(100)
                ->step(5),

            BooleanFilter::make('is_insured', 'Insured'),

            TrashedFilter::make('trashed', 'Archive State'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All Shipments')
                ->default(true)
                ->withCounts(false),

            TableTab::make('in_transit', 'In Transit')
                ->matchesValue('status', 'in_transit')
                ->badgeTone('info')
                ->withCounts(false),

            TableTab::make('customs_hold', 'Customs Hold')
                ->matchesValue('status', 'customs_hold')
                ->badgeTone('warning')
                ->withCounts(false),

            TableTab::make('critical_high_risk', 'Critical / High Risk')
                ->query(static function (Builder $query): void {
                    $model = $query->getModel();
                    $priorityCol = $model->qualifyColumn('priority');
                    $riskCol = $model->qualifyColumn('risk_score');

                    $query->where(static function (Builder $nested) use ($priorityCol, $riskCol): void {
                        $nested->where($priorityCol, 'critical')
                            ->orWhere($riskCol, '>=', 80);
                    });
                })
                ->badgeTone('danger')
                ->withCounts(false),

            TableTab::make('exceptions', 'Exceptions')
                ->matchesValue('status', 'exception')
                ->badgeTone('danger')
                ->withCounts(false),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('high_risk_customs', 'High-Risk Customs')
                ->group('Compliance')
                ->filters([
                    'status' => 'customs_hold',
                    'risk_score' => ['min' => 70],
                ])
                ->sort([['column' => 'risk_score', 'direction' => 'desc']]),

            PresetView::make('critical_express_ops', 'Critical Express Ops')
                ->group('Operations')
                ->filters([
                    'priority' => 'critical',
                ])
                ->sort([['column' => 'id', 'direction' => 'desc']]),

            PresetView::make('insured_top_value', 'Insured Top Value')
                ->group('Finance')
                ->filters([
                    'is_insured' => true,
                ])
                ->sort([['column' => 'declared_value_cents', 'direction' => 'desc']]),
        ];
    }

    public function rowActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;
        $canArchive = static fn (Request $request, mixed $row = null): bool => $request->user()?->role?->canMutate() === true
            && ($row === null || ! method_exists($row, 'trashed') || ! (bool) $row->trashed());
        $canRestore = static fn (Request $request, mixed $row = null): bool => $request->user()?->role?->canMutate() === true
            && ($row === null || ! method_exists($row, 'trashed') || (bool) $row->trashed());

        return [
            OpenDetailAction::make('open_detail', 'Inspect Details')
                ->presentation(DetailPresentation::SlideOver)
                ->authorize(true),

            TransitionAction::make('mark_in_transit', 'Mark In Transit')
                ->column('status')
                ->from(['draft', 'manifested'])
                ->to('in_transit')
                ->note(required: false, fieldName: 'note', label: 'Dispatch Note')
                ->beforeSave(static function (StressShipment $shipment): void {
                    if ($shipment->dispatched_at === null) {
                        $shipment->dispatched_at = now()->toImmutable();
                    }
                })
                ->afterTransition(static function (StressShipment $shipment, array $input, Request $request): void {
                    $note = trim((string) ($input['note'] ?? ''));

                    if ($note !== '') {
                        $shipment->auditNotes()->create([
                            'author' => $request->user()?->name ?? 'Operations',
                            'category' => 'routing',
                            'body' => mb_substr($note, 0, 255),
                            'created_at' => now()->toImmutable(),
                        ]);

                        $shipment->setAttribute('audit_notes_count', ((int) ($shipment->audit_notes_count ?? 0)) + 1);
                    }
                })
                ->authorize($canMutate),

            RowAction::make('add_audit_note', 'Add Compliance Note')
                ->icon('document-text')
                ->authorize($canMutate)
                ->fields([
                    ActionField::select('category', 'Category', [
                        'compliance' => 'Compliance',
                        'customs' => 'Customs',
                        'damage' => 'Damage',
                        'routing' => 'Routing',
                        'sla' => 'SLA',
                    ])->default('compliance')->required(),

                    ActionField::textarea('body', 'Audit Note')
                        ->required()
                        ->rules(['required', 'string', 'max:255']),
                ])
                ->handle(static function (StressShipment $shipment, array $input, Request $request): ActionResult {
                    $shipment->auditNotes()->create([
                        'author' => $request->user()?->name ?? 'Operations',
                        'category' => (string) ($input['category'] ?? 'compliance'),
                        'body' => trim((string) $input['body']),
                        'created_at' => now()->toImmutable(),
                    ]);

                    $fresh = $shipment->newQuery()
                        ->with(['organization.region', 'warehouse', 'carrier', 'customsDeclaration', 'tags'])
                        ->withCount(['legs', 'auditNotes'])
                        ->find($shipment->id) ?? $shipment;

                    return ActionResult::success("Added compliance note to {$shipment->reference_code}.")
                        ->refreshRow($fresh);
                }),

            FilterByRowAction::make('filter_same_org', 'Filter Same Org')
                ->filterBy(['organization_id' => 'organization_id'])
                ->authorize(true),

            ClipboardAction::make('copy_reference', 'Copy Reference')
                ->copyColumn('reference_code', 'Reference code copied.')
                ->authorize(true),

            DeleteAction::make('archive', 'Archive Shipment')
                ->undoable(true)
                ->authorize($canArchive),

            RestoreAction::make('restore', 'Restore')
                ->authorize($canRestore),
        ];
    }

    public function bulkActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            BulkAction::make('bulk_dispatch', 'Dispatch Selected')
                ->icon('truck')
                ->eligibleWhen(
                    static fn (StressShipment $shipment): bool => in_array($shipment->status, ['draft', 'manifested'], true),
                    'Only draft or manifested shipments can be dispatched.',
                )
                ->authorize($canMutate)
                ->handle(static function (Collection $rows): ActionResult {
                    $now = now()->toImmutable();
                    $ids = $rows->modelKeys();

                    if ($ids !== []) {
                        $timestamp = $now->toDateTimeString();

                        DB::connection('stress')->transaction(static function () use ($ids, $timestamp): void {
                            foreach (array_chunk($ids, 500) as $chunkIds) {
                                StressShipment::query()
                                    ->whereKey($chunkIds)
                                    ->whereNull('dispatched_at')
                                    ->update(['dispatched_at' => $timestamp]);

                                StressShipment::query()
                                    ->whereKey($chunkIds)
                                    ->update([
                                        'status' => 'in_transit',
                                        'updated_at' => $timestamp,
                                    ]);
                            }
                        });
                    }

                    return ActionResult::success("Dispatched {$rows->count()} shipment(s) to In Transit.")
                        ->clearSelection()
                        ->refreshTable();
                }),

            BulkAction::make('bulk_set_priority', 'Set Priority')
                ->icon('bolt')
                ->authorize($canMutate)
                ->fields([
                    ActionField::select('priority', 'Priority', self::PRIORITY_LABELS)
                        ->required(),
                ])
                ->handle(static function (Collection $rows, array $input): ActionResult {
                    $priority = (string) ($input['priority'] ?? 'standard');
                    $ids = $rows->modelKeys();

                    if ($ids !== []) {
                        StressShipment::query()
                            ->whereKey($ids)
                            ->update([
                                'priority' => $priority,
                                'updated_at' => now()->toDateTimeString(),
                            ]);
                    }

                    return ActionResult::success("Updated priority to {$priority} on {$rows->count()} shipment(s).")
                        ->clearSelection()
                        ->refreshTable();
                }),

            BulkAction::make('bulk_assign_tag', 'Attach Operational Tag')
                ->icon('tag')
                ->authorize($canMutate)
                ->fields([
                    ActionField::select('tag_slug', 'Operational Tag', static fn (): array => self::safeTagOptions())
                        ->required(),
                ])
                ->handle(static function (Collection $rows, array $input, Request $request): ActionResult {
                    $slug = (string) ($input['tag_slug'] ?? '');
                    $tag = StressTag::query()->where('slug', $slug)->first();

                    if (! $tag instanceof StressTag) {
                        return ActionResult::danger("Unknown operational tag [{$slug}].");
                    }

                    $role = $request->user()?->role?->value ?? 'manager';
                    $shipmentIds = [];

                    foreach ($rows as $shipment) {
                        if ($shipment instanceof StressShipment) {
                            $shipmentIds[$shipment->id] = true;
                        }
                    }

                    $pivotRows = [];

                    foreach (array_keys($shipmentIds) as $shipmentId) {
                        $pivotRows[] = [
                            'shipment_id' => $shipmentId,
                            'tag_id' => $tag->id,
                            'assigned_by' => $role,
                        ];
                    }

                    foreach (array_chunk($pivotRows, 500) as $chunk) {
                        DB::connection('stress')
                            ->table('stress_shipment_tag')
                            ->insertOrIgnore($chunk);
                    }

                    return ActionResult::success("Attached tag [{$tag->name}] to {$rows->count()} shipment(s).")
                        ->clearSelection()
                        ->refreshTable();
                }),

            DeleteAction::make('bulk_archive', 'Archive Selected')
                ->undoable(true)
                ->authorize($canMutate),
        ];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()
            ->mode(ExpandMode::Lazy)
            ->presentation(DetailPresentation::SlideOver)
            ->drawerWidth('2xl')
            ->detail(static function (RowDetail $detail, StressShipment $shipment): void {
                $shipment->loadMissing([
                    'organization.region',
                    'warehouse',
                    'carrier',
                    'customsDeclaration',
                    'tags',
                    'legs',
                    'auditNotes',
                ]);

                $metadata = is_array($shipment->metadata) ? $shipment->metadata : [];
                $customs = $shipment->customsDeclaration;

                $legItems = [];

                foreach ($shipment->legs as $leg) {
                    /** @var StressShipmentLeg $leg */
                    $legItems["Leg #{$leg->sequence}: {$leg->origin_code} → {$leg->destination_code}"] = sprintf(
                        '%s • %s • %s km',
                        strtoupper($leg->transport_mode),
                        $leg->status,
                        number_format($leg->distance_km),
                    );
                }

                if ($legItems === []) {
                    $legItems['Route'] = 'No legs recorded';
                }

                $noteItems = [];

                foreach ($shipment->auditNotes->take(10) as $note) {
                    /** @var StressAuditNote $note */
                    $timestamp = $note->created_at?->toIso8601String() ?? '—';
                    $noteItems["[{$note->category}] {$note->author} ({$timestamp})"] = $note->body;
                }

                if ($noteItems === []) {
                    $noteItems['Compliance Log'] = 'No audit notes recorded';
                }

                $detail
                    ->heading("Shipment {$shipment->reference_code}")
                    ->stats([
                        DetailStat::make('Declared Value', sprintf('$%s', number_format($shipment->declared_value_cents / 100, 2)))
                            ->tone('info'),
                        DetailStat::make('Weight', sprintf('%.1f kg', $shipment->weight_grams / 1000)),
                        DetailStat::make('Risk Score', $shipment->risk_score)
                            ->tone($shipment->risk_score >= 70 ? 'danger' : ($shipment->risk_score >= 40 ? 'warning' : 'success')),
                        DetailStat::make('Legs', $shipment->legs->count()),
                    ])
                    ->tabs([
                        'overview' => static function (RowDetail $tab) use ($shipment, $metadata, $customs): void {
                            $tab->keyValue([
                                'Organization' => $shipment->organization?->name ?? '—',
                                'Region' => $shipment->organization?->region?->name ?? '—',
                                'Warehouse' => $shipment->warehouse !== null
                                    ? "{$shipment->warehouse->code} ({$shipment->warehouse->city}, {$shipment->warehouse->country_code})"
                                    : '—',
                                'Carrier' => $shipment->carrier !== null
                                    ? "{$shipment->carrier->name} ({$shipment->carrier->service_class})"
                                    : '—',
                                'Service Tier' => self::SERVICE_TIER_LABELS[$shipment->service_tier] ?? $shipment->service_tier,
                                'Insured' => $shipment->is_insured ? 'Yes' : 'No',
                                'Signature Required' => $shipment->requires_signature ? 'Yes' : 'No',
                                'Incoterms' => (string) ($metadata['incoterms'] ?? '—'),
                                'HS Code' => (string) ($metadata['hs_code'] ?? '—'),
                                'Temperature (C)' => isset($metadata['temperature_c']) ? (string) $metadata['temperature_c'].'°C' : '—',
                                'Broker Code' => (string) ($metadata['broker_code'] ?? '—'),
                                'SLA Breach Risk' => (string) ($metadata['sla_breach_risk'] ?? '—'),
                                'Dispatched At' => $shipment->dispatched_at?->toIso8601String() ?? 'Pending',
                                'ETA' => $shipment->eta_at?->toIso8601String() ?? '—',
                                'Delivered At' => $shipment->delivered_at?->toIso8601String() ?? '—',
                            ], heading: 'Shipment Profile & Metadata');

                            $tab->keyValue($customs !== null ? [
                                'Declaration #' => $customs->declaration_number,
                                'Clearance Status' => $customs->clearance_status,
                                'Duty Amount' => sprintf('$%s', number_format($customs->duty_cents / 100, 2)),
                                'Broker' => $customs->broker_name,
                            ] : [
                                'Status' => 'No customs declaration required',
                            ], heading: 'Customs Declaration');
                        },
                        'legs' => static function (RowDetail $tab) use ($legItems): void {
                            $tab->keyValue($legItems, heading: 'Transit Legs');
                        },
                        'audit_notes' => static function (RowDetail $tab) use ($noteItems): void {
                            $tab->keyValue($noteItems, heading: 'Recent Audit & Compliance Notes');
                        },
                    ]);
            });
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Queued)
            ->filename(static fn (): string => 'stress-shipments-'.now()->format('Ymd-His'))
            ->maxRows(100000)
            ->chunkSize(2000)
            ->allowColumnSelection(true)
            ->allowScopeSelection(true)
            ->authorize(true);
    }

    public function emptyState(): ?EmptyState
    {
        return EmptyState::make()
            ->heading('No stress shipments seeded yet')
            ->description('Run php artisan demo:seed-stress --rows=1050000 to populate 1.05M shipments and 5.35M relational rows.')
            ->filteredHeading('No shipments match your active query')
            ->filteredDescription('Clear one or more filters or switch back to the All Shipments tab.')
            ->icon('server-stack');
    }

    /**
     * @return array<string, string>
     */
    private static function safeCarrierOptions(): array
    {
        try {
            return StressCarrier::query()
                ->orderBy('name')
                ->pluck('name', 'id')
                ->mapWithKeys(static fn (string $name, int|string $id): array => [(string) $id => $name])
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, string>
     */
    private static function safeTagOptions(): array
    {
        try {
            return StressTag::query()
                ->orderBy('name')
                ->pluck('name', 'slug')
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, string>
     */
    private static function safeTagColors(): array
    {
        try {
            return StressTag::query()
                ->pluck('tone', 'slug')
                ->all();
        } catch (Throwable) {
            return [];
        }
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

    /**
     * @param  list<string>  $allowed
     */
    private function resolveAllowlistedOption(
        ?Request $querySource,
        ?Request $sessionSource,
        string $queryKey,
        string $sessionKey,
        array $allowed,
        string $default,
    ): string {
        $fromQuery = $querySource?->query($queryKey);

        if (is_string($fromQuery) && in_array($fromQuery, $allowed, true)) {
            return $fromQuery;
        }

        if ($sessionSource !== null && $sessionSource->hasSession()) {
            $stored = $sessionSource->session()->get($sessionKey);

            if (is_string($stored) && in_array($stored, $allowed, true)) {
                return $stored;
            }
        }

        return $default;
    }
}
