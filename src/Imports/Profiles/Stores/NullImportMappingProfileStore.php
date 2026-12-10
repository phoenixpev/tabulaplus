<?php

declare(strict_types=1);

namespace Tabula\Imports\Profiles\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use RuntimeException;
use Tabula\Contracts\ImportMappingProfileStore;
use Tabula\Imports\Profiles\ImportMappingProfileData;

/**
 * Zero-overhead default no-op store used when import mapping profile persistence is disabled.
 */
final class NullImportMappingProfileStore implements ImportMappingProfileStore
{
    public function isServerBacked(): bool
    {
        return false;
    }

    public function list(Request $request, string $tableName, ?string $tenantScope = null): array
    {
        return [];
    }

    public function find(Request $request, string $tableName, string $profileId, ?string $tenantScope = null): ?ImportMappingProfileData
    {
        return null;
    }

    public function findSystemById(string $tableName, string $profileId, ?string $tenantScope = null): ?ImportMappingProfileData
    {
        return null;
    }

    public function listSystem(string $tableName, ?string $tenantScope = null, bool $teamOnly = true): array
    {
        return [];
    }

    public function save(Request $request, string $tableName, ImportMappingProfileData $profile, ?string $tenantScope = null): ImportMappingProfileData
    {
        throw new RuntimeException('Import mapping profile store is not server-backed.');
    }

    public function delete(Request $request, string $tableName, string $profileId, ?string $tenantScope = null): bool
    {
        return false;
    }

    public function countOwned(Request $request, string $tableName, ?string $tenantScope = null): int
    {
        return 0;
    }

    public function countTeam(string $tableName, ?string $tenantScope = null): int
    {
        return 0;
    }

    public function recordUsage(string $profileId, CarbonImmutable $usedAt): void {}
}
