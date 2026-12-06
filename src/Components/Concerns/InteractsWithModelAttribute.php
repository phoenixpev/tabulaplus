<?php

declare(strict_types=1);

namespace Tabula\Components\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Columns\Column;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Support\EditableRelationSaver;
use Tabula\TableConfig;

/**
 * Shared interaction configuration and default model-attribute persistence for built-in editable cells.
 */
trait InteractsWithModelAttribute
{
    /** @var array<int|string, mixed>|Closure|null */
    protected array|Closure|null $rules = null;

    /** @var array<int|string, mixed>|Closure */
    protected array|Closure $validationMessages = [];

    /** @var array<string, string>|Closure */
    protected array|Closure $validationAttributes = [];

    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    protected ?Closure $authorizeMany = null;

    /** @var array{title: string, message: string, confirm_label: string|null, cancel_label: string|null}|null */
    protected ?array $confirmConfig = null;

    protected ?Closure $saveUsing = null;

    protected bool $transactional = true;

    protected bool $allowRelationSave = false;

    protected ?string $saveRelationPath = null;

    protected ?string $saveRelationAttribute = null;

    protected bool $createRelationIfMissing = false;

    /** @var array<string, mixed>|Closure */
    protected array|Closure $createRelationDefaults = [];

    protected ?string $morphRelation = null;

    /** @var array<string, class-string<Model>> */
    protected array $morphMap = [];

    protected string $morphDelimiter = ':';

    protected ?string $morphLookupColumn = null;

    protected ?Closure $morphScope = null;

    protected ?string $syncRelation = null;

    protected ?string $syncLookupColumn = null;

    protected bool $syncDetach = true;

    protected ?Closure $syncScope = null;

    protected ?string $syncNestedRelationPath = null;

    protected ?string $syncNestedParentLookup = null;

    protected ?string $syncNestedChildLookup = null;

    protected string $syncNestedPathDelimiter = ' > ';

    protected bool $syncNestedDetach = true;

    protected bool $syncNestedDetachChildren = true;

    protected ?Closure $syncNestedScope = null;

    protected ?string $foreignKeyTarget = null;

    protected ?string $foreignKeyLookupColumn = null;

    protected ?Closure $foreignKeyScope = null;

    /** @var array<string, Closure> */
    protected array $undoHandlers = [];

    /**
     * @param  array<int|string, mixed>|Closure  $rules
     */
    public function rules(array|Closure $rules): static
    {
        $this->rules = $rules;

        return $this;
    }

    /**
     * @param  array<int|string, mixed>|Closure  $messages
     */
    public function messages(array|Closure $messages): static
    {
        $this->validationMessages = $messages;

        return $this;
    }

    /**
     * @param  array<int|string, mixed>|Closure  $messages
     */
    public function validationMessages(array|Closure $messages): static
    {
        return $this->messages($messages);
    }

    /**
     * @param  array<string, string>|Closure  $attributes
     */
    public function validationAttributes(array|Closure $attributes): static
    {
        $this->validationAttributes = $attributes;

        return $this;
    }

    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;
        $this->explicitAuthorize = true;

