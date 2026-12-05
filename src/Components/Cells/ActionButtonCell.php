<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Closure;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Components\CellComponent;
use Tabula\Components\ComponentInteraction;
use Tabula\Enums\ActionVariant;

/**
 * Inline cell button component ("tabula:action-button") exposing a "trigger" interaction.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends CellComponent<TRow>
 */
class ActionButtonCell extends CellComponent
{
    protected string|Closure $label = '';

    protected ?string $icon = null;

    protected ActionVariant $variant = ActionVariant::Secondary;

    protected ?string $fallbackText = null;

    protected ?Closure $hiddenWhen = null;

    /** @var array{title: string, message: string, confirm_label: string|null, cancel_label: string|null}|null */
    protected ?array $confirmConfig = null;

    protected bool|Closure $authorize = true;

    protected ?Closure $authorizeMany = null;

    protected bool $transactional = true;

    protected ?Closure $handler = null;

    /** @var array<string, Closure> */
    protected array $undoHandlers = [];

    public function component(): string
    {
        return 'tabula:action-button';
    }

    public function label(string|Closure $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function icon(?string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function variant(ActionVariant $variant = ActionVariant::Secondary): static
    {
        $this->variant = $variant;

        return $this;
    }

    public function fallbackText(?string $text): static
    {
        $this->fallbackText = $text;

        return $this;
    }

    public function hiddenWhen(Closure $predicate): static
    {
        $this->hiddenWhen = $predicate;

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

    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;

        return $this;
    }

    public function authorizeMany(Closure $callback): static
    {
        $this->authorizeMany = $callback;

        return $this;
    }

    public function transactional(bool $enabled = true): static
    {
        $this->transactional = $enabled;

        return $this;
    }

    public function handle(Closure $callback): static
    {
        $this->handler = $callback;

        return $this;
    }

    public function undo(string $name, Closure $handler): static
    {
        $this->undoHandlers[$name] = $handler;

        return $this;
    }

    /**
     * @return array{label: string, icon: string|null, variant: string, fallback_text: string|null}
     */
    public function schemaProps(Request $request): array
    {
        return [
            'label' => is_string($this->label) ? $this->label : '',
            'icon' => $this->icon,
            'variant' => $this->variant->value,
            'fallback_text' => $this->fallbackText,
        ];
    }

    /**
     * @return array{label?: string, hidden?: bool}
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        $props = [];

        if ($this->label instanceof Closure) {
            $resolved = ($this->label)($row, $value, $request);

            if (is_string($resolved)) {
                $props['label'] = $resolved;
            }
        }

        if ($this->hiddenWhen !== null) {
            $props['hidden'] = (bool) ($this->hiddenWhen)($row, $value, $request);
        }

        return $props;
    }

    /**
     * @return list<ComponentInteraction<TRow>>
     */
    public function interactions(): array
    {
        $interaction = ComponentInteraction::make('trigger')
            ->transactional($this->transactional);

        if ($this->hiddenWhen !== null) {
            $hiddenPred = $this->hiddenWhen;
            $baseAuth = $this->authorize;

            $interaction->authorize(function (Request $request, mixed $row) use ($hiddenPred, $baseAuth): bool {
                if ($hiddenPred($row, null, $request)) {
                    return false;
                }

                return $this->evaluateAuth($baseAuth, $request, $row);
            });
        } else {
            $interaction->authorize($this->authorize);
        }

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

        if ($this->handler !== null) {
            $interaction->handle($this->handler);
        }

        foreach ($this->undoHandlers as $undoName => $undoHandler) {
            $interaction->undo($undoName, $undoHandler);
        }

        return [$interaction];
    }

    private function evaluateAuth(bool|Closure $auth, Request $request, mixed $row): bool
    {
        if (is_bool($auth)) {
            return $auth;
        }

        $reflection = new ReflectionFunction($auth);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) $auth();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) $auth($row, $request);
        }

        if (count($params) === 1 && $firstType instanceof ReflectionNamedType && $firstType->getName() === Request::class) {
            return (bool) $auth($request);
        }

        return (bool) $auth($request, $row);
    }
}
