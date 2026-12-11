<?php

declare(strict_types=1);

namespace Tabula\Imports\Profiles;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\Enums\ImportMatchMode;
use Tabula\Exceptions\InvalidImportTransformException;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\Transforms\ImportTransformValidator;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;

/**
 * Sanitizes stored or preset import profiles against current actor permissions, active columns, companion sheets, and upsert capabilities.
 */
final class ImportProfileSanitizer
{
    public function __construct(
        private readonly ImportTransformValidator $transformValidator = new ImportTransformValidator,
    ) {}

    /**
     * Intersect a profile's columns, aliases, slots, sheets, transforms, defaults, and match mode with the current actor's ImportConfig.
     *
     * @return array{
     *     profile: ImportMappingProfileData,
     *     stripped_column_count: int,
     *     warnings: list<string>,
     * }
     */
    public function sanitize(
        ImportMappingProfileData $profile,
        ImportConfig $importConfig,
        ?ImportMappingProfileConfig $profileConfig,
        Request $request,
    ): array {
        $validColumnKeys = [];

        foreach ($importConfig->getColumns() as $column) {
            $validColumnKeys[$column->getKey()] = true;
        }

        $validSheetTargets = [];

        foreach ($importConfig->resolveChildSheets($request) as $childSheet) {
            $validSheetTargets[$childSheet->getKey()] = true;
        }

        foreach ($importConfig->getMatrixConfigs() as $matrix) {
            $validSheetTargets[$matrix->columnKey] = true;
        }

        $fillScopeKeys = array_flip(array_keys($importConfig->resolveFillScope($request)));

        $strippedColumns = [];
        $warnings = [];

        $cleanMapping = [];

        foreach ($profile->mapping as $colKey => $header) {
            if (! isset($validColumnKeys[$colKey])) {
                $strippedColumns[$colKey] = true;

                continue;
            }

            $cleanMapping[$colKey] = $header;
        }

        $cleanAliases = [];

        foreach ($profile->headerAliases as $aliasHeader => $colKey) {
            if (! isset($validColumnKeys[$colKey])) {
                $strippedColumns[$colKey] = true;

                continue;
            }

            $cleanAliases[$aliasHeader] = $colKey;
        }

        $cleanSlotMappings = [];

        foreach ($profile->slotMappings as $colKey => $slotHeaders) {
            if (! isset($validColumnKeys[$colKey])) {
                $strippedColumns[$colKey] = true;

                continue;
            }

            $cleanSlotMappings[$colKey] = $slotHeaders;
        }

        $cleanSheetMappings = [];

        foreach ($profile->sheetMappings as $sheetName => $targetKey) {
            if (! isset($validSheetTargets[$targetKey])) {
                $strippedColumns['sheet:'.$targetKey] = true;

                continue;
            }

            $cleanSheetMappings[$sheetName] = $targetKey;
        }

        $candidateTransforms = [];

        foreach ($profile->transforms as $colKey => $rules) {
            if (! isset($validColumnKeys[$colKey])) {
                $strippedColumns[$colKey] = true;

                continue;
            }

            $candidateTransforms[$colKey] = $rules;
        }

        $cleanTransforms = [];

        if ($candidateTransforms !== []) {
            $allowedTypes = $profileConfig?->getAllowedTransforms();
            $maxPerColumn = $profileConfig?->getMaxTransformsPerColumn();

            if (! $profile->isPreset() && $profileConfig !== null && ! $profileConfig->allowsCustomTransforms()) {
                $warnings[] = 'Custom column transforms are disabled for this table and were omitted.';
            } else {
                foreach ($candidateTransforms as $colKey => $rules) {
                    try {
                        $validated = $this->transformValidator->validate(
                            [$colKey => $rules],
                            array_keys($validColumnKeys),
                            $allowedTypes,
                            $maxPerColumn,
                        );

                        if (isset($validated[$colKey])) {
                            $cleanTransforms[$colKey] = $validated[$colKey];
                        }
                    } catch (InvalidImportTransformException $e) {
                        $warnings[] = $e->getMessage();
                    }
                }
            }
        }

        $cleanDefaults = [];
        $maxDefaultLen = max(1, ContainerConfig::int('tabula.imports.profiles.max_default_value_length', 255));

        foreach ($profile->columnDefaults as $colKey => $val) {
            if (! isset($validColumnKeys[$colKey])) {
                $strippedColumns[$colKey] = true;

                continue;
            }

            if (isset($fillScopeKeys[$colKey])) {
                continue;
            }

            if (! $profile->isPreset() && $profileConfig !== null && ! $profileConfig->allowsDefaultValues()) {
                continue;
            }

            if ($val !== null && (! is_scalar($val) || mb_strlen((string) $val, 'UTF-8') > $maxDefaultLen)) {
                continue;
            }

            $cleanDefaults[$colKey] = $val;
        }

        $strippedCount = count($strippedColumns);

        if ($strippedCount > 0) {
            $msg = trans('tabula::tabula.imports.profiles.stripped_columns', ['count' => $strippedCount]);

            if ($msg === 'tabula::tabula.imports.profiles.stripped_columns') {
                $msg = sprintf('%d column(s) in this profile are unavailable for your role and were omitted.', $strippedCount);
            }

            $warnings[] = $msg;
        }

        $upsertBy = $importConfig->getUpsertBy();
        $matchMode = $profile->matchMode;

        if ($upsertBy === [] && $matchMode->requiresUpsertBy()) {
            $matchMode = ImportMatchMode::InsertOnly;
            $coercedMsg = trans('tabula::tabula.imports.profiles.coerced_insert_only');

            if ($coercedMsg === 'tabula::tabula.imports.profiles.coerced_insert_only') {
                $coercedMsg = 'Match mode was reset to Insert only because this table has no upsert keys.';
            }

            $warnings[] = $coercedMsg;
        } elseif ($profileConfig !== null && ! $profileConfig->allowsMatchModeOverride() && ! $profile->isPreset()) {
            $matchMode = ImportMatchMode::defaultForUpsertBy($upsertBy);
        }

        $sanitizedProfile = new ImportMappingProfileData(
            id: $profile->id,
            tableName: $profile->tableName,
            name: $profile->name,
            description: $profile->description,
            visibility: $profile->visibility,
            isDefault: $profile->isDefault,
            headerSignature: $profile->headerSignature,
            mapping: $cleanMapping,
            headerAliases: $cleanAliases,
            slotMappings: $cleanSlotMappings,
            sheetMappings: $cleanSheetMappings,
            transforms: $cleanTransforms,
            columnDefaults: $cleanDefaults,
            matchMode: $matchMode,
            ownerId: $profile->ownerId,
            tenantScope: $profile->tenantScope,
            createdAt: $profile->createdAt,
            updatedAt: $profile->updatedAt,
        );

        return [
            'profile' => $sanitizedProfile,
            'stripped_column_count' => $strippedCount,
            'warnings' => $warnings,
        ];
    }

