<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\Events\ImportMappingProfileDeleted;
use Tabula\Events\ImportMappingProfileSaved;
use Tabula\Exceptions\ImportMappingProfileQuotaException;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Imports\Profiles\ImportMappingProfileManager;
use Tabula\Imports\Profiles\ImportMappingProfileResolver;
use Tabula\Imports\Profiles\ImportProfileSanitizer;
use Tabula\Imports\Transforms\ImportTransformValidator;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * REST CRUD controller for tenant- and actor-scoped import mapping profiles.
 */
final class TableImportProfileController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly IdempotencyStore $idempotency,
        private readonly ActorResolver $actorResolver = new ActorResolver,
        private readonly ImportTransformValidator $transformValidator = new ImportTransformValidator,
        private readonly ImportProfileSanitizer $sanitizer = new ImportProfileSanitizer,
        private readonly ?ImportMappingProfileManager $profileManager = null,
        private readonly ?ImportMappingProfileResolver $profileResolver = null,
    ) {}

    public function index(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleIndexForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleIndexForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $importConfig = TableBuilder::resolve($table, $config, $request)->resolveImportConfig();

        if (! $importConfig instanceof ImportConfig || ! $importConfig->hasMappingProfiles()) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeViewImportProfiles($importConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'view import mapping profiles');
        }

        $canManage = PolicyResolver::authorizeManageImportProfiles($importConfig, $table, $config, $request);
        $canShare = PolicyResolver::authorizeShareImportProfiles($importConfig, $table, $config, $request);
        $actorId = $this->actorResolver->resolve($request);
        $profileConfig = $importConfig->getMappingProfileConfig();
        $resolver = $this->resolveResolver();

        $serialized = [];

        foreach ($resolver->listVisible($table, $importConfig, $request) as $rawProfile) {
            $sanitized = $this->sanitizer->sanitize($rawProfile, $importConfig, $profileConfig, $request);
            $profile = $sanitized['profile'];

            [$canEdit, $canDelete] = $this->resolveProfileMutationPermissions($profile, $actorId, $canManage, $canShare);
            $serialized[] = $profile->toWireArray($canEdit, $canDelete, asJsonObjects: true);
        }

        return response()->json([
            'profiles' => $serialized,
            'can_manage' => $canManage,
            'can_share' => $canShare,
        ]);
    }

    public function store(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleStoreForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStoreForTable(AbstractTable $table, Request $request): Response
    {
        $config = $table->resolveConfig();
        $importConfig = TableBuilder::resolve($table, $config, $request)->resolveImportConfig();

        if (! $importConfig instanceof ImportConfig || ! $importConfig->hasMappingProfiles()) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeManageImportProfiles($importConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'manage import mapping profiles');
        }

        $execute = function () use ($table, $config, $importConfig, $request): Response {
            $validated = $this->validateProfileInput($request, $importConfig, $table, $config, isCreate: true);

            if ($this->isPrecognition($request)) {
                return $this->precognitionSuccessResponse();
            }

            $manager = $this->resolveManager();
            $store = $manager->resolveForTable($importConfig);
            $profileConfig = $importConfig->getMappingProfileConfig();
            $visibility = $validated['visibility'];

            try {
                $manager->enforceQuota(
                    store: $store,
                    config: $profileConfig,
                    request: $request,
                    tableName: $table->name(),
                    targetVisibility: $visibility,
                    isNew: true,
                );
            } catch (ImportMappingProfileQuotaException $e) {
                return $e->render($request);
            }

            $tenantScope = $manager->resolveTenantScope($request);
            $profile = new ImportMappingProfileData(
                id: '',
                tableName: $table->name(),
                name: $validated['name'],
                description: $validated['description'],
                visibility: $visibility,
                isDefault: $validated['is_default'],
                headerSignature: ImportMappingProfileData::computeHeaderSignature(
                    $validated['mapping'],
                    $validated['header_aliases'],
                    $validated['slot_mappings'],
                ),
                mapping: $validated['mapping'],
                headerAliases: $validated['header_aliases'],
                slotMappings: $validated['slot_mappings'],
                sheetMappings: $validated['sheet_mappings'],
                transforms: $validated['transforms'],
                columnDefaults: $validated['column_defaults'],
                matchMode: $validated['match_mode'],
                ownerId: $this->actorResolver->resolve($request),
                tenantScope: $tenantScope,
            );

            $saved = $store->save($request, $table->name(), $profile, $tenantScope);
            ImportMappingProfileResolver::flushRequestCache($request);

            ImportMappingProfileSaved::dispatch(
                $table->name(),
                $saved->id,
                'created',
                $saved->visibility->value,
                $saved->tenantScope,
                $request->user(),
            );

            $canShare = PolicyResolver::authorizeShareImportProfiles($importConfig, $table, $config, $request);
            [$canEdit, $canDelete] = $this->resolveProfileMutationPermissions(
                $saved,
                $this->actorResolver->resolve($request),
                canManage: true,
                canShare: $canShare,
            );

            return response()->json([
                'profile' => $saved->toWireArray($canEdit, $canDelete, asJsonObjects: true),
                'stripped_column_count' => 0,
            ], 201);
        };

        if ($this->isPrecognition($request)) {
            return $execute();
        }

        return $this->idempotency->execute($request, $table->name(), 'import_profile_create', $execute);
    }

    public function update(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleUpdateForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleUpdateForTable(AbstractTable $table, Request $request): Response
    {
        $config = $table->resolveConfig();
        $importConfig = TableBuilder::resolve($table, $config, $request)->resolveImportConfig();

        if (! $importConfig instanceof ImportConfig || ! $importConfig->hasMappingProfiles()) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeViewImportProfiles($importConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'view import mapping profiles');
        }

        $profileId = (string) $request->route('profileId', '');
        $existing = $this->resolveResolver()->findVisible($table, $importConfig, $request, $profileId);

        if ($existing === null || $existing->isPreset()) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeManageImportProfiles($importConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'manage import mapping profiles');
        }

        $canShare = PolicyResolver::authorizeShareImportProfiles($importConfig, $table, $config, $request);

        if ($existing->visibility === ImportProfileVisibility::Team && ! $canShare) {
            return $this->unauthorizedResponse($request, 'manage import mapping profiles');
        }

        $validated = $this->validateProfileInput($request, $importConfig, $table, $config, isCreate: false, existing: $existing);

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        $manager = $this->resolveManager();
        $store = $manager->resolveForTable($importConfig);
        $profileConfig = $importConfig->getMappingProfileConfig();

        try {
            $manager->enforceQuota(
                store: $store,
                config: $profileConfig,
                request: $request,
                tableName: $table->name(),
                targetVisibility: $validated['visibility'],
                isNew: false,
                previousVisibility: $existing->visibility,
            );
        } catch (ImportMappingProfileQuotaException $e) {
            return $e->render($request);
        }

        $tenantScope = $manager->resolveTenantScope($request);
        $updated = new ImportMappingProfileData(
            id: $existing->id,
            tableName: $table->name(),
            name: $validated['name'],
            description: $validated['description'],
            visibility: $validated['visibility'],
            isDefault: $validated['is_default'],
            headerSignature: ImportMappingProfileData::computeHeaderSignature(
                $validated['mapping'],
                $validated['header_aliases'],
                $validated['slot_mappings'],
            ),
            mapping: $validated['mapping'],
            headerAliases: $validated['header_aliases'],
            slotMappings: $validated['slot_mappings'],
            sheetMappings: $validated['sheet_mappings'],
            transforms: $validated['transforms'],
            columnDefaults: $validated['column_defaults'],
            matchMode: $validated['match_mode'],
            ownerId: $existing->ownerId,
            tenantScope: $existing->tenantScope ?? $tenantScope,
            createdAt: $existing->createdAt,
        );

        $saved = $store->save($request, $table->name(), $updated, $tenantScope);
        ImportMappingProfileResolver::flushRequestCache($request);

        ImportMappingProfileSaved::dispatch(
            $table->name(),
            $saved->id,
            'updated',
            $saved->visibility->value,
            $saved->tenantScope,
            $request->user(),
        );

        [$canEdit, $canDelete] = $this->resolveProfileMutationPermissions(
            $saved,
            $this->actorResolver->resolve($request),
            canManage: true,
            canShare: $canShare,
        );

        return response()->json([
            'profile' => $saved->toWireArray($canEdit, $canDelete, asJsonObjects: true),
            'stripped_column_count' => 0,
        ]);
    }

    public function destroy(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleDestroyForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDestroyForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $importConfig = TableBuilder::resolve($table, $config, $request)->resolveImportConfig();

        if (! $importConfig instanceof ImportConfig || ! $importConfig->hasMappingProfiles()) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeViewImportProfiles($importConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'view import mapping profiles');
        }

        $profileId = (string) $request->route('profileId', '');
        $existing = $this->resolveResolver()->findVisible($table, $importConfig, $request, $profileId);

        if ($existing === null || $existing->isPreset()) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeManageImportProfiles($importConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'manage import mapping profiles');
        }

        if ($existing->visibility === ImportProfileVisibility::Team
            && ! PolicyResolver::authorizeShareImportProfiles($importConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'manage import mapping profiles');
        }

        $manager = $this->resolveManager();
        $store = $manager->resolveForTable($importConfig);
        $tenantScope = $manager->resolveTenantScope($request);

        if (! $store->delete($request, $table->name(), $profileId, $tenantScope)) {
            return $this->notFoundResponse();
        }

        ImportMappingProfileResolver::flushRequestCache($request);

        ImportMappingProfileDeleted::dispatch(
            $table->name(),
            $profileId,
            $tenantScope,
            $request->user(),
        );

        return response()->json([
            'deleted' => true,
            'id' => $profileId,
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     name: string,
     *     description: ?string,
     *     visibility: ImportProfileVisibility,
     *     is_default: bool,
     *     mapping: array<string, string>,
     *     header_aliases: array<string, string>,
     *     slot_mappings: array<string, list<string>>,
     *     sheet_mappings: array<string, string>,
     *     transforms: array<string, list<array<string, mixed>>>,
     *     column_defaults: array<string, string|int|float|bool|null>,
     *     match_mode: ImportMatchMode,
     * }
     */
    private function validateProfileInput(
        Request $request,
        ImportConfig $importConfig,
        AbstractTable $table,
        TableConfig $config,
        bool $isCreate,
        ?ImportMappingProfileData $existing = null,
    ): array {
        $rules = [
            'name' => $isCreate ? ['required', 'string', 'min:1', 'max:100'] : ['sometimes', 'required', 'string', 'min:1', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'visibility' => [$isCreate ? 'nullable' : 'sometimes', 'string', 'in:personal,team'],
            'is_default' => ['sometimes', 'boolean'],
            'mapping' => [$isCreate ? 'present' : 'sometimes', 'array'],
            'mapping.*' => ['nullable', 'string', 'max:128'],
            'header_aliases' => ['nullable', 'array'],
            'header_aliases.*' => ['nullable', 'string', 'max:128'],
            'slot_mappings' => ['nullable', 'array'],
            'slot_mappings.*' => ['nullable', 'array'],
            'slot_mappings.*.*' => ['nullable', 'string', 'max:128'],
            'sheet_mappings' => ['nullable', 'array'],
            'sheet_mappings.*' => ['nullable', 'string', 'max:128'],
            'transforms' => ['nullable', 'array'],
            'column_defaults' => ['nullable', 'array'],
            'match_mode' => ['nullable', 'string', 'in:insert_only,upsert,update_only,skip_duplicates'],
        ];

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        /** @var array<string, mixed> $validated */
        $validated = $validator->validated();

        $name = array_key_exists('name', $validated)
            ? trim((string) $validated['name'])
            : ($existing?->name ?? '');

        if ($name === '') {
            throw ValidationException::withMessages([
                'name' => ['The profile name field is required.'],
            ]);
        }

        $description = array_key_exists('description', $validated)
            ? (is_string($validated['description']) && trim($validated['description']) !== '' ? trim($validated['description']) : null)
            : $existing?->description;

        $visibilityStr = array_key_exists('visibility', $validated)
            ? (string) $validated['visibility']
            : ($existing?->visibility->value ?? ImportProfileVisibility::Personal->value);
        $visibility = ImportProfileVisibility::tryFrom($visibilityStr) ?? ImportProfileVisibility::Personal;

        if ($visibility === ImportProfileVisibility::Team
            && ! PolicyResolver::authorizeShareImportProfiles($importConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'manage import mapping profiles');
        }

        $isDefault = array_key_exists('is_default', $validated)
            ? (bool) $validated['is_default']
            : ($existing?->isDefault ?? false);

        $validColKeys = array_map(static fn (ImportColumn $c): string => $c->getKey(), $importConfig->getColumns());
        $validKeySet = array_flip($validColKeys);

        $mapping = $existing?->mapping ?? [];

        if (array_key_exists('mapping', $validated)) {
            $mapping = [];

            foreach ((array) $validated['mapping'] as $colKey => $header) {
                $col = (string) $colKey;

                if (! isset($validKeySet[$col])) {
                    throw ValidationException::withMessages([
                        "mapping.{$col}" => ["Unknown import column [{$col}]."],
                    ]);
                }

                $hdr = is_string($header) ? trim($header) : '';

                if ($hdr !== '') {
                    $mapping[$col] = $hdr;
                }
            }
        }

        $headerAliases = $existing?->headerAliases ?? [];

        if (array_key_exists('header_aliases', $validated)) {
            $headerAliases = [];

            foreach ((array) ($validated['header_aliases'] ?? []) as $aliasHeader => $colKey) {
                $alias = trim((string) $aliasHeader);
                $targetCol = is_string($colKey) ? trim($colKey) : '';

                if ($alias === '' || mb_strlen($alias, 'UTF-8') > 128) {
                    throw ValidationException::withMessages([
                        'header_aliases' => ['Header alias keys must be between 1 and 128 characters.'],
                    ]);
                }

                if ($targetCol === '') {
                    continue;
                }

                if (! isset($validKeySet[$targetCol])) {
                    throw ValidationException::withMessages([
                        'header_aliases' => ["Header alias target [{$targetCol}] is not an active import column."],
                    ]);
                }

                $headerAliases[$alias] = $targetCol;
            }
        }

        $slotMappings = $existing?->slotMappings ?? [];

        if (array_key_exists('slot_mappings', $validated)) {
            $slotMappings = [];

            foreach ((array) ($validated['slot_mappings'] ?? []) as $colKey => $headers) {
                $col = (string) $colKey;

                if (! isset($validKeySet[$col])) {
                    throw ValidationException::withMessages([
                        "slot_mappings.{$col}" => ["Unknown slot column [{$col}]."],
                    ]);
                }

                $cleanedHeaders = [];

                foreach ((array) ($headers ?? []) as $headerItem) {
                    $trimmedHeader = is_string($headerItem) ? trim($headerItem) : '';

                    if ($trimmedHeader !== '') {
                        $cleanedHeaders[] = $trimmedHeader;
                    }
                }

                if ($cleanedHeaders !== []) {
                    $slotMappings[$col] = $cleanedHeaders;
                }
            }
        }

        $hasSheetMappings = array_key_exists('sheet_mappings', $validated);
        $hasTransforms = array_key_exists('transforms', $validated);
        $hasColumnDefaults = array_key_exists('column_defaults', $validated);
        $hasMatchMode = array_key_exists('match_mode', $validated) && is_string($validated['match_mode']) && $validated['match_mode'] !== '';

        $rawOverrides = $this->sanitizer->validateOverrides(
            importConfig: $importConfig,
            request: $request,
            transforms: $hasTransforms ? (is_array($validated['transforms']) ? $validated['transforms'] : []) : null,
            columnDefaults: $hasColumnDefaults ? (is_array($validated['column_defaults']) ? $validated['column_defaults'] : []) : null,
            sheetMappings: $hasSheetMappings ? (is_array($validated['sheet_mappings']) ? $validated['sheet_mappings'] : []) : null,
            matchMode: $hasMatchMode ? (string) $validated['match_mode'] : null,
            activeProfile: null,
        );

        $sheetMappings = $hasSheetMappings ? ($rawOverrides['sheet_mappings'] ?? []) : ($existing?->sheetMappings ?? []);
        $transforms = $hasTransforms ? ($rawOverrides['transforms'] ?? []) : ($existing?->transforms ?? []);
        $columnDefaults = $hasColumnDefaults ? ($rawOverrides['column_defaults'] ?? []) : ($existing?->columnDefaults ?? []);

        $upsertBy = $importConfig->getUpsertBy();
        $defaultMatchMode = ImportMatchMode::defaultForUpsertBy($upsertBy);
        $matchMode = $rawOverrides['match_mode'] ?? ($existing?->matchMode ?? $defaultMatchMode);

        if ($upsertBy === [] && $matchMode->requiresUpsertBy()) {
            $matchMode = ImportMatchMode::InsertOnly;
        }

        return [
            'name' => $name,
            'description' => $description,
            'visibility' => $visibility,
            'is_default' => $isDefault,
            'mapping' => $mapping,
            'header_aliases' => $headerAliases,
            'slot_mappings' => $slotMappings,
            'sheet_mappings' => $sheetMappings,
            'transforms' => $transforms,
            'column_defaults' => $columnDefaults,
            'match_mode' => $matchMode,
        ];
    }

    /**
     * @return array{0: bool, 1: bool}
     */
    private function resolveProfileMutationPermissions(
        ImportMappingProfileData $profile,
        string $actorId,
        bool $canManage,
        bool $canShare,
    ): array {
        if ($profile->isPreset()) {
            return [false, false];
        }

        if ($profile->visibility === ImportProfileVisibility::Team) {
            return [$canShare, $canShare];
        }

        $isOwner = $profile->ownerId !== null && $profile->ownerId === $actorId;

        return [$canManage && $isOwner, $canManage && $isOwner];
    }

    private function resolveManager(): ImportMappingProfileManager
    {
        return $this->profileManager ?? Container::getInstance()->make(ImportMappingProfileManager::class);
    }

    private function resolveResolver(): ImportMappingProfileResolver
    {
        return $this->profileResolver ?? Container::getInstance()->make(ImportMappingProfileResolver::class);
    }
}
