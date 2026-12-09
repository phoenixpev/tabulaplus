<?php

declare(strict_types=1);

namespace Tabula\Imports;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Tabula\Exports\XlsxMatrixConfig;
use Tabula\Exports\XlsxSlotConfig;
use Tabula\Support\JsonPathSql;

/**
 * Declarative column specification for schema-driven CSV/XLSX imports.
 */
class ImportColumn
{
    protected string $label;

    /** @var list<string> */
    protected array $aliases = [];

    protected bool $required = false;

    protected bool $nullable = false;

    protected mixed $default = null;

    protected bool $hasDefault = false;

    /** @var list<mixed>|Closure */
    protected array|Closure $rules = [];

    protected ?Closure $transformer = null;

    protected mixed $example = null;

    protected bool $hasExample = false;

    protected ?ImportRelationSpec $relationSpec = null;

    protected ?string $lookupLabelColumn = null;

    protected ?XlsxSlotConfig $slotConfig = null;

    protected ?XlsxMatrixConfig $matrixConfig = null;

    /** @var array<array-key, mixed>|Closure|null */
    protected array|Closure|null $lookupOptions = null;

    protected ?string $lookupSheetName = null;

    protected ?bool $clearOnEmpty = null;

    protected ?string $targetAttribute = null;

    protected bool $afterSaveOnly = false;

    final protected function __construct(
        protected readonly string $key,
        ?string $label = null,
    ) {
        $this->label = $label ?? Str::headline($key);
    }