        return $this;
    }

    public function authorizeMany(Closure $callback): static
    {
        $this->authorizeMany = $callback;

        return $this;
    }

    public function confirm(
        string $title,
        string $message,
        ?string $confirmLabel = null,
        ?string $cancelLabel = null,
    ): static {
        $this->confirmConfig = [
            'title' => $title,
            'message' => $message,
            'confirm_label' => $confirmLabel,
            'cancel_label' => $cancelLabel,
        ];

        return $this;
    }

    public function saveUsing(Closure $callback): static
    {
        $this->saveUsing = $callback;

        return $this;
    }

    public function allowRelationSave(bool $enabled = true): static
    {
        $this->allowRelationSave = $enabled;

        return $this;
    }

    public function saveRelation(?string $relation = null, ?string $attribute = null): static
    {
        $this->allowRelationSave = true;
        $this->saveRelationPath = $relation !== null && trim($relation) !== '' ? trim($relation) : null;
        $this->saveRelationAttribute = $attribute !== null && trim($attribute) !== '' ? trim($attribute) : null;

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure(mixed, Request, Model): array<string, mixed>  $defaults
     */
    public function createIfMissing(array|Closure $defaults = []): static
    {
        $this->allowRelationSave = true;
        $this->createRelationIfMissing = true;
        $this->createRelationDefaults = $defaults;

        return $this;
    }

    public function shouldCreateRelationIfMissing(): bool
    {
        return $this->createRelationIfMissing;
    }

    /**
     * @param  array<string, class-string<Model>>  $morphMap
     * @param  Closure(Builder<Model>, string, Request): mixed|null  $scope
     */
    public function saveMorphRelation(
        string $relation,
        array $morphMap,
        string $delimiter = ':',
        ?string $lookupColumn = null,
        ?Closure $scope = null,
    ): static {
        $trimmedRelation = trim($relation);

        if ($trimmedRelation === '') {
            throw new InvalidArgumentException('saveMorphRelation() requires a non-empty relation name.');
        }

        if ($delimiter === '') {
            throw new InvalidArgumentException('saveMorphRelation() requires a non-empty delimiter.');
        }

        if ($morphMap === []) {
            throw new InvalidArgumentException('saveMorphRelation() requires a non-empty morphMap.');
        }

        $normalizedMap = [];

        foreach ($morphMap as $alias => $modelClass) {
            if (! is_string($alias) || trim($alias) === '') {
                throw new InvalidArgumentException('saveMorphRelation() requires non-empty string alias keys in morphMap.');
            }

            if (
                ! is_string($modelClass)
                || $modelClass === ''
                || ! class_exists($modelClass)
                || ! is_subclass_of($modelClass, Model::class)
                || (new ReflectionClass($modelClass))->isAbstract()
            ) {
                $display = is_string($modelClass) ? $modelClass : get_debug_type($modelClass);

                throw new InvalidArgumentException("Invalid morph target model [{$display}] for alias [{$alias}].");
            }

            $normalizedMap[$alias] = $modelClass;
        }

        $this->allowRelationSave = true;
        $this->morphRelation = $trimmedRelation;
        $this->morphMap = $normalizedMap;
        $this->morphDelimiter = $delimiter;
        $this->morphLookupColumn = $lookupColumn !== null && trim($lookupColumn) !== '' ? trim($lookupColumn) : null;
        $this->morphScope = $scope;

        return $this;
    }

    /**
     * @param  Closure(Builder<Model>, Request): mixed|null  $scope
     */
    public function syncRelation(
        string $relation,
        ?string $lookupColumn = null,
        bool $detach = true,
        ?Closure $scope = null,
    ): static {
        $trimmed = trim($relation);

        if ($trimmed === '') {
            throw new InvalidArgumentException('syncRelation() requires a non-empty relation name.');
        }

        $this->allowRelationSave = true;
        $this->syncRelation = $trimmed;
        $this->syncLookupColumn = $lookupColumn !== null && trim($lookupColumn) !== '' ? trim($lookupColumn) : null;
        $this->syncDetach = $detach;
        $this->syncScope = $scope;

        return $this;
    }

    /**
     * @param  Closure(Builder<Model>, Request): mixed|null  $scope
     */
    public function syncNestedRelation(
        string $relationPath,
        ?string $parentLookup = null,
        ?string $childLookup = null,
        string $pathDelimiter = ' > ',
        bool $detach = true,
        ?Closure $scope = null,
        bool $detachChildren = true,
    ): static {
        $trimmedPath = trim($relationPath);
        $segments = $trimmedPath === '' ? [] : explode('.', $trimmedPath);

        if (count($segments) !== 2 || trim($segments[0]) === '' || trim($segments[1]) === '') {
            throw new InvalidArgumentException('syncNestedRelation() requires a 2-level dot relation path such as "categories.subcategories".');
        }

        if ($pathDelimiter === '') {
            throw new InvalidArgumentException('syncNestedRelation() requires a non-empty pathDelimiter.');
        }

        $this->allowRelationSave = true;
        $this->syncNestedRelationPath = trim($segments[0]).'.'.trim($segments[1]);
        $this->syncNestedParentLookup = $parentLookup !== null && trim($parentLookup) !== '' ? trim($parentLookup) : null;
        $this->syncNestedChildLookup = $childLookup !== null && trim($childLookup) !== '' ? trim($childLookup) : null;
        $this->syncNestedPathDelimiter = $pathDelimiter;
        $this->syncNestedDetach = $detach;
        $this->syncNestedDetachChildren = $detachChildren;
        $this->syncNestedScope = $scope;

        return $this;
    }

    /**
     * @param  Closure(Builder<Model>, Request): mixed|null  $scope
     */
    public function saveForeignKey(
        string $foreignKeyOrRelation,
        ?string $lookupColumn = null,
        ?Closure $scope = null,
    ): static {
        $trimmed = trim($foreignKeyOrRelation);

        if ($trimmed === '') {
            throw new InvalidArgumentException('saveForeignKey() requires a non-empty foreign key or relation name.');
        }

        $this->allowRelationSave = true;
        $this->foreignKeyTarget = $trimmed;
        $this->foreignKeyLookupColumn = $lookupColumn !== null && trim($lookupColumn) !== '' ? trim($lookupColumn) : null;
        $this->foreignKeyScope = $scope;

        return $this;
    }

    public function transactional(bool $enabled = true): static
    {
        $this->transactional = $enabled;

        return $this;
    }

    public function undo(string $name, Closure $handler): static
    {
        $this->undoHandlers[$name] = $handler;

        return $this;
    }

    public function usesDefaultSave(): bool
    {
        return $this->saveUsing === null;
    }

    public function allowsRelationSave(): bool
    {
        return $this->allowRelationSave;
    }

    public function hasExplicitSaveRelation(): bool
    {
        return $this->allowRelationSave && (
            $this->saveRelationPath !== null
            || $this->morphRelation !== null
            || $this->syncRelation !== null
            || $this->syncNestedRelationPath !== null
            || $this->foreignKeyTarget !== null
        );
    }

    /**
     * @param  Column<mixed>  $column
     * @return list<string>
     */
    public function getRelationEagerLoads(Column $column): array
    {
        if ($this->syncNestedRelationPath !== null) {
            return [$this->syncNestedRelationPath];
        }

        if ($this->syncRelation !== null) {
            return [$this->syncRelation];
        }

        if ($this->morphRelation !== null) {
            return [$this->morphRelation];
        }

        if ($this->foreignKeyTarget !== null) {
            return [$this->foreignKeyTarget];
        }

        if ($this->saveRelationPath !== null) {
            return [$this->saveRelationPath];
        }

        return [];
    }

    /**
     * @param  Column<mixed>  $column
     * @return array{relation: string, attribute: string}|null
     */
    public function resolveSaveRelationTarget(Column $column): ?array
    {
        if (! $this->allowRelationSave) {
            return null;
        }

        if ($this->morphRelation !== null || $this->syncRelation !== null || $this->syncNestedRelationPath !== null || $this->foreignKeyTarget !== null) {
            return null;
        }

        if ($this->saveRelationPath !== null) {
            $attribute = $this->saveRelationAttribute;

            if ($attribute === null) {
                $colAttr = $column->getAttribute();
                $prefix = $this->saveRelationPath.'.';

                if (str_starts_with($colAttr, $prefix)) {
                    $attribute = substr($colAttr, strlen($prefix));
                } elseif ($column->usesDotRelation()) {
                    $lastDot = strrpos($colAttr, '.');
                    $attribute = $lastDot !== false ? substr($colAttr, $lastDot + 1) : $colAttr;
                } else {
                    $attribute = $colAttr;
                }
            }

            if ($attribute === '') {
                return null;
            }

            return [
                'relation' => $this->saveRelationPath,
                'attribute' => $attribute,
            ];
        }

        if (! $column->usesDotRelation()) {
            return null;
        }

        $colAttr = $column->getAttribute();
        $lastDot = strrpos($colAttr, '.');

        if ($lastDot === false) {
            return null;
        }

        $relation = substr($colAttr, 0, $lastDot);
        $attribute = $this->saveRelationAttribute ?? substr($colAttr, $lastDot + 1);

        if ($relation === '' || $attribute === '') {
            return null;
        }

        return [
            'relation' => $relation,
            'attribute' => $attribute,
        ];
    }

    /**
     * @param  array<int|string, mixed>|Closure  $defaultRules
     * @param  Closure(mixed, mixed, Request): mixed|null  $valueCoercer
     */
    protected function buildAttributeInteraction(
        string $name,
        array|Closure $defaultRules,
        ?Closure $valueCoercer = null,
    ): ComponentInteraction {
        $interaction = ComponentInteraction::make($name)
            ->authorize($this->authorize)
            ->explicitAuthorize($this->explicitAuthorize)
            ->policyAbility('update')
            ->transactional($this->transactional);

        if ($this->authorizeMany !== null) {
            $interaction->authorizeMany($this->authorizeMany);
        }

        if ($this->confirmConfig !== null) {
            $interaction->confirm(
                $this->confirmConfig['title'],
                $this->confirmConfig['message'],
                $this->confirmConfig['confirm_label'],
                $this->confirmConfig['cancel_label'],
            );
        }

        foreach ($this->undoHandlers as $undoName => $undoHandler) {
            $interaction->undo($undoName, $undoHandler);
        }

        $interaction->rules(function (mixed $row, Request $request) use ($defaultRules): array {
            $base = $defaultRules instanceof Closure ? $defaultRules($row, $request) : $defaultRules;
            $isAssociativeBase = $base !== [] && ! array_is_list($base);

            if ($this->rules === null) {
                return $isAssociativeBase ? $base : ['value' => $base];
            }

            $custom = $this->resolveCustomRules($this->rules, $row, $request);

            if (! array_is_list($custom)) {
                return $isAssociativeBase ? array_replace($base, $custom) : $custom;
            }

            if ($isAssociativeBase) {
                $baseValue = is_array($base['value'] ?? null) ? array_values($base['value']) : [];

                return array_replace($base, [
                    'value' => $this->mergeListRules($baseValue, $custom),
                ]);
            }

            /** @var list<mixed> $base */
            return ['value' => $this->mergeListRules($base, $custom)];
        });

        if ($this->validationMessages !== []) {
            $interaction->messages($this->validationMessages);
        }

        if ($this->validationAttributes !== []) {
            $interaction->attributes($this->validationAttributes);
        }

        if ($this->getColumnLabel() !== null) {
            $interaction->attributeLabel($this->getColumnLabel());
        }

        $interaction->handle(function (mixed $row, array $payload, Request $request, ?Column $column) use ($valueCoercer): ComponentInteractionResult {
            $rawValue = $payload['value'] ?? null;
            $value = $valueCoercer !== null ? $valueCoercer($rawValue, $row, $request) : $rawValue;

            if ($this->saveUsing !== null) {
                $result = ($this->saveUsing)($row, $value, $request, $column);
                $relationsToReload = $this->collectReloadRelations($row, $column);

                if ($result instanceof ComponentInteractionResult) {
                    $resultRow = $result->getRow();

                    if ($resultRow instanceof Model && $relationsToReload !== []) {
                        $resultRow->load($relationsToReload);
                    }

                    return $result;
                }

                $fresh = $row instanceof Model ? ($row->fresh($relationsToReload) ?? $row) : $row;

                return ComponentInteractionResult::updated($fresh);
            }

            if ($row instanceof Model && $column !== null) {
                $config = $request->attributes->get('tabula.config');
                $resolvedConfig = $config instanceof TableConfig ? $config : null;

                if ($this->morphRelation !== null) {
                    EditableRelationSaver::saveMorphRelation(
                        row: $row,
                        relation: $this->morphRelation,
                        morphMap: $this->morphMap,
                        delimiter: $this->morphDelimiter,
                        lookupColumn: $this->morphLookupColumn,
                        scope: $this->morphScope,
                        value: $value,
                        request: $request,
                        config: $resolvedConfig,
                        explicitAuthorize: $this->explicitAuthorize,
                    );

                    return $this->reloadUpdatedRow($row, $column, [$this->morphRelation]);
                }

                if ($this->syncNestedRelationPath !== null) {
                    EditableRelationSaver::syncNestedManyToMany(
                        row: $row,
                        relationPath: $this->syncNestedRelationPath,
                        parentLookup: $this->syncNestedParentLookup,
                        childLookup: $this->syncNestedChildLookup,
                        pathDelimiter: $this->syncNestedPathDelimiter,
                        detach: $this->syncNestedDetach,
                        scope: $this->syncNestedScope,
                        values: $value,
                        request: $request,
                        config: $resolvedConfig,
                        explicitAuthorize: $this->explicitAuthorize,
                        detachChildren: $this->syncNestedDetachChildren,
                    );

                    return $this->reloadUpdatedRow($row, $column, [$this->syncNestedRelationPath]);
                }

                if ($this->syncRelation !== null) {
                    EditableRelationSaver::syncManyToMany(
                        row: $row,
                        relation: $this->syncRelation,
                        lookupColumn: $this->syncLookupColumn,
                        detach: $this->syncDetach,
                        scope: $this->syncScope,
                        values: $value,
                        request: $request,
                        config: $resolvedConfig,
                        explicitAuthorize: $this->explicitAuthorize,
                    );

                    return $this->reloadUpdatedRow($row, $column, [$this->syncRelation]);
                }

                if ($this->foreignKeyTarget !== null) {
                    $handledRelation = EditableRelationSaver::saveForeignKey(
                        row: $row,
                        foreignKeyOrRelation: $this->foreignKeyTarget,
                        lookupColumn: $this->foreignKeyLookupColumn,
                        scope: $this->foreignKeyScope,
                        value: $value,
                        request: $request,
                        config: $resolvedConfig,
                        explicitAuthorize: $this->explicitAuthorize,
                    );

                    return $this->reloadUpdatedRow(
                        $row,
                        $column,
                        $handledRelation ? [$this->foreignKeyTarget] : [],
                    );
                }

                $relationTarget = $this->resolveSaveRelationTarget($column);

                if ($relationTarget !== null) {
                    EditableRelationSaver::saveRelatedAttribute(
                        row: $row,
                        relationPath: $relationTarget['relation'],
                        attribute: $relationTarget['attribute'],
                        value: $value,
                        request: $request,
                        config: $resolvedConfig,
                        explicitAuthorize: $this->explicitAuthorize,
                        createIfMissing: $this->createRelationIfMissing,
                        createDefaults: $this->createRelationDefaults,
                    );

                    return $this->reloadUpdatedRow($row, $column, [$relationTarget['relation']]);
                }

                $targetAttribute = $column->hasJsonPath()
                    ? str_replace('.', '->', (string) $column->getJsonPath())
                    : $column->getAttribute();
                $row->forceFill([$targetAttribute => $value])->save();
                $relationsToReload = $this->collectReloadRelations($row, $column);
                $fresh = $row->fresh($relationsToReload) ?? $row;

                return ComponentInteractionResult::updated($fresh);
            }

            return ComponentInteractionResult::updated($row);
        });

        return $interaction;
    }

    /**
     * @param  list<string>  $extraRelations
     */
    private function reloadUpdatedRow(Model $row, Column $column, array $extraRelations = []): ComponentInteractionResult
    {
        $relationsToReload = $this->collectReloadRelations($row, $column, $extraRelations);
        $fresh = $row->fresh($relationsToReload) ?? $row->load($relationsToReload);

        return ComponentInteractionResult::updated($fresh);
    }

    /**
     * @param  list<mixed>  $base
     * @param  list<mixed>  $custom
     * @return list<mixed>
     */
    private function mergeListRules(array $base, array $custom): array
    {
        if ($custom === []) {
            return $base;
        }

        $presenceKeywords = ['required', 'nullable', 'present'];
        $hasExplicitPresence = false;

        foreach ($custom as $rule) {
            if (in_array($rule, $presenceKeywords, true)) {
                $hasExplicitPresence = true;

                break;
            }
        }

        if (! $hasExplicitPresence) {
            return array_values(array_merge($base, $custom));
        }

        $presence = array_values(array_filter(
            $custom,
            static fn (mixed $rule): bool => in_array($rule, $presenceKeywords, true),
        ));
        $restCustom = array_values(array_filter(
            $custom,
            static fn (mixed $rule): bool => ! in_array($rule, $presenceKeywords, true),
        ));
        $filteredBase = array_values(array_filter(
            $base,
            static fn (mixed $rule): bool => ! in_array($rule, $presenceKeywords, true)
                && ! (is_string($rule) && in_array($rule, $restCustom, true)),
        ));

        return array_values(array_merge($presence, $filteredBase, $restCustom));
    }

    /**
     * @param  list<string>  $extraRelations
     * @return list<string>
     */
    private function collectReloadRelations(mixed $row, ?Column $column, array $extraRelations = []): array
    {
        if (! $row instanceof Model || $column === null) {
            return [];
        }

        $relations = [];
        $coveredBases = [];

        foreach ($column->getEagerLoads() as $rel) {
            $relations[] = $rel;
            $coveredBases[explode(':', $rel, 2)[0]] = true;
        }

        $candidates = $extraRelations;

        if ($column->usesDotRelation()) {
            $attr = $column->getAttribute();
            $lastDot = strrpos($attr, '.');

            if ($lastDot !== false) {
                $candidates[] = substr($attr, 0, $lastDot);
            }
        }

        foreach ($candidates as $candidate) {
            if ($candidate === '' || isset($coveredBases[$candidate])) {
                continue;
            }

            if (Column::isValidRelationPath($row, $candidate)) {
                $relations[] = $candidate;
                $coveredBases[$candidate] = true;
            }
        }

        return array_values(array_unique($relations));
    }

    /**
     * @param  array<int|string, mixed>|Closure  $rules
     * @return array<int|string, mixed>
     */
    private function resolveCustomRules(array|Closure $rules, mixed $row, Request $request): array
    {
        if (! $rules instanceof Closure) {
            return $rules;
        }

        $reflection = new ReflectionFunction($rules);
        $params = $reflection->getParameters();

        if ($params === []) {
            $resolved = $rules();
        } else {
            $firstType = $params[0]->getType();
            $resolved = ($firstType instanceof ReflectionNamedType && $firstType->getName() === Request::class)
                ? $rules($request, $row)
                : $rules($row, $request);
        }

        return is_array($resolved) ? $resolved : [];
    }
}
