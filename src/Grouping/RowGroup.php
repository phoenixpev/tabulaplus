<?php

declare(strict_types=1);

namespace Tabula\Grouping;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;
use Tabula\Enums\DateBucket;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use UnitEnum;

/**
 * Declarative server-side row grouping option with optional DateBucket granularity and subtotal support.
 */
class RowGroup
{
    use Macroable;

    protected string $key;

    protected string $label;

    protected string $column;

    protected ?string $jsonPath = null;

    protected ?DateBucket $dateBucket = null;

    /** @var class-string<UnitEnum>|null */
    protected ?string $enumClass = null;

    protected ?Closure $labelResolver = null;

    protected string $direction = 'asc';

    protected bool $isDefault = false;

    protected bool|Closure $authorize = true;

    final protected function __construct(string $key, ?string $label = null, ?string $column = null)
    {
        self::assertValidKey($key);

        $this->key = $key;
        $this->label = $label ?? Str::headline($key);
        $this->column = $column ?? $key;
    }

    public static function make(string $key, ?string $label = null, ?string $column = null): static
    {
        return new static($key, $label, $column);
    }

    public static function date(
        string $column,
        ?string $label = null,
        DateBucket $bucket = DateBucket::Month,
        ?string $key = null,
    ): static {
        $instance = new static($key ?? $column, $label ?? Str::headline($column), $column);
        $instance->dateBucket = $bucket;

        return $instance;
    }

    public function key(string $key): static
    {
        self::assertValidKey($key);

        $this->key = $key;

        return $this;
    }

    private static function assertValidKey(string $key): void
    {
        if (str_contains($key, ',')) {
            throw new InvalidArgumentException("RowGroup key [{$key}] cannot contain commas.");
        }
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function column(string $column): static
    {
        $this->column = $column;

        return $this;
    }

    public function jsonPath(string $path): static
    {
        $normalized = JsonPathSql::toEloquentAttribute($path);
        $this->jsonPath = $normalized;
        $this->column = $normalized;

        return $this;
    }

    /**
     * @param  class-string<UnitEnum>  $enumClass
     */
    public function enum(string $enumClass): static
    {
        $this->enumClass = $enumClass;

        return $this;
    }

    public function labelResolver(Closure $resolver): static
    {
        $this->labelResolver = $resolver;

        return $this;
    }

    public function direction(string $direction = 'asc'): static
    {
        $this->direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';

        return $this;
    }

    public function default(bool $default = true): static
    {
        $this->isDefault = $default;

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

    public function getColumn(): string
    {
        return $this->column;
    }

    public function getJsonPath(): ?string
    {
        return $this->jsonPath;
    }

    public function getDateBucket(): ?DateBucket
    {
        return $this->dateBucket;
    }

    /**
     * @return class-string<UnitEnum>|null
     */
    public function getEnumClass(): ?string
    {
        return $this->enumClass;
    }

    public function getDirection(): string
    {
        return $this->direction;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function formatGroupLabel(mixed $rawKey): string
    {
        $rawKey = ScalarNormalizer::enumValue($rawKey);

        if ($this->labelResolver !== null) {
            return (string) ($this->labelResolver)($rawKey);
        }

        if ($rawKey === null || $rawKey === '') {
            return 'Unassigned';
        }

        $strKey = (string) $rawKey;

        if ($this->dateBucket !== null) {
            return $this->dateBucket->formatLabel($strKey);
        }

        if ($this->enumClass !== null && enum_exists($this->enumClass)) {
            foreach ($this->enumClass::cases() as $case) {
                $caseVal = ScalarNormalizer::toString($case);

                if ($caseVal === $strKey) {
                    return method_exists($case, 'label')
                        ? (string) $case->label()
                        : Str::headline($case->name);
                }
            }
        }

        return Str::headline($strKey);
    }

    /**
     * @return array{key: string, label: string}
     */
    public function toSchema(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
        ];
    }
}
