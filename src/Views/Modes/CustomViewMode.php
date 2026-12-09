<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableQueryContext;

/**
 * Inline factory view mode for arbitrary consumer-registered Vue layout components.
 */
class CustomViewMode extends TableViewMode
{
    protected string $modeKey;

    protected string $modeLabel;

    protected string $modeComponent;

    protected ?string $modeIcon = null;

    /** @var array<string, mixed> */
    protected array $props = [];

    protected ?Closure $modifyQueryCallback = null;

    protected string $aiViewType = 'custom';

    /** @var array<string, mixed> */
    protected array $aiCustomMetadata = [];

    protected bool $datePaginated = false;

    /** @var list<string> */
    protected array $datePeriods = DateWindowResolver::PERIODS;

    protected ?string $dateColumn = null;

    protected string $defaultPeriod = 'month';

    final protected function __construct(string $key, ?string $label = null)
    {
        $this->modeKey = $key;
        $this->modeLabel = $label ?? Str::headline($key);
        $this->modeComponent = 'app:view-'.Str::kebab($key);
    }

    public static function make(string $key, ?string $label = null): static
    {
        return new static($key, $label);
    }

    public function key(): string
    {
        return $this->modeKey;
    }

    public function label(?string $label = null): string|static
    {
        if (func_num_args() === 0) {
            return $this->modeLabel;
        }

        $this->modeLabel = $label ?? Str::headline($this->modeKey);

        return $this;
    }

    public function component(?string $component = null): string|static
    {
        if (func_num_args() === 0) {
            return $this->modeComponent;
        }

        if ($component !== null && $component !== '') {
            $this->modeComponent = $component;
        }

        return $this;
    }

    public function icon(?string $icon = null): string|static|null
    {
        if (func_num_args() === 0) {
            return $this->customIcon ?? $this->modeIcon;
        }

        $this->modeIcon = $icon;
        $this->customIcon = $icon;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $props
     */
    public function props(array $props): static
    {
        $this->props = array_merge($this->props, $props);

        return $this;
    }

    public function modifyQueryUsing(Closure $callback): static
    {
        $this->modifyQueryCallback = $callback;

        return $this;
    }

    public function aiType(string $type): static
    {
        $trimmed = trim($type);
        $this->aiViewType = $trimmed !== '' ? $trimmed : 'custom';

        return $this;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function aiMetadata(array $metadata): static
    {
        $this->aiCustomMetadata = array_merge($this->aiCustomMetadata, $metadata);

        return $this;
    }

    /**
     * @param  list<string>  $periods
     */
    public function datePaginated(
        bool $enabled = true,
        array $periods = DateWindowResolver::PERIODS,
        ?string $dateColumn = null,
        string $defaultPeriod = 'month',
    ): static {
        $this->datePaginated = $enabled;
        $filtered = array_values(array_unique(array_filter(
            array_map(static fn (mixed $p): string => strtolower(trim((string) $p)), $periods),
            static fn (string $p): bool => in_array($p, DateWindowResolver::PERIODS, true),
        )));
        $this->datePeriods = $filtered !== [] ? $filtered : DateWindowResolver::PERIODS;
        $this->dateColumn = $dateColumn;
        $normalizedDefault = strtolower(trim($defaultPeriod));
        $this->defaultPeriod = in_array($normalizedDefault, $this->datePeriods, true)
            ? $normalizedDefault
            : $this->datePeriods[0];

        return $this;
    }

    public function viewType(): string
    {
        return $this->aiViewType;
    }

    public function isDatePaginated(): bool
    {
        return $this->datePaginated;
    }

    /**
     * @return list<string>
     */
    public function supportedDatePeriods(): array
    {
        return $this->datePaginated ? $this->datePeriods : [];
    }

    public function defaultSortColumn(): ?string
    {
        return $this->dateColumn;
    }

    public function getDefaultDatePeriod(): string
    {
        return $this->defaultPeriod;
    }

    public function aiViewMetadata(
        Request $request,
        array $sensitivityContext,
        int $maxEnumOptions = 50,
    ): array {
        $metadata = [];

        if ($this->datePaginated) {
            $metadata['default_date_period'] = $this->getDefaultDatePeriod();

            if ($this->dateColumn !== null
                && $this->dateColumn !== ''
                && ! $this->isColumnSensitiveOrHidden($this->dateColumn, $sensitivityContext)) {
                $metadata['date_column'] = $this->dateColumn;
            }
        }

        $columnRefKeys = [
            'date_column',
            'start_date_column',
            'end_date_column',
            'resource_column',
            'hierarchy_column',
            'group_by_column',
            'swimlane_column',
        ];

        foreach ($this->aiCustomMetadata as $key => $value) {
            $strKey = (string) $key;

            if (in_array($strKey, $columnRefKeys, true) && is_string($value) && $this->isColumnSensitiveOrHidden($value, $sensitivityContext)) {
                continue;
            }

            if ($strKey === 'lanes' && is_array($value)) {
                $lanes = [];

                foreach (array_slice($value, 0, max(1, $maxEnumOptions)) as $lane) {
                    if (! is_array($lane) || ! isset($lane['key'])) {
                        continue;
                    }

                    $entry = [
                        'key' => (string) $lane['key'],
                        'label' => (string) ($lane['label'] ?? $lane['key']),
                    ];

                    if (isset($lane['group']) && is_string($lane['group']) && $lane['group'] !== '') {
                        $entry['group'] = $lane['group'];
                    }

                    $lanes[] = $entry;
                }

                $metadata['lanes'] = $lanes;

                continue;
            }

            $metadata[$strKey] = $value;
        }

        return $metadata;
    }

    public function schemaProps(Request $request): array
    {
        if (! $this->datePaginated || array_key_exists('date_paginated', $this->props)) {
            return $this->props;
        }

        return [
            ...$this->props,
            'date_paginated' => true,
        ];
    }

    public function modifyQuery(TableQueryContext $context): void
    {
        if ($this->modifyQueryCallback !== null) {
            ($this->modifyQueryCallback)($context);
        }
    }
}