    /**
     * Validate request-supplied profile, transform, default, sheet-mapping, and match-mode overrides consistently across CRUD, preview, and commit.
     *
     * @param  array<mixed>|null  $transforms
     * @param  array<mixed>|null  $columnDefaults
     * @param  array<mixed>|null  $sheetMappings
     * @return array{
     *     transforms: ?array<string, list<array<string, mixed>>>,
     *     column_defaults: ?array<string, string|int|float|bool|null>,
     *     sheet_mappings: ?array<string, string>,
     *     match_mode: ?ImportMatchMode,
     * }
     */
    public function validateOverrides(
        ImportConfig $importConfig,
        Request $request,
        ?array $transforms = null,
        ?array $columnDefaults = null,
        ?array $sheetMappings = null,
        ?string $matchMode = null,
        ?ImportMappingProfileData $activeProfile = null,
        ?string $profileId = null,
    ): array {
        if (! $importConfig->hasMappingProfiles()) {
            if ($profileId !== null && $profileId !== '') {
                throw ValidationException::withMessages([
                    'profile_id' => ['Import mapping profiles are not enabled for this table.'],
                ]);
            }

            if ($transforms !== null) {
                throw ValidationException::withMessages([
                    'transforms' => ['Import mapping profiles and transforms are not enabled for this table.'],
                ]);
            }

            if ($columnDefaults !== null) {
                throw ValidationException::withMessages([
                    'column_defaults' => ['Import mapping profiles and default values are not enabled for this table.'],
                ]);
            }

            if ($sheetMappings !== null) {
                throw ValidationException::withMessages([
                    'sheet_mappings' => ['Import mapping profiles and sheet mappings are not enabled for this table.'],
                ]);
            }

            if ($matchMode !== null && $matchMode !== '') {
                throw ValidationException::withMessages([
                    'match_mode' => ['Import match mode overrides are not enabled for this table.'],
                ]);
            }

            return [
                'transforms' => null,
                'column_defaults' => null,
                'sheet_mappings' => null,
                'match_mode' => null,
            ];
        }

        $profileConfig = $importConfig->getMappingProfileConfig();
        $upsertBy = $importConfig->getUpsertBy();
        $defaultMatchMode = ImportMatchMode::defaultForUpsertBy($upsertBy);
        $validColKeys = array_map(static fn (ImportColumn $c): string => $c->getKey(), $importConfig->getColumns());
        $validKeySet = array_flip($validColKeys);
        $fillScopeKeys = array_flip(array_keys($importConfig->resolveFillScope($request)));

        $validatedTransforms = null;

        if ($transforms !== null) {
            try {
                $validatedTransforms = $this->transformValidator->validate(
                    $transforms,
                    $validColKeys,
                    $profileConfig?->getAllowedTransforms(),
                    $profileConfig?->getMaxTransformsPerColumn(),
                );
            } catch (InvalidImportTransformException $e) {
                throw ValidationException::withMessages([
                    'transforms' => [$e->getMessage()],
                ]);
            }

            if ($validatedTransforms !== []
                && $profileConfig !== null
                && ! $profileConfig->allowsCustomTransforms()
                && ! ($activeProfile !== null && $activeProfile->isPreset() && $validatedTransforms === $activeProfile->transforms)) {
                throw ValidationException::withMessages([
                    'transforms' => ['Custom column transforms are disabled on this table.'],
                ]);
            }
        }

        $validatedDefaults = null;

        if ($columnDefaults !== null) {
            $maxDefaultLen = max(1, ContainerConfig::int('tabula.imports.profiles.max_default_value_length', 255));
            $validatedDefaults = [];

            foreach ($columnDefaults as $colKey => $val) {
                $col = (string) $colKey;

                if (! isset($validKeySet[$col])) {
                    throw ValidationException::withMessages([
                        "column_defaults.{$col}" => ["Unknown import column [{$col}]."],
                    ]);
                }

                if ($val !== null && ! is_scalar($val)) {
                    throw ValidationException::withMessages([
                        "column_defaults.{$col}" => ['Default value must be scalar or null.'],
                    ]);
                }

                if ($val !== null && mb_strlen((string) $val, 'UTF-8') > $maxDefaultLen) {
                    throw ValidationException::withMessages([
                        "column_defaults.{$col}" => ["Default value cannot exceed {$maxDefaultLen} characters."],
                    ]);
                }

                if (isset($fillScopeKeys[$col])) {
                    continue;
                }

                $validatedDefaults[$col] = $val;
            }

            if ($validatedDefaults !== []
                && $profileConfig !== null
                && ! $profileConfig->allowsDefaultValues()
                && ! ($activeProfile !== null && $activeProfile->isPreset() && $validatedDefaults === $activeProfile->columnDefaults)) {
                throw ValidationException::withMessages([
                    'column_defaults' => ['Profile default values are disabled on this table.'],
                ]);
            }
        }

        $validatedSheetMappings = null;

        if ($sheetMappings !== null) {
            $validSheetTargets = [];

            foreach ($importConfig->resolveChildSheets($request) as $cs) {
                $validSheetTargets[$cs->getKey()] = true;
            }

            foreach ($importConfig->getMatrixConfigs() as $mc) {
                $validSheetTargets[$mc->columnKey] = true;
            }

            $validatedSheetMappings = [];

            foreach ($sheetMappings as $sheetName => $targetKey) {
                $sheet = trim((string) $sheetName);

                if ($sheet === '' || mb_strlen($sheet, 'UTF-8') > 128) {
                    throw ValidationException::withMessages([
                        'sheet_mappings' => ['Companion sheet names must be between 1 and 128 characters.'],
                    ]);
                }

                if ($targetKey === null || $targetKey === '') {
                    continue;
                }

                if (! is_scalar($targetKey)) {
                    throw ValidationException::withMessages([
                        'sheet_mappings' => ['Companion sheet target must be a valid string.'],
                    ]);
                }

                $target = trim((string) $targetKey);

                if ($target === '') {
                    continue;
                }

                if (mb_strlen($target, 'UTF-8') > 128 || ! isset($validSheetTargets[$target])) {
                    throw ValidationException::withMessages([
                        'sheet_mappings' => ["Unknown companion sheet target [{$target}]."],
                    ]);
                }

                $validatedSheetMappings[$sheet] = $target;
            }
        }

        $validatedMatchMode = null;

        if ($matchMode !== null && $matchMode !== '') {
            $parsedMode = ImportMatchMode::tryFrom($matchMode);

            if ($parsedMode === null) {
                throw ValidationException::withMessages([
                    'match_mode' => ['Invalid import match mode.'],
                ]);
            }

            if ($upsertBy === [] && $parsedMode->requiresUpsertBy()) {
                throw ValidationException::withMessages([
                    'match_mode' => ['The selected match mode requires upsert_by keys on this table.'],
                ]);
            }

            if ($profileConfig !== null
                && ! $profileConfig->allowsMatchModeOverride()
                && $parsedMode !== $defaultMatchMode
                && ! ($activeProfile !== null && $activeProfile->isPreset() && $parsedMode === $activeProfile->matchMode)) {
                throw ValidationException::withMessages([
                    'match_mode' => ['Match mode override is disabled on this table.'],
                ]);
            }

            $validatedMatchMode = $parsedMode;
        }

        return [
            'transforms' => $validatedTransforms,
            'column_defaults' => $validatedDefaults,
            'sheet_mappings' => $validatedSheetMappings,
            'match_mode' => $validatedMatchMode,
        ];
    }

