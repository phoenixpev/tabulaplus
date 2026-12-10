<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tabula\Imports\Profiles\ImportMappingProfileData;

/**
 * Pluggable persistence contract for tenant- and actor-scoped import mapping profiles.
 */
interface ImportMappingProfileStore
{
    public function isServerBacked(): bool;

    /**
     * List all profiles visible to the current request actor within ($tenantScope, $tableName).
     *
     * @return list<ImportMappingProfileData>
     */
    public function list(Request $request, string $tableName, ?string $tenantScope = null): array;

    /**
     * Find a single profile visible to the current request actor within ($tenantScope, $tableName).
     */
    public function find(Request $request, string $tableName, string $profileId, ?string $tenantScope = null): ?ImportMappingProfileData;

    /**
     * Find a stored profile by ID for non-HTTP automated ingestion strictly within ($tenantScope, $tableName).
     */
    public function findSystemById(string $tableName, string $profileId, ?string $tenantScope = null): ?ImportMappingProfileData;

    /**
     * List stored profiles eligible for automated ingestion strictly within ($tenantScope, $tableName).
     *
     * @return list<ImportMappingProfileData>
     */
    public function listSystem(string $tableName, ?string $tenantScope = null, bool $teamOnly = true): array;

    /**
     * Create or update a profile. Assigns an identifier when $profile->id is empty.
     */
    public function save(Request $request, string $tableName, ImportMappingProfileData $profile, ?string $tenantScope = null): ImportMappingProfileData;

    /**
     * Delete a profile by ID within ($tenantScope, $tableName) if owned/permitted for $request.
     */
    public function delete(Request $request, string $tableName, string $profileId, ?string $tenantScope = null): bool;

    /**
     * Count profiles owned by the current actor within ($tenantScope, $tableName).
     */
    public function countOwned(Request $request, string $tableName, ?string $tenantScope = null): int;

    /**
     * Count team-shared profiles within ($tenantScope, $tableName).
     */
    public function countTeam(string $tableName, ?string $tenantScope = null): int;

    /**
     * Best-effort usage telemetry update (use_count++, last_used_at).
     */
    public function recordUsage(string $profileId, CarbonImmutable $usedAt): void;
}
