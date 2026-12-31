<?php

declare(strict_types=1);

namespace Tabula\Components;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JsonSerializable;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Actions\ActionConfirm;
use Tabula\Columns\Column;
use Tabula\Support\FriendlyValidationMessages;

/**
 * Declares a named, authorized, validated backend interaction on a CellComponent or RowComponent.
 *
 * @template TRow of mixed = Model
 */
final class ComponentInteraction implements JsonSerializable
{
    /** @var array<int|string, mixed>|Closure */
    private array|Closure $rules = [];

    /** @var array<int|string, mixed>|Closure */
    private array|Closure $messages = [];

    /** @var array<string, string>|Closure */
    private array|Closure $attributes = [];

    private ?string $attributeLabel = null;

    private bool|Closure $authorize = true;

    private bool $explicitAuthorize = false;

    private ?string $policyAbility = null;

    private ?Closure $authorizeMany = null;

    private ?ActionConfirm $confirm = null;

    private bool $transactional = true;

    private ?Closure $handler = null;

    /** @var array<string, Closure> */
    private array $undoHandlers = [];

    private function __construct(
        private readonly string $name,
    ) {}

    public static function make(string $name): self
    {
        return new self($name);
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @param  array<int|string, mixed>|Closure  $rules
     */
    public function rules(array|Closure $rules): self
    {
        $this->rules = $rules;

        return $this;
    }

    /**
     * @param  array<int|string, mixed>|Closure  $messages
     */
    public function messages(array|Closure $messages): static
    {
        $this->messages = $messages;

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
    public function attributes(array|Closure $attributes): static
    {
        $this->attributes = $attributes;

        return $this;
    }

    public function attributeLabel(?string $label): static
    {
        $this->attributeLabel = $label !== null && trim($label) !== '' ? trim($label) : null;

        return $this;
    }

    public function getAttributeLabel(): ?string
    {
        return $this->attributeLabel;
    }

    public function authorize(bool|Closure $callback): self
    {
        $this->authorize = $callback;
        $this->explicitAuthorize = true;

        return $this;
    }

    public function explicitAuthorize(bool $explicit = true): self
    {
        $this->explicitAuthorize = $explicit;

        return $this;
    }

    public function hasExplicitAuthorize(): bool
    {
        return $this->explicitAuthorize;
    }

    public function policyAbility(?string $ability): self
    {
        $this->policyAbility = $ability;

        return $this;
    }

    public function getPolicyAbility(): ?string
    {
        return $this->policyAbility;
    }

    public function authorizeMany(Closure $callback): self
    {
        $this->authorizeMany = $callback;

        return $this;
    }

    public function confirm(
        string $title,
        string $message,
        ?string $confirmLabel = null,
        ?string $cancelLabel = null,
    ): self {
        $this->confirm = ActionConfirm::make($title, $message, $confirmLabel, $cancelLabel);

        return $this;
    }

    public function getConfirm(): ?ActionConfirm
    {
        return $this->confirm;
    }

    public function transactional(bool $enabled = true): self
    {
        $this->transactional = $enabled;

        return $this;
    }

    public function isTransactional(): bool
    {
        return $this->transactional;
    }

    public function handle(Closure $callback): self
    {
        $this->handler = $callback;

        return $this;
    }

    public function undo(string $name, Closure $handler): self
    {
        $this->undoHandlers[$name] = $handler;

        return $this;
    }

    public function getUndoHandler(string $name): ?Closure
    {
        return $this->undoHandlers[$name] ?? null;
    }

    public function hasAuthorizeMany(): bool
    {
        return $this->authorizeMany !== null;
    }

    /**
     * Batch-evaluate authorization for a page of rows.
     *
     * @param  Collection<int, TRow>  $rows
     * @return array<string|int, bool>
     */
    public function evaluateAuthorizeMany(Request $request, Collection $rows): array
    {
        if ($this->authorizeMany === null) {
            return [];
        }

        $result = ($this->authorizeMany)($request, $rows);

        return is_array($result) ? $result : [];
    }

    /**
     * Determine whether this interaction is authorized at schema level (without evaluating per-row callbacks).
     */
    public function isAuthorizedForSchema(Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        $reflection = new ReflectionFunction($this->authorize);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) ($this->authorize)();
        }

        $firstType = $params[0]->getType();
        $firstAcceptsRequest = $firstType instanceof ReflectionNamedType
            && ($firstType->getName() === Request::class || is_a($request, $firstType->getName()));

        if (count($params) === 1 && $firstAcceptsRequest) {
            return (bool) ($this->authorize)($request);
        }

        if (count($params) === 2
            && $firstAcceptsRequest
            && $params[1]->isOptional()
            && $params[1]->allowsNull()
        ) {
            return (bool) ($this->authorize)($request, null);
        }

        return true;
    }