    public static function make(string $key, ?string $label = null): static
    {
        return new static($key, $label);
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    /**
     * @param  list<string>  $aliases
     */
    public function aliases(array $aliases): static
    {
        $this->aliases = array_values(array_map('strval', $aliases));

        return $this;
    }

    public function required(bool $required = true): static
    {
        $this->required = $required;

        return $this;
    }

    public function nullable(bool $nullable = true): static
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function default(mixed $value): static
    {
        $this->default = $value;
        $this->hasDefault = true;

        return $this;
    }

    /**
     * @param  list<mixed>|Closure  $rules
     */
    public function rules(array|Closure $rules): static
    {
        $this->rules = is_array($rules) ? array_values($rules) : $rules;

        return $this;
    }

    public function unique(string $table, ?string $column = null): static
    {
        $rule = Rule::unique($table, $column ?? $this->key);

        if (is_array($this->rules)) {
            $this->rules[] = $rule;
        } else {
            $existing = $this->rules;
            $this->rules = static function (array $row) use ($existing, $rule): array {
                $resolved = (array) $existing($row);
                $resolved[] = $rule;

                return $resolved;
            };
        }

        return $this;
    }

    public function transform(Closure $callback): static
    {
        $this->transformer = $callback;

        return $this;
    }

    public function example(mixed $value): static
    {
        $this->example = $value;
        $this->hasExample = true;

        return $this;
    }

    public function slots(
        int $minSlots = 3,
        ?int $maxSlots = null,
        string $headerPattern = '{label} [{n}]',
        bool $autoExpand = true,
        bool $allowDuplicates = false,
        string $overflow = 'join_last',
    ): static {
        $this->slotConfig = new XlsxSlotConfig(
            minSlots: $minSlots,
            maxSlots: $maxSlots,
            autoExpand: $autoExpand,
            headerPattern: $headerPattern,
            allowDuplicates: $allowDuplicates,
            overflow: $overflow,
        );

        return $this;
    }

    public function matrix(
        ?string $sheetName = null,
        string $checkedValue = 'Yes',
        int $maxOptions = 100,
        ?string $parentKeyColumn = null,
    ): static {
        $this->matrixConfig = new XlsxMatrixConfig(
            columnKey: $this->key,
            sheetName: $sheetName ?? ('Matrix_'.Str::studly($this->key)),
            parentKeyColumn: $parentKeyColumn,
            checkedValue: $checkedValue,
            maxOptions: $maxOptions,
        );

        return $this;
    }

    /**
     * @param  array<array-key, mixed>|Closure  $options
     */
    public function lookupOptions(array|Closure $options, ?string $sheetName = null): static
    {
        $this->lookupOptions = $options;
        $this->lookupSheetName = $sheetName;

        return $this;
    }

    public function clearOnEmpty(bool $enabled = true): static
    {
        $this->clearOnEmpty = $enabled;

        return $this;
    }

    public function targetAttribute(?string $attribute): static
    {
        $this->targetAttribute = $attribute !== null && $attribute !== '' ? $attribute : null;

        return $this;
    }

    public function getTargetAttribute(): ?string
    {
        return $this->targetAttribute;
    }

    public function jsonPath(string $path): static
    {
        $this->targetAttribute = JsonPathSql::toEloquentAttribute($path);

        return $this;
    }

    public function afterSaveOnly(bool $afterSaveOnly = true): static
    {
        $this->afterSaveOnly = $afterSaveOnly;

        return $this;
    }

    public function isAfterSaveOnly(): bool
    {
        return $this->afterSaveOnly;
    }

    /**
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
    ): static {
        $this->relationSpec = new ImportRelationSpec(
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

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure  $createDefaults
     */
    public function hasOne(string $relation, string $attribute, array|Closure $createDefaults = []): static
    {
        $this->relationSpec = new ImportRelationSpec(
            kind: ImportRelationSpec::KIND_HAS_ONE,
            relation: $relation,
            attribute: $attribute,
            createDefaults: $createDefaults,
        );

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure  $createDefaults
     */
    public function morphOne(string $relation, string $attribute, array|Closure $createDefaults = []): static
    {
        $this->relationSpec = new ImportRelationSpec(
            kind: ImportRelationSpec::KIND_MORPH_ONE,
            relation: $relation,
            attribute: $attribute,
            createDefaults: $createDefaults,
        );

        return $this;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>|Closure  $createDefaults
     */
    public function belongsToMany(
        string $relation,
        string $modelClass,
        string $lookupColumn = 'id',
        string $separator = ',',
        bool $createIfMissing = false,
        bool $detach = true,
        ?Closure $scope = null,
        array|Closure $createDefaults = [],
        ?string $lookupLabelColumn = null,
    ): static {
        $this->relationSpec = new ImportRelationSpec(
            kind: ImportRelationSpec::KIND_BELONGS_TO_MANY,
            relation: $relation,
            modelClass: $modelClass,
            lookupColumn: $lookupColumn,
            separator: $separator,
            createIfMissing: $createIfMissing,
            detach: $detach,
            scope: $scope,
            createDefaults: $createDefaults,
        );
        $this->lookupLabelColumn = $lookupLabelColumn !== null && trim($lookupLabelColumn) !== ''
            ? trim($lookupLabelColumn)
            : null;

        return $this;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>|Closure  $createDefaults
     */
    public function morphToMany(
        string $relation,
        string $modelClass,
        string $lookupColumn = 'id',
        string $separator = ',',
        bool $createIfMissing = false,
        bool $detach = true,
        ?Closure $scope = null,
        array|Closure $createDefaults = [],
    ): static {
        return $this->belongsToMany($relation, $modelClass, $lookupColumn, $separator, $createIfMissing, $detach, $scope, $createDefaults);
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>|Closure  $createDefaults
     */
    public function morphedByMany(
        string $relation,
        string $modelClass,
        string $lookupColumn = 'id',
        string $separator = ',',
        bool $createIfMissing = false,
        bool $detach = true,
        ?Closure $scope = null,
        array|Closure $createDefaults = [],
    ): static {
        return $this->belongsToMany($relation, $modelClass, $lookupColumn, $separator, $createIfMissing, $detach, $scope, $createDefaults);
    }

    /**
     * @param  'replace'|'append'  $mode
     * @param  array<string, mixed>|Closure  $createDefaults
     */
    public function hasMany(
        string $relation,
        string $attribute,
        string $separator = ',',
        string $mode = 'replace',
        array|Closure $createDefaults = [],
    ): static {
        $this->relationSpec = new ImportRelationSpec(
            kind: ImportRelationSpec::KIND_HAS_MANY,
            relation: $relation,
            attribute: $attribute,
            separator: $separator,
            mode: $mode,
            createDefaults: $createDefaults,
        );

        return $this;
    }

    /**
     * @param  'replace'|'append'  $mode
     * @param  array<string, mixed>|Closure  $createDefaults
     */
    public function morphMany(
        string $relation,
        string $attribute,
        string $separator = ',',
        string $mode = 'replace',
        array|Closure $createDefaults = [],
    ): static {
        $this->relationSpec = new ImportRelationSpec(
            kind: ImportRelationSpec::KIND_MORPH_MANY,
            relation: $relation,
            attribute: $attribute,
            separator: $separator,
            mode: $mode,
            createDefaults: $createDefaults,
        );

        return $this;
    }

    /**
     * @param  array<string, class-string<Model>>  $morphMap
     */
    public function morphTo(
        string $relation,
        array $morphMap,
        string $lookupColumn = 'id',
        string $delimiter = ':',
        ?string $typeColumn = null,
        ?string $idColumn = null,
        ?Closure $scope = null,
    ): static {
        $this->relationSpec = new ImportRelationSpec(
            kind: ImportRelationSpec::KIND_MORPH_TO,
            relation: $relation,
            lookupColumn: $lookupColumn,
            scope: $scope,
            morphMap: $morphMap,
            delimiter: $delimiter,
            typeColumn: $typeColumn,
            idColumn: $idColumn,
        );

        return $this;
    }

    /**
     * @param  class-string<Model>  $parentModelClass
     * @param  class-string<Model>  $childModelClass
     * @param  array<string, mixed>|Closure  $parentDefaults
     * @param  array<string, mixed>|Closure  $childDefaults
     */
    public function nestedRelation(
        string $relationPath,
        string $parentModelClass,
        string $childModelClass,
        string $parentLookup = 'name',
        string $childLookup = 'name',
        string $pathDelimiter = ' > ',
        string $separator = ',',
        bool $createIfMissing = false,
        bool $detach = true,
        ?Closure $scope = null,
        array|Closure $parentDefaults = [],
        array|Closure $childDefaults = [],
    ): static {
        $segments = array_map('trim', explode('.', trim($relationPath)));
        $normalizedPath = count($segments) === 2 && $segments[0] !== '' && $segments[1] !== ''
            ? $segments[0].'.'.$segments[1]
            : $relationPath;

        $this->relationSpec = new ImportRelationSpec(
            kind: ImportRelationSpec::KIND_NESTED_RELATION,
            relation: $normalizedPath,
            separator: $separator,
            createIfMissing: $createIfMissing,
            detach: $detach,
            scope: $scope,
            parentModelClass: $parentModelClass,
            childModelClass: $childModelClass,
            parentLookup: $parentLookup,
            childLookup: $childLookup,
            pathDelimiter: $pathDelimiter,
            parentDefaults: $parentDefaults,
            childDefaults: $childDefaults,
        );

        return $this;
    }

    public function getRelationSpec(): ?ImportRelationSpec
    {
        return $this->relationSpec;
    }

    public function hasRelationSpec(): bool
    {
        return $this->relationSpec !== null;
    }

    public function getLookupLabelColumn(): ?string
    {
        return $this->lookupLabelColumn;
    }

    public function getSlotConfig(): ?XlsxSlotConfig
    {
        return $this->slotConfig;
    }

    public function getMatrixConfig(): ?XlsxMatrixConfig
    {
        return $this->matrixConfig;
    }

    public function hasLookupOptions(): bool
    {
        return $this->lookupOptions !== null;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    public function resolveLookupOptions(Request $request): ?array
    {
        if ($this->lookupOptions === null) {
            return null;
        }

        $resolved = $this->lookupOptions instanceof Closure
            ? ($this->lookupOptions)($request)
            : $this->lookupOptions;

        return is_array($resolved) ? $resolved : null;
    }

    public function getLookupSheetName(): ?string
    {
        return $this->lookupSheetName;
    }

    public function shouldClearOnEmpty(bool $default = false): bool
    {
        return $this->clearOnEmpty ?? $default;
    }

    public function hasExplicitClearOnEmpty(): bool
    {
        return $this->clearOnEmpty !== null;
    }

    public function getKey(): string
    {
        return $this->key;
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

    public function getTransformer(): ?Closure
    {
        return $this->transformer;
    }

    public function hasDynamicRules(): bool
    {
        return $this->rules instanceof Closure;
    }

    /**
     * Build Laravel validation rules for a single row, skipping global unique checks on upsertBy key columns.
     *
     * @param  array<string, mixed>  $rowData
     * @return list<mixed>
     */
    public function buildRules(array $rowData = [], bool $isUpsertKey = false): array
    {
        $resolved = $this->rules instanceof Closure
            ? array_values((array) ($this->rules)($rowData))
            : $this->rules;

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

    /**
     * @return array{key: string, label: string, required: bool, default: mixed}
     */
    public function toSchema(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'required' => $this->required,
            'default' => $this->hasDefault ? $this->default : null,
        ];
    }
}
