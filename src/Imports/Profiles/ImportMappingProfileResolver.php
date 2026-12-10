<?php

declare(strict_types=1);

namespace Tabula\Imports\Profiles;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\Events\ImportMappingProfileAutoMatched;
use Tabula\Imports\ImportConfig;
use WeakMap;

/**
 * Resolves visible presets and stored import profiles, applies authorization/tenant filtering, and drives auto-matching.
 */
final class ImportMappingProfileResolver
{
    /** @var WeakMap<Request, array<string, list<ImportMappingProfileData>>>|null */
    private static ?WeakMap $requestProfilesCache = null;

    public function __construct(
        private readonly ImportMappingProfileManager $manager = new ImportMappingProfileManager,
        private readonly ImportProfileMatcher $matcher = new ImportProfileMatcher,
        private readonly ImportProfileSanitizer $sanitizer = new ImportProfileSanitizer,
    ) {}

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$requestProfilesCache === null) {
            return;
        }

        if ($request === null) {
            self::$requestProfilesCache = null;

            return;
        }

        unset(self::$requestProfilesCache[$request]);
    }

    /**
     * List all visible profiles (code presets first, then sorted personal/team profiles) for $request.
     *
     * @return list<ImportMappingProfileData>
     */
    public function listVisible(
        AbstractTable $table,
        ImportConfig $importConfig,
        Request $request,
    ): array {
        if (! $importConfig->hasMappingProfiles()) {
            return [];
        }

        $tableName = $table->name();
        $tenantScope = $this->manager->resolveTenantScope($request);
        $driverKey = $importConfig->getMappingProfileConfig()?->getDriver() ?? 'default';

        self::$requestProfilesCache ??= new WeakMap;
        $cacheKey = spl_object_id($table)."\0{$tableName}\0{$driverKey}\0".($tenantScope ?? '');
        $bucket = self::$requestProfilesCache[$request] ?? [];

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $profiles = [];

        foreach ($importConfig->getPresetMappingProfiles() as $preset) {
            $profiles[] = $preset->toData($tableName);
        }

        $store = $this->manager->resolveForTable($importConfig);

        if ($store->isServerBacked()) {
            foreach ($store->list($request, $tableName, $tenantScope) as $stored) {
                $profiles[] = $stored;
            }
        }

        $bucket[$cacheKey] = $profiles;
        self::$requestProfilesCache[$request] = $bucket;

        return $profiles;
    }

    /**
     * Find a visible preset or stored profile for $request, or null if missing/inaccessible.
     */
    public function findVisible(
        AbstractTable $table,
        ImportConfig $importConfig,
        Request $request,
        string $profileId,
    ): ?ImportMappingProfileData {
        if ($profileId === '' || ! $importConfig->hasMappingProfiles()) {
            return null;
        }

        $tableName = $table->name();

        foreach ($importConfig->getPresetMappingProfiles() as $preset) {
            if ($preset->getId() === $profileId || $preset->getRawId() === $profileId) {
                return $preset->toData($tableName);
            }
        }

        $store = $this->manager->resolveForTable($importConfig);

        if (! $store->isServerBacked()) {
            return null;
        }

        $tenantScope = $this->manager->resolveTenantScope($request);

        return $store->find($request, $tableName, $profileId, $tenantScope);
    }

    /**
     * Find a preset or stored profile for non-HTTP automated ingestion strictly inside ($tenantScope, $tableName).
     */
    public function findSystemProfile(
        AbstractTable $table,
        ImportConfig $importConfig,
        string $profileId,
        ?string $tenantScope = null,
    ): ?ImportMappingProfileData {
        if ($profileId === '') {
            return null;
        }

        $tableName = $table->name();

        foreach ($importConfig->getPresetMappingProfiles() as $preset) {
            if ($preset->getId() === $profileId || $preset->getRawId() === $profileId) {
                return $preset->toData($tableName);
            }
        }

        $store = $this->manager->resolveForTable($importConfig);

        if (! $store->isServerBacked()) {
            return null;
        }

        return $store->findSystemById($tableName, $profileId, $tenantScope);
    }

    /**
     * Resolve and score profiles for an import preview or token re-preview request.
     *
     * @param  list<string>  $headers
     * @param  list<string>  $detectedSheetNames
     * @return array{
     *     active_profile: ?ImportMappingProfileData,
     *     active_match: ?ImportProfileMatchResult,
     *     auto_matched: bool,
     *     reason: 'explicit'|'header_fingerprint'|'default'|null,
     *     score: ?float,
     *     suggestions: list<ImportProfileMatchResult>,
     *     warnings: list<string>,
     * }
     */
    public function resolveForPreview(
        AbstractTable $table,
        ImportConfig $importConfig,
        Request $request,
        array $headers,
        array $detectedSheetNames,
        ?string $requestedProfileId = null,
        bool $hasExplicitCustomMapping = false,
    ): array {
        $profileConfig = $importConfig->getMappingProfileConfig();
        $visible = $this->listVisible($table, $importConfig, $request);

        if ($requestedProfileId !== null && $requestedProfileId !== '') {
            $explicit = $this->findVisible($table, $importConfig, $request, $requestedProfileId);

            if ($explicit === null) {
                throw ValidationException::withMessages([
                    'profile_id' => ['The selected import mapping profile could not be found or is inaccessible.'],
                ]);
            }
        }

        $ranked = $this->matcher->rankAndAutoMatch(
            profiles: $visible,
            headers: $headers,
            detectedSheetNames: $detectedSheetNames,
            importConfig: $importConfig,
            profileConfig: $profileConfig,
            request: $request,
            requestedProfileId: $requestedProfileId,
            hasExplicitCustomMapping: $hasExplicitCustomMapping,
        );

        $activeMatch = $ranked['auto_matched'];
        $reason = $ranked['auto_reason'];
        $autoMatched = $activeMatch !== null && $reason !== 'explicit' && $reason !== null;

        if ($activeMatch !== null && $autoMatched && $reason !== null) {
            ImportMappingProfileAutoMatched::dispatch(
                $table->name(),
                $activeMatch->profile->id,
                $activeMatch->score,
                $reason,
                true,
                $this->manager->resolveTenantScope($request),
                $request->user(),
            );
        }

        return [
            'active_profile' => $activeMatch?->profile,
            'active_match' => $activeMatch,
            'auto_matched' => $autoMatched,
            'reason' => $reason,
            'score' => $activeMatch?->score,
            'suggestions' => $ranked['suggestions'],
            'warnings' => $activeMatch?->warnings ?? [],
        ];
    }

    /**
     * Resolve and sanitize a profile for non-HTTP automated ingestion.
     *
     * @param  list<string>  $headers
     * @param  list<string>  $detectedSheetNames
     */
    public function resolveForIngestion(
        AbstractTable $table,
        ImportConfig $importConfig,
        Request $syntheticRequest,
        array $headers,
        array $detectedSheetNames,
        ?string $explicitProfileId = null,
        bool $autoMatch = false,
        float $minConfidence = 0.85,
        ?string $tenantScope = null,
    ): ?ImportProfileMatchResult {
        $profileConfig = $importConfig->getMappingProfileConfig();
        $tableName = $table->name();

        if ($explicitProfileId !== null && $explicitProfileId !== '') {
            $explicit = null;

            foreach ($importConfig->getPresetMappingProfiles() as $preset) {
                if ($preset->getId() === $explicitProfileId || $preset->getRawId() === $explicitProfileId) {
                    $explicit = $preset->toData($tableName);

                    break;
                }
            }

            if ($explicit === null) {
                $store = $this->manager->resolveForTable($importConfig);

                if ($store->isServerBacked()) {
                    if ($syntheticRequest->user() !== null) {
                        $explicit = $store->find($syntheticRequest, $tableName, $explicitProfileId, $tenantScope);
                    } else {
                        $candidate = $store->findSystemById($tableName, $explicitProfileId, $tenantScope);
                        $explicit = $candidate !== null && $candidate->visibility === ImportProfileVisibility::Team
                            ? $candidate
                            : null;
                    }
                }
            }

            if ($explicit === null) {
                return null;
            }

            $sanitized = $this->sanitizer->sanitize($explicit, $importConfig, $profileConfig, $syntheticRequest);

            return $this->matcher->scoreProfile(
                $sanitized['profile'],
                $headers,
                $detectedSheetNames,
                $importConfig,
                $sanitized['stripped_column_count'],
                $sanitized['warnings'],
            );
        }

        if (! $autoMatch) {
            return null;
        }

        $candidates = [];

        foreach ($importConfig->getPresetMappingProfiles() as $preset) {
            $candidates[] = $preset->toData($tableName);
        }

        $store = $this->manager->resolveForTable($importConfig);

        if ($store->isServerBacked()) {
            $storedProfiles = $syntheticRequest->user() !== null
                ? $store->list($syntheticRequest, $tableName, $tenantScope)
                : $store->listSystem($tableName, $tenantScope, teamOnly: true);

            foreach ($storedProfiles as $stored) {
                $candidates[] = $stored;
            }
        }

        if ($candidates === []) {
            return null;
        }

        $ranked = $this->matcher->rankAndAutoMatch(
            profiles: $candidates,
            headers: $headers,
            detectedSheetNames: $detectedSheetNames,
            importConfig: $importConfig,
            profileConfig: $profileConfig,
            request: $syntheticRequest,
            preferSharedVisibility: true,
        );

        $top = $ranked['suggestions'][0] ?? null;

        if ($top === null || $top->score < $minConfidence) {
            return null;
        }

        return $top;
    }
}
