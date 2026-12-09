<?php

declare(strict_types=1);

namespace Tabula\Console\Generator;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Tabula\Columns\Column;
use Tabula\Console\Generator\Data\DiscoveredBelongsTo;
use Tabula\Console\Generator\Data\DiscoveredHasMany;
use Tabula\Console\Generator\Data\DiscoveredModel;
use Tabula\Console\Generator\Data\TableSchemaSnapshot;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Safely discovers Eloquent models, enum/scalar casts, policies, and BelongsTo/HasMany relations without side effects.
 *
 * @internal
 */
final class ModelRelationDiscoverer
{
    public function __construct(
        private readonly Filesystem $files,
        private readonly TableSchemaIntrospector $introspector,
        private readonly SensitiveColumnClassifier $sensitiveClassifier,
    ) {}

    public function findModelForTable(
        string $table,
        ?string $connection = null,
        ?TableSchemaSnapshot $snapshot = null,
    ): ?DiscoveredModel {
        $matches = $this->findModelsForTable($table, $connection, $snapshot);

        return $matches[0] ?? null;
    }

    /**
     * @return list<DiscoveredModel>
     */
    public function findModelsForTable(
        string $table,
        ?string $connection = null,
        ?TableSchemaSnapshot $snapshot = null,
    ): array {
        $targetTable = $this->stripTablePrefix($table, $connection);
        $targetUnqualified = $this->stripPublicPrefix($targetTable);
        $matches = [];

        foreach ($this->discoverCandidateModelClasses() as $fqcn) {
            $instance = $this->instantiateModelSafely($fqcn);

            if ($instance === null) {
                continue;
            }

            $modelConn = $instance->getConnectionName();

            if ($connection !== null && $modelConn !== null && $modelConn !== $connection) {
                continue;
            }

            $modelTable = $this->stripTablePrefix($instance->getTable(), $modelConn ?? $connection);
            $modelUnqualified = $this->stripPublicPrefix($modelTable);

            if ($modelTable !== $targetTable && $modelUnqualified !== $targetUnqualified) {
                continue;
            }

            $matches[] = $this->inspectModel($fqcn, $connection, $snapshot);
        }

        $targetStudly = Str::pluralStudly(Str::studly(str_replace('.', '_', $targetUnqualified)));

        usort($matches, static function (DiscoveredModel $a, DiscoveredModel $b) use ($targetStudly): int {
            $aExact = Str::pluralStudly(class_basename($a->fqcn)) === $targetStudly ? 0 : 1;
            $bExact = Str::pluralStudly(class_basename($b->fqcn)) === $targetStudly ? 0 : 1;

            if ($aExact !== $bExact) {
                return $aExact <=> $bExact;
            }

            return strcmp($a->fqcn, $b->fqcn);
        });

        return array_values($matches);
    }

