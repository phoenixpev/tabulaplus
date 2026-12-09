<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Columns\Column;
use Tabula\Imports\ImportRelationSpec;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Throwable;

/**
 * Fluent column builder for normalized 1:N companion child worksheets (Rel_*).
 */
final class XlsxChildColumn
{
    private string $label;

    /** @var list<string> */
    private array $aliases = [];

    private bool $required = false;

    private bool $nullable = false;

    private mixed $default = null;

    private bool $hasDefault = false;

    /** @var list<mixed>|Closure */
    private array|Closure $rules = [];

    private ?Closure $transformer = null;

    private mixed $example = null;

    private bool $hasExample = false;

    private ?Closure $exportFormatter = null;

    private ?ImportRelationSpec $belongsToSpec = null;

    private ?string $lookupLabelColumn = null;

    private int $lookupLimit = 500;

    /** @var array<array-key, mixed>|Closure|null */
    private array|Closure|null $lookupOptions = null;

    private ?string $lookupOptionsSheetName = null;

    private XlsxLookupSheet|Closure|null $lookupSheet = null;

    private function __construct(
        private readonly string $attribute,
        ?string $label = null,
    ) {
        if (trim($attribute) === '') {
            throw new InvalidArgumentException('XlsxChildColumn attribute must not be empty.');
        }

        $this->label = $label !== null && trim($label) !== '' ? $label : Str::headline($attribute);
    }

