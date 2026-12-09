<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use BackedEnum;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Enums\Aggregate;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use UnitEnum;

/**
 * Kanban board layout mode ("tabula:view-kanban") with column lanes, swimlanes, and card transition handler.
 */
class KanbanView extends TableViewMode
{
    protected ?string $groupByColumn = null;

    protected ?string $enumClass = null;

    /** @var list<array{key: string, label: string, tone: string|null}> */
    protected array $columns = [];

    protected ?string $cardTitle = null;

    protected ?string $cardSubtitle = null;

    /** @var list<string> */
    protected array $cardMeta = [];

    protected ?string $swimlaneColumn = null;

    protected ?string $subtotalColumn = null;

    protected ?Aggregate $subtotalAggregate = null;

    protected ?int $perColumnLimit = null;

    protected ?Closure $onMoveHandler = null;

    protected bool|Closure $authorizeMove = true;

    protected bool $explicitAuthorizeMove = false;

    protected bool $transactionalMove = true;

    /** @var list<string> */
    protected array $dynamicGroupByColumns = [];

    /** @var list<string> */
    protected array $dynamicSwimlaneByColumns = [];

    public static function make(): static
    {
        return new static;
    }

    public function key(): string
    {
        return 'kanban';
    }

    public function label(): string
    {
        return 'Kanban';
    }

    public function component(): string
    {
        return 'tabula:view-kanban';
    }

    public function icon(): ?string
    {
        return $this->customIcon ?? 'columns-3';
    }

    public function viewType(): string
    {
        return 'kanban';
    }

    /**
     * @param  class-string<UnitEnum>|array<int|string, string|array{key?: string, label?: string, tone?: string|null}>|null  $enumClassOrColumns
     */
    public function groupBy(string $column, array|string|null $enumClassOrColumns = null): static
    {
        $this->groupByColumn = $column;

        if (is_string($enumClassOrColumns) && enum_exists($enumClassOrColumns)) {
            $this->enumClass = $enumClassOrColumns;
            $this->columns = $this->resolveEnumColumns($enumClassOrColumns);
        } elseif (is_array($enumClassOrColumns)) {
            $this->columns($enumClassOrColumns);
        }

        return $this;
    }

    public function getGroupByColumn(): ?string
    {
        return $this->groupByColumn;
    }

