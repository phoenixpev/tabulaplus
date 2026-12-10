<?php

declare(strict_types=1);

namespace Tabula\Imports\Profiles;

use Illuminate\Http\Request;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;

/**
 * Computes header fingerprint similarity, alias/slot/sheet resolutions, and top-ranked profile suggestions.
 */
final class ImportProfileMatcher
{
    public function __construct(
        private readonly ImportProfileSanitizer $sanitizer = new ImportProfileSanitizer,
    ) {}

    /**
     * Evaluate, rank, and optionally pick the best auto-matched profile for uploaded headers and workbook sheets.
     *
     * @param  list<ImportMappingProfileData>  $profiles
     * @param  list<string>  $headers
     * @param  list<string>  $detectedSheetNames
     * @return array{
     *     suggestions: list<ImportProfileMatchResult>,
     *     auto_matched: ?ImportProfileMatchResult,
     *     auto_reason: 'explicit'|'header_fingerprint'|'default'|null,
     * }
     */
    public function rankAndAutoMatch(
        array $profiles,
        array $headers,
        array $detectedSheetNames,
        ImportConfig $importConfig,
        ?ImportMappingProfileConfig $profileConfig,
        Request $request,
        ?string $requestedProfileId = null,
        bool $hasExplicitCustomMapping = false,
        bool $preferSharedVisibility = false,
    ): array {
        $suggestions = [];

        foreach ($profiles as $rawProfile) {
            $sanitized = $this->sanitizer->sanitize($rawProfile, $importConfig, $profileConfig, $request);
            $result = $this->scoreProfile(
                $sanitized['profile'],
                $headers,
                $detectedSheetNames,
                $importConfig,
                $sanitized['stripped_column_count'],
                $sanitized['warnings'],
                allowPersonalDefaultBonus: ! $preferSharedVisibility,
            );

            $suggestions[] = $result;
        }

        usort(
            $suggestions,
            static fn (ImportProfileMatchResult $a, ImportProfileMatchResult $b): int => self::compareResults($a, $b, $preferSharedVisibility),
        );

        // Handle explicit profile selection when a non-empty profile_id is requested.
        if ($requestedProfileId !== null && $requestedProfileId !== '') {
            $explicitMatch = null;

            foreach ($suggestions as $candidate) {
                if ($candidate->profile->id === $requestedProfileId
                    || ($candidate->profile->isPreset() && $candidate->profile->id === 'preset:'.$requestedProfileId)) {
                    $explicitMatch = new ImportProfileMatchResult(
                        profile: $candidate->profile,
                        score: $candidate->score,
                        reason: 'explicit',
                        matchedHeaders: $candidate->matchedHeaders,
                        missingHeaders: $candidate->missingHeaders,
                        resolvedMapping: $candidate->resolvedMapping,
                        resolvedSlotMappings: $candidate->resolvedSlotMappings,
                        resolvedSheetMappings: $candidate->resolvedSheetMappings,
                        strippedColumnCount: $candidate->strippedColumnCount,
                        warnings: $candidate->warnings,
                    );

                    break;
                }
            }

            return [
                'suggestions' => array_slice($suggestions, 0, $profileConfig?->getMaxSuggestions() ?? 5),
                'auto_matched' => $explicitMatch,
                'auto_reason' => $explicitMatch !== null ? 'explicit' : null,
            ];
        }

        $maxSuggestions = $profileConfig?->getMaxSuggestions() ?? 5;
        $positiveSuggestions = array_values(array_filter(
            $suggestions,
            static fn (ImportProfileMatchResult $r): bool => $r->score > 0.0 || $r->profile->isDefault,
        ));
        $topSuggestions = array_slice($positiveSuggestions, 0, $maxSuggestions);

        // Explicit empty string profile_id === '' or custom mapping overrides disable auto-apply.
        if ($requestedProfileId === '' || $hasExplicitCustomMapping) {
            return [
                'suggestions' => $topSuggestions,
                'auto_matched' => null,
                'auto_reason' => null,
            ];
        }

        $threshold = $profileConfig !== null
            ? $profileConfig->getAutoApplyThreshold()
            : 0.85;

        if ($threshold !== null && isset($suggestions[0]) && $suggestions[0]->score >= $threshold) {
            $winner = $suggestions[0];

            return [
                'suggestions' => $topSuggestions,
                'auto_matched' => $winner,
                'auto_reason' => 'header_fingerprint',
            ];
        }

        // Fall back to default profile when no header-fingerprint winner cleared the threshold.
        foreach ($suggestions as $candidate) {
            if ($candidate->profile->isDefault) {
                $defaultMatch = new ImportProfileMatchResult(
                    profile: $candidate->profile,
                    score: $candidate->score,
                    reason: 'default',
                    matchedHeaders: $candidate->matchedHeaders,
                    missingHeaders: $candidate->missingHeaders,
                    resolvedMapping: $candidate->resolvedMapping,
                    resolvedSlotMappings: $candidate->resolvedSlotMappings,
                    resolvedSheetMappings: $candidate->resolvedSheetMappings,
                    strippedColumnCount: $candidate->strippedColumnCount,
                    warnings: $candidate->warnings,
                );

                return [
                    'suggestions' => $topSuggestions,
                    'auto_matched' => $defaultMatch,
                    'auto_reason' => 'default',
                ];
            }
        }

        return [
            'suggestions' => $topSuggestions,
            'auto_matched' => null,
            'auto_reason' => null,
        ];
    }

