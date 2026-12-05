<?php

declare(strict_types=1);

namespace Tabula\Actions;

use BackedEnum;
use Illuminate\Http\Request;
use Tabula\Enums\ActionType;
use UnitEnum;

/**
 * Zero-round-trip row action applying selected row attribute values to active table filters ("Show more like this").
 *
 * @template TRow of mixed = mixed
 *
 * @extends Action<TRow>
 */
class FilterByRowAction extends Action
{
    /** @var array<string, string> Map of filterKey => rowAttribute */
    protected array $filterMapping = [];

    protected bool $clearExisting = false;

    protected function setUp(): void
    {
        $this->type = ActionType::Frontend;
        $this->icon = 'funnel';
        $this->frontend('tabula:filter-by-row', [
            'mapping' => $this->filterMapping,
            'replace' => $this->clearExisting,
        ]);
    }

    /**
     * @param  array<int|string, string>  $filters  List of keys or [rowAttribute => filterKey] pairs
     */
    public function filterBy(array $filters, bool $replace = false): static
    {
        $normalized = [];

        foreach ($filters as $attr => $filterKey) {
            if (is_int($attr)) {
                $normalized[(string) $filterKey] = (string) $filterKey;
            } else {
                $normalized[(string) $filterKey] = (string) $attr;
            }
        }

        $this->filterMapping = $normalized;
        $this->clearExisting = $replace;

        return $this->frontend('tabula:filter-by-row', [
            'mapping' => $this->filterMapping,
            'replace' => $this->clearExisting,
        ]);
    }

    /**
     * @param  array<int|string, string>  $filters
     */
    public function filters(array $filters, bool $replace = false): static
    {
        return $this->filterBy($filters, $replace);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveRowMeta(mixed $row, Request $request): array
    {
        $meta = parent::resolveRowMeta($row, $request);
        $resolved = [];

        foreach ($this->filterMapping as $filterKey => $attribute) {
            $value = data_get($row, $attribute);

            if ($value instanceof BackedEnum) {
                $value = $value->value;
            } elseif ($value instanceof UnitEnum) {
                $value = $value->name;
            }

            if ($value !== null && $value !== '') {
                $resolved[$filterKey] = $value;
            }
        }

        if ($resolved !== []) {
            $meta['filters'] = $resolved;
            $meta['data'] = array_merge(
                is_array($meta['data'] ?? null) ? $meta['data'] : [],
                ['filters' => $resolved],
            );
        }

        return $meta;
    }
}
