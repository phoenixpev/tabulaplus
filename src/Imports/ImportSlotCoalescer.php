<?php

declare(strict_types=1);

namespace Tabula\Imports;

use Tabula\Exports\XlsxSlotConfig;
use Tabula\Support\ScalarNormalizer;

/**
 * Detects multi-slot column groups (e.g., "Tags [1]", "Tags [2]") across CSV and XLSX headers and coalesces row values.
 *
 * @internal
 */
final class ImportSlotCoalescer
{
    private const string DEFAULT_SLOT_REGEX = '/^(?<base>.+?)\s*\[(?<idx>[1-9]\d*)\]$/u';

    /**
     * Detect or validate slot header groups keyed by ImportColumn key.
     *
     * @param  list<string>  $headers
     * @param  array<string, list<string>>|null  $requestedSlotMappings
     * @return array<string, list<string>>
     */
    public function detectSlotMappings(
        ImportConfig $importConfig,
        array $headers,
        ?array $requestedSlotMappings = null,
    ): array {
        $headerSet = array_flip(array_filter($headers, static fn (string $h): bool => $h !== ''));
        $slotMappings = [];

        foreach ($importConfig->getColumns() as $column) {
            $colKey = $column->getKey();

            if ($requestedSlotMappings !== null && array_key_exists($colKey, $requestedSlotMappings)) {
                $requested = $requestedSlotMappings[$colKey];

                if ($requested === []) {
                    // Caller explicitly switched back to manual single-column mapping.
                    continue;
                }

                $validHeaders = [];

                foreach ($requested as $header) {
                    if ($header !== '' && isset($headerSet[$header]) && ! in_array($header, $validHeaders, true)) {
                        $validHeaders[] = $header;
                    }
                }

                if ($validHeaders !== []) {
                    $slotMappings[$colKey] = $validHeaders;
                }

                continue;
            }

            $matched = $this->autoDetectForColumn($column, $headers);

            if ($matched !== []) {
                $slotMappings[$colKey] = $matched;
            }
        }

        return $slotMappings;
    }

    /**
     * Coalesce and optionally deduplicate slot cells for a single row into a normalized list of non-empty tokens.
     *
     * @param  array<string, mixed>  $rawRow
     * @param  list<string>  $slotHeaders
     * @return list<string>
     */
    public function coalesceRow(
        ImportColumn $column,
        array $rawRow,
        array $slotHeaders,
        string $defaultDelimiter = ',',
    ): array {
        $slotCfg = $column->getSlotConfig();
        $allowDuplicates = $slotCfg?->allowDuplicates ?? false;
        $spec = $column->getRelationSpec();
        $sep = $spec !== null && $spec->separator !== '' ? $spec->separator : $defaultDelimiter;

        $values = [];

        foreach ($slotHeaders as $header) {
            if (! array_key_exists($header, $rawRow)) {
                continue;
            }

            $raw = $rawRow[$header];
            $str = ScalarNormalizer::toNullableString($raw, allowBool: false);

            if ($str === null) {
                continue;
            }

            $trimmed = trim($str);

            if ($trimmed === '') {
                continue;
            }

            $parts = ($sep !== '' && str_contains($trimmed, $sep))
                ? explode($sep, $trimmed)
                : [$trimmed];

            foreach ($parts as $part) {
                $token = trim($part);

                if ($token !== '') {
                    $values[] = $token;
                }
            }
        }

        if ($values === []) {
            return [];
        }

        return $allowDuplicates ? $values : array_values(array_unique($values));
    }

    /**
     * @param  list<string>  $headers
     * @return list<string>
     */
    private function autoDetectForColumn(ImportColumn $column, array $headers): array
    {
        $candidateBases = [];

        foreach (array_merge([$column->getKey(), $column->getLabel()], $column->getAliases()) as $name) {
            $norm = $this->normalizeName($name);

            if ($norm !== '') {
                $candidateBases[$norm] = true;
            }
        }

        $slotCfg = $column->getSlotConfig();
        $customRegex = $slotCfg !== null && $slotCfg->headerPattern !== '{label} [{n}]'
            ? $this->compilePatternRegex($slotCfg)
            : null;
        $customHasBase = $customRegex !== null && str_contains($customRegex, '(?<base>');

        /** @var array<int, list<string>> $bySlotIndex */
        $bySlotIndex = [];

        foreach ($headers as $header) {
            if ($header === '') {
                continue;
            }

            if ($customRegex !== null && preg_match($customRegex, $header, $m) === 1 && isset($m['idx'])) {
                if (! $customHasBase || (isset($m['base']) && isset($candidateBases[$this->normalizeName($m['base'])]))) {
                    $idx = (int) $m['idx'];
                    $bySlotIndex[$idx][] = $header;

                    continue;
                }
            }

            if (preg_match(self::DEFAULT_SLOT_REGEX, $header, $m) === 1 && isset($m['base'], $m['idx'])) {
                if (isset($candidateBases[$this->normalizeName($m['base'])])) {
                    $idx = (int) $m['idx'];
                    $bySlotIndex[$idx][] = $header;
                }
            }
        }

        if ($bySlotIndex === []) {
            return [];
        }

        ksort($bySlotIndex, SORT_NUMERIC);
        $ordered = [];

        foreach ($bySlotIndex as $group) {
            foreach ($group as $h) {
                if (! in_array($h, $ordered, true)) {
                    $ordered[] = $h;
                }
            }
        }

        return $ordered;
    }

    private function compilePatternRegex(XlsxSlotConfig $slotConfig): ?string
    {
        $pattern = trim($slotConfig->headerPattern);

        if ($pattern === '') {
            return null;
        }

        $quoted = preg_quote($pattern, '/');
        $regexBody = strtr($quoted, [
            '\\{label\\}' => '(?<base>.+?)',
            '\\{key\\}' => '(?<base>.+?)',
            '\\{n\\}' => '(?<idx>[1-9]\\d*)',
        ]);

        if (! str_contains($regexBody, '(?<idx>')) {
            return null;
        }

        return '/^'.$regexBody.'$/u';
    }

    private function normalizeName(string $name): string
    {
        return strtolower((string) preg_replace('/[\s_-]+/', '', trim($name)));
    }
}
