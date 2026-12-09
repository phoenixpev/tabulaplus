<?php

declare(strict_types=1);

namespace Tabula\Views;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Enums\PinPosition;
use Tabula\Enums\TableDensity;
use Tabula\Formatting\ConditionalFormattingSanitizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Immutable user column layout, density, and page-size preference payload.
 */
final readonly class ColumnPreferences
{
    /**
     * @param  list<string>  $visible
     * @param  list<string>  $order
     * @param  array{left: list<string>, right: list<string>}  $pinned
     * @param  array<string, int|float>  $widths
     * @param  list<array<string, mixed>>  $formattingRules
     */
    public function __construct(
        public int $schemaVersion = 1,
        public ?string $density = null,
        public ?int $perPage = null,
        public array $visible = [],
        public array $order = [],
        public array $pinned = ['left' => [], 'right' => []],
        public array $widths = [],
        public array $formattingRules = [],
    ) {}

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     */
    public static function defaults(array $visibleColumns, TableConfig $config, int $schemaVersion = 1): self
    {
        $visible = [];
        $order = [];
        $left = [];
        $right = [];

        foreach ($visibleColumns as $column) {
            $key = $column->getKey();
            $order[] = $key;

            if (! $column->isHiddenByDefault()) {
                $visible[] = $key;
            }

            if ($column->getDefaultPin() === PinPosition::Left) {
                $left[] = $key;
            } elseif ($column->getDefaultPin() === PinPosition::Right) {
                $right[] = $key;
            }
        }

        return new self(
            schemaVersion: $schemaVersion,
            density: $config->getDefaultDensity()->value,
            perPage: $config->getDefaultPerPage(),
            visible: $visible,
            order: $order,
            pinned: ['left' => $left, 'right' => $right],
            widths: [],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, int $schemaVersion = 1): self
    {
        $columns = isset($data['columns']) && is_array($data['columns']) ? $data['columns'] : $data;

        $visible = isset($columns['visible']) && is_array($columns['visible'])
            ? array_values(array_unique(self::stringList($columns['visible'])))
            : [];

        $order = isset($columns['order']) && is_array($columns['order'])
            ? array_values(array_unique(self::stringList($columns['order'])))
            : [];

        $rawPinned = isset($columns['pinned']) && is_array($columns['pinned']) ? $columns['pinned'] : [];
        $left = isset($rawPinned['left']) && is_array($rawPinned['left'])
            ? array_values(array_unique(self::stringList($rawPinned['left'])))
            : [];
        $right = isset($rawPinned['right']) && is_array($rawPinned['right'])
            ? array_values(array_unique(self::stringList($rawPinned['right'])))
            : [];

        $widths = [];

        if (isset($columns['widths']) && is_array($columns['widths'])) {
            foreach ($columns['widths'] as $colKey => $width) {
                if ((is_int($width) || is_float($width)) && $width > 0) {
                    $widths[(string) $colKey] = is_float($width) && floor($width) === $width ? (int) $width : $width;
                }
            }
        }

        $density = isset($data['density']) && is_string($data['density']) && $data['density'] !== ''
            ? $data['density']
            : null;

        $perPage = isset($data['per_page']) && (is_int($data['per_page']) || is_numeric($data['per_page']))
            ? (int) $data['per_page']
            : null;

        $version = isset($data['schema_version']) && (is_int($data['schema_version']) || is_numeric($data['schema_version']))
            ? (int) $data['schema_version']
            : $schemaVersion;

        $formattingRules = isset($data['formatting_rules']) && is_array($data['formatting_rules'])
            ? array_values(array_filter($data['formatting_rules'], 'is_array'))
            : [];

        return new self(
            schemaVersion: max(1, $version),
            density: $density,
            perPage: $perPage,
            visible: $visible,
            order: $order,
            pinned: ['left' => $left, 'right' => $right],
            widths: $widths,
            formattingRules: $formattingRules,
        );
    }

    /**
     * Upgrade stale schema versions and reconcile columns against currently visible PHP columns.
     *
     * @param  list<Column<mixed>>  $visibleColumns
     */
    public function reconcile(
        array $visibleColumns,
        AbstractTable $table,
        TableConfig $config,
        ?TableBuilder $builder = null,
        ?Request $request = null,
    ): self {
        $targetVersion = $table->schemaVersion();
        $source = $this;

        if ($this->schemaVersion < $targetVersion) {
            $migrated = $table->migrateSavedState($this->toMigrationState(), $this->schemaVersion);
            $source = self::fromArray($migrated, $targetVersion);
        }

        $visibleByKey = [];
        $allowedKeys = [];
        $pinnableKeys = [];

        foreach ($visibleColumns as $column) {
            $key = $column->getKey();
            $visibleByKey[$key] = $column;
            $allowedKeys[] = $key;

            if ($column->isPinnable()) {
                $pinnableKeys[] = $key;
            }
        }

        $hadStoredOrder = $source->order !== [];
        $knownStoredKeys = array_values(array_unique(array_merge($source->order, $source->visible)));

        $order = array_values(array_filter(
            $source->order,
            static fn (string $k): bool => in_array($k, $allowedKeys, true),
        ));

        $visible = array_values(array_filter(
            $source->visible,
            static fn (string $k): bool => in_array($k, $allowedKeys, true),
        ));

        foreach ($allowedKeys as $key) {
            $column = $visibleByKey[$key];

            if (! in_array($key, $order, true)) {
                $order[] = $key;
            }

            $isNewlyAdded = ! $hadStoredOrder || ! in_array($key, $knownStoredKeys, true);

            if ($isNewlyAdded && ! $column->isHiddenByDefault() && ! in_array($key, $visible, true)) {
                $visible[] = $key;
            } elseif (! $column->isToggleable() && ! $column->isHiddenByDefault() && ! in_array($key, $visible, true)) {
                $visible[] = $key;
            }
        }

        $left = array_values(array_filter(
            $source->pinned['left'],
            static fn (string $k): bool => in_array($k, $pinnableKeys, true),
        ));
        $right = array_values(array_filter(
            $source->pinned['right'],
            static fn (string $k): bool => in_array($k, $pinnableKeys, true) && ! in_array($k, $left, true),
        ));

        $widths = [];

        foreach ($source->widths as $colKey => $width) {
            if (in_array($colKey, $allowedKeys, true)) {
                $widths[$colKey] = $width;
            }
        }

        $density = $source->density !== null && TableDensity::tryFrom($source->density) !== null
            ? $source->density
            : $config->getDefaultDensity()->value;

        $perPage = $source->perPage !== null && in_array($source->perPage, $config->getPerPageOptions(), true)
            ? $source->perPage
            : null;

        $formattingRules = [];

        if ($config->allowsConditionalFormatting()) {
            $effectiveRequest = $request ?? $builder?->request() ?? Request::create('/');
            $effectiveBuilder = $builder ?? TableBuilder::resolve($table, $config, $effectiveRequest);
            $formattingRules = ConditionalFormattingSanitizer::sanitizeForRead(
                rawRules: $source->formattingRules,
                config: $config,
                visibleColumns: $visibleColumns,
                builder: $effectiveBuilder,
                request: $effectiveRequest,
            );
        }

        return new self(
            schemaVersion: $targetVersion,
            density: $density,
            perPage: $perPage,
            visible: $visible,
            order: $order,
            pinned: ['left' => $left, 'right' => $right],
            widths: $widths,
            formattingRules: $formattingRules,
        );
    }

    /**
     * @return array{
     *     density: string|null,
     *     per_page: int|null,
     *     visible: list<string>,
     *     order: list<string>,
     *     pinned: array{left: list<string>, right: list<string>},
     *     widths: array<string, int|float>,
     *     formatting_rules?: list<array<string, mixed>>,
     * }
     */
    public function toStorageArray(): array
    {
        $storage = [
            'density' => $this->density,
            'per_page' => $this->perPage,
            'visible' => $this->visible,
            'order' => $this->order,
            'pinned' => $this->pinned,
            'widths' => $this->widths,
        ];

        if ($this->formattingRules !== []) {
            $storage['formatting_rules'] = $this->formattingRules;
        }

        return $storage;
    }

    /**
     * @return array{
     *     density: string,
     *     per_page: int,
     *     columns: array{
     *         visible: list<string>,
     *         order: list<string>,
     *         pinned: array{left: list<string>, right: list<string>},
     *         widths: array<string, int|float>,
     *     },
     *     formatting_rules?: list<array<string, mixed>>,
     * }
     */
    public function toDynamicArray(TableConfig $config, int $fallbackPerPage): array
    {
        $dynamic = [
            'density' => $this->density ?? $config->getDefaultDensity()->value,
            'per_page' => $this->perPage ?? $fallbackPerPage,
            'columns' => [
                'visible' => $this->visible,
                'order' => $this->order,
                'pinned' => $this->pinned,
                'widths' => $this->widths,
            ],
        ];

        if ($config->allowsConditionalFormatting()) {
            $dynamic['formatting_rules'] = $this->formattingRules;
        }

        return $dynamic;
    }

    /**
     * @return array<string, mixed>
     */
    private function toMigrationState(): array
    {
        $state = [
            'density' => $this->density,
            'per_page' => $this->perPage,
            'columns' => [
                'visible' => $this->visible,
                'order' => $this->order,
                'pinned' => $this->pinned,
                'widths' => $this->widths,
            ],
        ];

        if ($this->formattingRules !== []) {
            $state['formatting_rules'] = $this->formattingRules;
        }

        return $state;
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private static function stringList(array $values): array
    {
        $items = [];

        foreach ($values as $value) {
            if (is_string($value) || is_int($value) || is_float($value)) {
                $items[] = (string) $value;
            }
        }

        return $items;
    }
}
