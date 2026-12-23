<?php

declare(strict_types=1);

namespace Tabula\Search;

use Tabula\Columns\Column;
use Tabula\Filters\Filter;
use Tabula\Filters\QueryBuilderFilter;

/**
 * Safe parser splitting structured search expressions into allowlisted field predicates and free-text fallback terms.
 */
final class StructuredSearchParser
{
    /**
     * Parse raw search text into allowlisted structured tokens + plain free-text remainder.
     *
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<mixed>>  $visibleFilters
     * @return array{
     *     tokens: list<array{
     *         field: string,
     *         negated: bool,
     *         operator: string,
     *         value: string,
     *         column: Column<mixed>|null,
     *         filter: Filter<mixed>|null,
     *     }>,
     *     free_text: string,
     * }
     */
    public function parse(string $input, array $visibleColumns, array $visibleFilters): array
    {
        $columnsByKey = [];

        foreach ($visibleColumns as $column) {
            if ($column->isSearchable()) {
                $columnsByKey[$column->getKey()] = $column;
            }
        }

        $filtersByKey = [];

        foreach ($visibleFilters as $filter) {
            if ($filter instanceof QueryBuilderFilter) {
                continue;
            }

            $filtersByKey[$filter->getKey()] = $filter;
        }

        $rawParts = $this->tokenizePreservingQuotes($input);
        $structuredTokens = [];
        $freeTextTerms = [];

        foreach ($rawParts as $part) {
            $parsed = $this->parseToken($part);

            if ($parsed === null) {
                $freeTextTerms[] = $this->stripOuterQuotes($part);

                continue;
            }

            $field = $parsed['field'];
            $column = $columnsByKey[$field] ?? null;
            $filter = $filtersByKey[$field] ?? null;

            // Strict allowlisting: unknown or hidden field keys fall back to plain LIKE text search.
            if ($column === null && $filter === null) {
                $freeTextTerms[] = $this->stripOuterQuotes($part);

                continue;
            }

            $structuredTokens[] = [
                'field' => $field,
                'negated' => $parsed['negated'],
                'operator' => $parsed['operator'],
                'value' => $parsed['value'],
                'column' => $column,
                'filter' => $filter,
            ];
        }

        return [
            'tokens' => $structuredTokens,
            'free_text' => trim(implode(' ', $freeTextTerms)),
        ];
    }

    /**
     * @return list<string>
     */
    private function tokenizePreservingQuotes(string $input): array
    {
        $matches = [];
        preg_match_all('/-?[A-Za-z0-9_.]+:(?:"[^"]*"|\'[^\']*\'|\S+)|"[^"]+"|\'[^\']+\'|\S+/u', $input, $matches);

        return array_values(array_filter(
            $matches[0] ?? [],
            static fn (string $token): bool => trim($token) !== '',
        ));
    }

    /**
     * @return array{field: string, negated: bool, operator: string, value: string}|null
     */
    private function parseToken(string $token): ?array
    {
        if (preg_match('/^(-)?([A-Za-z0-9_.]+):(.+)$/u', $token, $matches) !== 1) {
            return null;
        }

        $negated = $matches[1] === '-';
        $field = $matches[2];
        $rawValue = $matches[3];

        if ((str_starts_with($rawValue, '"') && str_ends_with($rawValue, '"'))
            || (str_starts_with($rawValue, "'") && str_ends_with($rawValue, "'"))) {
            $rawValue = substr($rawValue, 1, -1);
        }

        if ($rawValue === '') {
            return null;
        }

        $operator = '=';
        $value = $rawValue;

        if (preg_match('/^(>=|<=|>|<)(.+)$/', $rawValue, $opMatches) === 1) {
            $operator = $opMatches[1];
            $value = $opMatches[2];
        }

        if ($value === '') {
            return null;
        }

        return [
            'field' => $field,
            'negated' => $negated,
            'operator' => $operator,
            'value' => $value,
        ];
    }

    private function stripOuterQuotes(string $token): string
    {
        if (strlen($token) >= 2 && (
            (str_starts_with($token, '"') && str_ends_with($token, '"'))
            || (str_starts_with($token, "'") && str_ends_with($token, "'"))
        )) {
            return substr($token, 1, -1);
        }

        return $token;
    }
}