    /**
     * @return class-string<Model>|null
     */
    public function resolveExplicitModel(string $model): ?string
    {
        $trimmed = ltrim(str_replace('/', '\\', trim($model)), '\\');

        if ($trimmed === '') {
            return null;
        }

        $candidates = [
            $trimmed,
            'App\\Models\\'.$trimmed,
            'App\\'.$trimmed,
        ];

        foreach ($candidates as $candidate) {
            if (class_exists($candidate) && $this->instantiateModelSafely($candidate) !== null) {
                /** @var class-string<Model> $candidate */
                return $candidate;
            }
        }

        $shortTarget = class_basename($trimmed);

        foreach ($this->discoverCandidateModelClasses() as $fqcn) {
            if (strcasecmp($fqcn, $trimmed) === 0 || strcasecmp(class_basename($fqcn), $shortTarget) === 0) {
                return $fqcn;
            }
        }

        return null;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function inspectModel(
        string $modelClass,
        ?string $connection = null,
        ?TableSchemaSnapshot $snapshot = null,
    ): DiscoveredModel {
        $instance = $this->instantiateModelSafely($modelClass);

        if ($instance === null) {
            throw new \InvalidArgumentException("Model [{$modelClass}] cannot be safely instantiated without arguments.");
        }

        $modelConn = $instance->getConnectionName();
        $effectiveConn = $connection ?? $modelConn;
        $table = $this->stripTablePrefix($instance->getTable(), $effectiveConn);
        $primaryKey = (string) $instance->getKeyName();
        $usesSoftDeletes = in_array(SoftDeletes::class, class_uses_recursive($modelClass), true);
        $usesTimestamps = $instance->usesTimestamps();

        $hasPolicy = false;

        try {
            $hasPolicy = Gate::getPolicyFor($modelClass) !== null;
        } catch (Throwable) {
            $hasPolicy = false;
        }

        $hidden = array_values(array_map('strval', $instance->getHidden()));
        $enumCasts = [];
        $scalarCasts = [];

        foreach ($instance->getCasts() as $column => $cast) {
            if (! is_string($cast) || $cast === '') {
                continue;
            }

            if (enum_exists($cast) && is_subclass_of($cast, BackedEnum::class)) {
                /** @var class-string<BackedEnum> $cast */
                $enumCasts[(string) $column] = $cast;

                continue;
            }

            $scalarCasts[(string) $column] = $this->normalizeCastType($cast);
        }

        $fkCandidateMethods = $this->buildForeignKeyCandidateMethods($snapshot);
        $belongsTo = [];
        $hasMany = [];

        $reflection = new ReflectionClass($modelClass);

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $refMethod) {
            $methodName = $refMethod->getName();

            if (! Column::isSafeRelationMethod($instance, $methodName)) {
                continue;
            }

            $returnType = $refMethod->getReturnType();

            if ($returnType !== null) {
                if (! $this->declaresRelationReturnType($returnType)) {
                    continue;
                }
            } elseif (! isset($fkCandidateMethods[strtolower($methodName)])) {
                // Never invoke untyped public methods unless they match an FK relation candidate name.
                continue;
            }

            try {
                $relation = Relation::noConstraints(static fn (): mixed => $instance->{$methodName}());
            } catch (Throwable) {
                continue;
            }

            if ($relation instanceof BelongsTo) {
                $related = $relation->getRelated();
                $relatedConn = $related->getConnectionName() ?? $effectiveConn;
                $relatedTable = $this->stripTablePrefix($related->getTable(), $relatedConn);
                $ownerKey = (string) $relation->getOwnerKeyName();
                $foreignKey = (string) $relation->getForeignKeyName();
                [$displayColumn, $displayIndexed] = $this->resolveBelongsToDisplayColumn(
                    $relatedTable,
                    $ownerKey,
                    $relatedConn,
                    $related,
                );

                $belongsTo[] = new DiscoveredBelongsTo(
                    method: $methodName,
                    foreignKey: $foreignKey,
                    ownerKey: $ownerKey,
                    relatedModel: $related::class,
                    relatedTable: $relatedTable,
                    displayColumn: $displayColumn,
                    displayColumnIndexed: $displayIndexed,
                );

                continue;
            }

            if ($relation instanceof HasMany && $returnType !== null) {
                $related = $relation->getRelated();
                $relatedConn = $related->getConnectionName() ?? $effectiveConn;
                $relatedTable = $this->stripTablePrefix($related->getTable(), $relatedConn);
                $rawFk = (string) $relation->getForeignKeyName();
                $foreignKey = str_contains($rawFk, '.')
                    ? substr($rawFk, (int) strrpos($rawFk, '.') + 1)
                    : $rawFk;

                $hasMany[] = new DiscoveredHasMany(
                    method: $methodName,
                    foreignKey: $foreignKey,
                    relatedModel: $related::class,
                    relatedTable: $relatedTable,
                );
            }
        }

        return new DiscoveredModel(
            fqcn: $modelClass,
            table: $table,
            connection: $modelConn,
            primaryKey: $primaryKey,
            usesSoftDeletes: $usesSoftDeletes,
            usesTimestamps: $usesTimestamps,
            hasPolicy: $hasPolicy,
            hidden: $hidden,
            enumCasts: $enumCasts,
            scalarCasts: $scalarCasts,
            belongsTo: $belongsTo,
            hasMany: $hasMany,
        );
    }