    public static function make(string $attribute, ?string $label = null): self
    {
        return new self($attribute, $label);
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    /**
     * @param  list<string>  $aliases
     */
    public function aliases(array $aliases): self
    {
        $this->aliases = array_values(array_map('strval', $aliases));

        return $this;
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;

        return $this;
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function default(mixed $value): self
    {
        $this->default = $value;
        $this->hasDefault = true;

        return $this;
    }

    /**
     * @param  list<mixed>|Closure  $rules
     */
    public function rules(array|Closure $rules): self
    {
        $this->rules = is_array($rules) ? array_values($rules) : $rules;

        return $this;
    }

    public function transform(Closure $callback): self
    {
        $this->transformer = $callback;

        return $this;
    }

    public function example(mixed $value): self
    {
        $this->example = $value;
        $this->hasExample = true;

        return $this;
    }

    public function exportFormat(Closure $formatter): self
    {
        $this->exportFormatter = $formatter;

        return $this;
    }

    /**
     * Foreign-key lookup on the child model; auto-generates a Ref_* dropdown on this child column.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>|Closure  $createDefaults
     */
    public function belongsTo(
        string $modelClass,
        string $lookupColumn = 'id',
        ?string $foreignKey = null,
        bool $createIfMissing = false,
        ?Closure $scope = null,
        array|Closure $createDefaults = [],
        ?string $lookupLabelColumn = null,
        int $lookupLimit = 500,
    ): self {
        $this->belongsToSpec = new ImportRelationSpec(
            kind: ImportRelationSpec::KIND_BELONGS_TO,
            modelClass: $modelClass,
            lookupColumn: $lookupColumn,
            foreignKey: $foreignKey,
            createIfMissing: $createIfMissing,
            scope: $scope,
            createDefaults: $createDefaults,
        );
        $this->lookupLabelColumn = $lookupLabelColumn !== null && trim($lookupLabelColumn) !== ''
            ? trim($lookupLabelColumn)
            : null;
        $this->lookupLimit = max(1, min($lookupLimit, 5000));

        return $this;
    }

    /**
     * @param  array<array-key, mixed>|Closure  $options
     */
    public function lookupOptions(array|Closure $options, ?string $sheetName = null): self
    {
        $this->lookupOptions = $options;
        $this->lookupOptionsSheetName = $sheetName;

        return $this;
    }

    public function lookupSheet(XlsxLookupSheet|Closure $sheet): self
    {
        $this->lookupSheet = $sheet;

        return $this;
    }

    public function getAttribute(): string
    {
        return $this->attribute;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    /**
     * @return list<string>
     */
    public function getAliases(): array
    {
        return $this->aliases;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    public function isNullable(): bool
    {
        return $this->nullable;
    }

    public function hasDefault(): bool
    {
        return $this->hasDefault;
    }

    public function getDefault(): mixed
    {
        return $this->default;
    }

    public function hasDynamicRules(): bool
    {
        return $this->rules instanceof Closure;
    }

    public function getTransformer(): ?Closure
    {
        return $this->transformer;
    }

    public function hasExample(): bool
    {
        return $this->hasExample;
    }

    public function getExample(): mixed
    {
        if ($this->hasExample) {
            return $this->example;
        }

        return $this->hasDefault ? $this->default : '';
    }

    public function getBelongsToSpec(): ?ImportRelationSpec
    {
        return $this->belongsToSpec;
    }

    public function getLookupLabelColumn(): ?string
    {
        return $this->lookupLabelColumn;
    }

    public function getLookupLimit(): int
    {
        return $this->lookupLimit;
    }

    /**
     * @param  array<string, mixed>  $rowData
     * @param  list<string>  $upsertBy
     * @return list<mixed>
     */
    public function buildRules(array $rowData = [], array $upsertBy = []): array
    {
        $resolved = $this->rules instanceof Closure
            ? array_values((array) ($this->rules)($rowData))
            : $this->rules;

        $isUpsertKey = in_array($this->attribute, $upsertBy, true);

        if ($isUpsertKey) {
            $resolved = array_values(array_filter(
                $resolved,
                static function (mixed $rule): bool {
                    if ($rule instanceof Unique) {
                        return false;
                    }

                    if (is_string($rule) && ($rule === 'unique' || str_starts_with($rule, 'unique:'))) {
                        return false;
                    }

                    return true;
                },
            ));
        }

        $hasPresence = false;

        foreach ($resolved as $rule) {
            if ($rule === 'required' || $rule === 'nullable') {
                $hasPresence = true;

                break;
            }
        }

        if ($this->required) {
            $resolved = array_values(array_filter($resolved, static fn (mixed $r): bool => $r !== 'nullable'));

            if (! in_array('required', $resolved, true)) {
                array_unshift($resolved, 'required');
            }
        } elseif (! $hasPresence) {
            array_unshift($resolved, 'nullable');
        }

        return $resolved;
    }

    public function resolveBelongsToForeignKey(Model $childPrototype): ?string
    {
        if ($this->belongsToSpec === null) {
            return null;
        }

        if ($this->belongsToSpec->foreignKey !== null) {
            return $this->belongsToSpec->foreignKey;
        }

        if (str_ends_with($this->attribute, '_id')) {
            return $this->attribute;
        }

        foreach (array_values(array_unique([$this->attribute, Str::camel($this->attribute)])) as $method) {
            if (! Column::isSafeRelationMethod($childPrototype, $method)) {
                continue;
            }

            try {
                $rel = Relation::noConstraints(static fn (): mixed => $childPrototype->newInstance()->{$method}());
            } catch (Throwable) {
                continue;
            }

            if ($rel instanceof BelongsTo) {
                return $rel->getForeignKeyName();
            }
        }

        /** @var class-string<Model> $modelClass */
        $modelClass = $this->belongsToSpec->modelClass;

        return (new $modelClass)->getForeignKey();
    }

    /**
     * @param  array<string, scalar|null>|null  $prefetchedLookupByFk
     */
    public function extractExportValue(
        mixed $child,
        mixed $parent,
        Request $request,
        ?array $prefetchedLookupByFk = null,
        ?string $resolvedForeignKey = null,
    ): mixed {
        $raw = data_get($child, $this->attribute);

        if ($this->belongsToSpec !== null && $child instanceof Model) {
            $fkCol = $resolvedForeignKey ?? $this->resolveBelongsToForeignKey($child);
            $fkVal = $fkCol !== null ? $child->getAttribute($fkCol) : null;
            $fkKey = ScalarNormalizer::toNullableString($fkVal);

            if ($fkKey !== null && $prefetchedLookupByFk !== null && array_key_exists($fkKey, $prefetchedLookupByFk)) {
                $raw = $prefetchedLookupByFk[$fkKey];
            } elseif ($raw === null && $fkCol !== null) {
                $relationGuess = Str::endsWith($fkCol, '_id') ? Str::beforeLast($fkCol, '_id') : null;

                if ($relationGuess !== null && Column::isSafeRelationMethod($child, $relationGuess) && $child->relationLoaded($relationGuess)) {
                    $related = $child->getRelation($relationGuess);

                    if ($related instanceof Model) {
                        $raw = $related->getAttribute($this->belongsToSpec->lookupColumn);
                    }
                }
            }
        }

        if ($this->exportFormatter !== null) {
            $raw = ($this->exportFormatter)($raw, $child, $parent, $request);
        }

        $unwrapped = ScalarNormalizer::enumValue($raw);

        if ($unwrapped === null || is_scalar($unwrapped)) {
            return $unwrapped;
        }

        return ExportValueExtractor::normalize($unwrapped);
    }

    public function resolveLookupSheet(Request $request, bool $requireScopedAutoLookups = false): ?XlsxLookupSheet
    {
        if ($this->lookupSheet !== null) {
            $candidate = $this->lookupSheet instanceof Closure
                ? ($this->lookupSheet)($request)
                : $this->lookupSheet;

            if ($candidate instanceof XlsxLookupSheet) {
                return $candidate->columnKey === $this->attribute
                    ? $candidate
                    : new XlsxLookupSheet(
                        columnKey: $this->attribute,
                        sheetName: $candidate->sheetName,
                        headers: $candidate->headers,
                        rows: $candidate->rows,
                        allowMultiple: false,
                        maxValidationRows: $candidate->maxValidationRows,
                    );
            }
        }

        if ($this->lookupOptions !== null) {
            $options = $this->lookupOptions instanceof Closure
                ? ($this->lookupOptions)($request)
                : $this->lookupOptions;

            if (is_array($options)) {
                $sheetName = $this->lookupOptionsSheetName ?? ('Ref_'.Str::studly($this->attribute));

                return XlsxLookupSheet::make(
                    columnKey: $this->attribute,
                    sheetName: $sheetName,
                    options: $options,
                    allowMultiple: false,
                );
            }
        }

        if ($this->belongsToSpec !== null) {
            if ($requireScopedAutoLookups && $this->belongsToSpec->scope === null) {
                return null;
            }

            /** @var class-string<Model> $modelClass */
            $modelClass = $this->belongsToSpec->modelClass;
            $query = $modelClass::query();

            if ($this->belongsToSpec->scope !== null) {
                $this->invokeScope($this->belongsToSpec->scope, $query, $request);
            }

            $defaultLimit = min(5000, ContainerConfig::int('tabula.exports.xlsx.default_lookup_limit', 500, 1));
            $effectiveLimit = min($this->lookupLimit, $defaultLimit > 0 ? $this->lookupLimit : $defaultLimit);
            $sheetName = 'Ref_'.Str::studly($this->attribute);

            return XlsxLookupSheet::fromQuery(
                columnKey: $this->attribute,
                sheetName: $sheetName,
                query: $query,
                valueColumn: $this->belongsToSpec->lookupColumn,
                labelColumn: $this->lookupLabelColumn,
                allowMultiple: false,
                limit: $effectiveLimit,
            );
        }

        return null;
    }

    private function invokeScope(Closure $scope, mixed $query, Request $request): void
    {
        $params = (new ReflectionFunction($scope))->getParameters();

        if (count($params) <= 1) {
            $scope($query);

            return;
        }

        $secondType = $params[1]->getType();

        if ($secondType instanceof ReflectionNamedType && ! is_a($request, $secondType->getName())) {
            $scope($query);

            return;
        }

        $scope($query, $request);
    }
}
