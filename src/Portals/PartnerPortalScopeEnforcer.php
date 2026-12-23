<?php

declare(strict_types=1);

namespace Tabula\Portals;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;

/**
 * Enforces immutable partner portal scope_values on queries, filter payloads, and resolved rows.
 */
final class PartnerPortalScopeEnforcer
{
    public function assertNonEmptyScope(PartnerPortalGrantRecord $grant, PartnerPortalConfig $config): void
    {
        if ($config->getApplyScopeUsing() !== null) {
            return;
        }

        if ($grant->scopeValues === []) {
            throw new HttpException(422, 'Partner portal grant must define at least one immutable scope value.');
        }

        foreach (array_keys($grant->scopeValues) as $scopeKey) {
            if ($config->getScopeColumn((string) $scopeKey) === null) {
                throw new HttpException(422, "Partner portal scope key [{$scopeKey}] is not declared on this table.");
            }
        }
    }

    public function applyToQuery(
        object $query,
        PartnerPortalGrantRecord $grant,
        PartnerPortalConfig $config,
        Request $request,
    ): void {
        $this->assertNonEmptyScope($grant, $config);

        $callback = $config->getApplyScopeUsing();

        if ($callback !== null) {
            $callback($query, $grant->scopeValues, $grant, $request);

            return;
        }

        if (! $query instanceof EloquentBuilder && ! $query instanceof QueryBuilder) {
            throw new HttpException(422, 'Custom data source partner portals require applyScopeUsing().');
        }

        foreach ($grant->scopeValues as $scopeKey => $scopeValue) {
            $column = $config->getScopeColumn((string) $scopeKey);

            if ($column === null || preg_match('/^[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)*$/', $column) !== 1) {
                throw new HttpException(422, "Invalid partner portal scope column for key [{$scopeKey}].");
            }

            if ($scopeValue === null) {
                $query->whereNull($column);
            } elseif (is_array($scopeValue)) {
                $this->applyArrayScope($query, $column, array_values($scopeValue));
            } else {
                $normalized = $scopeValue instanceof BackedEnum ? $scopeValue->value : $scopeValue;
                $query->where($column, '=', $normalized);
            }
        }
    }

    /**
     * Reject any requested filter targeting an immutable scope key/column or non-allowlisted column.
     *
     * @param  array<string, mixed>  $requestedFilters
     */
    public function assertScopeFiltersUnmodified(
        array $requestedFilters,
        PartnerPortalGrantRecord $grant,
        PartnerPortalConfig $config,
    ): void {
        $offending = $this->findDisallowedFilterKey($requestedFilters, $grant, $config);

        if ($offending !== null) {
            throw new HttpException(
                422,
                (string) trans('tabula::tabula.portal.errors.scope_immutable'),
            );
        }
    }

    public function rowMatchesScope(
        mixed $row,
        PartnerPortalGrantRecord $grant,
        PartnerPortalConfig $config,
    ): bool {
        if ($row === null) {
            return false;
        }

        $matcher = $config->getMatchesRowUsing();

        if ($matcher !== null) {
            return (bool) $matcher($row, $grant->scopeValues, $grant);
        }

        if ($grant->scopeValues === []) {
            return false;
        }

        foreach ($grant->scopeValues as $scopeKey => $expected) {
            $column = $config->getScopeColumn((string) $scopeKey);

            if ($column === null) {
                return false;
            }

            $found = false;
            $actual = $this->extractRowAttribute($row, $column, $found);

            if (! $found) {
                return false;
            }

            if (is_array($expected)) {
                $matched = false;

                foreach ($expected as $candidate) {
                    if ($this->valuesEqual($actual, $candidate)) {
                        $matched = true;

                        break;
                    }
                }

                if (! $matched) {
                    return false;
                }
            } elseif (! $this->valuesEqual($actual, $expected)) {
                return false;
            }
        }

        return true;
    }

