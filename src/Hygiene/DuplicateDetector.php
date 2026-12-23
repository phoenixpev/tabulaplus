<?php

declare(strict_types=1);

namespace Tabula\Hygiene;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Security\TableGuardrails;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;

/**
 * Stateless, bounded duplicate candidate detector using exact buckets and O(N * W) Sorted Neighborhood fuzzy blocking.
 */
final class DuplicateDetector
{
    /**
     * Detect duplicate clusters across an iterable collection of Eloquent models, objects, or arrays.
     *
     * @param  iterable<mixed>  $rows
     * @param  array<int|string, Column<mixed>>  $columns
     * @return array{clusters: list<DuplicateClusterData>, scanned_rows: int, truncated: bool, comparisons: int}
     */
    public function detect(
        DuplicateDetectionConfig $config,
        iterable $rows,
        string $tableName,
        ?string $tenantScope = null,
        array $columns = [],
        string $rowKeyColumn = 'id',
        ?TableGuardrails $guardrails = null,
        ?ConnectionInterface $connection = null,
    ): array {
        $rules = $config->getRules();

        if ($rules === []) {
            return [
                'clusters' => [],
                'scanned_rows' => 0,
                'truncated' => false,
                'comparisons' => 0,
            ];
        }

        $columnLookup = $this->buildColumnLookup($columns);
        $this->assertValidRules($rules, $columnLookup);

        $callback = function () use ($config, $rows, $tableName, $tenantScope, $columnLookup, $rowKeyColumn): array {
            $maxScanRows = $config->getMaxScanRows();
            $materialized = [];
            $rowIds = [];
            $truncated = false;

            foreach ($rows as $row) {
                if (count($materialized) >= $maxScanRows) {
                    $truncated = true;

                    break;
                }

                $rowId = $this->extractRowId($row, $rowKeyColumn);

                if ($rowId === null) {
                    continue;
                }

                $materialized[] = $row;
                $rowIds[] = $rowId;
            }

            return $this->detectMaterialized(
                config: $config,
                rows: $materialized,
                rowIds: $rowIds,
                tableName: $tableName,
                tenantScope: $tenantScope,
                columnLookup: $columnLookup,
                truncated: $truncated,
            );
        };

        if ($connection !== null) {
            $effectiveGuardrails = $guardrails ?? TableGuardrails::make()->maxExecutionMs(
                ContainerConfig::int('tabula.hygiene.max_execution_ms', 3000, 1),
            );

            /** @var array{clusters: list<DuplicateClusterData>, scanned_rows: int, truncated: bool, comparisons: int} */
            return $effectiveGuardrails->runWithTimeout($connection, $callback, $tableName);
        }

        return $callback();
    }

    /**
     * Detect duplicate clusters from an Eloquent query with bounded row fetching and statement timeout protection.
     *
     * @param  Builder<Model>  $query
     * @param  array<int|string, Column<mixed>>  $columns
     * @return array{clusters: list<DuplicateClusterData>, scanned_rows: int, truncated: bool, comparisons: int}
     */
    public function detectFromQuery(
        DuplicateDetectionConfig $config,
        Builder $query,
        string $tableName,
        ?string $tenantScope = null,
        array $columns = [],
        ?string $rowKeyColumn = null,
        ?TableGuardrails $guardrails = null,
    ): array {
        $rules = $config->getRules();

        if ($rules === []) {
            return [
                'clusters' => [],
                'scanned_rows' => 0,
                'truncated' => false,
                'comparisons' => 0,
            ];
        }

        $columnLookup = $this->buildColumnLookup($columns);
        $this->assertValidRules($rules, $columnLookup);

        $connection = $query->getConnection();
        $keyName = $rowKeyColumn ?? $query->getModel()->getKeyName();
        $effectiveGuardrails = $guardrails ?? TableGuardrails::make()->maxExecutionMs(
            ContainerConfig::int('tabula.hygiene.max_execution_ms', 3000, 1),
        );

        /** @var array{clusters: list<DuplicateClusterData>, scanned_rows: int, truncated: bool, comparisons: int} */
        return $effectiveGuardrails->runWithTimeout(
            $connection,
            function () use ($config, $query, $tableName, $tenantScope, $columnLookup, $keyName): array {
                $maxScanRows = $config->getMaxScanRows();
                $fetched = (clone $query)->limit($maxScanRows + 1)->get();
                $truncated = $fetched->count() > $maxScanRows;

                if ($truncated) {
                    $fetched = $fetched->take($maxScanRows);
                }

                $rows = [];
                $rowIds = [];

                foreach ($fetched as $row) {
                    $rowId = $this->extractRowId($row, $keyName);

                    if ($rowId === null) {
                        continue;
                    }

                    $rows[] = $row;
                    $rowIds[] = $rowId;
                }

                return $this->detectMaterialized(
                    config: $config,
                    rows: $rows,
                    rowIds: $rowIds,
                    tableName: $tableName,
                    tenantScope: $tenantScope,
                    columnLookup: $columnLookup,
                    truncated: $truncated,
                );
            },
            $tableName,
        );
    }

