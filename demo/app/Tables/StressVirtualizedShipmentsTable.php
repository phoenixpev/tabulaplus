<?php

declare(strict_types=1);

namespace App\Tables;

use App\Models\Stress\StressCarrier;
use App\Models\Stress\StressShipment;
use App\Models\Stress\StressTag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\ClipboardAction;
use Tabula\Actions\FilterByRowAction;
use Tabula\Actions\TransitionAction;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\PinPosition;
use Tabula\Enums\SearchMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Throwable;

/**
 * Fully virtualized (unpaginated, chunk-loaded, variable-row-height) view of the 1M+ stress shipments.
 *
 * @extends AbstractTable<StressShipment>
 */
final class StressVirtualizedShipmentsTable extends AbstractTable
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
            // rowHeight is only an estimate for rows that have not been measured yet: rows here are
            // naturally ~53-97px (status/priority chips, multi-tag cells) and may change at runtime
            // (density, wrap mode), so the grid measures real rows instead of trusting it.
            ->virtualize(true, chunkSize: 200, rowHeight: 60)
            ->maxHeight('600px')
            ->topScrollbar(true)
            ->countStrategy(CountStrategy::Cached, cacheTtl: 60)
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('stress_virt')
            ->routeNamePrefix('demo.stress-test.virtualized')
            ->inertiaPropName('virtualizedTable')
            ->allowGuestMutations()
            ->allowColumnVisibility(true)
            ->allowColumnOrdering(true)
            ->allowColumnPinning(true)
            ->allowColumnResizing(true)
            ->keyboardNavigation(true)
            ->contextMenu(true)
            ->debug(true);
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

                if ($query->getConnection()->getDriverName() === 'pgsql') {
                    $query->whereRaw("LOWER({$wrapped}) LIKE LOWER(?) ESCAPE '!'", ["{$escaped}%"]);

                    return;
                }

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
                ->defaultPin(PinPosition::Left)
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

            TextColumn::make('region_name', 'Region')
                ->attribute('organization.region.name')
                ->pinnable(),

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

            TextColumn::make('tags', 'Tags')
                ->attribute('tags')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->maxVisibleTags(2)
                        ->syncRelation('tags', lookupColumn: 'slug')
                        ->options(static fn (): array => self::safeTagOptions())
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

            DateColumn::make('dispatched_at', 'Dispatched')
                ->sortable()
                ->pinnable()
                ->nulls(null)
                ->format('datetime'),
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
        ];
    }

    public function rowActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            ClipboardAction::make('copy_reference', 'Copy Reference')
                ->copyColumn('reference_code', 'Reference code copied.')
                ->authorize(true),

            FilterByRowAction::make('filter_same_org', 'Filter Same Org')
                ->filterBy(['organization_id' => 'organization_id'])
                ->authorize(true),

            TransitionAction::make('mark_in_transit', 'Mark In Transit')
                ->column('status')
                ->from(['draft', 'manifested'])
                ->to('in_transit')
                ->beforeSave(static function (StressShipment $shipment): void {
                    if ($shipment->dispatched_at === null) {
                        $shipment->dispatched_at = now()->toImmutable();
                    }
                })
                ->authorize($canMutate),
        ];
    }

    public function bulkActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            BulkAction::make('bulk_set_status', 'Set Status')
                ->icon('bolt')
                ->authorize($canMutate)
                ->fields([
                    ActionField::select('status', 'Status', self::STATUS_LABELS)
                        ->required(),
                ])
                ->handle(static function (Collection $rows, array $input): ActionResult {
                    $status = (string) ($input['status'] ?? 'draft');
                    $ids = $rows->modelKeys();

                    if ($ids !== [] && isset(self::STATUS_LABELS[$status])) {
                        StressShipment::query()
                            ->whereKey($ids)
                            ->update([
                                'status' => $status,
                                'updated_at' => now()->toDateTimeString(),
                            ]);
                    }

                    return ActionResult::success("Updated status to {$status} on {$rows->count()} shipment(s).")
                        ->clearSelection()
                        ->refreshTable();
                }),
        ];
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
}