    /**
     * Reject any non-empty raw request override parameters when the actor lacks permission to view/use import profiles.
     */
    public static function assertRequestOverridesAuthorized(Request $request): void
    {
        $input = $request->all();

        foreach (['profile_id', 'match_mode'] as $scalarKey) {
            if (! array_key_exists($scalarKey, $input)) {
                continue;
            }

            $val = $input[$scalarKey];

            if ($val !== null && (! is_string($val) || trim($val) !== '')) {
                self::denyOverride($request);
            }
        }

        foreach (['transforms', 'column_defaults', 'sheet_mappings'] as $mapKey) {
            if (! array_key_exists($mapKey, $input)) {
                continue;
            }

            if (self::isNonEmptyMapInput($input[$mapKey])) {
                self::denyOverride($request);
            }
        }
    }

    /**
     * Reject any non-empty parsed override parameters when the actor lacks permission to view/use import profiles.
     *
     * @param  array<mixed>|null  $transforms
     * @param  array<mixed>|null  $columnDefaults
     * @param  array<mixed>|null  $sheetMappings
     */
    public static function assertOverridesAuthorized(
        ?string $profileId = null,
        ?array $transforms = null,
        ?array $columnDefaults = null,
        ?array $sheetMappings = null,
        ?string $matchMode = null,
        ?Request $request = null,
    ): void {
        if (
            ($profileId !== null && trim($profileId) !== '')
            || ($matchMode !== null && trim($matchMode) !== '')
            || ($transforms !== null && $transforms !== [])
            || ($columnDefaults !== null && $columnDefaults !== [])
            || ($sheetMappings !== null && $sheetMappings !== [])
        ) {
            self::denyOverride($request);
        }
    }

    private static function isNonEmptyMapInput(mixed $val): bool
    {
        if ($val === null) {
            return false;
        }

        if (is_array($val)) {
            return $val !== [];
        }

        if (is_string($val)) {
            $trimmed = trim($val);

            if ($trimmed === '') {
                return false;
            }

            $decoded = json_decode($trimmed, true);

            return ! (json_last_error() === JSON_ERROR_NONE && ($decoded === null || $decoded === []));
        }

        return true;
    }

    private static function denyOverride(?Request $request = null): never
    {
        throw UnauthorizedMessageResolver::exception($request, 'manage import mapping profiles');
    }
}