    /**
     * Evaluate a single sanitized profile against uploaded headers and sheets.
     *
     * @param  list<string>  $headers
     * @param  list<string>  $detectedSheetNames
     * @param  list<string>  $warnings
     */
    public function scoreProfile(
        ImportMappingProfileData $profile,
        array $headers,
        array $detectedSheetNames,
        ImportConfig $importConfig,
        int $strippedColumnCount = 0,
        array $warnings = [],
        bool $allowPersonalDefaultBonus = true,
    ): ImportProfileMatchResult {
        $columnsByKey = [];
        $requiredKeys = [];

        foreach ($importConfig->getColumns() as $column) {
            $columnsByKey[$column->getKey()] = $column;

            if ($column->isRequired()) {
                $requiredKeys[$column->getKey()] = true;
            }
        }

        /** @var array<string, list<string>> $normToRawHeaders */
        $normToRawHeaders = [];
        /** @var array<string, string> $exactHeaders */
        $exactHeaders = [];

        foreach ($headers as $rawHeader) {
            if ($rawHeader === '') {
                continue;
            }

            $exactHeaders[$rawHeader] = $rawHeader;
            $norm = ImportMappingProfileData::normalizeHeader($rawHeader);

            if ($norm !== '') {
                $normToRawHeaders[$norm][] = $rawHeader;
            }
        }

        // Build target header candidate lists per column key from mapping + header_aliases + column aliases.
        /** @var array<string, list<string>> $colCandidates */
        $colCandidates = [];

        foreach ($profile->mapping as $colKey => $mappedHeader) {
            $colCandidates[$colKey][] = $mappedHeader;
        }

        foreach ($profile->headerAliases as $aliasHeader => $colKey) {
            $colCandidates[$colKey][] = $aliasHeader;
        }

        foreach ($colCandidates as $colKey => $existing) {
            $col = $columnsByKey[$colKey] ?? null;

            if ($col instanceof ImportColumn) {
                foreach (array_merge([$col->getKey(), $col->getLabel()], $col->getAliases()) as $colAlias) {
                    if (! in_array($colAlias, $existing, true)) {
                        $colCandidates[$colKey][] = $colAlias;
                    }
                }
            }
        }

        $resolvedMapping = [];
        $matchedHeaderSet = [];
        $missingHeaders = [];
        $matchedTargets = 0;
        $expectedTargets = 0;

        foreach ($colCandidates as $colKey => $candidateHeaders) {
            if (isset($profile->slotMappings[$colKey])) {
                // Slot column scored in slot loop below to avoid double-counting.
                continue;
            }

            $expectedTargets++;
            $foundHeader = $this->findMatchingHeader($candidateHeaders, $exactHeaders, $normToRawHeaders);

            if ($foundHeader !== null) {
                $resolvedMapping[$colKey] = $foundHeader;
                $matchedHeaderSet[$foundHeader] = true;
                $matchedTargets++;
            } elseif (isset($profile->mapping[$colKey])) {
                $missingHeaders[] = $profile->mapping[$colKey];
            } elseif (isset($candidateHeaders[0])) {
                $missingHeaders[] = $candidateHeaders[0];
            }
        }

        $resolvedSlotMappings = [];

        foreach ($profile->slotMappings as $colKey => $slotHeaders) {
            $expectedTargets++;
            $matchedSlots = [];

            foreach ($slotHeaders as $slotHeader) {
                $matched = $this->findMatchingHeader([$slotHeader], $exactHeaders, $normToRawHeaders);

                if ($matched !== null) {
                    $matchedSlots[] = $matched;
                    $matchedHeaderSet[$matched] = true;
                } else {
                    $missingHeaders[] = $slotHeader;
                }
            }

            if ($matchedSlots !== []) {
                $resolvedSlotMappings[$colKey] = $matchedSlots;
                $matchedTargets++;
            }
        }

        // Companion workbook sheets (FEAT-11).
        /** @var array<string, string> $normSheets */
        $normSheets = [];

        foreach ($detectedSheetNames as $sheetName) {
            $norm = ImportMappingProfileData::normalizeHeader($sheetName);

            if ($norm !== '') {
                $normSheets[$norm] = $sheetName;
            }
        }

        $resolvedSheetMappings = [];

        foreach ($profile->sheetMappings as $profileSheetName => $targetKey) {
            $expectedTargets++;

            if (in_array($profileSheetName, $detectedSheetNames, true)) {
                $resolvedSheetMappings[$profileSheetName] = $targetKey;
                $matchedTargets++;
            } else {
                $normTarget = ImportMappingProfileData::normalizeHeader($profileSheetName);

                if ($normTarget !== '' && isset($normSheets[$normTarget])) {
                    $resolvedSheetMappings[$normSheets[$normTarget]] = $targetKey;
                    $matchedTargets++;
                } else {
                    $missingHeaders[] = $profileSheetName;
                }
            }
        }

        $matchedHeaders = [];

        foreach ($headers as $rawHeader) {
            if (isset($matchedHeaderSet[$rawHeader])) {
                $matchedHeaders[] = $rawHeader;
            }
        }

        $unmatchedUploadedCount = count(array_filter(
            $headers,
            static fn (string $h): bool => $h !== '' && ! isset($matchedHeaderSet[$h]),
        ));

        $score = 0.0;

        if ($matchedTargets > 0 && $expectedTargets > 0) {
            $unionSize = $expectedTargets + $unmatchedUploadedCount;
            $jaccard = $matchedTargets / max(1, $unionSize);

            $matchedRequired = 0;

            foreach ($requiredKeys as $reqKey => $_) {
                if (isset($resolvedMapping[$reqKey])
                    || isset($resolvedSlotMappings[$reqKey])
                    || array_key_exists($reqKey, $profile->columnDefaults)) {
                    $matchedRequired++;
                }
            }

            $requiredRatio = $requiredKeys === []
                ? 1.0
                : $matchedRequired / max(1, count($requiredKeys));
            $applyDefaultBonus = $profile->isDefault
                && ($allowPersonalDefaultBonus || $profile->visibility !== ImportProfileVisibility::Personal);
            $isDefaultBonus = $applyDefaultBonus ? 0.10 : 0.0;

            $rawScore = ($jaccard * 0.70) + ($requiredRatio * 0.20) + $isDefaultBonus;
            $score = round(min(1.0, max(0.0, $rawScore)), 4);
        }

        return new ImportProfileMatchResult(
            profile: $profile,
            score: $score,
            reason: 'header_fingerprint',
            matchedHeaders: $matchedHeaders,
            missingHeaders: $missingHeaders,
            resolvedMapping: $resolvedMapping,
            resolvedSlotMappings: $resolvedSlotMappings,
            resolvedSheetMappings: $resolvedSheetMappings,
            strippedColumnCount: $strippedColumnCount,
            warnings: $warnings,
        );
    }