    /**
     * @return list<array{key: string, label: string, tone: string|null}>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    public function getSwimlaneColumn(): ?string
    {
        return $this->swimlaneColumn;
    }

    /**
     * @param  list<string>  $columns
     */
    public function allowDynamicGroupBy(array $columns): static
    {
        $this->dynamicGroupByColumns = array_values(array_unique(array_filter(
            array_map('strval', $columns),
            static fn (string $c): bool => $c !== '',
        )));

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function allowDynamicSwimlaneBy(array $columns): static
    {
        $this->dynamicSwimlaneByColumns = array_values(array_unique(array_filter(
            array_map('strval', $columns),
            static fn (string $c): bool => $c !== '',
        )));

        return $this;
    }

    /**
     * @param  array<int|string, string|array{key?: string, label?: string, tone?: string|null}>  $columns
     */
    public function columns(array $columns): static
    {
        $normalized = [];

        foreach ($columns as $key => $value) {
            if (is_array($value)) {
                $colKey = (string) ($value['key'] ?? $key);
                $normalized[] = [
                    'key' => $colKey,
                    'label' => (string) ($value['label'] ?? Str::headline($colKey)),
                    'tone' => isset($value['tone']) && is_string($value['tone']) ? $value['tone'] : null,
                ];

                continue;
            }

            $colKey = is_int($key) ? (string) $value : (string) $key;
            $normalized[] = [
                'key' => $colKey,
                'label' => (string) $value,
                'tone' => null,
            ];
        }

        $this->columns = $normalized;

        return $this;
    }

    public function cardTitle(?string $column): static
    {
        $this->cardTitle = $column;

        return $this;
    }

    public function cardSubtitle(?string $column): static
    {
        $this->cardSubtitle = $column;

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function cardMeta(array $columns): static
    {
        $this->cardMeta = array_values(array_map('strval', $columns));

        return $this;
    }

    public function swimlaneBy(?string $column): static
    {
        $this->swimlaneColumn = $column;

        return $this;
    }

    public function subtotal(?string $column, Aggregate $aggregate = Aggregate::Sum): static
    {
        $this->subtotalColumn = $column;
        $this->subtotalAggregate = $column !== null ? $aggregate : null;

        return $this;
    }

    public function perColumnLimit(?int $limit): static
    {
        $this->perColumnLimit = $limit !== null ? max(1, $limit) : null;

        return $this;
    }

    public function onMove(?Closure $handler, bool $transactional = true): static
    {
        $this->onMoveHandler = $handler;
        $this->transactionalMove = $transactional;

        return $this;
    }

    public function authorizeMove(bool|Closure $condition): static
    {
        $this->authorizeMove = $condition;
        $this->explicitAuthorizeMove = true;

        return $this;
    }

    public function hasExplicitAuthorizeMove(): bool
    {
        return $this->explicitAuthorizeMove;
    }

    public function hasMoveHandler(): bool
    {
        return $this->onMoveHandler !== null;
    }

    public function isTransactionalMove(): bool
    {
        return $this->transactionalMove;
    }

    public function isMoveAuthorized(Request $request, mixed $row = null): bool
    {
        return $this->authorizeRowCallback($this->authorizeMove, $request, $row);
    }

    /**
     * @return list<string>|null
     */
    public function allowedMoveTargets(): ?array
    {
        if ($this->columns !== []) {
            return array_values(array_map(
                static fn (array $col): string => $col['key'],
                $this->columns,
            ));
        }

        if ($this->enumClass !== null && enum_exists($this->enumClass)) {
            return array_values(array_map(
                static fn (UnitEnum $case): string => ScalarNormalizer::toString($case),
                $this->enumClass::cases(),
            ));
        }

        return null;
    }

    public function executeMove(mixed $row, string $targetValue, Request $request): ComponentInteractionResult
    {
        $handler = $this->onMoveHandler;

        if ($handler === null) {
            return ComponentInteractionResult::updated($row);
        }

        $targetArg = $this->coerceTargetArgument($handler, $targetValue);
        $result = $handler($row, $targetArg, $request);

        if ($result instanceof ComponentInteractionResult) {
            return $result;
        }

        return ComponentInteractionResult::updated($row);
    }

    public function aiViewMetadata(
        Request $request,
        array $sensitivityContext,
        int $maxEnumOptions = 50,
    ): array {
        $metadata = [];
        $groupBySensitive = $this->groupByColumn === null
            || $this->groupByColumn === ''
            || $this->isColumnSensitiveOrHidden($this->groupByColumn, $sensitivityContext);

        if (! $groupBySensitive) {
            $metadata['group_by_column'] = $this->groupByColumn;
            $lanes = [];

            foreach (array_slice($this->columns, 0, max(1, $maxEnumOptions)) as $col) {
                $lanes[] = [
                    'key' => (string) $col['key'],
                    'label' => (string) $col['label'],
                ];
            }

            $metadata['lanes'] = $lanes;
        }

        if ($this->swimlaneColumn !== null
            && $this->swimlaneColumn !== ''
            && ! $this->isColumnSensitiveOrHidden($this->swimlaneColumn, $sensitivityContext)) {
            $metadata['swimlane_column'] = $this->swimlaneColumn;
        }

        $visibleColumns = $sensitivityContext['visible_columns'] ?? [];

        if ($this->dynamicGroupByColumns !== []) {
            $allowedGroupBy = array_values(array_filter(
                $this->dynamicGroupByColumns,
                static fn (string $col): bool => isset($visibleColumns[$col]),
            ));

            if ($allowedGroupBy !== []) {
                $metadata['dynamic_group_by_columns'] = $allowedGroupBy;
            }
        }

        if ($this->dynamicSwimlaneByColumns !== []) {
            $allowedSwimlaneBy = array_values(array_filter(
                $this->dynamicSwimlaneByColumns,
                static fn (string $col): bool => isset($visibleColumns[$col]),
            ));

            if ($allowedSwimlaneBy !== []) {
                $metadata['dynamic_swimlane_by_columns'] = $allowedSwimlaneBy;
            }
        }

        return $metadata;
    }

    public function viewOptionValidationRules(TableBuilder $builder, Request $request): array
    {
        if ($this->dynamicGroupByColumns === [] && $this->dynamicSwimlaneByColumns === []) {
            return [];
        }

        $safeVisible = $this->resolveSafeVisibleColumnKeys($builder, $request);
        $rules = [];

        if ($this->dynamicGroupByColumns !== []) {
            $allowedGroupBy = array_values(array_intersect($this->dynamicGroupByColumns, $safeVisible));

            if ($allowedGroupBy !== []) {
                $rules['group_by'] = ['nullable', 'string', Rule::in($allowedGroupBy)];
            }
        }

        if ($this->dynamicSwimlaneByColumns !== []) {
            $allowedSwimlaneBy = array_values(array_intersect($this->dynamicSwimlaneByColumns, $safeVisible));

            if ($allowedSwimlaneBy !== []) {
                $rules['swimlane_by'] = ['nullable', 'string', Rule::in($allowedSwimlaneBy)];
            }
        }

        return $rules;
    }

    public function aiViewOptionSchema(
        TableBuilder $builder,
        Request $request,
        array $sensitivityContext,
        int $maxEnumOptions = 50,
    ): array {
        $visibleColumns = $sensitivityContext['visible_columns'] ?? [];
        $schemas = [];

        if ($this->dynamicGroupByColumns !== []) {
            $allowedGroupBy = array_slice(
                array_values(array_filter(
                    $this->dynamicGroupByColumns,
                    static fn (string $col): bool => isset($visibleColumns[$col]),
                )),
                0,
                max(1, $maxEnumOptions),
            );

            if ($allowedGroupBy !== []) {
                $schemas['group_by'] = [
                    'type' => ['string', 'null'],
                    'enum' => [...$allowedGroupBy, null],
                    'description' => 'Column key used to group Kanban board lanes.',
                ];
            }
        }

        if ($this->dynamicSwimlaneByColumns !== []) {
            $allowedSwimlaneBy = array_slice(
                array_values(array_filter(
                    $this->dynamicSwimlaneByColumns,
                    static fn (string $col): bool => isset($visibleColumns[$col]),
                )),
                0,
                max(1, $maxEnumOptions),
            );

            if ($allowedSwimlaneBy !== []) {
                $schemas['swimlane_by'] = [
                    'type' => ['string', 'null'],
                    'enum' => [...$allowedSwimlaneBy, null],
                    'description' => 'Column key used to group Kanban board horizontal swimlanes, or null for none.',
                ];
            }
        }

        return $schemas;
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, mixed>
     */
    protected function resolveSchemaProps(
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        return $this->schemaProps($request, $table, $config);
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     */
    public function schemaProps(
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $canMove = $this->onMoveHandler !== null
            && ($table !== null && $config !== null
                ? PolicyResolver::authorizeKanbanMoveForSchema($this, $table, $config, $request)
                : $this->isMoveAuthorized($request));

        return [
            'group_by' => $this->groupByColumn,
            'columns' => $this->columns,
            'card_title' => $this->cardTitle,
            'card_subtitle' => $this->cardSubtitle,
            'card_meta' => $this->cardMeta,
            'swimlane_by' => $this->swimlaneColumn,
            'subtotal_column' => $this->subtotalColumn,
            'subtotal_aggregate' => $this->subtotalAggregate?->value,
            'per_column_limit' => $this->perColumnLimit,
            'can_move' => $canMove,
        ];
    }

    /**
     * @param  class-string<UnitEnum>  $enumClass
     * @return list<array{key: string, label: string, tone: string|null}>
     */
    private function resolveEnumColumns(string $enumClass): array
    {
        $columns = [];

        foreach ($enumClass::cases() as $case) {
            $key = ScalarNormalizer::toString($case);
            $label = method_exists($case, 'label')
                ? (string) $case->label()
                : Str::headline($case->name);

            $tone = null;

            if (method_exists($case, 'tone')) {
                $rawTone = $case->tone();
                $tone = $rawTone instanceof BackedEnum ? ScalarNormalizer::toString($rawTone) : (is_string($rawTone) ? $rawTone : null);
            }

            $columns[] = [
                'key' => $key,
                'label' => $label,
                'tone' => $tone,
            ];
        }

        return $columns;
    }

    private function coerceTargetArgument(Closure $handler, string $targetValue): mixed
    {
        $reflection = new ReflectionFunction($handler);
        $params = $reflection->getParameters();
        $secondType = isset($params[1]) ? $params[1]->getType() : null;

        if ($secondType instanceof ReflectionNamedType && enum_exists($secondType->getName())) {
            $enumClass = $secondType->getName();

            if (is_a($enumClass, BackedEnum::class, true)) {
                $matched = $enumClass::tryFrom($targetValue);

                if ($matched !== null) {
                    return $matched;
                }
            }
        }

        return $targetValue;
    }
}
