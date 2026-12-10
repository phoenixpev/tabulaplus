<?php

declare(strict_types=1);

namespace Tabula\Imports\Profiles;

use Closure;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Enums\ImportTransformType;
use Tabula\Support\ContainerConfig;

/**
 * Declarative per-table opt-in configuration for saved import mapping profiles, transforms, and dry-run previews.
 */
final class ImportMappingProfileConfig
{
    private ?string $driver = null;

    private bool $allowPersonal = true;

    private bool $allowTeamSharing = false;

    private bool $allowCustomTransforms = true;

    /** @var list<ImportTransformType>|null */
    private ?array $allowedTransforms = null;

    private bool $allowDefaultValues = true;

    private bool $allowMatchModeOverride = true;

    private bool $allowDryRunBreakdown = true;

    private ?float $autoApplyThreshold;

    private bool $explicitAutoApplyThreshold = false;

    private int $maxSuggestions = 5;

    private int $maxProfilesPerTable;

    private int $maxProfilesPerUser;

    private ?int $maxTeamProfiles;

    private int $maxTransformsPerColumn;

    private bool|Closure|null $authorizeView = null;

    private bool|Closure|null $authorizeManage = null;

    private bool|Closure $authorizeShare = false;

    private bool $explicitAuthorizeShare = false;

    private function __construct()
    {
        $rawThreshold = ContainerConfig::get('tabula.imports.profiles.auto_apply_threshold', 0.85);
        $this->autoApplyThreshold = is_numeric($rawThreshold)
            ? max(0.0, min(1.0, (float) $rawThreshold))
            : null;

        $this->allowTeamSharing = ContainerConfig::bool('tabula.imports.profiles.allow_team_sharing', false);
        $this->maxProfilesPerTable = max(1, ContainerConfig::int('tabula.imports.profiles.max_profiles_per_table', 50));
        $this->maxProfilesPerUser = max(1, ContainerConfig::int('tabula.imports.profiles.max_per_user_per_table', 25));
        $rawTeamMax = ContainerConfig::get('tabula.imports.profiles.max_team_per_table', 50);
        $this->maxTeamProfiles = is_numeric($rawTeamMax) ? max(1, (int) $rawTeamMax) : null;
        $this->maxTransformsPerColumn = max(1, min(16, ContainerConfig::int('tabula.imports.transforms.max_transforms_per_column', 5)));
    }

    public static function make(): self
    {
        return new self;
    }