    /**
     * Evaluate authorization for a single row (falls back to authorizeMany when only batch callback is set).
     *
     * @param  TRow  $row
     */
    public function isAuthorized(Request $request, mixed $row): bool
    {
        if (is_bool($this->authorize)) {
            if (! $this->authorize) {
                return false;
            }

            if ($this->authorizeMany !== null) {
                return $this->resolveFromBatch($request, $row);
            }

            return true;
        }

        $callback = $this->authorize;
        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) $callback();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) $callback($row, $request);
        }

        if (count($params) === 1 && $firstType instanceof ReflectionNamedType && $firstType->getName() === Request::class) {
            return (bool) $callback($request);
        }

        return (bool) $callback($request, $row);
    }

    /**
     * Resolve Laravel validation rules for the interaction payload.
     *
     * @param  TRow  $row
     * @return array<string, mixed>
     */
    public function resolveRules(mixed $row, Request $request): array
    {
        $rawRules = $this->resolveClosureArray($this->rules, $row, $request);

        if ($rawRules === []) {
            return [];
        }

        if (array_is_list($rawRules)) {
            return ['value' => $rawRules];
        }

        /** @var array<string, mixed> $rawRules */
        return $rawRules;
    }

    /**
     * Resolve custom validation error messages for the interaction payload.
     *
     * @param  TRow  $row
     * @return array<int|string, mixed>
     */
    public function resolveMessages(mixed $row, Request $request): array
    {
        return $this->resolveClosureArray($this->messages, $row, $request);
    }

    /**
     * Resolve custom attribute labels for the interaction payload.
     *
     * @param  TRow  $row
     * @return array<string, string>
     */
    public function resolveAttributes(mixed $row, Request $request): array
    {
        $resolved = $this->resolveClosureArray($this->attributes, $row, $request);
        $normalized = [];

        foreach ($resolved as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Validate the interaction payload, returning validated input or throwing ValidationException.
     *
     * @param  array<string, mixed>  $payload
     * @param  TRow  $row
     * @param  list<string>|null  $validateOnly
     * @return array<string, mixed>
     */
    public function validatePayload(
        array $payload,
        mixed $row,
        Request $request,
        ?array $validateOnly = null,
        ?string $defaultAttributeLabel = null,
    ): array {
        $rules = $this->resolveRules($row, $request);

        if ($rules === []) {
            return $payload;
        }

        $effectiveLabel = $this->attributeLabel ?? $defaultAttributeLabel;
        $attributes = $this->resolveAttributes($row, $request);

        if ($effectiveLabel !== null && trim($effectiveLabel) !== '') {
            $attributes = ['value' => trim($effectiveLabel), ...$attributes];
        }

        $messages = FriendlyValidationMessages::forRules(
            $rules,
            $this->resolveMessages($row, $request),
            $attributes,
        );

        $validator = Validator::make($payload, $rules, $messages, $attributes);

        if ($validator->fails()) {
            if ($validateOnly !== null && $validateOnly !== []) {
                $matchingErrors = [];

                foreach ($validator->errors()->messages() as $field => $messages) {
                    $normalizedField = str_starts_with($field, 'payload.') ? substr($field, 8) : $field;

                    if (in_array($field, $validateOnly, true) || in_array($normalizedField, $validateOnly, true)) {
                        $matchingErrors[$field] = $messages;
                    }
                }

                if ($matchingErrors === []) {
                    return $payload;
                }

                throw ValidationException::withMessages($matchingErrors);
            }

            throw new ValidationException($validator);
        }

        /** @var array<string, mixed> $validated */
        $validated = $validator->validated();

        return array_merge($payload, $validated);
    }

    /**
     * Execute the interaction handler against the resolved row.
     *
     * @param  TRow  $row
     * @param  array<string, mixed>  $payload
     * @param  Column<TRow>|null  $column
     */
    public function execute(mixed $row, array $payload, Request $request, ?Column $column = null): ComponentInteractionResult
    {
        if ($this->handler === null) {
            return ComponentInteractionResult::none();
        }

        $result = ($this->handler)($row, $payload, $request, $column);

        if ($result instanceof ComponentInteractionResult) {
            return $result;
        }

        $fresh = $row instanceof Model ? ($row->fresh() ?? $row) : $row;

        return ComponentInteractionResult::updated($fresh);
    }

    /**
     * @return array{name: string, confirm: array<string, string>|null}
     */
    public function toSchema(): array
    {
        return [
            'name' => $this->name,
            'confirm' => $this->confirm?->toArray(),
        ];
    }

    /**
     * @return array{name: string, confirm: array<string, string>|null}
     */
    public function jsonSerialize(): array
    {
        return $this->toSchema();
    }

    /**
     * @param  TRow  $row
     */
    private function resolveFromBatch(Request $request, mixed $row): bool
    {
        /** @var Collection<int, TRow> $collection */
        $collection = new Collection([$row]);
        $map = $this->evaluateAuthorizeMany($request, $collection);

        if ($row instanceof Model) {
            $key = $row->getKey();

            if ($key !== null && array_key_exists($key, $map)) {
                return (bool) $map[$key];
            }
        }

        return (bool) reset($map);
    }

    /**
     * @param  array<int|string, mixed>|Closure  $source
     * @param  TRow  $row
     * @return array<int|string, mixed>
     */
    private function resolveClosureArray(array|Closure $source, mixed $row, Request $request): array
    {
        if (! $source instanceof Closure) {
            return $source;
        }

        $reflection = new ReflectionFunction($source);
        $params = $reflection->getParameters();

        if ($params === []) {
            $resolved = $source();
        } else {
            $firstType = $params[0]->getType();
            $isRequestFirst = $firstType instanceof ReflectionNamedType
                && ($firstType->getName() === Request::class || is_subclass_of($firstType->getName(), Request::class));

            $resolved = $isRequestFirst
                ? $source($request, $row)
                : $source($row, $request);
        }

        return is_array($resolved) ? $resolved : [];
    }
}
