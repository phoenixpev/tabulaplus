<?php

declare(strict_types=1);

namespace Tabula\Actions;

use BadMethodCallException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\Enums\ActionVariant;

/**
 * Groups related header, row, or bulk actions into a menu, auto-hiding when all children are unauthorized.
 *
 * @method static static ellipsis(string $key = 'more', array<int, Action<mixed>> $actions = [])
 * @method static ellipsis(bool $enabled = true)
 */
final class ActionGroup
{
    private ?string $icon = null;

    private ActionVariant $variant = ActionVariant::Default;

    private bool|Closure $authorize = true;

    private string $triggerStyle = 'button';

    private bool $iconOnly = false;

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

    /**
     * @param  array<int|string, mixed>  $arguments
     */
    public static function __callStatic(string $name, array $arguments): mixed
    {
        if ($name === 'ellipsis') {
            return self::makeEllipsis(...$arguments);
        }

        throw new BadMethodCallException(sprintf('Call to undefined static method %s::%s().', self::class, $name));
    }

    /**
     * @param  array<int|string, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        if ($name === 'ellipsis') {
            return $this->setEllipsis(...$arguments);
        }

        throw new BadMethodCallException(sprintf('Call to undefined method %s::%s().', self::class, $name));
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

    public function iconOnly(bool $enabled = true): static
    {
        $this->iconOnly = $enabled;

        return $this;
    }

    public function getTriggerStyle(): string
    {
        return $this->triggerStyle;
    }

    public function isIconOnly(): bool
    {
        return $this->iconOnly;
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
            'trigger_style' => $this->triggerStyle,
            'icon_only' => $this->iconOnly,
            'confirm' => null,
            'fields' => [],
            'actions' => $childSchemas,
        ];
    }

    /**
     * @param  list<Action<mixed>>  $actions
     */
    private static function makeEllipsis(string $key = 'more', array $actions = []): static
    {
        $group = new self($key, Str::headline($key), array_values($actions));
        $group->triggerStyle = 'ellipsis';
        $group->iconOnly = true;

        return $group;
    }

    private function setEllipsis(bool $enabled = true): static
    {
        $this->triggerStyle = $enabled ? 'ellipsis' : 'button';

        return $this;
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
