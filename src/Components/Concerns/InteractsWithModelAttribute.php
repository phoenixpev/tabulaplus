<?php

declare(strict_types=1);

namespace Tabula\Components\Concerns;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Columns\Column;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Security\PolicyResolver;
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
        return $this->allowRelationSave && $this->saveRelationPath !== null;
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
     * @param  list<mixed>|Closure  $defaultRules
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

            if ($this->rules === null) {
                return ['value' => $base];
            }

            $custom = $this->resolveCustomRules($this->rules, $row, $request);

            if (! array_is_list($custom)) {
                return $custom;
            }

            $hasExplicitPresence = false;

            foreach ($custom as $rule) {
                if ($rule === 'required' || $rule === 'nullable') {
                    $hasExplicitPresence = true;

                    break;
                }
            }

            if ($hasExplicitPresence) {
                $presence = array_values(array_filter(
                    $custom,
                    static fn (mixed $rule): bool => $rule === 'required' || $rule === 'nullable',
                ));
                $restCustom = array_values(array_filter(
                    $custom,
                    static fn (mixed $rule): bool => $rule !== 'required' && $rule !== 'nullable',
                ));
                $base = array_values(array_filter(
                    $base,
                    static fn (mixed $rule): bool => $rule !== 'required'
                        && $rule !== 'nullable'
                        && ! (is_string($rule) && in_array($rule, $restCustom, true)),
                ));

                return ['value' => array_values(array_merge($presence, $base, $restCustom))];
            }

            return ['value' => array_values(array_merge($base, $custom))];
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
                $relationTarget = $this->resolveSaveRelationTarget($column);

                if ($relationTarget !== null) {
                    $related = Column::resolveRelatedModel($row, $relationTarget['relation'], throwOnInvalid: true);
                    $config = $request->attributes->get('tabula.config');

                    if ($config instanceof TableConfig && $config->usesPolicy() && ! $this->explicitAuthorize) {
                        if (! PolicyResolver::allowsRelatedModel($request, $config, 'update', $related, $row::class)) {
                            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
                        }
                    }

                    $related->forceFill([$relationTarget['attribute'] => $value])->save();
                    $relationsToReload = $this->collectReloadRelations($row, $column, [$relationTarget['relation']]);
                    $fresh = $row->fresh($relationsToReload) ?? $row->load($relationsToReload);

                    return ComponentInteractionResult::updated($fresh);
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