    /**
     * @param  list<string>  $candidateHeaders
     * @param  array<string, string>  $exactHeaders
     * @param  array<string, list<string>>  $normToRawHeaders
     */
    private function findMatchingHeader(array $candidateHeaders, array $exactHeaders, array $normToRawHeaders): ?string
    {
        foreach ($candidateHeaders as $candidate) {
            if ($candidate !== '' && isset($exactHeaders[$candidate])) {
                return $exactHeaders[$candidate];
            }
        }

        foreach ($candidateHeaders as $candidate) {
            $norm = ImportMappingProfileData::normalizeHeader($candidate);

            if ($norm !== '' && isset($normToRawHeaders[$norm][0])) {
                return $normToRawHeaders[$norm][0];
            }
        }

        return null;
    }

    private static function compareResults(
        ImportProfileMatchResult $a,
        ImportProfileMatchResult $b,
        bool $preferSharedVisibility = false,
    ): int {
        $scoreCmp = $b->score <=> $a->score;

        if ($scoreCmp !== 0) {
            return $scoreCmp;
        }

        if ($preferSharedVisibility) {
            $visCmp = self::visibilityRank($b->profile->visibility, true) <=> self::visibilityRank($a->profile->visibility, true);

            if ($visCmp !== 0) {
                return $visCmp;
            }
        }

        $defaultCmp = ($b->profile->isDefault ? 1 : 0) <=> ($a->profile->isDefault ? 1 : 0);

        if ($defaultCmp !== 0) {
            return $defaultCmp;
        }

        if (! $preferSharedVisibility) {
            $visCmp = self::visibilityRank($b->profile->visibility, false) <=> self::visibilityRank($a->profile->visibility, false);

            if ($visCmp !== 0) {
                return $visCmp;
            }
        }

        $aTs = $a->profile->updatedAt?->getTimestamp() ?? 0;
        $bTs = $b->profile->updatedAt?->getTimestamp() ?? 0;
        $tsCmp = $bTs <=> $aTs;

        if ($tsCmp !== 0) {
            return $tsCmp;
        }

        return strcmp($a->profile->id, $b->profile->id);
    }

    private static function visibilityRank(ImportProfileVisibility $visibility, bool $preferSharedVisibility = false): int
    {
        if ($preferSharedVisibility) {
            return match ($visibility) {
                ImportProfileVisibility::Preset => 3,
                ImportProfileVisibility::Team => 2,
                ImportProfileVisibility::Personal => 1,
            };
        }

        return match ($visibility) {
            ImportProfileVisibility::Personal => 3,
            ImportProfileVisibility::Team => 2,
            ImportProfileVisibility::Preset => 1,
        };
    }
}
