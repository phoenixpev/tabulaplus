<?php

declare(strict_types=1);

namespace Tabula\Components\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Columns\Column;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;

/**
 * Shared interaction configuration and default model-attribute persistence for built-in editable cells.
 */
trait InteractsWithModelAttribute
{
    /** @var array<int|string, mixed>|Closure|null */
    protected array|Closure|null $rules = null;

    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    protected ?Closure $authorizeMany = null;

    /** @var array{title: string, message: string, confirm_label: string|null, cancel_label: string|null}|null */
    protected ?array $confirmConfig = null;

    protected ?Closure $saveUsing = null;

    protected bool $transactional = true;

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
                $base = array_values(array_filter(
                    $base,
                    static fn (mixed $rule): bool => $rule !== 'required' && $rule !== 'nullable',
                ));
            }

            return ['value' => array_values(array_merge($base, $custom))];
        });

        $interaction->handle(function (mixed $row, array $payload, Request $request, ?Column $column) use ($valueCoercer): ComponentInteractionResult {
            $rawValue = $payload['value'] ?? null;
            $value = $valueCoercer !== null ? $valueCoercer($rawValue, $row, $request) : $rawValue;

            if ($this->saveUsing !== null) {
                $result = ($this->saveUsing)($row, $value, $request, $column);

                if ($result instanceof ComponentInteractionResult) {
                    return $result;
                }

                $fresh = $row instanceof Model ? ($row->fresh() ?? $row) : $row;

                return ComponentInteractionResult::updated($fresh);
            }

            if ($row instanceof Model && $column !== null) {
                $targetAttribute = $column->hasJsonPath()
                    ? str_replace('.', '->', (string) $column->getJsonPath())
                    : $column->getAttribute();
                $row->forceFill([$targetAttribute => $value])->save();
                $fresh = $row->fresh() ?? $row;

                return ComponentInteractionResult::updated($fresh);
            }

            return ComponentInteractionResult::updated($row);
        });

        return $interaction;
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
