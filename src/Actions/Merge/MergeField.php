<?php

declare(strict_types=1);

namespace Tabula\Actions\Merge;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Support\ScalarNormalizer;
use Throwable;
use Traversable;

/**
 * Allowlisted mergeable field configuration with strategy resolution, authorization, and Laravel validation rules.
 */
final class MergeField
{
    /** @var list<string> */
    private const array PROTOTYPE_POLLUTION_KEYS = ['__proto__', 'constructor', 'prototype'];

    private string $label;

    private ?string $columnName = null;

    private MergeFieldStrategy $strategy = MergeFieldStrategy::Pick;

    private string $separator = "\n\n";

    private ?Closure $customResolver = null;

    private bool $allowCustomInput = false;

    /** @var list<mixed> */
    private array $rules = [];

    private ?Closure $authorizeCallback = null;

    private bool $allowMasked = false;

    private bool $nullable = true;

    private function __construct(
        private readonly string $name,
        ?string $label = null,
    ) {
        if ($name === '' || in_array($name, self::PROTOTYPE_POLLUTION_KEYS, true)) {
            throw new InvalidArgumentException("Invalid merge field name [{$name}].");
        }

        $this->label = $label ?? Str::headline($name);
    }

    public static function make(string $name, ?string $label = null): self
    {
        return new self($name, $label);
    }

    public function column(?string $column): self
    {
        if ($column !== null) {
            if ($column === '' || in_array($column, self::PROTOTYPE_POLLUTION_KEYS, true)) {
                throw new InvalidArgumentException("Invalid merge field column [{$column}].");
            }
        }

        $this->columnName = $column;

        return $this;
    }

    public function strategy(MergeFieldStrategy|string $strategy): self
    {
        $this->strategy = is_string($strategy) ? MergeFieldStrategy::from($strategy) : $strategy;

        return $this;
    }

    public function separator(string $separator = "\n\n"): self
    {
        $this->separator = $separator;

        return $this;
    }

    public function resolveUsing(Closure $resolver): self
    {
        $this->strategy = MergeFieldStrategy::Custom;
        $this->customResolver = $resolver;

        return $this;
    }

    public function allowCustomInput(bool $enabled = true): self
    {
        $this->allowCustomInput = $enabled;

        return $this;
    }

    /**
     * @param  list<mixed>|string  $rules
     */
    public function rules(array|string $rules): self
    {
        if (is_string($rules)) {
            $this->rules = array_values(array_filter(
                explode('|', $rules),
                static fn (string $part): bool => $part !== '',
            ));

            return $this;
        }

        $this->rules = array_values($rules);

        return $this;
    }

    public function authorize(Closure $callback): self
    {
        $this->authorizeCallback = $callback;

        return $this;
    }

