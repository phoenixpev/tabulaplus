<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Tabula\Query\TableQueryContext;

/**
 * Geographic marker/cluster map layout mode ("tabula:view-map") backed by a pluggable frontend map adapter.
 */
class MapView extends TableViewMode
{
    protected string $latColumn = 'lat';

    protected string $lngColumn = 'lng';

    protected ?string $titleColumn = null;

    protected ?string $subtitleColumn = null;

    /** @var bool|list<string> */
    protected bool|array $popupDetail = true;

    protected bool $cluster = true;

    /** @var array{lat: float, lng: float, zoom: int}|null */
    protected ?array $defaultCenter = null;

    protected bool $viewportFiltering = false;

    public static function make(): static
    {
        return new static;
    }

    public function key(): string
    {
        return 'map';
    }

    public function label(): string
    {
        return 'Map';
    }

    public function component(): string
    {
        return 'tabula:view-map';
    }

    public function icon(): ?string
    {
        return $this->customIcon ?? 'map-pin';
    }

    public function viewType(): string
    {
        return 'map';
    }

    public function latColumn(string $column): static
    {
        $this->latColumn = $column;

        return $this;
    }

    public function lngColumn(string $column): static
    {
        $this->lngColumn = $column;

        return $this;
    }

    public function titleColumn(?string $column): static
    {
        $this->titleColumn = $column;

        return $this;
    }

    public function subtitleColumn(?string $column): static
    {
        $this->subtitleColumn = $column;

        return $this;
    }

    /**
     * @param  bool|list<string>  $detail
     */
    public function popupDetail(bool|array $detail = true): static
    {
        $this->popupDetail = is_array($detail)
            ? array_values(array_map('strval', $detail))
            : $detail;

        return $this;
    }

    public function cluster(bool $cluster = true): static
    {
        $this->cluster = $cluster;

        return $this;
    }

    public function defaultCenter(float $lat, float $lng, int $zoom = 10): static
    {
        $this->defaultCenter = [
            'lat' => $lat,
            'lng' => $lng,
            'zoom' => max(1, min(22, $zoom)),
        ];

        return $this;
    }

    public function filterByViewport(bool $enabled = true): static
    {
        $this->viewportFiltering = $enabled;

        return $this;
    }

    public function modifyQuery(TableQueryContext $context): void
    {
        if (! $this->viewportFiltering) {
            return;
        }

        $query = $context->query();

        if (! $query instanceof EloquentBuilder && ! $query instanceof QueryBuilder) {
            return;
        }

        $bounds = $this->extractViewportBounds($context);

        if ($bounds === null) {
            return;
        }

        $latCol = $query instanceof EloquentBuilder
            ? $query->getModel()->qualifyColumn($this->latColumn)
            : $this->latColumn;
        $lngCol = $query instanceof EloquentBuilder
            ? $query->getModel()->qualifyColumn($this->lngColumn)
            : $this->lngColumn;

        $query->whereBetween($latCol, [min($bounds['south'], $bounds['north']), max($bounds['south'], $bounds['north'])]);
        $query->whereBetween($lngCol, [min($bounds['west'], $bounds['east']), max($bounds['west'], $bounds['east'])]);
    }

    public function aiViewMetadata(
        Request $request,
        array $sensitivityContext,
        int $maxEnumOptions = 50,
    ): array {
        return [
            'viewport_filtering' => $this->viewportFiltering,
        ];
    }

    public function schemaProps(Request $request): array
    {
        return [
            'lat_column' => $this->latColumn,
            'lng_column' => $this->lngColumn,
            'title_column' => $this->titleColumn,
            'subtitle_column' => $this->subtitleColumn,
            'popup_detail' => $this->popupDetail,
            'cluster' => $this->cluster,
            'default_center' => $this->defaultCenter,
            'viewport_filtering' => $this->viewportFiltering,
        ];
    }

    /**
     * @return array{south: float, west: float, north: float, east: float}|null
     */
    private function extractViewportBounds(TableQueryContext $context): ?array
    {
        $prefix = $context->config->getUrlParamPrefix();
        $bounds = $prefix !== null && $prefix !== ''
            ? $context->request->query("{$prefix}.bounds")
            : $context->request->query('bounds');

        if (is_array($bounds)
            && is_numeric($bounds['south'] ?? null)
            && is_numeric($bounds['west'] ?? null)
            && is_numeric($bounds['north'] ?? null)
            && is_numeric($bounds['east'] ?? null)) {
            return [
                'south' => (float) $bounds['south'],
                'west' => (float) $bounds['west'],
                'north' => (float) $bounds['north'],
                'east' => (float) $bounds['east'],
            ];
        }

        $bbox = $prefix !== null && $prefix !== ''
            ? $context->request->query("{$prefix}.bbox")
            : $context->request->query('bbox');

        if (is_string($bbox)) {
            $parts = array_map('trim', explode(',', $bbox));

            if (count($parts) === 4 && is_numeric($parts[0]) && is_numeric($parts[1]) && is_numeric($parts[2]) && is_numeric($parts[3])) {
                return [
                    'west' => (float) $parts[0],
                    'south' => (float) $parts[1],
                    'east' => (float) $parts[2],
                    'north' => (float) $parts[3],
                ];
            }
        }

        return null;
    }
}
