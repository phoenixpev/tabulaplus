<?php

declare(strict_types=1);

namespace Tabula\Imports\Profiles\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tabula\Contracts\ImportMappingProfileStore;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Security\ActorResolver;

/**
 * In-memory import mapping profile store with strict tenant/actor isolation and PHPUnit test assertions.
 */
final class ArrayImportMappingProfileStore implements ImportMappingProfileStore
{
    /** @var array<string, ImportMappingProfileData> */
    private array $profiles = [];

    /** @var list<string> */
    private array $savedIds = [];

    /** @var list<string> */
    private array $deletedIds = [];

    /** @var array<string, int> */
    private array $usageCounts = [];

    /**
     * @param  list<ImportMappingProfileData>  $seedProfiles
     * @param  (callable(Request): ?string)|null  $scopeResolver
     */
    public function __construct(
        array $seedProfiles = [],
        private readonly mixed $scopeResolver = null,
        private readonly ActorResolver $actorResolver = new ActorResolver,
    ) {
        foreach ($seedProfiles as $profile) {
            if ($profile instanceof ImportMappingProfileData) {
                $id = $profile->id !== '' ? $profile->id : (string) Str::ulid();
                $this->profiles[$id] = $profile->withSignature(id: $id);
            }
        }
    }

    public function isServerBacked(): bool
    {
        return true;
    }

    public function list(Request $request, string $tableName, ?string $tenantScope = null): array
    {
        $actorId = $this->actorResolver->resolve($request);
        $scope = $this->resolveTenant($request, $tenantScope);
        $visible = [];

        foreach ($this->profiles as $profile) {
            if ($this->isVisibleToActor($profile, $tableName, $scope, $actorId)) {
                $visible[] = $profile;
            }
        }

        return $this->sortProfiles($visible);
    }

    public function find(Request $request, string $tableName, string $profileId, ?string $tenantScope = null): ?ImportMappingProfileData
    {
        $actorId = $this->actorResolver->resolve($request);
        $scope = $this->resolveTenant($request, $tenantScope);
        $profile = $this->profiles[$profileId] ?? null;

        if ($profile === null || ! $this->isVisibleToActor($profile, $tableName, $scope, $actorId)) {
            return null;
        }

        return $profile;
    }

    public function findSystemById(string $tableName, string $profileId, ?string $tenantScope = null): ?ImportMappingProfileData
    {
        $profile = $this->profiles[$profileId] ?? null;

        if ($profile === null || $profile->tableName !== $tableName || $profile->tenantScope !== $tenantScope) {
            return null;
        }

        return $profile;
    }

    public function listSystem(string $tableName, ?string $tenantScope = null, bool $teamOnly = true): array
    {
        $matching = [];

        foreach ($this->profiles as $profile) {
            if ($profile->tableName !== $tableName || $profile->tenantScope !== $tenantScope) {
                continue;
            }

            if ($teamOnly && $profile->visibility !== ImportProfileVisibility::Team) {
                continue;
            }

            $matching[] = $profile;
        }

        return $this->sortProfiles($matching);
    }

    public function save(Request $request, string $tableName, ImportMappingProfileData $profile, ?string $tenantScope = null): ImportMappingProfileData
    {
        $actorId = $this->actorResolver->resolve($request);
        $scope = $this->resolveTenant($request, $tenantScope);
        $now = CarbonImmutable::now('UTC');
        $isUpdate = $profile->id !== '' && isset($this->profiles[$profile->id]);
        $existing = $isUpdate ? ($this->profiles[$profile->id] ?? null) : null;
        $id = $isUpdate ? $profile->id : (string) Str::ulid();
        $ownerId = $existing !== null && $existing->ownerId !== null ? $existing->ownerId : ($profile->ownerId ?? $actorId);

        if ($profile->isDefault) {
            foreach ($this->profiles as $pid => $other) {
                if ($pid !== $id
                    && $other->tableName === $tableName
                    && $other->tenantScope === $scope
                    && $other->visibility === $profile->visibility
                    && $other->ownerId === $ownerId
                    && $other->isDefault) {
                    $this->profiles[$pid] = $other->withSignature(isDefault: false);
                }
            }
        }

        $stored = new ImportMappingProfileData(
            id: $id,
            tableName: $tableName,
            name: $profile->name,
            description: $profile->description,
            visibility: $profile->visibility,
            isDefault: $profile->isDefault,
            headerSignature: $profile->headerSignature ?? ImportMappingProfileData::computeHeaderSignature(
                $profile->mapping,
                $profile->headerAliases,
                $profile->slotMappings,
            ),
            mapping: $profile->mapping,
            headerAliases: $profile->headerAliases,
            slotMappings: $profile->slotMappings,
            sheetMappings: $profile->sheetMappings,
            transforms: $profile->transforms,
            columnDefaults: $profile->columnDefaults,
            matchMode: $profile->matchMode,
            ownerId: $ownerId,
            tenantScope: $scope,
            createdAt: $existing?->createdAt ?? $now,
            updatedAt: $now,
        );

        $this->profiles[$id] = $stored;
        $this->savedIds[] = $id;

        return $stored;
    }

