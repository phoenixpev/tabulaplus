<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Http\Request;
use Tabula\Enums\QuickCreatePosition;

/**
 * Inline quick-create row bar configuration for AbstractTable::quickCreate().
 */
final class QuickCreateConfig
{
    private QuickCreatePosition $position = QuickCreatePosition::Bottom;

    private ?string $triggerLabel = null;

    private bool|Closure $authorize = true;

    private bool $explicitAuthorize = false;

    /** @var list<ActionField> */
    private array $fields = [];

    private ?Closure $createUsing = null;

    private string $refresh = 'table';

    private ?string $message = null;

    public static function make(): self
    {
        return new self;
    }

    public function position(QuickCreatePosition $position): self
    {
        $this->position = $position;

        return $this;
    }

    public function triggerLabel(?string $label): self
    {
        $this->triggerLabel = $label;

        return $this;
    }

    public function authorize(bool|Closure $callback): self
    {
        $this->authorize = $callback;
        $this->explicitAuthorize = true;

        return $this;
    }

    public function hasExplicitAuthorize(): bool
    {
        return $this->explicitAuthorize;
    }

    /**
     * @param  list<ActionField>  $fields
     */
    public function fields(array $fields): self
    {
        $this->fields = array_values($fields);

        return $this;
    }

    public function createUsing(Closure $callback): self
    {
        $this->createUsing = $callback;

        return $this;
    }

    public function refresh(string $mode = 'table'): self
    {
        $this->refresh = in_array($mode, ['row', 'table'], true) ? $mode : 'table';

        return $this;
    }

    public function message(?string $message): self
    {
        $this->message = $message;

        return $this;
    }

    public function isAuthorized(Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        return (bool) ($this->authorize)($request);
    }

    /**
     * @return list<ActionField>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function getCreateUsing(): ?Closure
    {
        return $this->createUsing;
    }

    public function getRefresh(): string
    {
        return $this->refresh;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    /**
     * @return array{
     *     position: string,
     *     trigger_label: string|null,
     *     fields: list<array<string, mixed>>,
     * }|null
     */
    public function toSchema(Request $request): ?array
    {
        if (! $this->isAuthorized($request)) {
            return null;
        }

        return [
            'position' => $this->position->value,
            'trigger_label' => $this->triggerLabel,
            'fields' => array_map(
                static fn (ActionField $field): array => $field->toSchema($request),
                $this->fields,
            ),
        ];
    }
}
