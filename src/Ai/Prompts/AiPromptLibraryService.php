<?php

declare(strict_types=1);

namespace Tabula\Ai\Prompts;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\Prompts\Stores\DatabaseAiPromptLibraryStore;
use Tabula\Ai\Prompts\Stores\NullAiPromptLibraryStore;
use Tabula\Ai\Prompts\Stores\PromptStoreSupport;
use Tabula\Contracts\AiPromptLibraryStore;
use Tabula\Events\TableAiPromptLibraryChanged;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryEngine;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Coordinates code-defined and persisted AI prompt templates, dynamic per-actor SelectFilter
 * option hydration, authorization, quotas, CRUD persistence, and safe server-side interpolation.
 */
final class AiPromptLibraryService
{
    public function __construct(
        private readonly AiPromptLibraryManager $manager,
        private readonly AiPromptInterpolator $interpolator,
        private readonly ActorResolver $actorResolver,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @return list<AiPromptTemplateData>
     */
    public function listForActor(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): array {
        if (! $aiConfig->allowsPromptLibrary()) {
            return [];
        }

        $canQuery = $aiConfig->allowsQuery() && PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request);
        $canSummarize = $aiConfig->allowsSummarize() && PolicyResolver::authorizeAi($aiConfig, 'summarize', $table, $config, $request);

        if (! $canQuery && ! $canSummarize) {
            return [];
        }

        if (! PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'list', $table, $config, $request)) {
            return [];
        }

        $filterOptionCatalog = $this->buildFilterOptionCatalog($table, $config, $aiConfig, $request);
        $items = [];

        foreach ($aiConfig->getPromptTemplates() as $codeTemplate) {
            if (! $codeTemplate->isVisible($request)) {
                continue;
            }

            $target = $codeTemplate->getTarget();

            if (($target === 'query' && ! $canQuery) || ($target === 'summarize' && ! $canSummarize)) {
                continue;
            }

            $dto = $codeTemplate->toTemplateData();
            $hydratedParams = $this->hydrateTemplateParameters($dto->parameters, $filterOptionCatalog);

            if ($hydratedParams === null) {
                continue;
            }

            $items[] = $dto->withParameters($hydratedParams);
        }

        $store = $this->manager->resolveForTable($aiConfig);

        if (! $store instanceof NullAiPromptLibraryStore) {
            foreach ($store->listTemplates($request, $table->name()) as $stored) {
                if (($stored->target === 'query' && ! $canQuery) || ($stored->target === 'summarize' && ! $canSummarize)) {
                    continue;
                }

                $hydratedParams = $this->hydrateTemplateParameters($stored->parameters, $filterOptionCatalog);

                if ($hydratedParams === null) {
                    continue;
                }

                $canEdit = PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'update', $table, $config, $request, $stored);
                $canDelete = PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'delete', $table, $config, $request, $stored);