    public function delete(Request $request, string $tableName, string $profileId, ?string $tenantScope = null): bool
    {
        $profile = $this->find($request, $tableName, $profileId, $tenantScope);

        if ($profile === null) {
            return false;
        }

        unset($this->profiles[$profileId]);
        $this->deletedIds[] = $profileId;

        return true;
    }

    public function countOwned(Request $request, string $tableName, ?string $tenantScope = null): int
    {
        $actorId = $this->actorResolver->resolve($request);
        $scope = $this->resolveTenant($request, $tenantScope);
        $count = 0;

        foreach ($this->profiles as $profile) {
            if ($profile->tableName === $tableName
                && $profile->tenantScope === $scope
                && $profile->ownerId === $actorId) {
                $count++;
            }
        }

        return $count;
    }

    public function countTeam(string $tableName, ?string $tenantScope = null): int
    {
        $count = 0;

        foreach ($this->profiles as $profile) {
            if ($profile->tableName === $tableName
                && $profile->tenantScope === $tenantScope
                && $profile->visibility === ImportProfileVisibility::Team) {
                $count++;
            }
        }

        return $count;
    }

    public function recordUsage(string $profileId, CarbonImmutable $usedAt): void
    {
        $this->usageCounts[$profileId] = ($this->usageCounts[$profileId] ?? 0) + 1;
    }

    public function assertProfileSaved(?string $nameOrId = null): self
    {
        Assert::assertNotEmpty($this->savedIds, 'Expected at least one import mapping profile to be saved.');

        if ($nameOrId !== null) {
            $matched = false;

            foreach ($this->savedIds as $id) {
                $profile = $this->profiles[$id] ?? null;

                if ($id === $nameOrId || ($profile !== null && $profile->name === $nameOrId)) {
                    $matched = true;

                    break;
                }
            }

            Assert::assertTrue($matched, sprintf('Failed asserting that profile [%s] was saved.', $nameOrId));
        }

        return $this;
    }

    public function assertProfileDeleted(string $profileId): self
    {
        Assert::assertContains($profileId, $this->deletedIds, sprintf('Failed asserting that profile [%s] was deleted.', $profileId));

        return $this;
    }

    public function assertProfileUsed(string $profileId, ?int $minTimes = 1): self
    {
        $count = $this->usageCounts[$profileId] ?? 0;
        Assert::assertGreaterThanOrEqual($minTimes ?? 1, $count, sprintf('Failed asserting that profile [%s] was used.', $profileId));

        return $this;
    }

    private function resolveTenant(Request $request, ?string $tenantScope): ?string
    {
        if ($tenantScope !== null) {
            return $tenantScope;
        }

        if ($this->scopeResolver !== null) {
            $resolved = ($this->scopeResolver)($request);

            return is_string($resolved) && $resolved !== '' ? $resolved : null;
        }

        return null;
    }

    private function isVisibleToActor(
        ImportMappingProfileData $profile,
        string $tableName,
        ?string $tenantScope,
        string $actorId,
    ): bool {
        return $profile->isVisibleTo($tableName, $tenantScope, $actorId);
    }

    /**
     * @param  list<ImportMappingProfileData>  $profiles
     * @return list<ImportMappingProfileData>
     */
    private function sortProfiles(array $profiles): array
    {
        usort($profiles, ImportMappingProfileData::compareStored(...));

        return $profiles;
    }
}
