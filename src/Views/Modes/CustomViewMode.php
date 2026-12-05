<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\Query\TableQueryContext;

/**
 * Inline factory view mode for arbitrary consumer-registered Vue layout components.
 */
class CustomViewMode extends TableViewMode
{
    protected string $modeKey;

    protected string $modeLabel;

    protected string $modeComponent;

    protected ?string $modeIcon = null;

    /** @var array<string, mixed> */
    protected array $props = [];

    protected ?Closure $modifyQueryCallback = null;

    final protected function __construct(string $key, ?string $label = null)
    {
        $this->modeKey = $key;
        $this->modeLabel = $label ?? Str::headline($key);
        $this->modeComponent = 'app:view-'.Str::kebab($key);
    }

    public static function make(string $key, ?string $label = null): static
    {
        return new static($key, $label);
    }

    public function key(): string
    {
        return $this->modeKey;
    }

    public function label(?string $label = null): string|static
    {
        if (func_num_args() === 0) {
            return $this->modeLabel;
        }

        $this->modeLabel = $label ?? Str::headline($this->modeKey);

        return $this;
    }

    public function component(?string $component = null): string|static
    {
        if (func_num_args() === 0) {
            return $this->modeComponent;
        }

        if ($component !== null && $component !== '') {
            $this->modeComponent = $component;
        }

        return $this;
    }

    public function icon(?string $icon = null): string|static|null
    {
        if (func_num_args() === 0) {
            return $this->customIcon ?? $this->modeIcon;
        }

        $this->modeIcon = $icon;
        $this->customIcon = $icon;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $props
     */
    public function props(array $props): static
    {
        $this->props = array_merge($this->props, $props);

        return $this;
    }

    public function modifyQueryUsing(Closure $callback): static
    {
        $this->modifyQueryCallback = $callback;

        return $this;
    }

    public function schemaProps(Request $request): array
    {
        return $this->props;
    }

    public function modifyQuery(TableQueryContext $context): void
    {
        if ($this->modifyQueryCallback !== null) {
            ($this->modifyQueryCallback)($context);
        }
    }
}