    /**
     * Filter preview column keys so MaskedTextCell columns are never emitted in cluster previews.
     *
     * @param  list<string>  $previewColumns
     * @param  array<int|string, Column<mixed>>  $columns
     * @return list<string>
     */
    public function sanitizePreviewColumns(array $previewColumns, array $columns): array
    {
        $lookup = $this->buildColumnLookup($columns);
        $safe = [];

        foreach ($previewColumns as $colKey) {
            $column = $lookup[$colKey] ?? null;

            if ($column !== null && $column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            if (! in_array($colKey, $safe, true)) {
                $safe[] = $colKey;
            }
        }

        return $safe;
    }

    /**
     * @param  list<mixed>  $rows
     * @param  list<string>  $rowIds
     * @param  array<string, Column<mixed>>  $columnLookup
     * @return array{clusters: list<DuplicateClusterData>, scanned_rows: int, truncated: bool, comparisons: int}
     */
    private function detectMaterialized(
        DuplicateDetectionConfig $config,
        array $rows,
        array $rowIds,
        string $tableName,
        ?string $tenantScope,
        array $columnLookup,
        bool $truncated,
    ): array {
        $rowCount = count($rows);

        if ($rowCount < MergeRecordsAction::MIN_ALLOWED_ROWS) {
            return [
                'clusters' => [],
                'scanned_rows' => $rowCount,
                'truncated' => $truncated,
                'comparisons' => 0,
            ];
        }

        $rules = $config->getRules();
        $minScore = $config->getMinScore();
        $effectiveWindow = min($config->getWindowSize(), max(1, $config->getMaxBlockSize()));
        $maxClusterSize = max(MergeRecordsAction::MIN_ALLOWED_ROWS, min(MergeRecordsAction::MAX_ALLOWED_ROWS, $config->getMaxClusterSize()));

        /** @var array<int, array<int, string>> $exactKeysPerRule */
        $exactKeysPerRule = [];
        /** @var array<int, array<int, string>> $fuzzyNormsPerRule */
        $fuzzyNormsPerRule = [];
        /** @var array<string, array<int, float>> $candidateRuleScores */
        $candidateRuleScores = [];
        $comparisons = 0;

        foreach ($rules as $ruleIndex => $rule) {
            $exactKeysPerRule[$ruleIndex] = [];
            $fuzzyNormsPerRule[$ruleIndex] = [];

            if ($rule->isExact()) {
                $isMaskedOptIn = $this->ruleTargetsMaskedColumn($rule, $columnLookup);
                /** @var array<string, list<array{idx: int, id: string}>> $buckets */
                $buckets = [];

                foreach ($rows as $idx => $row) {
                    $key = $this->extractExactKey($row, $rule, $columnLookup, $isMaskedOptIn);

                    if ($key === null) {
                        continue;
                    }

                    $exactKeysPerRule[$ruleIndex][$idx] = $key;
                    $buckets[$key][] = ['idx' => $idx, 'id' => $rowIds[$idx]];
                }

                foreach ($buckets as $entries) {
                    $len = count($entries);

                    if ($len < 2) {
                        continue;
                    }

                    usort($entries, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

                    for ($i = 0; $i < $len; $i++) {
                        $upper = min($len - 1, $i + $effectiveWindow);

                        for ($j = $i + 1; $j <= $upper; $j++) {
                            $comparisons++;
                            $pairKey = $this->pairKey($entries[$i]['idx'], $entries[$j]['idx']);
                            $candidateRuleScores[$pairKey][$ruleIndex] = 1.0;
                        }
                    }
                }

                continue;
            }

            $algorithm = $rule->algorithm;
            $blocking = $rule->blocking;

            if ($algorithm === null || $blocking === null) {
                continue;
            }

            /** @var array<string, list<array{idx: int, norm: string, id: string}>> $blocks */
            $blocks = [];

            foreach ($rows as $idx => $row) {
                $raw = $this->extractStringField($row, $rule->columns[0], $columnLookup);

                if ($raw === null || $raw === '') {
                    continue;
                }

                $norm = StringSimilarity::normalize($raw, $rule->normalizer);

                if ($norm === '') {
                    continue;
                }

                $fuzzyNormsPerRule[$ruleIndex][$idx] = $norm;
                $blockKey = StringSimilarity::blockingKey($norm, $blocking);

                if ($blockKey === '') {
                    continue;
                }

                $blocks[$blockKey][] = ['idx' => $idx, 'norm' => $norm, 'id' => $rowIds[$idx]];
            }

            // Blocking + Sorted Neighborhood keeps worst-case comparisons strictly O(N * W).
            foreach ($blocks as $entries) {
                $len = count($entries);

                if ($len < 2) {
                    continue;
                }

                usort($entries, static function (array $a, array $b): int {
                    $cmp = strcmp($a['norm'], $b['norm']);

                    return $cmp !== 0 ? $cmp : strcmp($a['id'], $b['id']);
                });

                for ($i = 0; $i < $len; $i++) {
                    $upper = min($len - 1, $i + $effectiveWindow);

                    for ($j = $i + 1; $j <= $upper; $j++) {
                        $comparisons++;
                        $similarity = StringSimilarity::score($entries[$i]['norm'], $entries[$j]['norm'], $algorithm);

                        if ($similarity >= $rule->threshold) {
                            $pairKey = $this->pairKey($entries[$i]['idx'], $entries[$j]['idx']);
                            $candidateRuleScores[$pairKey][$ruleIndex] = $similarity;
                        }
                    }
                }
            }
        }

        if ($candidateRuleScores === []) {
            return [
                'clusters' => [],
                'scanned_rows' => $rowCount,
                'truncated' => $truncated,
                'comparisons' => $comparisons,
            ];
        }

        /** @var array<int, int> $parent */
        $parent = [];
        /** @var list<array{a: int, b: int, score: float, rules: list<array{key: string, label: string, score: float}>}> $edges */
        $edges = [];

        foreach ($candidateRuleScores as $pairKey => $knownRuleScores) {
            [$idxA, $idxB] = array_map('intval', explode(':', $pairKey, 2));
            $weightedScore = 0.0;
            $matchedRules = [];

            foreach ($rules as $ruleIndex => $rule) {
                $ruleScore = $knownRuleScores[$ruleIndex] ?? null;

                if ($ruleScore === null) {
                    if ($rule->isExact()) {
                        $valA = $exactKeysPerRule[$ruleIndex][$idxA] ?? null;
                        $valB = $exactKeysPerRule[$ruleIndex][$idxB] ?? null;

                        if ($valA !== null && $valB !== null && $valA === $valB) {
                            $ruleScore = 1.0;
                        }
                    } elseif ($rule->algorithm !== null) {
                        $normA = $fuzzyNormsPerRule[$ruleIndex][$idxA] ?? null;
                        $normB = $fuzzyNormsPerRule[$ruleIndex][$idxB] ?? null;

                        if ($normA !== null && $normB !== null) {
                            $comparisons++;
                            $computed = StringSimilarity::score($normA, $normB, $rule->algorithm);

                            if ($computed >= $rule->threshold) {
                                $ruleScore = $computed;
                            }
                        }
                    }
                }

                if ($ruleScore === null) {
                    continue;
                }

                $weightedScore += $rule->weight * $ruleScore;
                $matchedRules[] = [
                    'key' => $rule->key,
                    'label' => $rule->label,
                    'score' => round($ruleScore, 4),
                ];
            }

            $finalScore = round(min(1.0, $weightedScore), 4);

            if ($finalScore < $minScore || $matchedRules === []) {
                continue;
            }

            usort($matchedRules, static function (array $a, array $b): int {
                $cmp = $b['score'] <=> $a['score'];

                return $cmp !== 0 ? $cmp : strcmp($a['key'], $b['key']);
            });

            $edges[] = [
                'a' => $idxA,
                'b' => $idxB,
                'score' => $finalScore,
                'rules' => $matchedRules,
            ];

            $this->union($parent, $idxA, $idxB);
        }

        if ($edges === []) {
            return [
                'clusters' => [],
                'scanned_rows' => $rowCount,
                'truncated' => $truncated,
                'comparisons' => $comparisons,
            ];
        }

        /** @var array<int, list<int>> $components */
        $components = [];

        foreach (array_keys($parent) as $idx) {
            $root = $this->find($parent, $idx);
            $components[$root][] = $idx;
        }

        /** @var array<int, list<int>> $edgesByNode */
        $edgesByNode = [];

        foreach ($edges as $edgeIdx => $edge) {
            $edgesByNode[$edge['a']][] = $edgeIdx;
            $edgesByNode[$edge['b']][] = $edgeIdx;
        }

        $now = CarbonImmutable::now('UTC');
        $clusters = [];

        foreach ($components as $memberIndices) {
            if (count($memberIndices) < MergeRecordsAction::MIN_ALLOWED_ROWS) {
                continue;
            }

            usort($memberIndices, static fn (int $a, int $b): int => strcmp($rowIds[$a], $rowIds[$b]));
            $chunks = $this->splitBoundedCluster($memberIndices, $maxClusterSize);

            foreach ($chunks as $chunk) {
                $chunkSet = array_flip($chunk);
                $chunkRowIds = array_map(static fn (int $i): string => $rowIds[$i], $chunk);
                $maxInternalScore = 0.0;
                $maxIncidentScore = 0.0;
                /** @var array<string, array{key: string, label: string, score: float}> $internalRules */
                $internalRules = [];
                /** @var array<string, array{key: string, label: string, score: float}> $incidentRules */
                $incidentRules = [];
                /** @var array<int, true> $seenEdgeIndices */
                $seenEdgeIndices = [];

                foreach ($chunk as $nodeIdx) {
                    foreach ($edgesByNode[$nodeIdx] ?? [] as $edgeIdx) {
                        if (isset($seenEdgeIndices[$edgeIdx])) {
                            continue;
                        }

                        $seenEdgeIndices[$edgeIdx] = true;
                        $edge = $edges[$edgeIdx];
                        $hasA = isset($chunkSet[$edge['a']]);
                        $hasB = isset($chunkSet[$edge['b']]);

                        if ($edge['score'] > $maxIncidentScore) {
                            $maxIncidentScore = $edge['score'];
                        }

                        foreach ($edge['rules'] as $matchedRule) {
                            $existing = $incidentRules[$matchedRule['key']] ?? null;

                            if ($existing === null || $matchedRule['score'] > $existing['score']) {
                                $incidentRules[$matchedRule['key']] = $matchedRule;
                            }
                        }

                        if ($hasA && $hasB) {
                            if ($edge['score'] > $maxInternalScore) {
                                $maxInternalScore = $edge['score'];
                            }

                            foreach ($edge['rules'] as $matchedRule) {
                                $existing = $internalRules[$matchedRule['key']] ?? null;

                                if ($existing === null || $matchedRule['score'] > $existing['score']) {
                                    $internalRules[$matchedRule['key']] = $matchedRule;
                                }
                            }
                        }
                    }
                }

                $clusterScore = $maxInternalScore > 0.0 ? $maxInternalScore : $maxIncidentScore;
                $clusterRules = array_values($internalRules !== [] ? $internalRules : $incidentRules);

                usort($clusterRules, static function (array $a, array $b): int {
                    $cmp = $b['score'] <=> $a['score'];

                    return $cmp !== 0 ? $cmp : strcmp($a['key'], $b['key']);
                });

                $clusterKey = DuplicateClusterData::computeClusterKey($tableName, $tenantScope, $chunkRowIds);
                $clusters[] = new DuplicateClusterData(
                    tableName: $tableName,
                    tenantScope: $tenantScope,
                    clusterKey: $clusterKey,
                    score: round($clusterScore, 4),
                    rowIds: $chunkRowIds,
                    matchedRules: $clusterRules,
                    status: 'open',
                    scannedAt: $now,
                );
            }
        }

        usort($clusters, static function (DuplicateClusterData $a, DuplicateClusterData $b): int {
            $cmp = $b->score <=> $a->score;

            return $cmp !== 0 ? $cmp : strcmp($a->clusterKey, $b->clusterKey);
        });

        $maxClusters = $config->getMaxClusters();

        if (count($clusters) > $maxClusters) {
            $clusters = array_slice($clusters, 0, $maxClusters);
            $truncated = true;
        }

        return [
            'clusters' => $clusters,
            'scanned_rows' => $rowCount,
            'truncated' => $truncated,
            'comparisons' => $comparisons,
        ];
    }

    /**
     * Split a connected component into chunks strictly within [2, $maxClusterSize] with zero orphan singletons.
     *
     * @param  list<int>  $sortedIndices
     * @return list<list<int>>
     */
    private function splitBoundedCluster(array $sortedIndices, int $maxClusterSize): array
    {
        $chunks = array_chunk($sortedIndices, $maxClusterSize);
        $lastIdx = count($chunks) - 1;

        if ($lastIdx >= 1 && count($chunks[$lastIdx]) === 1 && count($chunks[$lastIdx - 1]) >= 3) {
            $moved = array_pop($chunks[$lastIdx - 1]);
            array_unshift($chunks[$lastIdx], $moved);
        }

        return array_values(array_filter(
            $chunks,
            static fn (array $chunk): bool => count($chunk) >= MergeRecordsAction::MIN_ALLOWED_ROWS,
        ));
    }

    /**
     * @param  array<int, int>  $parent
     */
    private function find(array &$parent, int $x): int
    {
        if (! isset($parent[$x])) {
            $parent[$x] = $x;

            return $x;
        }

        while ($parent[$x] !== $x) {
            $parent[$x] = $parent[$parent[$x]];
            $x = $parent[$x];
        }

        return $x;
    }

    /**
     * @param  array<int, int>  $parent
     */
    private function union(array &$parent, int $a, int $b): void
    {
        $rootA = $this->find($parent, $a);
        $rootB = $this->find($parent, $b);

        if ($rootA === $rootB) {
            return;
        }

        if ($rootA < $rootB) {
            $parent[$rootB] = $rootA;
        } else {
            $parent[$rootA] = $rootB;
        }
    }

    private function pairKey(int $a, int $b): string
    {
        return $a < $b ? "{$a}:{$b}" : "{$b}:{$a}";
    }

    /**
     * @param  array<int|string, Column<mixed>>  $columns
     * @return array<string, Column<mixed>>
     */
    private function buildColumnLookup(array $columns): array
    {
        $lookup = [];

        foreach ($columns as $column) {
            if (! $column instanceof Column) {
                continue;
            }

            $lookup[$column->getKey()] = $column;
            $attribute = $column->getAttribute();

            if ($attribute !== '' && ! isset($lookup[$attribute])) {
                $lookup[$attribute] = $column;
            }
        }

        return $lookup;
    }

    /**
     * @param  list<DuplicateMatchRule>  $rules
     * @param  array<string, Column<mixed>>  $columnLookup
     */
    private function assertValidRules(array $rules, array $columnLookup): void
    {
        foreach ($rules as $rule) {
            foreach ($rule->columns as $colName) {
                $column = $columnLookup[$colName] ?? null;

                if ($column === null || ! ($column->getComponent() instanceof MaskedTextCell)) {
                    continue;
                }

                if ($rule->isFuzzy()) {
                    throw new InvalidArgumentException(
                        "Fuzzy duplicate rule [{$rule->key}] cannot target MaskedTextCell column [{$column->getKey()}].",
                    );
                }

                if (! $rule->allowHashedMasked) {
                    throw new InvalidArgumentException(
                        "Exact duplicate rule [{$rule->key}] cannot target MaskedTextCell column [{$column->getKey()}] without allowHashedMasked opt-in.",
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, Column<mixed>>  $columnLookup
     */
    private function ruleTargetsMaskedColumn(DuplicateMatchRule $rule, array $columnLookup): bool
    {
        foreach ($rule->columns as $colName) {
            $column = $columnLookup[$colName] ?? null;

            if ($column !== null && $column->getComponent() instanceof MaskedTextCell) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, Column<mixed>>  $columnLookup
     */
    private function extractExactKey(
        mixed $row,
        DuplicateMatchRule $rule,
        array $columnLookup,
        bool $hashKey,
    ): ?string {
        $parts = [];
        $hasAny = false;

        foreach ($rule->columns as $colName) {
            $raw = $this->extractStringField($row, $colName, $columnLookup);
            $normalized = $raw !== null ? StringSimilarity::normalize($raw, $rule->normalizer) : '';

            if ($normalized !== '') {
                $hasAny = true;
            }

            $parts[] = $normalized;
        }

        if (! $hasAny) {
            return null;
        }

        $composite = implode("\0", $parts);

        return $hashKey ? hash('sha256', $composite) : $composite;
    }

    /**
     * @param  array<string, Column<mixed>>  $columnLookup
     */
    private function extractStringField(mixed $row, string $fieldName, array $columnLookup): ?string
    {
        $column = $columnLookup[$fieldName] ?? null;
        $raw = $column !== null
            ? $column->extractValue($row)
            : ExportValueExtractor::extract($row, $fieldName);

        return ScalarNormalizer::toNullableString($raw, allowBool: false);
    }

    private function extractRowId(mixed $row, string $rowKeyColumn): ?string
    {
        if ($row instanceof Model) {
            $key = $rowKeyColumn === $row->getKeyName()
                ? $row->getKey()
                : data_get($row, $rowKeyColumn);
        } else {
            $key = data_get($row, $rowKeyColumn);
        }

        $normalized = ScalarNormalizer::toNullableString($key, allowBool: false);

        return $normalized !== null && $normalized !== '' ? $normalized : null;
    }
}
