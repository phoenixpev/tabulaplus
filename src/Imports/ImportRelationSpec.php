<?php

declare(strict_types=1);

namespace Tabula\Imports;

use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use ReflectionClass;

/**
 * Immutable declarative specification describing how an ImportColumn resolves or persists an Eloquent relationship.
 */
final readonly class ImportRelationSpec
{
    public const string KIND_BELONGS_TO = 'belongsTo';

    public const string KIND_HAS_ONE = 'hasOne';

    public const string KIND_MORPH_ONE = 'morphOne';

    public const string KIND_BELONGS_TO_MANY = 'belongsToMany';

    public const string KIND_HAS_MANY = 'hasMany';

    public const string KIND_MORPH_MANY = 'morphMany';

    public const string KIND_MORPH_TO = 'morphTo';

    public const string KIND_NESTED_RELATION = 'nestedRelation';

    /** @var list<string> */
    private const array VALID_KINDS = [
        self::KIND_BELONGS_TO,
        self::KIND_HAS_ONE,
        self::KIND_MORPH_ONE,
        self::KIND_BELONGS_TO_MANY,
        self::KIND_HAS_MANY,
        self::KIND_MORPH_MANY,
        self::KIND_MORPH_TO,
        self::KIND_NESTED_RELATION,
    ];

    /**
     * @param  class-string<Model>|null  $modelClass
     * @param  'replace'|'append'  $mode
     * @param  array<string, mixed>|Closure  $createDefaults
     * @param  array<string, class-string<Model>>  $morphMap
     * @param  class-string<Model>|null  $parentModelClass
     * @param  class-string<Model>|null  $childModelClass
     * @param  array<string, mixed>|Closure  $parentDefaults
     * @param  array<string, mixed>|Closure  $childDefaults
     */
    public function __construct(
        public string $kind,
        public ?string $relation = null,
        public ?string $modelClass = null,
        public string $lookupColumn = 'id',
        public ?string $foreignKey = null,
        public ?string $attribute = null,
        public string $separator = ',',
        public string $mode = 'replace',
        public bool $createIfMissing = false,
        public bool $detach = true,
        public ?Closure $scope = null,
        public array|Closure $createDefaults = [],
        public array $morphMap = [],
        public string $delimiter = ':',
        public ?string $typeColumn = null,
        public ?string $idColumn = null,
        public ?string $parentModelClass = null,
        public ?string $childModelClass = null,
        public string $parentLookup = 'name',
        public string $childLookup = 'name',
        public string $pathDelimiter = ' > ',
        public array|Closure $parentDefaults = [],
        public array|Closure $childDefaults = [],
    ) {
        $this->assertValid();
    }

    public function isPreSave(): bool
    {
        return $this->kind === self::KIND_BELONGS_TO || $this->kind === self::KIND_MORPH_TO;
    }

    public function isPostSave(): bool
    {
        return ! $this->isPreSave();
    }

    private function assertValid(): void
    {
        if (! in_array($this->kind, self::VALID_KINDS, true)) {
            throw new InvalidArgumentException("Unsupported import relation kind [{$this->kind}].");
        }

        if (! in_array($this->mode, ['replace', 'append'], true)) {
            throw new InvalidArgumentException("Import relation mode must be 'replace' or 'append', got [{$this->mode}].");
        }

        match ($this->kind) {
            self::KIND_BELONGS_TO => $this->assertBelongsToValid(),
            self::KIND_HAS_ONE, self::KIND_MORPH_ONE => $this->assertSingleChildValid(),
            self::KIND_BELONGS_TO_MANY => $this->assertBelongsToManyValid(),
            self::KIND_HAS_MANY, self::KIND_MORPH_MANY => $this->assertManyChildValid(),
            self::KIND_MORPH_TO => $this->assertMorphToValid(),
            self::KIND_NESTED_RELATION => $this->assertNestedRelationValid(),
        };
    }

    private function assertBelongsToValid(): void
    {
        self::assertConcreteModelClass($this->modelClass, 'belongsTo modelClass');
        self::assertNonEmptyIdentifier($this->lookupColumn, 'lookupColumn');

        if ($this->foreignKey !== null) {
            self::assertNonEmptyIdentifier($this->foreignKey, 'foreignKey');
        }
    }

    private function assertSingleChildValid(): void
    {
        self::assertNonEmptyIdentifier($this->relation, 'relation');
        self::assertNonEmptyIdentifier($this->attribute, 'attribute');
    }

    private function assertBelongsToManyValid(): void
    {
        self::assertNonEmptyIdentifier($this->relation, 'relation');
        self::assertConcreteModelClass($this->modelClass, 'belongsToMany modelClass');
        self::assertNonEmptyIdentifier($this->lookupColumn, 'lookupColumn');

        if ($this->separator === '') {
            throw new InvalidArgumentException('Import relation separator must not be empty.');
        }
    }

    private function assertManyChildValid(): void
    {
        self::assertNonEmptyIdentifier($this->relation, 'relation');
        self::assertNonEmptyIdentifier($this->attribute, 'attribute');

        if ($this->separator === '') {
            throw new InvalidArgumentException('Import relation separator must not be empty.');
        }
    }

    private function assertMorphToValid(): void
    {
        self::assertNonEmptyIdentifier($this->relation, 'relation');
        self::assertNonEmptyIdentifier($this->lookupColumn, 'lookupColumn');

        if ($this->delimiter === '') {
            throw new InvalidArgumentException('Import morphTo delimiter must not be empty.');
        }

        if ($this->typeColumn !== null) {
            self::assertNonEmptyIdentifier($this->typeColumn, 'typeColumn');
        }

        if ($this->idColumn !== null) {
            self::assertNonEmptyIdentifier($this->idColumn, 'idColumn');
        }

        if ($this->morphMap === []) {
            throw new InvalidArgumentException('Import morphTo requires a non-empty morphMap.');
        }

        foreach ($this->morphMap as $alias => $modelClass) {
            if (! is_string($alias) || trim($alias) === '') {
                throw new InvalidArgumentException('Import morphTo morphMap aliases must be non-empty strings.');
            }

            self::assertConcreteModelClass($modelClass, "morphMap['{$alias}']");
        }
    }

    private function assertNestedRelationValid(): void
    {
        $trimmed = $this->relation !== null ? trim($this->relation) : '';
        $segments = $trimmed === '' ? [] : explode('.', $trimmed);

        if (count($segments) !== 2 || trim($segments[0]) === '' || trim($segments[1]) === '') {
            throw new InvalidArgumentException('Import nestedRelation requires a 2-level dot relation path such as "categories.subcategories".');
        }

        self::assertConcreteModelClass($this->parentModelClass, 'nestedRelation parentModelClass');
        self::assertConcreteModelClass($this->childModelClass, 'nestedRelation childModelClass');
        self::assertNonEmptyIdentifier($this->parentLookup, 'parentLookup');
        self::assertNonEmptyIdentifier($this->childLookup, 'childLookup');

        if ($this->pathDelimiter === '') {
            throw new InvalidArgumentException('Import nestedRelation pathDelimiter must not be empty.');
        }

        if ($this->separator === '') {
            throw new InvalidArgumentException('Import relation separator must not be empty.');
        }
    }

    private static function assertNonEmptyIdentifier(?string $value, string $field): void
    {
        if ($value === null || trim($value) === '') {
            throw new InvalidArgumentException("Import relation {$field} must be a non-empty string.");
        }
    }

    private static function assertConcreteModelClass(mixed $class, string $context): void
    {
        if (! is_string($class) || $class === '' || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            throw new InvalidArgumentException("Import relation {$context} must be a valid concrete Eloquent Model class.");
        }

        if ((new ReflectionClass($class))->isAbstract()) {
            throw new InvalidArgumentException("Import relation {$context} must not be an abstract Model class.");
        }
    }
}
