<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Closure;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Enums\RedactionStrategy;

/**
 * Fluent role/policy-based export column redaction profile.
 */
final class ExportRedactionProfile
{
    protected string $name;

    protected ?string $label = null;

    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    protected ?RedactionStrategy $defaultForSensitive = null;

    /** @var array<string, RedactionStrategy|Closure> */
    protected array $columnRules = [];

    protected bool $maskMaskedCells = false;

    protected bool $allowUnmaskingMaskedCells = false;

    protected int $hashLength = 16;

    protected string $placeholder = '[REDACTED]';

    final protected function __construct(string $name)
    {
        $this->name = $name;
    }

    public static function make(string $name): static
    {
        return new self($name);
    }

    public function label(?string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;
        $this->explicitAuthorize = true;

        return $this;
    }

    public function defaultForSensitive(RedactionStrategy $strategy): static
    {
        $this->defaultForSensitive = $strategy;

        return $this;
    }

    public function column(string $key, RedactionStrategy|Closure $strategy): static
    {
        $this->columnRules[$key] = $strategy;

        return $this;
    }

    /**
     * @param  array<string, RedactionStrategy|Closure>  $strategies
     */
    public function columns(array $strategies): static
    {
        foreach ($strategies as $key => $strategy) {
            if (is_string($key) && $key !== '' && ($strategy instanceof RedactionStrategy || $strategy instanceof Closure)) {
                $this->columnRules[$key] = $strategy;
            }
        }

        return $this;
    }

    public function maskMaskedCells(bool $allow = true): static
    {
        $this->maskMaskedCells = $allow;

        return $this;
    }

    public function allowUnmaskingMaskedCells(bool $allow = true): static
    {
        $this->allowUnmaskingMaskedCells = $allow;

        return $this;
    }

    public function hashLength(int $length): static
    {
        $this->hashLength = max(1, min(64, $length));

        return $this;
    }

    public function placeholder(string $placeholder): static
    {
        $this->placeholder = $placeholder !== '' ? $placeholder : '[REDACTED]';

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function hasExplicitAuthorize(): bool
    {
        return $this->explicitAuthorize;
    }

    public function isAuthorized(Request $request): bool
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

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) ($this->authorize)($request->user(), $request);
        }

        return (bool) ($this->authorize)($request);
    }

    public function getDefaultForSensitive(): ?RedactionStrategy
    {
        return $this->defaultForSensitive;
    }

    public function getColumnRule(string $key): RedactionStrategy|Closure|null
    {
        return $this->columnRules[$key] ?? null;
    }

    /**
     * @return array<string, RedactionStrategy|Closure>
     */
    public function getColumnRules(): array
    {
        return $this->columnRules;
    }

    public function getColumnRedactor(string $key): ?Closure
    {
        $rule = $this->columnRules[$key] ?? null;

        return $rule instanceof Closure ? $rule : null;
    }

    public function shouldMaskMaskedCells(): bool
    {
        return $this->maskMaskedCells;
    }

    public function allowsUnmaskingMaskedCells(): bool
    {
        return $this->allowUnmaskingMaskedCells;
    }

    public function getHashLength(): int
    {
        return $this->hashLength;
    }

    public function getPlaceholder(): string
    {
        return $this->placeholder;
    }
}
