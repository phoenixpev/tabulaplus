<?php

declare(strict_types=1);

namespace App\Tables;

use App\Models\Stress\StressShipment;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Enums\PinPosition;
use Tabula\Enums\SearchMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryContext;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Throwable;

/**
 * Unpaginated scale-slice stress table loading 500..5,000 rows via primary-key-bounded id <= $slice.
 *
 * @extends AbstractTable<StressShipment>
 */
final class UnpaginatedStressSliceTable extends AbstractTable
{
    public const int DEFAULT_SLICE = 500;

    /** @var list<int> */
    public const array ALLOWED_SLICES = [500, 1000, 2500, 5000];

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

    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * Resolve and strictly whitelist the `?slice=500|1000|2500|5000` query parameter.
     */
    public static function resolveSlice(?Request $request = null): int
    {
        $resolvedRequest = $request ?? self::resolveCurrentRequest();

        if ($resolvedRequest === null) {
            return self::DEFAULT_SLICE;
        }

        $raw = $resolvedRequest->query('slice');

        if (! is_int($raw) && ! is_string($raw)) {
            return self::DEFAULT_SLICE;
        }

        $parsed = filter_var($raw, FILTER_VALIDATE_INT);

        if ($parsed === false) {
            return self::DEFAULT_SLICE;
        }

        return in_array($parsed, self::ALLOWED_SLICES, true) ? $parsed : self::DEFAULT_SLICE;
    }

    /**
     * Gracefully degrade to an empty in-memory source when the stress connection is unmigrated.
     */
    public function dataSource(): ?DataSource
    {
        try {
            if (! Schema::connection('stress')->hasTable('stress_shipments')) {
                return CollectionDataSource::make([], 'id');
            }
        } catch (Throwable) {
            return CollectionDataSource::make([], 'id');
        }

        return null;
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->withoutPagination()
            ->maxHeight('520px')
            ->topScrollbar(true)
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('unpag_stress')
            ->routeNamePrefix('demo.unpaginated.stress-slice')
            ->inertiaPropName('unpaginatedStressTable')
            ->allowColumnVisibility(true)
            ->allowColumnPinning(true)
            ->allowColumnResizing(true)
            ->allowMultiSort(true, maxColumns: 3)
            ->debug(true);
    }

    /**
     * @return Builder<StressShipment>
     */
    public function query(): Builder
    {
        return StressShipment::query()
            ->with(['organization.region', 'warehouse', 'carrier']);
    }

    /**
     * @param  Builder<StressShipment>  $query
     */
    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        $slice = self::resolveSlice($context->request);

        $query->where($query->getModel()->qualifyColumn('id'), '<=', $slice);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['reference_code'])
            ->mode(SearchMode::StartsWith)
            ->placeholder('Prefix search reference (e.g. SHP-0000)...')
            ->query(static function (Builder $query, string $term): void {
                $escaped = strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']);
                $qualified = $query->getModel()->qualifyColumn('reference_code');
                $wrapped = $query->getQuery()->getGrammar()->wrap($qualified);
                $driver = $query->getConnection()->getDriverName();

                if ($driver === 'pgsql') {
                    $query->whereRaw("LOWER({$wrapped}) LIKE LOWER(?) ESCAPE '!'", ["{$escaped}%"]);

                    return;
                }

                $query->whereRaw("{$wrapped} LIKE ? ESCAPE '!'", ["{$escaped}%"]);
            });
    }

    public function columns(): array
    {
        return [
            NumberColumn::make('id', 'ID')
                ->width('96px')
                ->decimals(0)
                ->alignRight()
                ->sortable()
                ->defaultSort('asc')
                ->pinnable()
                ->defaultPin(PinPosition::Left),

            TextColumn::make('reference_code', 'Reference')
                ->width('155px')
                ->sortable()
                ->searchable()
                ->monospace()
                ->pinnable()
                ->defaultPin(PinPosition::Left),

            TextColumn::make('organization_name', 'Organization')
                ->width('190px')
                ->attribute('organization.name')
                ->pinnable(),

            BadgeColumn::make('region_code', 'Region')
                ->width('110px')
                ->attribute('organization.region.code')
                ->pinnable()
                ->component(BadgeCell::make()->defaultTone('info')),

            TextColumn::make('warehouse_code', 'Warehouse')
                ->width('130px')
                ->attribute('warehouse.code')
                ->monospace()
                ->pinnable(),

            TextColumn::make('carrier_name', 'Carrier')
                ->width('160px')
                ->attribute('carrier.name')
                ->pinnable(),

            BadgeColumn::make('priority', 'Priority')
                ->width('120px')
                ->sortable()
                ->pinnable()
                ->component(
                    BadgeCell::make()
                        ->labels(self::PRIORITY_LABELS)
                        ->colors(self::PRIORITY_COLORS),
                ),

            MoneyColumn::make('declared_value_cents', 'Declared Value')
                ->width('150px')
                ->currency('USD')
                ->inCents(true)
                ->alignRight()
                ->sortable()
                ->pinnable(),

            BooleanColumn::make('is_insured', 'Insured')
                ->width('115px')
                ->trueLabel('Insured')
                ->falseLabel('Uninsured')
                ->pinnable(),

            BadgeColumn::make('status', 'Status')
                ->width('145px')
                ->sortable()
                ->pinnable()
                ->defaultPin(PinPosition::Right)
                ->component(
                    BadgeCell::make()
                        ->labels(self::STATUS_LABELS)
                        ->colors(self::STATUS_COLORS),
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

            BooleanFilter::make('is_insured', 'Insured'),
        ];
    }

    private static function resolveCurrentRequest(): ?Request
    {
        $container = Container::getInstance();

        if (! $container->bound('request')) {
            return null;
        }

        $request = $container->make('request');

        return $request instanceof Request ? $request : null;
    }
}