    /**
     * @return list<class-string<Model>>
     */
    private function discoverCandidateModelClasses(): array
    {
        $paths = $this->resolveModelPaths();
        $classes = [];

        foreach ($paths as $directory) {
            if ($directory === '' || ! $this->files->isDirectory($directory)) {
                continue;
            }

            foreach ($this->files->allFiles($directory) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $path = $file->getRealPath() ?: $file->getPathname();
                $fqcn = $this->extractClassFromFile($path);

                if ($fqcn === null) {
                    continue;
                }

                if (! class_exists($fqcn)) {
                    require_once $path;
                }

                if ($this->instantiateModelSafely($fqcn) !== null) {
                    /** @var class-string<Model> $fqcn */
                    $classes[$fqcn] = true;
                }
            }
        }

        /** @var list<class-string<Model>> $result */
        $result = array_keys($classes);
        sort($result);

        return $result;
    }

    /**
     * @return list<string>
     */
    private function resolveModelPaths(): array
    {
        $configured = array_values(array_filter(array_map(
            'strval',
            ContainerConfig::array('tabula.generator.model_paths'),
        )));

        if ($configured !== []) {
            return $configured;
        }

        return [app()->path('Models')];
    }

    private function instantiateModelSafely(string $fqcn): ?Model
    {
        if (! class_exists($fqcn)) {
            return null;
        }

        try {
            $ref = new ReflectionClass($fqcn);

            if ($ref->isAbstract() || $ref->isAnonymous() || ! $ref->isSubclassOf(Model::class)) {
                return null;
            }

            $ctor = $ref->getConstructor();

            if ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0) {
                return null;
            }

            $instance = $ref->newInstance();

            return $instance instanceof Model ? $instance : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function extractClassFromFile(string $path): ?string
    {
        $contents = $this->files->get($path);
        $tokens = token_get_all($contents);
        $namespace = '';
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $nsParts = [];

                for ($j = $i + 1; $j < $count; $j++) {
                    if ($tokens[$j] === ';' || $tokens[$j] === '{') {
                        break;
                    }

                    if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_STRING, T_NAME_QUALIFIED], true)) {
                        $nsParts[] = $tokens[$j][1];
                    }
                }

                $namespace = implode('\\', $nsParts);
            }

            if ($token[0] === T_CLASS) {
                $prevMeaningful = null;

                for ($p = $i - 1; $p >= 0; $p--) {
                    if (is_array($tokens[$p]) && $tokens[$p][0] === T_WHITESPACE) {
                        continue;
                    }

                    $prevMeaningful = $tokens[$p];

                    break;
                }

                if ($prevMeaningful === '::' || (is_array($prevMeaningful) && in_array($prevMeaningful[0], [T_NEW, T_ABSTRACT], true))) {
                    continue;
                }

                for ($j = $i + 1; $j < $count; $j++) {
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                        continue;
                    }

                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                        $className = $tokens[$j][1];

                        return $namespace !== '' ? $namespace.'\\'.$className : $className;
                    }

                    break;
                }
            }
        }

        return null;
    }

    private function declaresRelationReturnType(ReflectionType $returnType): bool
    {
        if ($returnType instanceof ReflectionNamedType) {
            return ! $returnType->isBuiltin() && is_a($returnType->getName(), Relation::class, true);
        }

        if ($returnType instanceof ReflectionUnionType) {
            foreach ($returnType->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && ! $member->isBuiltin() && is_a($member->getName(), Relation::class, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<string, true>
     */
    private function buildForeignKeyCandidateMethods(?TableSchemaSnapshot $snapshot): array
    {
        if ($snapshot === null) {
            return [];
        }

        $candidates = [];

        $addColumn = static function (string $colName) use (&$candidates): void {
            if (str_ends_with($colName, '_id')) {
                $stem = substr($colName, 0, -3);

                if ($stem !== '') {
                    $candidates[strtolower($stem)] = true;
                    $candidates[strtolower(Str::camel($stem))] = true;
                }
            }

            if (str_ends_with($colName, '_by')) {
                $candidates[strtolower($colName)] = true;
                $candidates[strtolower(Str::camel($colName))] = true;
                if ($colName === 'created_by') {
                    $candidates['creator'] = true;
                    $candidates['author'] = true;
                }
                if ($colName === 'updated_by') {
                    $candidates['updater'] = true;
                    $candidates['editor'] = true;
                }
            }
        };

        foreach ($snapshot->foreignKeys as $fk) {
            if ($fk->isSimpleSingleColumn && isset($fk->columns[0])) {
                $addColumn($fk->columns[0]);
            }
        }

        foreach ($snapshot->columns as $col) {
            if (str_ends_with($col->name, '_id') || str_ends_with($col->name, '_by')) {
                $addColumn($col->name);
            }
        }

        return $candidates;
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private function resolveBelongsToDisplayColumn(
        string $relatedTable,
        string $ownerKey,
        ?string $connection,
        Model $relatedModel,
    ): array {
        try {
            $relatedSnapshot = $this->introspector->introspect($relatedTable, $connection);
        } catch (Throwable) {
            return [$ownerKey, true];
        }

        $hidden = array_values(array_map('strval', $relatedModel->getHidden()));
        $casts = $relatedModel->getCasts();
        $extraPatterns = array_values(array_filter(array_map(
            'strval',
            ContainerConfig::array('tabula.generator.extra_sensitive_patterns'),
        )));

        $allowed = [];

        foreach ($relatedSnapshot->columns as $col) {
            $cast = isset($casts[$col->name]) && is_string($casts[$col->name]) ? $casts[$col->name] : null;
            $class = $this->sensitiveClassifier->classify($col->name, $hidden, $cast, $extraPatterns);

            if ($class['status'] === SensitiveColumnClassifier::STATUS_ALLOWED) {
                $allowed[] = $col;
            }
        }

        $priorityNames = [
            'name',
            'full_name',
            'title',
            'label',
            'display_name',
            'email',
            'username',
            'slug',
            'code',
            'sku',
            'number',
        ];

        foreach ($priorityNames as $priority) {
            foreach ($allowed as $col) {
                if (strcasecmp($col->name, $priority) === 0) {
                    return [$col->name, $col->isLeadingIndexed];
                }
            }
        }

        foreach ($allowed as $col) {
            if ($col->isLeadingIndexed && in_array($col->typeName, ['varchar', 'uuid', 'ulid'], true)) {
                return [$col->name, true];
            }
        }

        foreach ($allowed as $col) {
            if (in_array($col->typeName, ['varchar', 'uuid', 'ulid'], true)) {
                return [$col->name, $col->isLeadingIndexed];
            }
        }

        $ownerCol = $relatedSnapshot->findColumn($ownerKey);

        return [$ownerKey, $ownerCol?->isLeadingIndexed ?? true];
    }

    private function normalizeCastType(string $cast): string
    {
        $lower = strtolower(trim($cast));

        if (str_starts_with($lower, 'encrypted')) {
            return 'encrypted';
        }

        if (str_contains($cast, '\\')) {
            $base = strtolower(class_basename($cast));

            if (in_array($base, ['asarrayobject', 'ascollection'], true)) {
                return 'array';
            }

            return $base;
        }

        return strtolower(explode(':', $lower, 2)[0]);
    }

    private function stripTablePrefix(string $table, ?string $connection): string
    {
        try {
            $prefix = (string) DB::connection($connection)->getTablePrefix();
        } catch (Throwable) {
            $prefix = '';
        }

        if ($prefix !== '' && str_starts_with($table, $prefix)) {
            return substr($table, strlen($prefix));
        }

        return $table;
    }

    private function stripPublicPrefix(string $table): string
    {
        if (str_starts_with(strtolower($table), 'public.')) {
            return substr($table, 7);
        }

        return $table;
    }
}
