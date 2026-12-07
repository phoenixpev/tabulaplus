<?php

declare(strict_types=1);

namespace Tabula\Filters;

use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Tabula\Query\TableQueryContext;
use Tabula\Support\JsonPathSql;
use Throwable;
use UnitEnum;

/**
 * Recursive AND/OR rule-builder filter strictly allowlisted against RuleField definitions.
 *
 * @template TRow of Model = Model
 *
 * @extends Filter<TRow>
 */
class QueryBuilderFilter extends Filter
{
    /** @var list<string> */
    private const array NO_VALUE_OPERATORS = ['is_empty', 'is_not_empty', 'is_true', 'is_false'];

    protected int $maxDepth = 2;

    protected int $maxRules = 15;

    /** @var list<RuleField> */
    protected array $fields = [];

    public function type(): string
    {
        return 'query_builder';
    }

    public function maxDepth(int $depth = 2): static
    {
        $this->maxDepth = max(1, $depth);

        return $this;
    }

    public function maxRules(int $maxRules = 15): static
    {
        $this->maxRules = max(1, $maxRules);

        return $this;
    }

    /**
     * @param  list<RuleField>  $fields
     */
    public function fields(array $fields): static
    {
        $this->fields = array_values($fields);

        return $this;
    }

    public function getMaxDepth(): int
    {
        return $this->maxDepth;
    }

    public function getMaxRules(): int
    {
        return $this->maxRules;
    }

    /**
     * @return list<RuleField>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function validationRules(Request $request): array
    {
        $fieldsByKey = $this->indexFieldsByKey();
        $maxDepth = $this->maxDepth;
        $maxRules = $this->maxRules;

        return [
            '' => [
                'nullable',
                'array',
                function (string $attribute, mixed $value, Closure $fail) use ($fieldsByKey, $maxDepth, $maxRules): void {
                    if (! is_array($value) || $value === []) {
                        return;
                    }

                    $ruleCount = 0;
                    $error = $this->validateNode($value, depth: 1, maxDepth: $maxDepth, maxRules: $maxRules, ruleCount: $ruleCount, fieldsByKey: $fieldsByKey);

                    if ($error !== null) {
                        $fail($error);
                    }
                },
            ],
        ];
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        if (! is_array($value) || $value === []) {
            return;
        }

        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $value, $context);

            return;
        }

        $fieldsByKey = $this->indexFieldsByKey();

        if ($fieldsByKey === []) {
            return;
        }

        $this->applyGroupToEloquent($query, $value, 'and', $fieldsByKey, $context);
    }

    /**
     * Apply validated rule tree directly onto a non-Eloquent Illuminate\Database\Query\Builder.
     */
    public function applyToQueryBuilder(QueryBuilder $query, mixed $value, TableQueryContext $context): void
    {
        if (! is_array($value) || $value === []) {
            return;
        }

        $fieldsByKey = $this->indexFieldsByKey();

        if ($fieldsByKey === []) {
            return;
        }

        $this->applyGroupToBaseQuery($query, $value, 'and', $fieldsByKey, $context);
    }

    /**
     * Evaluate a rule tree in memory against an array/object row (used by CollectionDataSource & ScoutDataSource).
     */
    public function matchesRow(mixed $row, mixed $value, TableQueryContext $context): bool
    {
        if (! is_array($value) || $value === []) {
            return true;
        }

        $fieldsByKey = $this->indexFieldsByKey();

        if ($fieldsByKey === []) {
            return true;
        }

        return $this->evaluateNodeInMemory($row, $value, $fieldsByKey, $context);
    }

    public function toSchema(Request $request): array
    {
        return [
            ...parent::toSchema($request),
            'meta' => [
                ...$this->meta,
                'max_depth' => $this->maxDepth,
                'max_rules' => $this->maxRules,
                'fields' => array_map(
                    static fn (RuleField $field): array => $field->toSchema(),
                    $this->fields,
                ),
            ],
        ];
    }