    public function assertRowMatchesScope(
        mixed $row,
        PartnerPortalGrantRecord $grant,
        PartnerPortalConfig $config,
    ): void {
        if (! $this->rowMatchesScope($row, $grant, $config)) {
            throw new HttpException(404, (string) trans('tabula::tabula.errors.not_found'));
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function findDisallowedFilterKey(
        array $filters,
        PartnerPortalGrantRecord $grant,
        PartnerPortalConfig $config,
    ): ?string {
        $protectedKeys = [];

        foreach ($config->getScopeColumns() as $scopeKey => $column) {
            $protectedKeys[$scopeKey] = true;
            $protectedKeys[$column] = true;

            $dotPos = strrpos($column, '.');

            if ($dotPos !== false) {
                $protectedKeys[substr($column, $dotPos + 1)] = true;
            }
        }

        foreach (array_keys($grant->scopeValues) as $scopeKey) {
            $protectedKeys[(string) $scopeKey] = true;
        }

        $allowedColumns = array_flip(array_values(array_intersect(
            $grant->allowedColumns,
            $config->getAllowedColumns(),
        )));

        foreach ($filters as $key => $value) {
            $keyStr = (string) $key;

            if ($this->isEmptyFilterValue($value)) {
                continue;
            }

            if (isset($protectedKeys[$keyStr])) {
                return $keyStr;
            }

            if (is_array($value) && isset($value['rules']) && is_array($value['rules'])) {
                $nestedOffender = $this->findDisallowedRuleField($value['rules'], $protectedKeys, $allowedColumns);

                if ($nestedOffender !== null) {
                    return $nestedOffender;
                }

                continue;
            }

            if (! isset($allowedColumns[$keyStr])) {
                return $keyStr;
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $rules
     * @param  array<string, true>  $protectedKeys
     * @param  array<string, int>  $allowedColumns
     */
    private function findDisallowedRuleField(array $rules, array $protectedKeys, array $allowedColumns): ?string
    {
        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            if (isset($rule['rules']) && is_array($rule['rules'])) {
                $nested = $this->findDisallowedRuleField($rule['rules'], $protectedKeys, $allowedColumns);

                if ($nested !== null) {
                    return $nested;
                }

                continue;
            }

            $field = $rule['field'] ?? null;

            if (is_string($field) && $field !== '') {
                if (isset($protectedKeys[$field]) || ! isset($allowedColumns[$field])) {
                    return $field;
                }
            }
        }

        return null;
    }

    private function isEmptyFilterValue(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }

        return is_array($value) && $value === [];
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<mixed>  $values
     */
    private function applyArrayScope(EloquentBuilder|QueryBuilder $query, string $column, array $values): void
    {
        if ($values === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $hasNull = false;
        $nonNull = [];

        foreach ($values as $item) {
            if ($item === null) {
                $hasNull = true;
            } else {
                $nonNull[] = $item instanceof BackedEnum ? $item->value : $item;
            }
        }

        if ($hasNull && $nonNull === []) {
            $query->whereNull($column);

            return;
        }

        if ($hasNull) {
            $query->where(static function (EloquentBuilder|QueryBuilder $nested) use ($column, $nonNull): void {
                $nested->whereIn($column, $nonNull)->orWhereNull($column);
            });

            return;
        }

        $query->whereIn($column, $nonNull);
    }

    private function extractRowAttribute(mixed $row, string $column, bool &$found): mixed
    {
        $candidates = [$column];
        $dotPos = strrpos($column, '.');

        if ($dotPos !== false) {
            $candidates[] = substr($column, $dotPos + 1);
        }

        foreach ($candidates as $key) {
            if ($row instanceof Model) {
                if (array_key_exists($key, $row->getAttributes())) {
                    $found = true;

                    return $row->getAttribute($key);
                }
            } elseif (is_array($row)) {
                if (array_key_exists($key, $row)) {
                    $found = true;

                    return $row[$key];
                }
            } elseif (is_object($row)) {
                $vars = get_object_vars($row);

                if (array_key_exists($key, $vars)) {
                    $found = true;

                    return $vars[$key];
                }
            }
        }

        $found = false;

        return null;
    }

    private function valuesEqual(mixed $actual, mixed $expected): bool
    {
        if ($actual instanceof BackedEnum) {
            $actual = $actual->value;
        }

        if ($expected instanceof BackedEnum) {
            $expected = $expected->value;
        }

        if ($actual === null || $expected === null) {
            return $actual === $expected;
        }

        if (is_bool($actual) || is_bool($expected)) {
            return $actual === $expected;
        }

        if (is_scalar($actual) && is_scalar($expected)) {
            return (string) $actual === (string) $expected;
        }

        return false;
    }
}
