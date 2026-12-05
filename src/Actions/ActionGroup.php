<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Http\Request;
use Tabula\Enums\ActionVariant;

/**
 * Groups related header, row, or bulk actions into a menu, auto-hiding when all children are unauthorized.
 */
final class ActionGroup
{
    private ?string $icon = null;

    private ActionVariant $variant = ActionVariant::Default;

    private bool|Closure $authorize = true;

    /**
     * @param  list<Action<mixed>>  $actions
     */
    private function __construct(
        private readonly string $key,
        private readonly string $label,
        private array $actions = [],
    ) {}

    /**
     * @param  list<Action<mixed>>  $actions
     */
    public static function make(string $key, string $label, array $actions = []): self
    {
        return new self($key, $label, array_values($actions));
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function icon(?string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    public function variant(ActionVariant $variant): self
    {
        $this->variant = $variant;

        return $this;
    }

    public function authorize(bool|Closure $callback): self
    {
        $this->authorize = $callback;

        return $this;
    }

    /**
     * @param  list<Action<mixed>>  $actions
     */
    public function actions(array $actions): self
    {
        $this->actions = array_values($actions);

        return $this;
    }

    /**
     * @return list<Action<mixed>>
     */
    public function getActions(): array
    {
        return $this->actions;
    }

    public function isAuthorized(Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        return (bool) ($this->authorize)($request);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function toSchema(Request $request, bool $forBulk = false): ?array
    {
        if (! $this->isAuthorized($request)) {
            return null;
        }

        $childSchemas = [];

        foreach ($this->actions as $action) {
            if ($action->isAuthorizedForSchema($request)) {
                $childSchemas[] = $action->toSchema($request, $forBulk);
            }
        }

        if ($childSchemas === []) {
            return null;
        }

        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => 'group',
            'icon' => $this->icon,
            'variant' => $this->variant->value,
            'confirm' => null,
            'fields' => [],
            'actions' => $childSchemas,
        ];
    }

    /**
     * Flatten an array of Actions and ActionGroups into a flat list of Action instances.
     *
     * @param  list<Action<mixed>|ActionGroup>  $items
     * @return list<Action<mixed>>
     */
    public static function flatten(array $items): array
    {
        $flat = [];

        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                foreach ($item->getActions() as $child) {
                    $flat[] = $child;
                }

                continue;
            }

            if ($item instanceof Action) {
                $flat[] = $item;
            }
        }

        return $flat;
    }
}