    /**
     * @return array<string, RuleField>
     */
    private function indexFieldsByKey(): array
    {
        $map = [];

        foreach ($this->fields as $field) {
            $map[$field->getKey()] = $field;
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, RuleField>  $fieldsByKey
     */
    private function validateNode(
        array $node,
        int $depth,
        int $maxDepth,
        int $maxRules,
        int &$ruleCount,
        array $fieldsByKey,
    ): ?string {
        if ($depth === 1 && self::hasPrototypePollutionKeys($node)) {
            return 'Rule payload contains disallowed prototype keys.';
        }

        if ($depth > $maxDepth) {
            return "Rule nesting depth exceeds maximum allowed depth of {$maxDepth}.";
        }

        $combinator = $node['combinator'] ?? null;
        $rules = $node['rules'] ?? null;

        if (! is_string($combinator) || ! in_array(strtolower($combinator), ['and', 'or'], true)) {
            return 'Rule group combinator must be "and" or "or".';
        }

        if (! is_array($rules)) {
            return 'Rule group must contain a rules array.';
        }

        foreach ($rules as $child) {
            if (! is_array($child)) {
                return 'Each entry in rules must be an object.';
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                $nestedError = $this->validateNode($child, $depth + 1, $maxDepth, $maxRules, $ruleCount, $fieldsByKey);

                if ($nestedError !== null) {
                    return $nestedError;
                }

                continue;
            }

            $ruleCount++;

            if ($ruleCount > $maxRules) {
                return "Total number of rules exceeds maximum allowed count of {$maxRules}.";
            }

            $leafError = $this->validateLeaf($child, $fieldsByKey);

            if ($leafError !== null) {
                return $leafError;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $leaf
     * @param  array<string, RuleField>  $fieldsByKey
     */
    private function validateLeaf(array $leaf, array $fieldsByKey): ?string
    {
        $fieldKey = $leaf['field'] ?? null;
        $operator = $leaf['operator'] ?? null;

        if (! is_string($fieldKey) || ! isset($fieldsByKey[$fieldKey])) {
            $fieldLabel = is_scalar($fieldKey) ? (string) $fieldKey : 'invalid';

            return "Unknown or disallowed rule field [{$fieldLabel}].";
        }

        $field = $fieldsByKey[$fieldKey];

        if (! is_string($operator) || ! in_array($operator, $field->getOperators(), true)) {
            $operatorLabel = is_scalar($operator) ? (string) $operator : 'invalid';

            return "Unsupported operator [{$operatorLabel}] for field [{$fieldKey}].";
        }

        if (in_array($operator, self::NO_VALUE_OPERATORS, true)) {
            return null;
        }

        if (! array_key_exists('value', $leaf)) {
            return "Rule operator [{$operator}] on [{$fieldKey}] requires a value.";
        }

        $val = $leaf['value'];

        if ($operator === 'between') {
            $bounds = $this->extractBetweenBounds($val);

            if ($bounds === null) {
                return "Operator [between] on [{$fieldKey}] requires two bounds.";
            }

            if ($field->getType() === 'number') {
                if (! is_numeric($bounds[0]) || ! is_numeric($bounds[1]) || (float) $bounds[1] < (float) $bounds[0]) {
                    return "Invalid numeric between bounds on [{$fieldKey}].";
                }
            } elseif ($field->getType() === 'date') {
                if ((! is_string($bounds[0]) && ! is_numeric($bounds[0])) || (! is_string($bounds[1]) && ! is_numeric($bounds[1]))) {
                    return "Invalid date between bounds on [{$fieldKey}].";
                }

                try {
                    $a = CarbonImmutable::parse((string) $bounds[0]);
                    $b = CarbonImmutable::parse((string) $bounds[1]);

                    if ($b->lt($a)) {
                        return "Invalid date between bounds on [{$fieldKey}].";
                    }
                } catch (Throwable) {
                    return "Invalid date between bounds on [{$fieldKey}].";
                }
            }

            return null;
        }

        if (in_array($operator, ['in', 'not_in'], true)) {
            if (! is_array($val) || $val === []) {
                return "Operator [{$operator}] on [{$fieldKey}] requires a non-empty list.";
            }

            $allowed = $field->allowedOptionValues();

            foreach ($val as $item) {
                if (! is_scalar($item) || $item === '') {
                    return "List items for [{$fieldKey}] must be non-empty scalars.";
                }

                if ($allowed !== null && ! in_array((string) $item, $allowed, true)) {
                    return "Invalid option value [{$item}] for [{$fieldKey}].";
                }
            }

            return null;
        }

        if ($val === null || $val === '' || is_array($val) || is_object($val)) {
            return "Rule operator [{$operator}] on [{$fieldKey}] requires a scalar value.";
        }

        if ($field->getType() === 'number' && ! is_numeric($val)) {
            return "Field [{$fieldKey}] requires a numeric value.";
        }

        if ($field->getType() === 'enum') {
            $allowed = $field->allowedOptionValues();

            if ($allowed !== null && ! in_array((string) $val, $allowed, true)) {
                return "Invalid option value [{$val}] for [{$fieldKey}].";
            }
        }

        if ($field->getType() === 'date') {
            if (in_array($operator, ['in_last_days', 'in_next_days'], true)) {
                if (! is_numeric($val) || (int) $val < 0) {
                    return "Operator [{$operator}] on [{$fieldKey}] requires a non-negative integer.";
                }

                return null;
            }

            try {
                CarbonImmutable::parse((string) $val);
            } catch (Throwable) {
                return "Invalid date value [{$val}] for [{$fieldKey}].";
            }
        }

        return null;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $group
     * @param  array<string, RuleField>  $fieldsByKey
     */
    private function applyGroupToEloquent(
        Builder $query,
        array $group,
        string $outerBoolean,
        array $fieldsByKey,
        TableQueryContext $context,
    ): void {
        $combinator = strtolower((string) ($group['combinator'] ?? 'and')) === 'or' ? 'or' : 'and';
        $rules = is_array($group['rules'] ?? null) ? $group['rules'] : [];

        if ($rules === []) {
            return;
        }

        $query->where(function (Builder $nested) use ($rules, $combinator, $fieldsByKey, $context): void {
            $isFirst = true;

            foreach ($rules as $child) {
                if (! is_array($child)) {
                    continue;
                }

                $bool = $isFirst ? 'and' : $combinator;
                $isFirst = false;

                if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                    $this->applyGroupToEloquent($nested, $child, $bool, $fieldsByKey, $context);

                    continue;
                }

                $fieldKey = (string) ($child['field'] ?? '');
                $field = $fieldsByKey[$fieldKey] ?? null;

                if ($field === null) {
                    continue;
                }

                $operator = (string) ($child['operator'] ?? '');
                $val = $child['value'] ?? null;

                $this->applyLeafToEloquent($nested, $field, $operator, $val, $bool, $context);
            }
        }, boolean: $outerBoolean);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyLeafToEloquent(
        Builder $query,
        RuleField $field,
        string $operator,
        mixed $value,
        string $boolean,
        TableQueryContext $context,
    ): void {
        if ($field->hasJsonPath()) {
            $expr = JsonPathSql::extract($query, (string) $field->getJsonPath(), $this->resolveJsonCast($field));
            $this->applyExpressionPredicate($query, $expr, $query->getConnection()->getDriverName(), $field, $operator, $value, $boolean, $context);

            return;
        }

        $col = $field->getColumn();

        if (str_contains($col, '.')) {
            $pos = (int) strrpos($col, '.');
            $relation = substr($col, 0, $pos);
            $attr = substr($col, $pos + 1);
            $relCallback = function (Builder $relQuery) use ($attr, $field, $operator, $value, $context): void {
                $qualified = $relQuery->getModel()->qualifyColumn($attr);
                $wrapped = $relQuery->getQuery()->getGrammar()->wrap($qualified);
                $this->applyExpressionPredicate($relQuery, $wrapped, $relQuery->getConnection()->getDriverName(), $field, $operator, $value, 'and', $context);
            };

            if ($boolean === 'or') {
                $query->orWhereHas($relation, $relCallback);
            } else {
                $query->whereHas($relation, $relCallback);
            }

            return;
        }

        $qualified = $query->getModel()->qualifyColumn($col);
        $wrapped = $query->getQuery()->getGrammar()->wrap($qualified);
        $this->applyExpressionPredicate($query, $wrapped, $query->getConnection()->getDriverName(), $field, $operator, $value, $boolean, $context);
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  array<string, RuleField>  $fieldsByKey
     */
    private function applyGroupToBaseQuery(
        QueryBuilder $query,
        array $group,
        string $outerBoolean,
        array $fieldsByKey,
        TableQueryContext $context,
        ?QueryBuilder $rootQuery = null,
    ): void {
        $combinator = strtolower((string) ($group['combinator'] ?? 'and')) === 'or' ? 'or' : 'and';
        $rules = is_array($group['rules'] ?? null) ? $group['rules'] : [];

        if ($rules === []) {
            return;
        }

        $tableQuery = $rootQuery ?? $query;

        $query->where(function (QueryBuilder $nested) use ($rules, $combinator, $fieldsByKey, $context, $tableQuery): void {
            $isFirst = true;

            foreach ($rules as $child) {
                if (! is_array($child)) {
                    continue;
                }

                $bool = $isFirst ? 'and' : $combinator;
                $isFirst = false;

                if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                    $this->applyGroupToBaseQuery($nested, $child, $bool, $fieldsByKey, $context, $tableQuery);

                    continue;
                }

                $field = $fieldsByKey[(string) ($child['field'] ?? '')] ?? null;

                if ($field === null) {
                    continue;
                }

                $operator = (string) ($child['operator'] ?? '');
                $val = $child['value'] ?? null;
                $driver = $nested->getConnection()->getDriverName();
                $sourceQuery = $nested->from !== null ? $nested : $tableQuery;
                $expr = $field->hasJsonPath()
                    ? JsonPathSql::extract($sourceQuery, (string) $field->getJsonPath(), $this->resolveJsonCast($field))
                    : $nested->getGrammar()->wrap($field->getColumn());

                $this->applyExpressionPredicate($nested, $expr, $driver, $field, $operator, $val, $bool, $context);
            }
        }, boolean: $outerBoolean);
    }

    private function resolveJsonCast(RuleField $field): ?string
    {
        return match ($field->getType()) {
            'number' => 'numeric',
            'boolean' => 'boolean',
            default => null,
        };
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     */
    private function applyExpressionPredicate(
        Builder|QueryBuilder $query,
        string $wrappedExpr,
        string $driver,
        RuleField $field,
        string $operator,
        mixed $value,
        string $boolean,
        TableQueryContext $context,
    ): void {
        $type = $field->getType();
        $method = $boolean === 'or' ? 'orWhere' : 'where';
        $rawMethod = $boolean === 'or' ? 'orWhereRaw' : 'whereRaw';

        if ($operator === 'is_true') {
            $query->{$rawMethod}("{$wrappedExpr} = ?", [true]);

            return;
        }

        if ($operator === 'is_false') {
            $query->{$rawMethod}("{$wrappedExpr} = ?", [false]);

            return;
        }

        if ($operator === 'is_empty') {
            if ($type === 'text') {
                $query->{$method}(static function (Builder|QueryBuilder $q) use ($wrappedExpr): void {
                    $q->whereRaw("{$wrappedExpr} IS NULL")->orWhereRaw("{$wrappedExpr} = ?", ['']);
                });
            } else {
                $query->{$rawMethod}("{$wrappedExpr} IS NULL");
            }

            return;
        }

        if ($operator === 'is_not_empty') {
            if ($type === 'text') {
                $query->{$method}(static function (Builder|QueryBuilder $q) use ($wrappedExpr): void {
                    $q->whereRaw("{$wrappedExpr} IS NOT NULL")->whereRaw("{$wrappedExpr} != ?", ['']);
                });
            } else {
                $query->{$rawMethod}("{$wrappedExpr} IS NOT NULL");
            }

            return;
        }

        if ($type === 'number') {
            if ($operator === 'between') {
                $bounds = $this->extractBetweenBounds($value);

                if ($bounds !== null) {
                    $min = $field->scaleNumber((float) $bounds[0]);
                    $max = $field->scaleNumber((float) $bounds[1]);
                    $query->{$rawMethod}("({$wrappedExpr} >= ? AND {$wrappedExpr} <= ?)", [$min, $max]);
                }

                return;
            }

            $scaled = $field->scaleNumber((float) $value);
            $sqlOp = match ($operator) {
                'equals' => '=',
                'not_equals' => '!=',
                'gt' => '>',
                'gte' => '>=',
                'lt' => '<',
                'lte' => '<=',
                default => null,
            };

            if ($sqlOp !== null) {
                if ($operator === 'not_equals') {
                    $query->{$rawMethod}("({$wrappedExpr} IS NULL OR {$wrappedExpr} != ?)", [$scaled]);
                } else {
                    $query->{$rawMethod}("{$wrappedExpr} {$sqlOp} ?", [$scaled]);
                }
            }

            return;
        }

        if ($type === 'date') {
            $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
            $now = CarbonImmutable::parse($context->state->now !== '' ? $context->state->now : 'now', 'UTC')->setTimezone($tz);

            if ($operator === 'in_last_days') {
                $days = max(0, (int) $value);
                $start = $days === 0 ? $now->startOfDay()->utc() : $now->subDays($days - 1)->startOfDay()->utc();
                $end = $now->endOfDay()->utc();
                $query->{$rawMethod}("({$wrappedExpr} >= ? AND {$wrappedExpr} <= ?)", [$start->toDateTimeString(), $end->toDateTimeString()]);

                return;
            }

            if ($operator === 'in_next_days') {
                $days = max(0, (int) $value);
                $start = $now->startOfDay()->utc();
                $end = $now->addDays($days)->endOfDay()->utc();
                $query->{$rawMethod}("({$wrappedExpr} >= ? AND {$wrappedExpr} <= ?)", [$start->toDateTimeString(), $end->toDateTimeString()]);

                return;
            }

            if ($operator === 'between') {
                $bounds = $this->extractBetweenBounds($value);

                if ($bounds !== null) {
                    $from = CarbonImmutable::parse((string) $bounds[0], $tz)->startOfDay()->utc();
                    $to = CarbonImmutable::parse((string) $bounds[1], $tz)->endOfDay()->utc();
                    $query->{$rawMethod}("({$wrappedExpr} >= ? AND {$wrappedExpr} <= ?)", [$from->toDateTimeString(), $to->toDateTimeString()]);
                }

                return;
            }

            $parsed = CarbonImmutable::parse((string) $value, $tz);

            match ($operator) {
                'on' => $query->{$rawMethod}(
                    "({$wrappedExpr} >= ? AND {$wrappedExpr} <= ?)",
                    [$parsed->startOfDay()->utc()->toDateTimeString(), $parsed->endOfDay()->utc()->toDateTimeString()],
                ),
                'before' => $query->{$rawMethod}("{$wrappedExpr} < ?", [$parsed->startOfDay()->utc()->toDateTimeString()]),
                'after' => $query->{$rawMethod}("{$wrappedExpr} > ?", [$parsed->endOfDay()->utc()->toDateTimeString()]),
                default => null,
            };

            return;
        }

        if ($type === 'enum' && in_array($operator, ['in', 'not_in'], true)) {
            $items = is_array($value) ? array_values(array_map('strval', $value)) : [];

            if ($items === []) {
                return;
            }

            $placeholders = implode(', ', array_fill(0, count($items), '?'));

            if ($operator === 'in') {
                $query->{$rawMethod}("{$wrappedExpr} IN ({$placeholders})", $items);
            } else {
                $query->{$rawMethod}("({$wrappedExpr} IS NULL OR {$wrappedExpr} NOT IN ({$placeholders}))", $items);
            }

            return;
        }

        $strVal = (string) $value;

        if ($type === 'enum') {
            if ($operator === 'equals') {
                $query->{$rawMethod}("{$wrappedExpr} = ?", [$strVal]);
            } elseif ($operator === 'not_equals') {
                $query->{$rawMethod}("({$wrappedExpr} IS NULL OR {$wrappedExpr} != ?)", [$strVal]);
            }

            return;
        }

        // Text field
        if ($operator === 'equals') {
            $query->{$rawMethod}("{$wrappedExpr} = ?", [$strVal]);

            return;
        }

        if ($operator === 'not_equals') {
            $query->{$rawMethod}("({$wrappedExpr} IS NULL OR {$wrappedExpr} != ?)", [$strVal]);

            return;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $strVal);
        $pattern = match ($operator) {
            'contains', 'not_contains' => "%{$escaped}%",
            'starts_with' => "{$escaped}%",
            'ends_with' => "%{$escaped}",
            default => null,
        };

        if ($pattern === null) {
            return;
        }

        $isNegated = $operator === 'not_contains';
        $likeExpr = $driver === 'pgsql'
            ? "{$wrappedExpr} ILIKE ? ESCAPE '\\'"
            : "LOWER({$wrappedExpr}) LIKE ? ESCAPE '\\'";
        $likeBinding = $driver === 'pgsql' ? $pattern : mb_strtolower($pattern, 'UTF-8');

        if ($isNegated) {
            $query->{$rawMethod}("({$wrappedExpr} IS NULL OR NOT ({$likeExpr}))", [$likeBinding]);
        } else {
            $query->{$rawMethod}($likeExpr, [$likeBinding]);
        }
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, RuleField>  $fieldsByKey
     */
    private function evaluateNodeInMemory(
        mixed $row,
        array $node,
        array $fieldsByKey,
        TableQueryContext $context,
    ): bool {
        $combinator = strtolower((string) ($node['combinator'] ?? 'and')) === 'or' ? 'or' : 'and';
        $rules = is_array($node['rules'] ?? null) ? $node['rules'] : [];

        if ($rules === []) {
            return true;
        }

        foreach ($rules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                $matches = $this->evaluateNodeInMemory($row, $child, $fieldsByKey, $context);
            } else {
                $field = $fieldsByKey[(string) ($child['field'] ?? '')] ?? null;
                $matches = $field === null
                    ? true
                    : $this->evaluateLeafInMemory($row, $field, (string) ($child['operator'] ?? ''), $child['value'] ?? null, $context);
            }

            if ($combinator === 'and' && ! $matches) {
                return false;
            }

            if ($combinator === 'or' && $matches) {
                return true;
            }
        }

        return $combinator === 'and';
    }

    private function evaluateLeafInMemory(
        mixed $row,
        RuleField $field,
        string $operator,
        mixed $value,
        TableQueryContext $context,
    ): bool {
        $dotKey = $field->hasJsonPath()
            ? str_replace('->', '.', (string) $field->getJsonPath())
            : $field->getColumn();

        $actual = data_get($row, $dotKey);

        if ($actual instanceof BackedEnum) {
            $actual = $actual->value;
        } elseif ($actual instanceof UnitEnum) {
            $actual = $actual->name;
        }

        if ($operator === 'is_true') {
            return (bool) $actual === true;
        }

        if ($operator === 'is_false') {
            return (bool) $actual === false;
        }

        if ($operator === 'is_empty') {
            return $actual === null || $actual === '';
        }

        if ($operator === 'is_not_empty') {
            return $actual !== null && $actual !== '';
        }

        if ($field->getType() === 'number') {
            if ($actual === null || ! is_numeric($actual)) {
                return $operator === 'not_equals';
            }

            $actualNum = (float) $actual;

            if ($operator === 'between') {
                $bounds = $this->extractBetweenBounds($value);

                return $bounds !== null
                    && $actualNum >= (float) $field->scaleNumber((float) $bounds[0])
                    && $actualNum <= (float) $field->scaleNumber((float) $bounds[1]);
            }

            $target = (float) $field->scaleNumber((float) $value);

            return match ($operator) {
                'equals' => $actualNum == $target,
                'not_equals' => $actualNum != $target,
                'gt' => $actualNum > $target,
                'gte' => $actualNum >= $target,
                'lt' => $actualNum < $target,
                'lte' => $actualNum <= $target,
                default => false,
            };
        }

        if ($field->getType() === 'date') {
            if ($actual === null || $actual === '') {
                return false;
            }

            $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
            $now = CarbonImmutable::parse($context->state->now !== '' ? $context->state->now : 'now', 'UTC')->setTimezone($tz);
            $actualDate = $actual instanceof \DateTimeInterface
                ? CarbonImmutable::instance($actual)->utc()
                : CarbonImmutable::parse((string) $actual, 'UTC')->utc();

            if ($operator === 'in_last_days') {
                $days = max(0, (int) $value);
                $start = ($days === 0 ? $now->startOfDay() : $now->subDays($days - 1)->startOfDay())->utc();
                $end = $now->endOfDay()->utc();

                return $actualDate->betweenIncluded($start, $end);
            }

            if ($operator === 'in_next_days') {
                $days = max(0, (int) $value);

                return $actualDate->betweenIncluded($now->startOfDay()->utc(), $now->addDays($days)->endOfDay()->utc());
            }

            if ($operator === 'between') {
                $bounds = $this->extractBetweenBounds($value);

                return $bounds !== null && $actualDate->betweenIncluded(
                    CarbonImmutable::parse((string) $bounds[0], $tz)->startOfDay()->utc(),
                    CarbonImmutable::parse((string) $bounds[1], $tz)->endOfDay()->utc(),
                );
            }

            $target = CarbonImmutable::parse((string) $value, $tz);

            return match ($operator) {
                'on' => $actualDate->betweenIncluded($target->startOfDay()->utc(), $target->endOfDay()->utc()),
                'before' => $actualDate->lt($target->startOfDay()->utc()),
                'after' => $actualDate->gt($target->endOfDay()->utc()),
                default => false,
            };
        }

        if ($field->getType() === 'enum') {
            $actualStr = $actual === null ? '' : (string) $actual;

            if ($operator === 'in') {
                return in_array($actualStr, array_map('strval', (array) $value), true);
            }

            if ($operator === 'not_in') {
                return $actual === null || ! in_array($actualStr, array_map('strval', (array) $value), true);
            }

            if ($operator === 'equals') {
                return $actual !== null && $actualStr === (string) $value;
            }

            return $actual === null || $actualStr !== (string) $value;
        }

        // Text
        $actualStr = $actual === null ? null : (string) $actual;
        $needle = (string) $value;

        return match ($operator) {
            'equals' => $actualStr === $needle,
            'not_equals' => $actualStr === null || $actualStr !== $needle,
            'contains' => $actualStr !== null && mb_stripos($actualStr, $needle, 0, 'UTF-8') !== false,
            'not_contains' => $actualStr === null || mb_stripos($actualStr, $needle, 0, 'UTF-8') === false,
            'starts_with' => $actualStr !== null && str_starts_with(mb_strtolower($actualStr, 'UTF-8'), mb_strtolower($needle, 'UTF-8')),
            'ends_with' => $actualStr !== null && str_ends_with(mb_strtolower($actualStr, 'UTF-8'), mb_strtolower($needle, 'UTF-8')),
            default => false,
        };
    }

    /**
     * @return array{0: mixed, 1: mixed}|null
     */
    private function extractBetweenBounds(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        if (isset($value['min'], $value['max'])) {
            return [$value['min'], $value['max']];
        }

        if (isset($value['from'], $value['to'])) {
            return [$value['from'], $value['to']];
        }

        if (array_is_list($value) && count($value) >= 2 && $value[0] !== null && $value[1] !== null && $value[0] !== '' && $value[1] !== '') {
            return [$value[0], $value[1]];
        }

        return null;
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function hasPrototypePollutionKeys(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true)) {
                return true;
            }

            if (is_array($value) && self::hasPrototypePollutionKeys($value)) {
                return true;
            }
        }

        return false;
    }
}
