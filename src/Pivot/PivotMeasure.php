<?php

declare(strict_types=1);

namespace Tabula\Pivot;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;
use Tabula\Enums\Aggregate;
use Tabula\Support\JsonPathSql;

/**
 * Declarative aggregate measure specification for PivotView cross-tab matrices.
 */
class PivotMeasure
{
    use Macroable;

    /** @var list<string> */
    private const array VALID_FORMATS = ['number', 'money', 'percent'];

    protected string $key;

    protected string $label;

    protected ?string $column = null;

    protected ?string $jsonPath = null;

    protected Aggregate $aggregate = Aggregate::Count;

    protected string $format = 'number';

    protected ?string $currency = null;

    protected ?string $currencyColumn = null;

    protected bool $inCents = true;

    protected int $decimals = 2;

    protected bool|Closure $authorize = true;

    final protected function __construct(string $key, ?string $label = null)
    {
        self::assertValidKey($key);

        $this->key = $key;
        $this->label = $label ?? Str::headline($key);
    }

    public static function make(string $key, ?string $label = null): static
    {
        return new static($key, $label);
    }

    public static function sum(string $key, string $column, ?string $label = null): static
    {
        return (new static($key, $label))
            ->column($column)
            ->aggregate(Aggregate::Sum);
    }

    public static function avg(string $key, string $column, ?string $label = null): static
    {
        return (new static($key, $label))
            ->column($column)
            ->aggregate(Aggregate::Avg);
    }

    public static function min(string $key, string $column, ?string $label = null): static
    {
        return (new static($key, $label))
            ->column($column)
            ->aggregate(Aggregate::Min);
    }

    public static function max(string $key, string $column, ?string $label = null): static
    {
        return (new static($key, $label))
            ->column($column)
            ->aggregate(Aggregate::Max);
    }

    public static function count(string $key = 'count', ?string $column = null, ?string $label = null): static
    {
        return (new static($key, $label))
            ->column($column)
            ->aggregate(Aggregate::Count);
    }

    public function column(?string $column): static
    {
        $normalized = $column !== null && trim($column) !== '' ? trim($column) : null;
        $this->column = $normalized;
        $this->jsonPath = null;

        return $this;
    }

    public function jsonPath(string $path): static
    {
        $normalized = JsonPathSql::toEloquentAttribute($path);
        $this->jsonPath = $normalized;
        $this->column = $normalized;

        return $this;
    }

    public function aggregate(Aggregate $aggregate): static
    {
        $this->aggregate = $aggregate;

        return $this;
    }

    public function format(string $format): static
    {
        $normalized = strtolower(trim($format));

        if (! in_array($normalized, self::VALID_FORMATS, true)) {
            throw new InvalidArgumentException("Invalid PivotMeasure format [{$format}]. Expected number, money, or percent.");
        }

        $this->format = $normalized;

        return $this;
    }

    public function currency(?string $currency): static
    {
        $trimmed = $currency !== null ? trim($currency) : '';
        $this->currency = $trimmed !== '' ? strtoupper($trimmed) : null;

        return $this;
    }

    public function currencyColumn(?string $column): static
    {
        $trimmed = $column !== null ? trim($column) : '';
        $this->currencyColumn = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function inCents(bool $inCents = true): static
    {
        $this->inCents = $inCents;

        return $this;
    }

    public function decimals(int $decimals = 2): static
    {
        $this->decimals = max(0, min(6, $decimals));

        return $this;
    }

    public function authorize(bool|Closure $condition): static
    {
        $this->authorize = $condition;

        return $this;
    }

    public function isAuthorized(Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        return (bool) ($this->authorize)($request);
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getColumn(): ?string
    {
        return $this->column;
    }

    public function getJsonPath(): ?string
    {
        return $this->jsonPath;
    }

    public function getAggregate(): Aggregate
    {
        return $this->aggregate;
    }

    public function getFormat(): string
    {
        return $this->format;
    }

    public function getCurrency(): ?string
    {
        return $this->currency;
    }

    public function getCurrencyColumn(): ?string
    {
        return $this->currencyColumn;
    }

    public function isInCents(): bool
    {
        return $this->inCents;
    }

    public function getDecimals(): int
    {
        return $this->decimals;
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     aggregate: string,
     *     format: string,
     *     currency: string|null,
     *     in_cents: bool,
     *     decimals: int,
     * }
     */
    public function toSchema(?string $effectiveCurrency = null): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'aggregate' => $this->aggregate->value,
            'format' => $this->format,
            'currency' => $effectiveCurrency ?? $this->currency,
            'in_cents' => $this->inCents,
            'decimals' => $this->decimals,
        ];
    }

    private static function assertValidKey(string $key): void
    {
        if ($key === '' || str_contains($key, ',')) {
            throw new InvalidArgumentException("PivotMeasure key [{$key}] must be non-empty and cannot contain commas.");
        }
    }
}
