<?php

declare(strict_types=1);

namespace Tabula\Components;

use Closure;
use Illuminate\Http\Request;

/**
 * Inline custom CellComponent factory without requiring a dedicated subclass.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends CellComponent<TRow>
 */
final class CustomCell extends CellComponent
{
    /** @var array<string, mixed>|Closure */
    private array|Closure $props = [];

    private ?Closure $rowPropsResolver = null;

    private ?Closure $valueSerializer = null;

    /** @var list<ComponentInteraction<TRow>> */
    private array $declaredInteractions = [];

    private ?Closure $interactionsResolver = null;

    private function __construct(
        private readonly string $componentKey,
    ) {}

    public static function for(string $componentKey): self
    {
        return new self($componentKey);
    }

    public function component(): string
    {
        return $this->componentKey;
    }

    /**
     * @param  array<string, mixed>|Closure  $props
     */
    public function props(array|Closure $props): self
    {
        $this->props = $props;

        return $this;
    }

    public function rowPropsUsing(Closure $callback): self
    {
        $this->rowPropsResolver = $callback;

        return $this;
    }

    public function serializeUsing(Closure $callback): self
    {
        $this->valueSerializer = $callback;

        return $this;
    }

    /**
     * @param  ComponentInteraction<TRow>|string  $interaction
     */
    public function interaction(ComponentInteraction|string $interaction, ?Closure $configure = null): self
    {
        if ($interaction instanceof ComponentInteraction) {
            $this->declaredInteractions[] = $interaction;

            return $this;
        }

        $instance = ComponentInteraction::make($interaction);

        if ($configure !== null) {
            $configure($instance);
        }

        $this->declaredInteractions[] = $instance;

        return $this;
    }

    public function interactionsUsing(Closure $callback): self
    {
        $this->interactionsResolver = $callback;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function schemaProps(Request $request): array
    {
        if ($this->props instanceof Closure) {
            $resolved = ($this->props)($request);

            return is_array($resolved) ? $resolved : [];
        }

        return $this->props;
    }

    /**
     * @return array<string, mixed>
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        if ($this->rowPropsResolver === null) {
            return [];
        }

        $resolved = ($this->rowPropsResolver)($row, $value, $request);

        return is_array($resolved) ? $resolved : [];
    }

    public function serializeValue(mixed $value, mixed $row): mixed
    {
        if ($this->valueSerializer !== null) {
            return ($this->valueSerializer)($value, $row);
        }

        return parent::serializeValue($value, $row);
    }

    /**
     * @return list<ComponentInteraction<TRow>>
     */
    public function interactions(): array
    {
        $interactions = $this->interactionsResolver !== null
            ? ($this->interactionsResolver)()
            : $this->declaredInteractions;

        if (! is_array($interactions)) {
            $interactions = $this->declaredInteractions;
        }

        $interactions = array_values($interactions);

        if ($this->columnLabel !== null) {
            foreach ($interactions as $interaction) {
                if ($interaction instanceof ComponentInteraction && $interaction->getAttributeLabel() === null) {
                    $interaction->attributeLabel($this->columnLabel);
                }
            }
        }

        return $interactions;
    }
}
