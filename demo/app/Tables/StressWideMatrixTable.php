<?php

declare(strict_types=1);

namespace App\Tables;

use App\Models\Stress\StressCarrier;
use App\Models\Stress\StressOrganization;
use App\Models\Stress\StressShipment;
use App\Models\Stress\StressTag;
use App\Models\Stress\StressWarehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\EmptyState;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\ExecutionMode;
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
use Throwable;

/**
 * 50-column wide matrix table on the isolated 'stress' connection with 2L/2R default pinning and horizontal/vertical scrolling.
 *
 * @extends AbstractTable<StressShipment>
 */
final class StressWideMatrixTable extends AbstractTable
{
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

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Cursor)
            ->countStrategy(CountStrategy::Capped, cap: 50000, cacheTtl: 60)
            ->tabCounts(TabCountMode::None)
            ->perPageOptions([15, 20, 25, 50])
            ->defaultPerPage(20)
            ->maxPage(null)
            ->topScrollbar(true)
            ->maxHeight('520px')
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('stress_wide')
            ->routeNamePrefix('demo.stress-test.wide-matrix')
            ->inertiaPropName('wideMatrixTable')
            ->allowGuestMutations()
            ->allowMultiSort(true, maxColumns: 3)
            ->allowColumnVisibility(true)
            ->allowColumnOrdering(true)
            ->allowColumnPinning(true)
            ->allowColumnResizing(true)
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
            ->with(['organization.region', 'warehouse', 'carrier', 'customsDeclaration', 'tags', 'legs'])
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
            // Default Left-Pinned (2)
            TextColumn::make('reference_code', 'Reference')
                ->sortable()
                ->searchable()
                ->pinnable()
                ->defaultPin(PinPosition::Left)
                ->width('155px')
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('organization_name', 'Organization')
                ->attribute('organization.name')
                ->pinnable()
                ->defaultPin(PinPosition::Left)
                ->width('200px'),

            // Core Shipment Fields
            NumberColumn::make('id', 'ID')
                ->sortable()
                ->defaultSort('desc')
                ->decimals(0)
                ->pinnable()
                ->width('96px'),

            BadgeColumn::make('priority', 'Priority')
                ->sortable()
                ->pinnable()
                ->width('125px')
                ->component(
                    SelectCell::make()
                        ->options(self::PRIORITY_LABELS)
                        ->colors(self::PRIORITY_COLORS)
                        ->authorize($canMutate),
                ),

            BadgeColumn::make('service_tier', 'Service Tier')
                ->sortable()
                ->unindexedOk()
                ->pinnable()
                ->width('135px')
                ->component(
                    BadgeCell::make()
                        ->labels(self::SERVICE_TIER_LABELS)
                        ->colors([
                            'standard' => 'neutral',
                            'cold_chain' => 'info',
                            'hazmat' => 'danger',
                            'oversized' => 'warning',
                            'white_glove' => 'success',
                        ])
                        ->defaultTone('neutral'),
                ),

            NumberColumn::make('weight_grams', 'Weight (g)')
                ->decimals(0)
                ->suffix(' g')
                ->pinnable()
                ->width('125px'),

            NumberColumn::make('risk_score', 'Risk Score')
                ->sortable()
                ->decimals(0)
                ->pinnable()
                ->width('115px')
                ->component(
                    EditableNumberCell::make()
                        ->min(0)
                        ->max(100)
                        ->step(1)
                        ->authorize($canMutate),
                ),

            BooleanColumn::make('is_insured', 'Insured')
                ->pinnable()
                ->width('120px')
                ->component(
                    ToggleCell::make()
                        ->onLabel('Insured')
                        ->offLabel('Uninsured')
                        ->authorize($canMutate),
                ),

            BooleanColumn::make('requires_signature', 'Signature Req')
                ->pinnable()
                ->width('130px')
                ->component(
                    ToggleCell::make()
                        ->onLabel('Required')
                        ->offLabel('Optional')
                        ->authorize($canMutate),
                ),

            DateColumn::make('dispatched_at', 'Dispatched At')
                ->sortable()
                ->pinnable()
                ->nulls(NullsPosition::Last)
                ->coalesce('9999-12-31 23:59:59')
                ->format('datetime')
                ->width('185px'),

            DateColumn::make('eta_at', 'ETA')
                ->format('datetime')
                ->pinnable()
                ->width('185px'),

            DateColumn::make('delivered_at', 'Delivered At')
                ->format('datetime')
                ->width('185px'),

            DateColumn::make('created_at', 'Created At')
                ->format('datetime')
                ->width('185px'),

            DateColumn::make('updated_at', 'Updated At')
                ->format('datetime')
                ->width('185px'),

            // Organization & Region Relations
            TextColumn::make('organization_code', 'Org Code')
                ->attribute('organization.code')
                ->pinnable()
                ->width('125px')
                ->component(CodeCell::make()->copyable(false)),

            BadgeColumn::make('organization_tier', 'Org Tier')
                ->attribute('organization.tier')
                ->width('125px')
                ->component(
                    BadgeCell::make()
                        ->colors([
                            'enterprise' => 'success',
                            'growth' => 'info',
                            'midmarket' => 'warning',
                            'startup' => 'neutral',
                        ])
                        ->defaultTone('neutral'),
                ),

            NumberColumn::make('organization_sla_hours', 'Org SLA (h)')
                ->attribute('organization.sla_hours')
                ->decimals(0)
                ->suffix(' h')
                ->width('115px'),

            TextColumn::make('region_code', 'Region')
                ->attribute('organization.region.code')
                ->pinnable()
                ->width('110px')
                ->component(BadgeCell::make()->defaultTone('info')),

            TextColumn::make('region_name', 'Region Name')
                ->attribute('organization.region.name')
                ->width('175px'),

            TextColumn::make('region_timezone', 'Hub Timezone')
                ->attribute('organization.region.hub_timezone')
                ->width('175px'),

            // Warehouse Relation
            TextColumn::make('warehouse_code', 'Warehouse')
                ->attribute('warehouse.code')
                ->pinnable()
                ->width('120px')
                ->component(CodeCell::make()->copyable(false)),

            TextColumn::make('warehouse_name', 'Warehouse Name')
                ->attribute('warehouse.name')
                ->width('175px'),

            TextColumn::make('warehouse_city', 'WH City')
                ->attribute('warehouse.city')
                ->width('140px'),

            TextColumn::make('warehouse_country', 'WH Country')
                ->attribute('warehouse.country_code')
                ->width('115px')
                ->component(BadgeCell::make()->defaultTone('neutral')),

            // Carrier Relation
            TextColumn::make('carrier_id', 'Carrier')
                ->attribute('carrier_id')
                ->pinnable()
                ->width('175px')
                ->component(
                    SelectCell::make()
                        ->saveForeignKey('carrier')
                        ->options(static fn (): array => self::safeCarrierOptions())
                        ->authorize($canMutate),
                ),

            TextColumn::make('carrier_code', 'Carrier Code')
                ->attribute('carrier.code')
                ->width('125px')
                ->component(CodeCell::make()->copyable(false)),

            BadgeColumn::make('carrier_service_class', 'Carrier Class')
                ->attribute('carrier.service_class')
                ->width('130px')
                ->component(
                    BadgeCell::make()
                        ->colors([
                            'air' => 'info',
                            'ocean' => 'neutral',
                            'ground' => 'success',
                            'rail' => 'warning',
                        ])
                        ->defaultTone('neutral'),
                ),

            NumberColumn::make('carrier_on_time_pct', 'Carrier On-Time %')
                ->value(static fn (StressShipment $shipment): ?float => $shipment->carrier !== null
                    ? round($shipment->carrier->on_time_rate / 100, 2)
                    : null)
                ->decimals(2)
                ->suffix('%')
                ->width('145px'),

            // Customs Declaration Relation (hasOne nullable)
            TextColumn::make('customs_declaration_number', 'Customs Decl #')
                ->attribute('customsDeclaration.declaration_number')
                ->width('180px')
                ->component(CodeCell::make()->copyable(false)),

            BadgeColumn::make('customs_status', 'Customs Status')
                ->attribute('customsDeclaration.clearance_status')
                ->pinnable()
                ->width('135px')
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

            MoneyColumn::make('customs_duty_cents', 'Customs Duty')
                ->attribute('customsDeclaration.duty_cents')
                ->currency('USD')
                ->inCents(true)
                ->width('135px'),

            TextColumn::make('customs_broker', 'Customs Broker')
                ->attribute('customsDeclaration.broker_name')
                ->width('195px'),

            // Tags (BelongsToMany) + Counts
            Column::make('tags', 'Tags')
                ->attribute('tags')
                ->with(['tags'])
                ->pinnable()
                ->width('220px')
                ->exportFormat(static fn (mixed $value, StressShipment $shipment): string => $shipment->tags->pluck('slug')->implode(', '))
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->maxVisibleTags(2)
                        ->syncRelation('tags', lookupColumn: 'slug')
                        ->options(static fn (): array => self::safeTagOptions())
                        ->colors(self::safeTagColors())
                        ->authorize($canMutate)
                        ->saveUsing(static function (StressShipment $shipment, mixed $value, Request $request): void {
                            $slugs = is_array($value)
                                ? array_values(array_unique(array_filter(
                                    array_map('strval', $value),
                                    static fn (string $slug): bool => $slug !== '',
                                )))
                                : [];

                            $tagIds = $slugs === []
                                ? []
                                : StressTag::query()->whereIn('slug', $slugs)->pluck('id')->all();

                            $assignedBy = $request->user()?->role?->value ?? 'operations';
                            $shipment->tags()->syncWithPivotValues($tagIds, ['assigned_by' => $assignedBy]);
                            $shipment->unsetRelation('tags');
                        }),
                ),

            NumberColumn::make('tags_count', 'Tags Count')
                ->value(static fn (StressShipment $shipment): int => $shipment->tags->count())
                ->decimals(0)
                ->width('110px'),

            NumberColumn::make('legs_count', 'Legs')
                ->decimals(0)
                ->suffix(' legs')
                ->width('105px'),

            NumberColumn::make('audit_notes_count', 'Audit Notes')
                ->decimals(0)
                ->width('115px'),

            // Route Legs (hasMany) Derived Columns
            TextColumn::make('primary_leg_route', 'Primary Route')
                ->value(static function (StressShipment $shipment): ?string {
                    $leg = $shipment->legs->first();

                    return $leg !== null ? "{$leg->origin_code} -> {$leg->destination_code}" : null;
                })
                ->width('170px'),

            BadgeColumn::make('primary_leg_mode', 'Primary Mode')
                ->value(static fn (StressShipment $shipment): ?string => $shipment->legs->first()?->transport_mode)
                ->width('130px')
                ->component(
                    BadgeCell::make()
                        ->colors([
                            'air' => 'info',
                            'ocean' => 'neutral',
                            'ground' => 'success',
                            'rail' => 'warning',
                        ])
                        ->defaultTone('neutral'),
                ),

            NumberColumn::make('total_distance_km', 'Total Distance')
                ->value(static fn (StressShipment $shipment): int => (int) $shipment->legs->sum('distance_km'))
                ->decimals(0)
                ->suffix(' km')
                ->width('135px'),

            // JSON Metadata Extractions (5)
            TextColumn::make('incoterms', 'Incoterms')
                ->jsonPath('metadata->incoterms')
                ->width('115px')
                ->component(BadgeCell::make()->defaultTone('neutral')),

            TextColumn::make('hs_code', 'HS Code')
                ->jsonPath('metadata->hs_code')
                ->width('125px')
                ->component(CodeCell::make()->copyable(false)),

            NumberColumn::make('temperature_c', 'Temp (°C)')
                ->jsonPath('metadata->temperature_c')
                ->decimals(1)
                ->suffix(' °C')
                ->width('120px'),

            TextColumn::make('broker_code', 'Broker Code')
                ->jsonPath('metadata->broker_code')
                ->width('130px')
                ->component(CodeCell::make()->copyable(false)),

            BadgeColumn::make('sla_breach_risk', 'SLA Breach Risk')
                ->jsonPath('metadata->sla_breach_risk')
                ->width('140px')
                ->component(
                    BadgeCell::make()
                        ->colors([
                            'high' => 'danger',
                            'medium' => 'warning',
                            'low' => 'success',
                        ])
                        ->defaultTone('neutral'),
                ),

            // Computed Metrics (4)
            NumberColumn::make('weight_kg', 'Weight (kg)')
                ->value(static fn (StressShipment $shipment): float => round($shipment->weight_grams / 1000, 2))
                ->decimals(2)
                ->suffix(' kg')
                ->width('125px'),

            NumberColumn::make('value_per_kg_usd', 'Value / kg')
                ->value(static fn (StressShipment $shipment): float => $shipment->weight_grams > 0
                    ? round(($shipment->declared_value_cents / 100) / ($shipment->weight_grams / 1000), 2)
                    : 0.0)
                ->decimals(2)
                ->prefix('$')
                ->width('135px'),

            NumberColumn::make('duty_ratio_pct', 'Duty Ratio %')
                ->value(static fn (StressShipment $shipment): ?float => $shipment->customsDeclaration !== null && $shipment->declared_value_cents > 0
                    ? round(($shipment->customsDeclaration->duty_cents / $shipment->declared_value_cents) * 100, 2)
                    : null)
                ->decimals(2)
                ->suffix('%')
                ->width('125px'),

            NumberColumn::make('transit_window_hours', 'Transit Window')
                ->value(static fn (StressShipment $shipment): ?float => $shipment->dispatched_at !== null && $shipment->eta_at !== null
                    ? round($shipment->dispatched_at->diffInMinutes($shipment->eta_at, absolute: false) / 60, 1)
                    : null)
                ->decimals(1)
                ->suffix(' h')
                ->width('140px'),

            // Default Right-Pinned (2)
            MoneyColumn::make('declared_value_cents', 'Declared Value')
                ->currency('USD')
                ->inCents(true)
                ->sortable()
                ->pinnable()
                ->defaultPin(PinPosition::Right)
                ->width('145px'),

            BadgeColumn::make('status', 'Status')
                ->sortable()
                ->pinnable()
                ->defaultPin(PinPosition::Right)
                ->width('155px')
                ->component(
                    SelectCell::make()
                        ->options(self::STATUS_LABELS)
                        ->colors(self::STATUS_COLORS)
                        ->authorize($canMutate),
                ),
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

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Queued)
            ->filename(static fn (): string => 'stress-wide-matrix-'.now()->format('Ymd-His'))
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
            ->description('Run php artisan demo:seed-stress --rows=1050000 to populate the 50-column stress matrix.')
            ->filteredHeading('No shipments match your active query')
            ->filteredDescription('Clear one or more filters or switch back to All Shipments.')
            ->icon('table-cells');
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
}