    public function allowMasked(bool $enabled = true): self
    {
        $this->allowMasked = $enabled;

        return $this;
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getColumn(): string
    {
        return $this->columnName ?? $this->name;
    }

    public function getStrategy(): MergeFieldStrategy
    {
        return $this->strategy;
    }

    public function getSeparator(): string
    {
        return $this->separator;
    }

    public function getCustomResolver(): ?Closure
    {
        return $this->customResolver;
    }

    public function allowsCustomInput(): bool
    {
        return $this->allowCustomInput;
    }

    /**
     * @return list<mixed>
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    public function hasAuthorizeCallback(): bool
    {
        return $this->authorizeCallback !== null;
    }

    public function allowsMasked(): bool
    {
        return $this->allowMasked;
    }

    public function isNullable(): bool
    {
        return $this->nullable;
    }

    public function isAuthorizedFor(Request $request, Model $model): bool
    {
        if ($this->authorizeCallback === null) {
            return true;
        }

        $fn = $this->authorizeCallback;
        $reflection = new ReflectionFunction($fn);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) $fn();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType) {
            $firstName = $firstType->getName();

            if ($firstName === Request::class || is_a($request, $firstName)) {
                return count($params) === 1 ? (bool) $fn($request) : (bool) $fn($request, $model);
            }

            if (is_a($model, $firstName) || is_subclass_of($firstName, Model::class)) {
                return count($params) === 1 ? (bool) $fn($model) : (bool) $fn($model, $request);
            }
        }

        return count($params) === 1 ? (bool) $fn($request) : (bool) $fn($request, $model);
    }

    public function extractRawValue(Model $model): mixed
    {
        $col = $this->getColumn();

        if (str_contains($col, '->')) {
            return data_get($model, str_replace('->', '.', $col));
        }

        return $model->getAttribute($col);
    }

    /**
     * Resolve the default winning value for this field according to its configured MergeFieldStrategy.
     *
     * @param  EloquentCollection<int, Model>  $duplicates
     * @param  array<string, mixed>  $rawValuesByRowKey  Ordered with master first, then duplicates in selection order
     */
    public function resolveDefaultValue(
        Model $master,
        EloquentCollection $duplicates,
        array $rawValuesByRowKey,
        Request $request,
    ): mixed {
        if ($rawValuesByRowKey === []) {
            $orderedValues = [$this->extractRawValue($master)];

            foreach ($duplicates as $duplicate) {
                $orderedValues[] = $this->extractRawValue($duplicate);
            }
        } else {
            $orderedValues = array_values($rawValuesByRowKey);
        }

        return match ($this->strategy) {
            MergeFieldStrategy::Pick => $orderedValues[0] ?? $this->extractRawValue($master),
            MergeFieldStrategy::ConcatUnique => $this->resolveConcatUnique($orderedValues),
            MergeFieldStrategy::Max => $this->resolveExtreme($orderedValues, pickMax: true),
            MergeFieldStrategy::Min => $this->resolveExtreme($orderedValues, pickMax: false),
            MergeFieldStrategy::Custom => $this->customResolver !== null
                ? ($this->customResolver)($master, $duplicates, $rawValuesByRowKey, $request)
                : ($orderedValues[0] ?? $this->extractRawValue($master)),
        };
    }

    /**
     * @param  list<mixed>  $orderedValues
     */
    private function resolveConcatUnique(array $orderedValues): mixed
    {
        $isArrayMode = false;

        foreach ($orderedValues as $value) {
            if (is_array($value) || $value instanceof Traversable) {
                $isArrayMode = true;

                break;
            }
        }

        if ($isArrayMode) {
            $result = [];
            $seenAssoc = [];
            $sawEmptyArray = false;

            foreach ($orderedValues as $value) {
                if ($value === null || $value === '') {
                    continue;
                }

                if ($value === []) {
                    $sawEmptyArray = true;

                    continue;
                }

                $items = is_array($value)
                    ? $value
                    : ($value instanceof Traversable ? iterator_to_array($value, false) : [$value]);

                foreach ($items as $item) {
                    if ($item === null || $item === '') {
                        continue;
                    }

                    if (is_array($item)) {
                        if (array_is_list($item)) {
                            foreach ($item as $nested) {
                                if ($nested !== null && $nested !== '' && ! in_array($nested, $result, true)) {
                                    $result[] = $nested;
                                }
                            }
                        } else {
                            $signature = json_encode($item, JSON_THROW_ON_ERROR);

                            if (! isset($seenAssoc[$signature])) {
                                $seenAssoc[$signature] = true;
                                $result[] = $item;
                            }
                        }

                        continue;
                    }

                    if (! in_array($item, $result, true)) {
                        $result[] = $item;
                    }
                }
            }

            if ($result === [] && ! $sawEmptyArray && $this->nullable) {
                return null;
            }

            return $result;
        }

        $segments = [];
        $seenStrings = [];

        foreach ($orderedValues as $value) {
            if ($value === null || $value === '') {
                continue;
            }

            if ($value instanceof DateTimeInterface) {
                $str = CarbonImmutable::instance($value)->utc()->toIso8601String();
            } elseif (is_bool($value)) {
                $str = $value ? 'true' : 'false';
            } else {
                $str = ScalarNormalizer::toString($value);
            }

            if ($str === '') {
                continue;
            }

            $parts = ($this->separator !== '' && str_contains($str, $this->separator))
                ? explode($this->separator, $str)
                : [$str];

            foreach ($parts as $part) {
                $trimmed = trim($part);

                if ($trimmed === '' || isset($seenStrings[$trimmed])) {
                    continue;
                }

                $seenStrings[$trimmed] = true;
                $segments[] = $trimmed;
            }
        }

        if ($segments === []) {
            return $this->nullable ? null : '';
        }

        return implode($this->separator, $segments);
    }

    /**
     * @param  list<mixed>  $orderedValues
     */
    private function resolveExtreme(array $orderedValues, bool $pickMax): mixed
    {
        $bestKind = null;
        $bestComparable = null;
        $bestRaw = null;

        foreach ($orderedValues as $value) {
            $parsed = $this->parseComparableValue($value);

            if ($parsed === null) {
                continue;
            }

            if ($bestKind === null) {
                $bestKind = $parsed['kind'];
                $bestComparable = $parsed['comparable'];
                $bestRaw = $value;

                continue;
            }

            if ($parsed['kind'] !== $bestKind) {
                continue;
            }

            if ($bestKind === 'num') {
                /** @var float $candNum */
                $candNum = $parsed['comparable'];
                /** @var float $bestNum */
                $bestNum = $bestComparable;

                if ($pickMax ? ($candNum > $bestNum) : ($candNum < $bestNum)) {
                    $bestComparable = $candNum;
                    $bestRaw = $value;
                }
            } elseif ($bestKind === 'date') {
                /** @var CarbonImmutable $candDate */
                $candDate = $parsed['comparable'];
                /** @var CarbonImmutable $bestDate */
                $bestDate = $bestComparable;

                if ($pickMax ? $candDate->gt($bestDate) : $candDate->lt($bestDate)) {
                    $bestComparable = $candDate;
                    $bestRaw = $value;
                }
            }
        }

        return $bestRaw;
    }

    /**
     * @return array{kind: 'num'|'date', comparable: float|CarbonImmutable}|null
     */
    private function parseComparableValue(mixed $value): ?array
    {
        if ($value === null || $value === '' || is_bool($value) || is_array($value)) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return [
                'kind' => 'date',
                'comparable' => CarbonImmutable::instance($value)->utc(),
            ];
        }

        if (is_int($value) || is_float($value) || is_numeric($value)) {
            return [
                'kind' => 'num',
                'comparable' => (float) $value,
            ];
        }

        if (is_string($value) && preg_match('/\d/', $value) === 1) {
            try {
                return [
                    'kind' => 'date',
                    'comparable' => CarbonImmutable::parse($value, 'UTC')->utc(),
                ];
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }
}