                $items[] = $stored
                    ->withParameters($hydratedParams)
                    ->withPermissions($canEdit, $canDelete);
            }
        }

        usort($items, static function (AiPromptTemplateData $a, AiPromptTemplateData $b): int {
            $pinCmp = ($b->isPinned ? 1 : 0) <=> ($a->isPinned ? 1 : 0);

            if ($pinCmp !== 0) {
                return $pinCmp;
            }

            $tierA = $a->source === 'code' ? 0 : ($a->scope === 'team' ? 1 : 2);
            $tierB = $b->source === 'code' ? 0 : ($b->scope === 'team' ? 1 : 2);

            if ($tierA !== $tierB) {
                return $tierA <=> $tierB;
            }

            $titleCmp = mb_strtolower($a->title, 'UTF-8') <=> mb_strtolower($b->title, 'UTF-8');

            return $titleCmp !== 0 ? $titleCmp : ($a->id <=> $b->id);
        });

        return $items;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     prompts: list<array<string, mixed>>,
     *     can_save: bool,
     *     can_share: bool,
     *     max_saved_prompts: int,
     *     owned_count: int,
     * }
     */
    public function listResponse(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): array {
        $items = $this->listForActor($table, $config, $aiConfig, $request);
        $store = $this->manager->resolveForTable($aiConfig);
        $canSave = $this->canSaveForActor($table, $config, $aiConfig, $request, $store);
        $canShare = $canSave
            && $request->user() !== null
            && PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'share', $table, $config, $request);
        $ownedCount = $store->isWritable() && ! ($store instanceof DatabaseAiPromptLibraryStore && $request->user() === null)
            ? $store->countOwnedTemplates($request, $table->name())
            : 0;

        return [
            'prompts' => array_map(
                static fn (AiPromptTemplateData $template): array => $template->toWireArray(),
                $items,
            ),
            'can_save' => $canSave,
            'can_share' => $canShare,
            'max_saved_prompts' => $aiConfig->getMaxSavedPrompts(),
            'owned_count' => $ownedCount,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<mixed>  $input
     */
    public function create(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        array $input,
    ): AiPromptTemplateData {
        if (AiPromptInterpolator::hasPrototypePollutionKeys($input)) {
            throw ValidationException::withMessages([
                'template' => ['Invalid prototype key in prompt payload.'],
            ]);
        }

        $store = $this->manager->resolveForTable($aiConfig);

        if (! $this->canSaveForActor($table, $config, $aiConfig, $request, $store)) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        $validated = $this->validateMutationInput($input, $aiConfig, isUpdate: false);
        $title = AiPromptInterpolator::sanitizePlainText((string) $validated['title']);

        if ($title === '') {
            throw ValidationException::withMessages([
                'title' => ['The title field is required.'],
            ]);
        }

        $target = (string) $validated['target'];
        $this->assertTargetEnabledAndAuthorized($table, $config, $aiConfig, $request, $target);

        $scope = (string) ($validated['scope'] ?? 'personal');

        if ($scope === 'team' && ($request->user() === null || ! PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'share', $table, $config, $request))) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        $cleanTemplate = AiPromptInterpolator::sanitizePlainText((string) $validated['template']);
        /** @var list<mixed> $rawParams */
        $rawParams = is_array($validated['parameters'] ?? null) ? $validated['parameters'] : [];
        $normalizedParams = $this->interpolator->validateDefinition($cleanTemplate, $rawParams, $aiConfig->getMaxPromptLength());

        $filterOptionCatalog = $this->buildFilterOptionCatalog($table, $config, $aiConfig, $request);
        $this->validateFilterOptionSources($normalizedParams, $filterOptionCatalog);

        $maxOwned = $aiConfig->getMaxSavedPrompts();

        if ($store->countOwnedTemplates($request, $table->name()) >= $maxOwned) {
            throw ValidationException::withMessages([
                'title' => ["Maximum saved prompts limit ({$maxOwned}) reached for this table."],
            ]);
        }

        if ($scope === 'team') {
            $maxShared = ContainerConfig::int('tabula.ai.prompt_library.max_shared_prompts_per_table', 50, 1);

            if ($store->countSharedTemplates($request, $table->name()) >= $maxShared) {
                throw ValidationException::withMessages([
                    'scope' => ["Maximum shared team prompts limit ({$maxShared}) reached for this table."],
                ]);
            }
        }

        $description = $this->normalizeOptionalText($validated['description'] ?? null, 280);
        $category = $this->normalizeOptionalText($validated['category'] ?? null, 64);
        $mergeMode = $target === 'summarize' ? null : (is_string($validated['merge_mode'] ?? null) ? $validated['merge_mode'] : null);
        $isPinned = (bool) ($validated['is_pinned'] ?? false);

        $visibleToRoles = $scope === 'team' ? $this->normalizeTargetingList($validated['visible_to_roles'] ?? null) : null;
        $sharedWithTeams = $scope === 'team' ? $this->normalizeTargetingList($validated['shared_with_teams'] ?? null) : null;
        $sharedWithUsers = $scope === 'team' ? $this->normalizeTargetingList($validated['shared_with_users'] ?? null) : null;

        $draft = new AiPromptTemplateData(
            id: '',
            title: mb_substr($title, 0, 120),
            template: $cleanTemplate,
            target: $target,
            description: $description,
            category: $category,
            mergeMode: $mergeMode,
            parameters: $normalizedParams,
            source: 'stored',
            scope: $scope,
            isPinned: $isPinned,
            canEdit: true,
            canDelete: true,
            visibleToRoles: $visibleToRoles,
            sharedWithUsers: $sharedWithUsers,
            sharedWithTeams: $sharedWithTeams,
        );

        $created = $store->createTemplate($request, $table->name(), $draft);
        $hydratedParams = $this->hydrateTemplateParameters($created->parameters, $filterOptionCatalog) ?? $created->parameters;
        $canEdit = PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'update', $table, $config, $request, $created);
        $canDelete = PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'delete', $table, $config, $request, $created);

        $this->dispatchChangedEvent($table, 'created', $created->id, $created->scope, $request);

        return $created
            ->withParameters($hydratedParams)
            ->withPermissions($canEdit, $canDelete);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<mixed>  $input
     */
    public function update(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $promptId,
        array $input,
    ): AiPromptTemplateData {
        if (AiPromptInterpolator::hasPrototypePollutionKeys($input)) {
            throw ValidationException::withMessages([
                'template' => ['Invalid prototype key in prompt payload.'],
            ]);
        }

        if (str_starts_with($promptId, 'code:')) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        $store = $this->manager->resolveForTable($aiConfig);

        if (! $this->isStoreActorWritable($aiConfig, $request, $store)) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        $existing = $store->findTemplate($request, $table->name(), $promptId);

        if ($existing === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'update', $table, $config, $request, $existing)) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        $validated = $this->validateMutationInput($input, $aiConfig, isUpdate: true);

        $title = array_key_exists('title', $validated)
            ? AiPromptInterpolator::sanitizePlainText((string) $validated['title'])
            : $existing->title;

        if ($title === '') {
            throw ValidationException::withMessages([
                'title' => ['The title field is required.'],
            ]);
        }

        $target = array_key_exists('target', $validated) ? (string) $validated['target'] : $existing->target;
        $this->assertTargetEnabledAndAuthorized($table, $config, $aiConfig, $request, $target);

        $scope = array_key_exists('scope', $validated) ? (string) $validated['scope'] : $existing->scope;

        if ($scope === 'team' && ($request->user() === null || ! PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'share', $table, $config, $request))) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        if ($scope === 'team' && $existing->scope !== 'team') {
            $maxShared = ContainerConfig::int('tabula.ai.prompt_library.max_shared_prompts_per_table', 50, 1);

            if ($store->countSharedTemplates($request, $table->name()) >= $maxShared) {
                throw ValidationException::withMessages([
                    'scope' => ["Maximum shared team prompts limit ({$maxShared}) reached for this table."],
                ]);
            }
        }

        $cleanTemplate = array_key_exists('template', $validated)
            ? AiPromptInterpolator::sanitizePlainText((string) $validated['template'])
            : $existing->template;
        /** @var list<mixed> $rawParams */
        $rawParams = array_key_exists('parameters', $validated)
            ? (is_array($validated['parameters']) ? $validated['parameters'] : [])
            : $existing->parameters;

        $normalizedParams = $this->interpolator->validateDefinition($cleanTemplate, $rawParams, $aiConfig->getMaxPromptLength());
        $filterOptionCatalog = $this->buildFilterOptionCatalog($table, $config, $aiConfig, $request);

        if (array_key_exists('parameters', $validated)) {
            $this->validateFilterOptionSources($normalizedParams, $filterOptionCatalog);
        }

        $description = array_key_exists('description', $validated)
            ? $this->normalizeOptionalText($validated['description'], 280)
            : $existing->description;
        $category = array_key_exists('category', $validated)
            ? $this->normalizeOptionalText($validated['category'], 64)
            : $existing->category;
        $mergeMode = $target === 'summarize'
            ? null
            : (array_key_exists('merge_mode', $validated) ? (is_string($validated['merge_mode']) ? $validated['merge_mode'] : null) : $existing->mergeMode);
        $isPinned = array_key_exists('is_pinned', $validated) ? (bool) $validated['is_pinned'] : $existing->isPinned;

        $visibleToRoles = $scope === 'team'
            ? (array_key_exists('visible_to_roles', $validated) ? $this->normalizeTargetingList($validated['visible_to_roles']) : $existing->visibleToRoles)
            : null;
        $sharedWithTeams = $scope === 'team'
            ? (array_key_exists('shared_with_teams', $validated) ? $this->normalizeTargetingList($validated['shared_with_teams']) : $existing->sharedWithTeams)
            : null;
        $sharedWithUsers = $scope === 'team'
            ? (array_key_exists('shared_with_users', $validated) ? $this->normalizeTargetingList($validated['shared_with_users']) : $existing->sharedWithUsers)
            : null;

        $draft = new AiPromptTemplateData(
            id: $existing->id,
            title: mb_substr($title, 0, 120),
            template: $cleanTemplate,
            target: $target,
            description: $description,
            category: $category,
            mergeMode: $mergeMode,
            parameters: $normalizedParams,
            source: 'stored',
            scope: $scope,
            isPinned: $isPinned,
            canEdit: true,
            canDelete: true,
            ownerType: $existing->ownerType,
            ownerId: $existing->ownerId,
            ownerName: $existing->ownerName,
            tenantScope: $existing->tenantScope,
            visibleToRoles: $visibleToRoles,
            sharedWithUsers: $sharedWithUsers,
            sharedWithTeams: $sharedWithTeams,
            createdAt: $existing->createdAt,
        );

        $updated = $store->updateTemplate($request, $table->name(), $promptId, $draft);
        $hydratedParams = $this->hydrateTemplateParameters($updated->parameters, $filterOptionCatalog) ?? $updated->parameters;
        $canEdit = PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'update', $table, $config, $request, $updated);
        $canDelete = PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'delete', $table, $config, $request, $updated);

        $this->dispatchChangedEvent($table, 'updated', $updated->id, $updated->scope, $request);

        return $updated
            ->withParameters($hydratedParams)
            ->withPermissions($canEdit, $canDelete);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function delete(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $promptId,
    ): void {
        if (str_starts_with($promptId, 'code:')) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        $store = $this->manager->resolveForTable($aiConfig);

        if (! $this->isStoreActorWritable($aiConfig, $request, $store)) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        $existing = $store->findTemplate($request, $table->name(), $promptId);

        if ($existing === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'delete', $table, $config, $request, $existing)) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        $store->deleteTemplate($request, $table->name(), $promptId);

        $this->dispatchChangedEvent($table, 'deleted', $existing->id, $existing->scope, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<mixed>  $rawParams
     * @return array{prompt: string, template: AiPromptTemplateData}
     */
    public function resolveAndInterpolate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $templateId,
        array $rawParams,
        string $expectedTarget,
    ): array {
        if (AiPromptInterpolator::hasPrototypePollutionKeys($rawParams)) {
            throw ValidationException::withMessages([
                'template_params' => ['Invalid prototype key in template parameters.'],
            ]);
        }

        if (! $aiConfig->allowsPromptLibrary()
            || ! PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'list', $table, $config, $request)) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $matched = null;

        foreach ($this->listForActor($table, $config, $aiConfig, $request) as $candidate) {
            if ($candidate->id === $templateId && $candidate->target === $expectedTarget) {
                $matched = $candidate;

                break;
            }
        }

        if ($matched === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $rendered = $this->interpolator->interpolate(
            $matched->template,
            $matched->parameters,
            $rawParams,
            $aiConfig->getMaxPromptLength(),
        );

        return [
            'prompt' => $rendered,
            'template' => $matched,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function canSaveForActor(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        ?AiPromptLibraryStore $store = null,
    ): bool {
        $resolvedStore = $store ?? $this->manager->resolveForTable($aiConfig);

        if (! $this->isStoreActorWritable($aiConfig, $request, $resolvedStore)) {
            return false;
        }

        return PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'create', $table, $config, $request);
    }

    private function isStoreActorWritable(AiConfig $aiConfig, Request $request, AiPromptLibraryStore $store): bool
    {
        if (! $aiConfig->allowsSavedPrompts() || ! $store->isWritable()) {
            return false;
        }

        $user = $request->user();

        if ($store instanceof DatabaseAiPromptLibraryStore && $user === null) {
            return false;
        }

        return PromptStoreSupport::resolveActorOrSessionOwner($request) !== null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, list<array{value: string, label: string}>>
     */
    private function buildFilterOptionCatalog(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): array {
        $builder = TableBuilder::resolve($table, $config, $request);
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveAttributes = $targets['attributes'];
        $excludedFilters = array_flip($aiConfig->getExcludedFilters());
        $maxEnumOptions = $aiConfig->getMaxEnumOptions();
        $catalog = [];

        foreach ($builder->filters() as $filter) {
            if (! $filter instanceof SelectFilter || ! $filter->isVisible($request)) {
                continue;
            }

            $filterKey = $filter->getKey();

            if (isset($excludedFilters[$filterKey])) {
                continue;
            }

            if (TableQueryEngine::matchesSensitiveTarget($filterKey, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($filter->getColumn(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($filter->getJsonPath(), $sensitiveAttributes)) {
                continue;
            }

            if ($filter->isAsync()) {
                continue;
            }

            $schema = $filter->toSchema($request);
            $rawOptions = is_array($schema['options'] ?? null) ? array_values($schema['options']) : [];
            $cleanOptions = [];

            foreach (array_slice($rawOptions, 0, $maxEnumOptions) as $opt) {
                if (! is_array($opt) || ! array_key_exists('value', $opt)) {
                    continue;
                }

                $val = AiPromptInterpolator::sanitizePlainText((string) $opt['value']);
                $lbl = AiPromptInterpolator::sanitizePlainText((string) ($opt['label'] ?? $opt['value']));

                if ($val === '') {
                    continue;
                }

                $cleanOptions[] = [
                    'value' => $val,
                    'label' => $lbl !== '' ? $lbl : $val,
                ];
            }

            $catalog[$filterKey] = $cleanOptions;
        }

        return $catalog;
    }

    /**
     * @param  list<array<string, mixed>>  $parameters
     * @param  array<string, list<array{value: string, label: string}>>  $filterOptionCatalog
     * @return list<array<string, mixed>>|null
     */
    private function hydrateTemplateParameters(array $parameters, array $filterOptionCatalog): ?array
    {
        $hydrated = [];

        foreach ($parameters as $param) {
            if (! is_array($param)) {
                continue;
            }

            $source = $param['options_source'] ?? null;

            if (($param['type'] ?? null) === 'enum' && is_array($source) && ($source['type'] ?? null) === 'filter') {
                $filterKey = (string) ($source['filter_key'] ?? '');

                if ($filterKey !== '' && array_key_exists($filterKey, $filterOptionCatalog)) {
                    $param['options'] = $filterOptionCatalog[$filterKey];
                } else {
                    $param['options'] = [];

                    if ((bool) ($param['required'] ?? true)) {
                        return null;
                    }
                }
            }

            $hydrated[] = $param;
        }

        return $hydrated;
    }

    /**
     * @param  list<array<string, mixed>>  $parameters
     * @param  array<string, list<array{value: string, label: string}>>  $filterOptionCatalog
     */
    private function validateFilterOptionSources(array $parameters, array $filterOptionCatalog): void
    {
        $errors = [];

        foreach ($parameters as $idx => $param) {
            $source = $param['options_source'] ?? null;

            if (! is_array($source) || ($source['type'] ?? null) !== 'filter') {
                continue;
            }

            $filterKey = (string) ($source['filter_key'] ?? '');

            if ($filterKey === '' || ! array_key_exists($filterKey, $filterOptionCatalog)) {
                $errors["parameters.{$idx}.options_source.filter_key"][] = "The selected filter [{$filterKey}] is unavailable for prompt parameters.";

                continue;
            }

            $default = $param['default'] ?? null;

            if ($default !== null && $default !== '') {
                $allowedValues = array_column($filterOptionCatalog[$filterKey], 'value');

                if (! in_array((string) $default, $allowedValues, true)) {
                    $errors["parameters.{$idx}.default"][] = 'Default value must match one of the selected filter options.';
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function assertTargetEnabledAndAuthorized(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $target,
    ): void {
        if (! $aiConfig->isCapabilityEnabled($target)) {
            throw ValidationException::withMessages([
                'target' => ["The {$target} target is not enabled for this table."],
            ]);
        }

        if (! PolicyResolver::authorizeAi($aiConfig, $target, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'use the AI assistant');
        }
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    private function validateMutationInput(array $input, AiConfig $aiConfig, bool $isUpdate): array
    {
        $reqRule = $isUpdate ? ['sometimes', 'required'] : ['required'];
        $maxLen = $aiConfig->getMaxPromptLength();

        $scalarIdRule = static function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_string($value) && ! is_int($value)) {
                $fail("The {$attribute} must be a string or integer.");

                return;
            }

            if (mb_strlen((string) $value) > 128) {
                $fail("The {$attribute} must not be greater than 128 characters.");
            }
        };

        $rules = [
            'title' => [...$reqRule, 'string', 'min:1', 'max:120'],
            'description' => ['nullable', 'string', 'max:280'],
            'category' => ['nullable', 'string', 'max:64'],
            'target' => [...$reqRule, 'string', 'in:query,summarize'],
            'template' => [...$reqRule, 'string', 'min:1', 'max:'.$maxLen],
            'merge_mode' => ['nullable', 'string', 'in:merge,replace'],
            'parameters' => $isUpdate
                ? ['sometimes', 'array', 'max:'.AiPromptInterpolator::MAX_PARAMETERS]
                : ['present', 'array', 'max:'.AiPromptInterpolator::MAX_PARAMETERS],
            'scope' => ['sometimes', 'string', 'in:personal,team'],
            'is_pinned' => ['sometimes', 'boolean'],
            'visible_to_roles' => ['nullable', 'array'],
            'visible_to_roles.*' => ['string', 'max:128'],
            'shared_with_teams' => ['nullable', 'array'],
            'shared_with_teams.*' => [$scalarIdRule],
            'shared_with_users' => ['nullable', 'array'],
            'shared_with_users.*' => [$scalarIdRule],
        ];

        $validator = Validator::make($input, $rules);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        /** @var array<string, mixed> */
        return $validator->validated();
    }

    private function normalizeOptionalText(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = AiPromptInterpolator::sanitizePlainText($value);

        return $clean !== '' ? mb_substr($clean, 0, $maxLength) : null;
    }

    /**
     * @return list<string>|null
     */
    private function normalizeTargetingList(mixed $values): ?array
    {
        if (! is_array($values) || $values === []) {
            return null;
        }

        $clean = [];

        foreach ($values as $value) {
            if (! is_string($value) && ! is_int($value)) {
                continue;
            }

            $str = AiPromptInterpolator::sanitizePlainText((string) $value);

            if ($str !== '') {
                $clean[] = mb_substr($str, 0, 128);
            }
        }

        $clean = array_values(array_unique($clean));

        return $clean !== [] ? $clean : null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  'created'|'updated'|'deleted'  $action
     * @param  'personal'|'team'  $scope
     */
    private function dispatchChangedEvent(
        AbstractTable $table,
        string $action,
        string $templateId,
        string $scope,
        Request $request,
    ): void {
        $container = Container::getInstance();
        $configRepo = ContainerConfig::config();

        if ($configRepo === null || ! $container->bound('events')) {
            return;
        }

        if ($configRepo->get('tabula.observability.events', true) !== true) {
            return;
        }

        $container->make('events')->dispatch(new TableAiPromptLibraryChanged(
            tableClass: $table::class,
            tableName: $table->name(),
            action: $action,
            templateId: $templateId,
            scope: $scope === 'team' ? 'team' : 'personal',
            actorId: $this->actorResolver->resolve($request),
            user: $request->user(),
        ));
    }
}