    public function driver(?string $driver): self
    {
        $trimmed = $driver !== null ? strtolower(trim($driver)) : null;
        $this->driver = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function allowPersonal(bool $enabled = true): self
    {
        $this->allowPersonal = $enabled;

        return $this;
    }

    public function allowTeamSharing(bool $enabled = true): self
    {
        $this->allowTeamSharing = $enabled;

        return $this;
    }

    public function allowCustomTransforms(bool $enabled = true): self
    {
        $this->allowCustomTransforms = $enabled;

        return $this;
    }

    public function allowTransforms(bool $enabled = true): self
    {
        return $this->allowCustomTransforms($enabled);
    }

    /**
     * @param  list<ImportTransformType|string>  $types
     */
    public function allowedTransforms(array $types): self
    {
        $resolved = [];

        foreach ($types as $type) {
            $enum = $type instanceof ImportTransformType
                ? $type
                : ImportTransformType::tryFrom(strtolower(trim((string) $type)));

            if ($enum !== null && ! in_array($enum, $resolved, true)) {
                $resolved[] = $enum;
            }
        }

        $this->allowedTransforms = $resolved;

        return $this;
    }

    public function allowDefaultValues(bool $enabled = true): self
    {
        $this->allowDefaultValues = $enabled;

        return $this;
    }

    public function allowDefaults(bool $enabled = true): self
    {
        return $this->allowDefaultValues($enabled);
    }

    public function allowMatchModeOverride(bool $enabled = true): self
    {
        $this->allowMatchModeOverride = $enabled;

        return $this;
    }

    public function allowDryRunBreakdown(bool $enabled = true): self
    {
        $this->allowDryRunBreakdown = $enabled;

        return $this;
    }

    public function autoApplyThreshold(?float $threshold = 0.85): self
    {
        $this->autoApplyThreshold = $threshold === null
            ? null
            : max(0.0, min(1.0, $threshold));
        $this->explicitAutoApplyThreshold = true;

        return $this;
    }

    public function maxSuggestions(int $limit = 5): self
    {
        $this->maxSuggestions = max(1, min(10, $limit));

        return $this;
    }

    public function maxProfilesPerTable(int $limit = 50): self
    {
        $this->maxProfilesPerTable = max(1, $limit);

        return $this;
    }

    public function maxProfilesPerUser(int $limit = 25): self
    {
        $this->maxProfilesPerUser = max(1, $limit);

        return $this;
    }

    public function maxTeamProfiles(?int $limit = 50): self
    {
        $this->maxTeamProfiles = $limit === null ? null : max(1, $limit);

        return $this;
    }

    public function maxTransformsPerColumn(int $limit = 5): self
    {
        $this->maxTransformsPerColumn = max(1, min(16, $limit));

        return $this;
    }

    public function authorizeView(bool|Closure $callback): self
    {
        $this->authorizeView = $callback;

        return $this;
    }

    public function authorizeManage(bool|Closure $callback): self
    {
        $this->authorizeManage = $callback;

        return $this;
    }

    public function authorizeShare(bool|Closure $callback): self
    {
        $this->authorizeShare = $callback;
        $this->explicitAuthorizeShare = true;

        return $this;
    }

    public function getDriver(): ?string
    {
        return $this->driver;
    }

    public function allowsPersonal(): bool
    {
        return $this->allowPersonal;
    }

    public function allowsTeamSharing(): bool
    {
        return $this->allowTeamSharing;
    }

    public function allowsCustomTransforms(): bool
    {
        return $this->allowCustomTransforms;
    }

    /**
     * @return list<ImportTransformType>
     */
    public function getAllowedTransforms(): array
    {
        return $this->allowedTransforms ?? ImportTransformType::cases();
    }

    public function allowsDefaultValues(): bool
    {
        return $this->allowDefaultValues;
    }

    public function allowsMatchModeOverride(): bool
    {
        return $this->allowMatchModeOverride;
    }

    public function allowsDryRunBreakdown(): bool
    {
        return $this->allowDryRunBreakdown;
    }

    public function getAutoApplyThreshold(): ?float
    {
        return $this->autoApplyThreshold;
    }

    public function hasExplicitAutoApplyThreshold(): bool
    {
        return $this->explicitAutoApplyThreshold;
    }

    public function getMaxSuggestions(): int
    {
        return $this->maxSuggestions;
    }

    public function getMaxProfilesPerTable(): int
    {
        return $this->maxProfilesPerTable;
    }

    public function getMaxProfilesPerUser(): int
    {
        return $this->maxProfilesPerUser;
    }

    public function getMaxTeamProfiles(): ?int
    {
        return $this->maxTeamProfiles;
    }

    public function getMaxTransformsPerColumn(): int
    {
        return $this->maxTransformsPerColumn;
    }

    public function hasExplicitViewAuthorize(): bool
    {
        return $this->authorizeView !== null;
    }

    public function isViewAuthorized(Request $request): bool
    {
        return $this->evaluateCallback($this->authorizeView ?? true, $request);
    }

    public function hasExplicitManageAuthorize(): bool
    {
        return $this->authorizeManage !== null;
    }

    public function isManageAuthorized(Request $request): bool
    {
        return $this->evaluateCallback($this->authorizeManage ?? true, $request);
    }

    public function hasExplicitShareAuthorize(): bool
    {
        return $this->explicitAuthorizeShare;
    }

    public function isShareAuthorized(Request $request): bool
    {
        if (! $this->allowTeamSharing) {
            return false;
        }

        return $this->evaluateCallback($this->authorizeShare, $request);
    }

    private function evaluateCallback(bool|Closure $callback, Request $request): bool
    {
        if (is_bool($callback)) {
            return $callback;
        }

        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) $callback();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) $callback($request->user(), $request);
        }

        return (bool) $callback($request);
    }
}
