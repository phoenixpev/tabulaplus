<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Contracts\RowKeyEncoder;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableQueryContext;
use Tabula\Security\PolicyResolver;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\Support\SchemaColumnCache;
use Tabula\TableConfig;
use Throwable;
use Traversable;
use UnitEnum;

/**
 * Resource planning & Gantt chart layout mode ("tabula:view-gantt") with overlap date filtering,
 * O(1) relation eager-loading, dependency encoding, capacity metadata, and interactive schedule mutations.
 */
class GanttView extends TableViewMode
{
    protected string $startDateColumn = 'start_date';

    protected ?string $endDateColumn = 'end_date';

    protected ?string $titleColumn = null;

    protected ?string $subtitleColumn = null;

    protected ?string $toneColumn = null;

    protected ?string $progressColumn = null;

    protected bool|Closure $milestoneCondition = false;

    protected ?string $resourceColumn = null;

    protected ?string $resourceLabelColumn = null;

    protected ?string $resourceRelation = null;

    protected string $resourceRelationLabelColumn = 'name';

    protected ?string $resourceRelationKeyColumn = null;

    protected ?string $resourceRelationForeignKeyColumn = null;

    /** @var array<int|string, mixed>|string|Closure */
    protected array|string|Closure $resourcesSource = [];

    protected bool $hasExplicitResources = false;

    protected string $unassignedLabel = 'Unassigned';

    protected bool $allowUnassignedReassign = false;

    protected bool $collapsibleResources = true;

    protected bool $defaultCollapsedResources = false;

    protected ?string $dependsOnColumn = null;

    protected ?string $dependsOnRelation = null;

    protected ?string $dependsOnKeyColumn = null;

    protected ?string $effortColumn = null;

    protected string $effortUnit = 'h';

    protected float|Closure|null $defaultCapacity = null;

    protected string $capacityPer = 'day';

    protected float $warningThreshold = 0.85;

    protected float $dangerThreshold = 1.0;

    protected string $defaultPeriod = 'month';

    /** @var list<string> */
    protected array $allowedPeriods = ['day', 'week', 'month', 'quarter'];

    protected string $snapUnit = 'day';

    /** @var list<int>|null */
    protected ?array $workingDays = [1, 2, 3, 4, 5];

    protected bool $showTodayLine = true;

    protected ?Closure $onRescheduleHandler = null;

    protected bool $transactionalReschedule = true;

    protected bool|Closure $authorizeReschedule = true;

    protected bool $explicitAuthorizeReschedule = false;

    protected ?Closure $onResizeHandler = null;

    protected bool $transactionalResize = true;

    protected bool $resizeUsesReschedule = false;

    protected bool|Closure $authorizeResize = true;

    protected bool $explicitAuthorizeResize = false;

    protected ?Closure $onReassignHandler = null;

    protected bool $transactionalReassign = true;

    protected bool|Closure $authorizeReassign = true;

    protected bool $explicitAuthorizeReassign = false;

    protected ?Closure $resourceTargetValidator = null;

    public static function make(): static
    {
        return new static;
    }

    public function key(): string
    {
        return 'gantt';
    }

    public function label(): string
    {
        return 'Gantt';
    }

    public function component(): string
    {
        return 'tabula:view-gantt';
    }

    public function icon(): ?string
    {
        return $this->customIcon ?? 'gantt';
    }

    public function startDateColumn(string $column): static
    {
        $this->startDateColumn = $column;

        return $this;
    }

    public function getStartDateColumn(): string
    {
        return $this->startDateColumn;
    }

    public function endDateColumn(?string $column): static
    {
        $this->endDateColumn = $column;

        return $this;
    }

    public function getEndDateColumn(): ?string
    {
        return $this->endDateColumn;
    }

    public function titleColumn(?string $column): static
    {
        $this->titleColumn = $column;

        return $this;
    }

    public function getTitleColumn(): ?string
    {
        return $this->titleColumn;
    }

    public function subtitleColumn(?string $column): static
    {
        $this->subtitleColumn = $column;

        return $this;
    }

    public function getSubtitleColumn(): ?string
    {
        return $this->subtitleColumn;
    }

    public function toneColumn(?string $column): static
    {
        $this->toneColumn = $column;

        return $this;
    }

    public function getToneColumn(): ?string
    {
        return $this->toneColumn;
    }

    public function progressColumn(?string $column): static
    {
        $this->progressColumn = $column;

        return $this;
    }

    public function getProgressColumn(): ?string
    {
        return $this->progressColumn;
    }

    public function milestoneWhen(bool|Closure $condition = true): static
    {
        $this->milestoneCondition = $condition;

        return $this;
    }

    public function resourceColumn(string $column, ?string $labelColumn = null): static
    {
        $this->resourceColumn = $column;
        $this->resourceLabelColumn = $labelColumn;

        return $this;
    }

    public function resourceRelation(
        string $relation,
        string $labelColumn = 'name',
        ?string $keyColumn = null,
        ?string $foreignKeyColumn = null,
    ): static {
        $this->resourceRelation = $relation;
        $this->resourceRelationLabelColumn = $labelColumn;
        $this->resourceRelationKeyColumn = $keyColumn;
        $this->resourceRelationForeignKeyColumn = $foreignKeyColumn;

        return $this;
    }

    /**
     * Declare explicit resource lanes from a static list/map, UnitEnum class-string, or per-request Closure.
     *
     * @param  array<int|string, mixed>|class-string<UnitEnum>|Closure(Request): iterable<int|string, mixed>  $resources
     */
    public function resources(array|string|Closure $resources): static
    {
        if (is_string($resources) && ! enum_exists($resources)) {
            throw new InvalidArgumentException("Invalid GanttView resources enum [{$resources}].");
        }

        $this->resourcesSource = $resources;
        $this->hasExplicitResources = true;

        return $this;
    }

    public function unassignedLabel(string $label): static
    {
        $this->unassignedLabel = $label;

        return $this;
    }

    public function allowUnassignedReassign(bool $allow = true): static
    {
        $this->allowUnassignedReassign = $allow;

        return $this;
    }

    public function allowsUnassignedReassign(): bool
    {
        return $this->allowUnassignedReassign;
    }

    public function collapsibleResources(bool $collapsible = true, bool $defaultCollapsed = false): static
    {
        $this->collapsibleResources = $collapsible;
        $this->defaultCollapsedResources = $collapsible && $defaultCollapsed;

        return $this;
    }

    public function dependsOnColumn(string $column): static
    {
        $this->dependsOnColumn = $column;

        return $this;
    }

    public function dependsOnRelation(string $relation, ?string $keyColumn = null): static
    {
        $this->dependsOnRelation = $relation;
        $this->dependsOnKeyColumn = $keyColumn;

        return $this;
    }

    public function effortColumn(string $column, string $unit = 'h'): static
    {
        $this->effortColumn = $column;
        $this->effortUnit = trim($unit) !== '' ? $unit : 'h';

        return $this;
    }

    public function resourceCapacity(float|Closure $capacity, string $per = 'day'): static
    {
        $normalizedPer = strtolower(trim($per));

        if (! in_array($normalizedPer, ['day', 'week'], true)) {
            throw new InvalidArgumentException("Invalid GanttView capacity period [{$per}]. Expected day or week.");
        }

        if (is_float($capacity) && (! is_finite($capacity) || $capacity <= 0.0)) {
            throw new InvalidArgumentException('GanttView resourceCapacity() must be greater than zero.');
        }

        $this->defaultCapacity = $capacity;
        $this->capacityPer = $normalizedPer;

        return $this;
    }

    public function overloadThresholds(float $warning = 0.85, float $danger = 1.0): static
    {
        if (! is_finite($warning) || ! is_finite($danger) || $warning <= 0.0 || $danger < $warning) {
            throw new InvalidArgumentException('GanttView overloadThresholds() requires 0 < warning <= danger.');
        }

        $this->warningThreshold = $warning;
        $this->dangerThreshold = $danger;

        return $this;
    }

    public function defaultPeriod(string $period): static
    {
        $normalized = strtolower(trim($period));

        if (! in_array($normalized, DateWindowResolver::PERIODS, true)) {
            throw new InvalidArgumentException("Invalid GanttView period [{$period}]. Expected day, week, month, or quarter.");
        }

        $this->defaultPeriod = $normalized;

        return $this;
    }

    /**
     * @param  list<string>  $periods
     */
    public function allowedPeriods(array $periods): static
    {
        if ($periods === []) {
            throw new InvalidArgumentException('GanttView allowedPeriods() must contain at least one period.');
        }

        $normalized = [];

        foreach ($periods as $period) {
            $value = strtolower(trim((string) $period));

            if (! in_array($value, DateWindowResolver::PERIODS, true)) {
                throw new InvalidArgumentException("Invalid GanttView period [{$period}]. Expected day, week, month, or quarter.");
            }

            $normalized[$value] = $value;
        }

        $this->allowedPeriods = array_values($normalized);

        return $this;
    }

    public function snapUnit(string $unit): static
    {
        $normalized = strtolower(trim($unit));

        if (! in_array($normalized, ['day', 'hour'], true)) {
            throw new InvalidArgumentException("Invalid GanttView snapUnit [{$unit}]. Expected day or hour.");
        }

        $this->snapUnit = $normalized;

        return $this;
    }

    /**
     * @param  list<int>|null  $isoWeekdays
     */
    public function workingDays(?array $isoWeekdays): static
    {
        if ($isoWeekdays === null) {
            $this->workingDays = null;

            return $this;
        }

        if ($isoWeekdays === []) {
            throw new InvalidArgumentException('GanttView workingDays() must be null or a non-empty list of ISO weekday integers (1..7).');
        }

        $normalized = [];

        foreach ($isoWeekdays as $day) {
            if (! is_int($day) || $day < 1 || $day > 7) {
                throw new InvalidArgumentException('GanttView workingDays() values must be ISO weekday integers between 1 and 7.');
            }

            $normalized[$day] = $day;
        }

        $list = array_values($normalized);
        sort($list);
        $this->workingDays = $list;

        return $this;
    }

    public function showTodayLine(bool $show = true): static
    {
        $this->showTodayLine = $show;

        return $this;
    }

    public function onReschedule(?Closure $handler, bool $transactional = true): static
    {
        $this->onRescheduleHandler = $handler;
        $this->transactionalReschedule = $transactional;

        return $this;
    }

    public function onResize(?Closure $handler, bool $transactional = true): static
    {
        $this->onResizeHandler = $handler;
        $this->transactionalResize = $transactional;

        return $this;
    }

    public function resizeUsesReschedule(bool $enabled = true): static
    {
        $this->resizeUsesReschedule = $enabled;

        return $this;
    }

    /**
     * Register a resource reassignment handler.
     *
     * Security note: when neither `resources()` nor `validateResourceTarget()` is configured on a dynamic
     * `resourceColumn`, this handler MUST validate tenant ownership of `$targetResource` before persisting.
     */
    public function onReassign(?Closure $handler, bool $transactional = true): static
    {
        $this->onReassignHandler = $handler;
        $this->transactionalReassign = $transactional;

        return $this;
    }

    public function authorizeReschedule(bool|Closure $condition): static
    {
        $this->authorizeReschedule = $condition;
        $this->explicitAuthorizeReschedule = true;

        return $this;
    }

    public function authorizeResize(bool|Closure $condition): static
    {
        $this->authorizeResize = $condition;
        $this->explicitAuthorizeResize = true;

        return $this;
    }

    public function authorizeReassign(bool|Closure $condition): static
    {
        $this->authorizeReassign = $condition;
        $this->explicitAuthorizeReassign = true;

        return $this;
    }

    public function validateResourceTarget(?Closure $validator): static
    {
        $this->resourceTargetValidator = $validator;

        return $this;
    }

    public function hasRescheduleHandler(): bool
    {
        return $this->onRescheduleHandler !== null;
    }

    public function hasResizeHandler(): bool
    {
        return $this->onResizeHandler !== null || ($this->resizeUsesReschedule && $this->onRescheduleHandler !== null);
    }

    public function hasReassignHandler(): bool
    {
        return $this->onReassignHandler !== null;
    }

    public function rescheduleAcceptsResource(): bool
    {
        if ($this->onRescheduleHandler === null) {
            return false;
        }

        $params = (new ReflectionFunction($this->onRescheduleHandler))->getParameters();

        if (count($params) >= 5) {
            return true;
        }

        return count($params) === 4 && ! $this->isRequestParameter($params[3]);
    }

    public function acceptsResourceInReschedule(): bool
    {
        return $this->rescheduleAcceptsResource();
    }

    public function isTransactionalReschedule(): bool
    {
        return $this->transactionalReschedule;
    }

    public function isTransactionalResize(): bool
    {
        return $this->onResizeHandler !== null ? $this->transactionalResize : $this->transactionalReschedule;
    }

    public function isTransactionalReassign(): bool
    {
        return $this->transactionalReassign;
    }

    public function hasExplicitAuthorizeReschedule(): bool
    {
        return $this->explicitAuthorizeReschedule;
    }

    public function hasExplicitAuthorizeResize(): bool
    {
        if ($this->explicitAuthorizeResize) {
            return true;
        }

        return $this->usesRescheduleFallbackForResize() && $this->explicitAuthorizeReschedule;
    }

    public function hasExplicitAuthorizeReassign(): bool
    {
        return $this->explicitAuthorizeReassign;
    }

    public function isRescheduleAuthorized(Request $request, mixed $row = null): bool
    {
        return $this->authorizeRowCallback($this->authorizeReschedule, $request, $row);
    }

    public function isResizeAuthorized(Request $request, mixed $row = null): bool
    {
        if (! $this->explicitAuthorizeResize && $this->usesRescheduleFallbackForResize()) {
            return $this->authorizeRowCallback($this->authorizeReschedule, $request, $row);
        }

        return $this->authorizeRowCallback($this->authorizeResize, $request, $row);
    }

    public function isReassignAuthorized(Request $request, mixed $row = null): bool
    {
        return $this->authorizeRowCallback($this->authorizeReassign, $request, $row);
    }

    public function isDatePaginated(): bool
    {
        return true;
    }

    public function defaultSortColumn(): ?string
    {
        return $this->startDateColumn;
    }

    public function defaultSortDirection(): string
    {
        return 'asc';
    }

    public function getDefaultDatePeriod(): string
    {
        return $this->defaultPeriod;
    }

    public function modifyQuery(TableQueryContext $context): void
    {
        $query = $context->query();

        DateWindowResolver::applyOverlapRangeToQuery($query, $context, $this, $this->startDateColumn, $this->endDateColumn);

        if ($query !== null) {
            $this->applyEagerLoads($query, $context->config->getRowKey());
        }
    }

    /**
     * Eager-load declared resource and dependency relations on Eloquent queries in O(1) queries.
     */
    public function applyEagerLoads(object $query, ?string $defaultKeyColumn = null): void
    {
        if (! $query instanceof EloquentBuilder) {
            return;
        }

        $existing = $query->getEagerLoads();
        $coveredBases = [];

        foreach (array_keys($existing) as $existingRel) {
            $coveredBases[explode(':', (string) $existingRel, 2)[0]] = true;
        }

        $withs = $this->collectRelationEagerLoads($query->getModel(), $coveredBases, $defaultKeyColumn);

        if ($withs === []) {
            return;
        }

        $query->with($withs);
        $query->setEagerLoads(array_merge($query->getEagerLoads(), $existing));
    }

    /**
     * Reload Gantt relation dependencies on a single Model (used after undo handlers).
     */
    public function reloadModelRelations(Model $model, ?string $defaultKeyColumn = null): void
    {
        $withs = $this->collectRelationEagerLoads($model, defaultKeyColumn: $defaultKeyColumn);

        if ($withs !== []) {
            $model->load($withs);
        }
    }

    /**
     * @param  array<string, true>  $coveredBases
     * @return array<int|string, string|Closure>
     */
    private function collectRelationEagerLoads(
        Model $model,
        array $coveredBases = [],
        ?string $defaultKeyColumn = null,
    ): array {
        $withs = [];

        if ($this->resourceRelation !== null && $this->resourceRelation !== '') {
            if (! isset($coveredBases[$this->resourceRelation]) && Column::isValidRelationPath($model, $this->resourceRelation)) {
                $withs[] = $this->resourceRelation;
            }
        }

        if ($this->dependsOnRelation !== null && $this->dependsOnRelation !== '') {
            if (! isset($coveredBases[$this->dependsOnRelation]) && Column::isValidRelationPath($model, $this->dependsOnRelation)) {
                $depWith = $this->buildDependencyEagerLoad($model, $this->dependsOnRelation, $defaultKeyColumn);

                if (is_array($depWith)) {
                    foreach ($depWith as $relKey => $constraint) {
                        $withs[$relKey] = $constraint;
                    }
                } else {
                    $withs[] = $depWith;
                }
            }
        }

        return $withs;
    }

    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     capacity: float|null,
     *     tone: string|null,
     *     avatar: string|null,
     *     group: string|null,
     * }>
     */
    public function resolveResources(Request $request): array
    {
        $source = $this->resourcesSource;

        if (is_string($source) && enum_exists($source)) {
            return $this->normalizeEnumResources($source, $request);
        }

        if ($source instanceof Closure) {
            $raw = $source($request);
        } else {
            $raw = $source;
        }

        if ($raw instanceof Traversable) {
            $raw = iterator_to_array($raw);
        }

        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $normalized = [];
        $seen = [];
        $isList = array_is_list($raw);

        foreach ($raw as $rawKey => $item) {
            if ($item instanceof UnitEnum) {
                $spec = $this->normalizeEnumCase($item, $request);
            } elseif (is_array($item)) {
                $candidateKey = $item['key'] ?? ($isList ? null : $rawKey);
                $key = ScalarNormalizer::toString($candidateKey, allowBool: false);

                if ($key === '') {
                    continue;
                }

                $rawLabel = $item['label'] ?? null;
                $label = is_string($rawLabel) && $rawLabel !== ''
                    ? $rawLabel
                    : (ScalarNormalizer::toNullableString($rawLabel, allowBool: false) ?? Str::headline($key));

                $capacity = null;

                if (array_key_exists('capacity', $item) && $item['capacity'] !== null) {
                    if (is_numeric($item['capacity'])) {
                        $capFloat = (float) $item['capacity'];

                        if (is_finite($capFloat) && $capFloat >= 0.0) {
                            $capacity = $capFloat;
                        }
                    }
                } elseif ($this->defaultCapacity instanceof Closure) {
                    $capacity = $this->evaluateCapacityClosure($key, $request);
                }

                $rawTone = $item['tone'] ?? null;
                $tone = $rawTone instanceof BackedEnum
                    ? ScalarNormalizer::toString($rawTone)
                    : (is_string($rawTone) && $rawTone !== '' ? $rawTone : null);

                $rawAvatar = $item['avatar'] ?? null;
                $avatar = is_string($rawAvatar) && $rawAvatar !== '' ? $rawAvatar : null;

                $rawGroup = $item['group'] ?? null;
                $group = is_string($rawGroup) && $rawGroup !== '' ? $rawGroup : null;

                $spec = [
                    'key' => $key,
                    'label' => $label,
                    'capacity' => $capacity,
                    'tone' => $tone,
                    'avatar' => $avatar,
                    'group' => $group,
                ];
            } else {
                $key = $isList
                    ? ScalarNormalizer::toString($item, allowBool: false)
                    : ScalarNormalizer::toString($rawKey, allowBool: false);

                if ($key === '') {
                    continue;
                }

                $label = $isList
                    ? $key
                    : (ScalarNormalizer::toNullableString($item, allowBool: false) ?? Str::headline($key));

                $spec = [
                    'key' => $key,
                    'label' => $label,
                    'capacity' => $this->defaultCapacity instanceof Closure
                        ? $this->evaluateCapacityClosure($key, $request)
                        : null,
                    'tone' => null,
                    'avatar' => null,
                    'group' => null,
                ];
            }

            if (isset($seen[$spec['key']])) {
                continue;
            }

            $seen[$spec['key']] = true;
            $normalized[] = $spec;
        }

        return $normalized;
    }

    /**
     * @return array<string, string>
     */
    public function resolveResourceLabelMap(Request $request): array
    {
        $labels = [];

        foreach ($this->resolveResources($request) as $spec) {
            $labels[$spec['key']] = $spec['label'];
        }

        return $labels;
    }

    /**
     * @return list<string>|null
     */
    public function allowedResourceTargets(Request $request): ?array
    {
        if (! $this->hasExplicitResources) {
            return null;
        }

        $targets = array_values(array_map(
            static fn (array $spec): string => $spec['key'],
            $this->resolveResources($request),
        ));

        if ($this->allowUnassignedReassign && ! in_array('', $targets, true)) {
            $targets[] = '';
        }

        return $targets;
    }

    public function validateResolvedResourceTarget(string $resource, mixed $row, Request $request): void
    {
        if ($this->resourceTargetValidator === null) {
            return;
        }

        $outcome = ($this->resourceTargetValidator)($resource, $row, $request);

        if ($outcome === true) {
            return;
        }

        $message = is_string($outcome) && trim($outcome) !== ''
            ? $outcome
            : trans('tabula::tabula.validation.in');

        throw ValidationException::withMessages([
            'resource' => [$message],
        ]);
    }

    public function resolveRowResourceKey(mixed $row): string
    {
        if ($this->resourceColumn !== null) {
            $raw = $this->extractAttributeValue($row, $this->resourceColumn);

            return $this->normalizeResourceKey($raw);
        }

        if ($this->resourceRelation !== null) {
            $related = $this->resolveRelationValue($row, $this->resourceRelation);

            if (is_object($related) || is_array($related)) {
                $keyCol = $this->resourceRelationKeyColumn;

                if ($keyCol !== null) {
                    return $this->normalizeResourceKey(data_get($related, $keyCol));
                }

                $raw = $related instanceof Model ? $related->getKey() : data_get($related, 'id');

                return $this->normalizeResourceKey($raw);
            }

            if ($this->resourceRelationKeyColumn === null && $this->resourceRelationForeignKeyColumn !== null) {
                return $this->normalizeResourceKey($this->extractAttributeValue($row, $this->resourceRelationForeignKeyColumn));
            }
        }

        return '';
    }

    public function executeReschedule(
        mixed $row,
        string $startDate,
        ?string $endDate,
        ?string $resource,
        Request $request,
    ): ComponentInteractionResult {
        $handler = $this->onRescheduleHandler;

        if ($handler === null) {
            return ComponentInteractionResult::updated($row);
        }

        $tz = $this->resolveRequestTimezone($request);
        $params = (new ReflectionFunction($handler))->getParameters();

        $startArg = $this->coerceDateParameter($params[1] ?? null, $startDate, $tz);
        $endArg = $endDate !== null ? $this->coerceDateParameter($params[2] ?? null, $endDate, $tz) : null;
        $paramCount = count($params);

        if ($paramCount >= 5) {
            $resourceArg = $this->coerceResourceParameter($params[3], $resource);
            $result = $handler($row, $startArg, $endArg, $resourceArg, $request);
        } elseif ($paramCount === 4) {
            if ($this->isRequestParameter($params[3])) {
                $result = $handler($row, $startArg, $endArg, $request);
            } else {
                $resourceArg = $this->coerceResourceParameter($params[3], $resource);
                $result = $handler($row, $startArg, $endArg, $resourceArg);
            }
        } elseif ($paramCount === 3) {
            $result = $this->isRequestParameter($params[2])
                ? $handler($row, $startArg, $request)
                : $handler($row, $startArg, $endArg);
        } else {
            $result = $handler($row, $startArg);
        }

        return $result instanceof ComponentInteractionResult
            ? $result
            : ComponentInteractionResult::updated($row);
    }

    public function executeResize(
        mixed $row,
        string $startDate,
        string $endDate,
        string $edge,
        Request $request,
    ): ComponentInteractionResult {
        if ($this->onResizeHandler === null) {
            if ($this->resizeUsesReschedule && $this->onRescheduleHandler !== null) {
                return $this->executeReschedule($row, $startDate, $endDate, null, $request);
            }

            return ComponentInteractionResult::updated($row);
        }

        $handler = $this->onResizeHandler;
        $tz = $this->resolveRequestTimezone($request);
        $params = (new ReflectionFunction($handler))->getParameters();

        $startArg = $this->coerceDateParameter($params[1] ?? null, $startDate, $tz);
        $endArg = $this->coerceDateParameter($params[2] ?? null, $endDate, $tz);
        $paramCount = count($params);

        if ($paramCount >= 5) {
            $result = $handler($row, $startArg, $endArg, $edge, $request);
        } elseif ($paramCount === 4) {
            $result = $this->isRequestParameter($params[3])
                ? $handler($row, $startArg, $endArg, $request)
                : $handler($row, $startArg, $endArg, $edge);
        } elseif ($paramCount === 3) {
            $result = $this->isRequestParameter($params[2])
                ? $handler($row, $startArg, $request)
                : $handler($row, $startArg, $endArg);
        } else {
            $result = $handler($row, $startArg);
        }

        return $result instanceof ComponentInteractionResult
            ? $result
            : ComponentInteractionResult::updated($row);
    }

    public function executeReassign(
        mixed $row,
        string $resourceKey,
        ?string $startDate,
        ?string $endDate,
        Request $request,
    ): ComponentInteractionResult {
        $handler = $this->onReassignHandler;

        if ($handler === null) {
            return ComponentInteractionResult::updated($row);
        }

        $tz = $this->resolveRequestTimezone($request);
        $params = (new ReflectionFunction($handler))->getParameters();
        $paramCount = count($params);

        $targetArg = $this->coerceResourceParameter($params[1] ?? null, $resourceKey);
        $startArg = $startDate !== null ? $this->coerceDateParameter($params[2] ?? null, $startDate, $tz) : null;
        $endArg = $endDate !== null ? $this->coerceDateParameter($params[3] ?? null, $endDate, $tz) : null;

        if ($paramCount >= 5) {
            $result = $handler($row, $targetArg, $startArg, $endArg, $request);
        } elseif ($paramCount === 4) {
            $result = $this->isRequestParameter($params[3])
                ? $handler($row, $targetArg, $startArg, $request)
                : $handler($row, $targetArg, $startArg, $endArg);
        } elseif ($paramCount === 3) {
            $result = $this->isRequestParameter($params[2])
                ? $handler($row, $targetArg, $request)
                : $handler($row, $targetArg, $startArg);
        } elseif ($paramCount === 2) {
            $result = $handler($row, $targetArg);
        } else {
            $result = $handler($row);
        }

        return $result instanceof ComponentInteractionResult
            ? $result
            : ComponentInteractionResult::updated($row);
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, mixed>
     */
    protected function resolveSchemaProps(
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        return $this->schemaProps($request, $table, $config);
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, mixed>
     */
    public function schemaProps(
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $canReschedule = $this->hasRescheduleHandler()
            && ($table !== null && $config !== null
                ? PolicyResolver::authorizeGanttRescheduleForSchema($this, $table, $config, $request)
                : $this->isRescheduleAuthorized($request));

        $canResize = $this->hasResizeHandler()
            && ($table !== null && $config !== null
                ? PolicyResolver::authorizeGanttResizeForSchema($this, $table, $config, $request)
                : $this->isResizeAuthorized($request));

        $canReassign = $this->hasReassignHandler()
            && ($table !== null && $config !== null
                ? PolicyResolver::authorizeGanttReassignForSchema($this, $table, $config, $request)
                : $this->isReassignAuthorized($request));

        $capacity = null;

        if ($this->effortColumn !== null || $this->defaultCapacity !== null) {
            $capacity = [
                'enabled' => true,
                'effort_column' => $this->effortColumn,
                'unit' => $this->effortUnit,
                'default_capacity' => is_float($this->defaultCapacity) ? $this->defaultCapacity : null,
                'per' => $this->capacityPer,
                'warning_threshold' => $this->warningThreshold,
                'danger_threshold' => $this->dangerThreshold,
            ];
        }

        return [
            'date_paginated' => true,
            'start_date_column' => $this->startDateColumn,
            'end_date_column' => $this->endDateColumn,
            'title_column' => $this->titleColumn,
            'subtitle_column' => $this->subtitleColumn,
            'tone_column' => $this->toneColumn,
            'progress_column' => $this->progressColumn,
            'resource_column' => $this->resolveSchemaResourceColumn($table),
            'unassigned_label' => $this->unassignedLabel,
            'allow_unassigned_reassign' => $this->allowUnassignedReassign,
            'collapsible_resources' => $this->collapsibleResources,
            'default_collapsed_resources' => $this->defaultCollapsedResources,
            'resources' => $this->resolveResources($request),
            'default_period' => $this->defaultPeriod,
            'allowed_periods' => $this->allowedPeriods,
            'snap_unit' => $this->snapUnit,
            'working_days' => $this->workingDays,
            'show_today_line' => $this->showTodayLine,
            'has_dependencies' => $this->dependsOnColumn !== null || $this->dependsOnRelation !== null,
            'capacity' => $capacity,
            'can_reschedule' => $canReschedule,
            'can_resize' => $canResize,
            'can_reassign' => $canReassign,
        ];
    }

    /**
     * Compute per-row Gantt metadata (`meta.gantt`) only when GanttView is active.
     *
     * @param  array{
     *     encoder: RowKeyEncoder,
     *     tableScope: string,
     *     routeScope: string,
     *     actorScope: string|null,
     *     timezone: string,
     *     rowRawKey?: string|int,
     *     rowEncodedKey?: string,
     *     resourceLabels?: array<string, string>,
     * }  $rowCtx
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     resource_key: string,
     *     resource_label: string,
     *     is_milestone: bool,
     *     progress: float|null,
     *     effort: float|null,
     *     depends_on: list<string>,
     *     can_reschedule: bool,
     *     can_resize: bool,
     *     can_reassign: bool,
     * }
     */
    public function serializeRowMeta(
        mixed $row,
        Request $request,
        array $rowCtx,
        AbstractTable $table,
        TableConfig $config,
    ): array {
        $resourceLabels = $rowCtx['resourceLabels'] ?? $this->resolveResourceLabelMap($request);
        $resourceKey = $this->resolveRowResourceKey($row);
        $resourceLabel = $this->resolveRowResourceLabel($row, $resourceKey, $resourceLabels);

        $rowRawKey = $rowCtx['rowRawKey'] ?? data_get($row, $config->getRowKey());
        $rowEncodedKey = $rowCtx['rowEncodedKey'] ?? (
            (is_int($rowRawKey) || is_string($rowRawKey)) && $rowRawKey !== ''
                ? $rowCtx['encoder']->encode($rowRawKey, $rowCtx['tableScope'], $rowCtx['routeScope'], $rowCtx['actorScope'])
                : ''
        );

        return [
            'resource_key' => $resourceKey,
            'resource_label' => $resourceLabel,
            'is_milestone' => $this->resolveIsMilestone($row, $request, $rowCtx['timezone']),
            'progress' => $this->resolveProgress($row),
            'effort' => $this->resolveEffort($row),
            'depends_on' => $this->resolveDependsOn(
                row: $row,
                rowCtx: $rowCtx,
                config: $config,
                rowRawKey: $rowRawKey,
                rowEncodedKey: $rowEncodedKey,
            ),
            'can_reschedule' => $this->hasRescheduleHandler()
                && PolicyResolver::authorizeGanttReschedule($this, $table, $config, $request, $row),
            'can_resize' => $this->hasResizeHandler()
                && PolicyResolver::authorizeGanttResize($this, $table, $config, $request, $row),
            'can_reassign' => $this->hasReassignHandler()
                && PolicyResolver::authorizeGanttReassign($this, $table, $config, $request, $row),
        ];
    }

    private function usesRescheduleFallbackForResize(): bool
    {
        return $this->onResizeHandler === null && $this->resizeUsesReschedule && $this->onRescheduleHandler !== null;
    }

    /**
     * @return string|array<string, Closure>
     */
    private function buildDependencyEagerLoad(Model $model, string $relationPath, ?string $defaultKeyColumn = null): string|array
    {
        if (str_contains($relationPath, '.')) {
            return $relationPath;
        }

        try {
            $relation = Relation::noConstraints(static fn (): mixed => $model->{$relationPath}());
        } catch (Throwable) {
            return $relationPath;
        }

        if (! $relation instanceof Relation || $relation instanceof MorphTo) {
            return $relationPath;
        }

        $related = $relation->getRelated();
        $selectCols = null;

        if ($relation instanceof BelongsTo) {
            $ownerKey = $relation->getOwnerKeyName();
            $keyCol = $this->dependsOnKeyColumn ?? $ownerKey;
            $selectCols = [
                $related->qualifyColumn($ownerKey),
                $related->qualifyColumn($keyCol),
            ];
        } elseif ($relation instanceof BelongsToMany) {
            $relatedKey = $relation->getRelatedKeyName();
            $keyCol = $this->dependsOnKeyColumn ?? $relatedKey;
            $selectCols = [
                $related->qualifyColumn($relatedKey),
                $related->qualifyColumn($keyCol),
            ];
        } elseif ($relation instanceof HasOneOrMany) {
            $keyCol = $this->dependsOnKeyColumn ?? $related->getKeyName();
            $selectCols = [
                $related->qualifyColumn($keyCol),
                $relation->getQualifiedForeignKeyName(),
            ];

            if ($relation instanceof MorphOneOrMany) {
                $selectCols[] = $relation->getQualifiedMorphType();
            }
        }

        if ($selectCols === null) {
            return $relationPath;
        }

        $extraKeyCol = $this->resolveDefaultDependencySelectColumn($model, $related, $defaultKeyColumn);

        if ($extraKeyCol !== null) {
            $selectCols[] = $extraKeyCol;
        }

        $selectCols = array_values(array_unique($selectCols));

        return [$relationPath => static fn (mixed $q): mixed => $q->select($selectCols)];
    }

    private function resolveDefaultDependencySelectColumn(
        Model $model,
        Model $related,
        ?string $defaultKeyColumn,
    ): ?string {
        if ($this->dependsOnKeyColumn !== null || $defaultKeyColumn === null || $defaultKeyColumn === '') {
            return null;
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $defaultKeyColumn) !== 1) {
            return null;
        }

        $existsOnRelated = $related->getTable() === $model->getTable()
            || SchemaColumnCache::nullable($related->getConnection(), $related->getTable(), $defaultKeyColumn) !== null;

        return $existsOnRelated ? $related->qualifyColumn($defaultKeyColumn) : null;
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     */
    private function resolveSchemaResourceColumn(?AbstractTable $table): ?string
    {
        if ($this->resourceColumn !== null) {
            return $this->resourceColumn;
        }

        if ($this->resourceRelationForeignKeyColumn !== null) {
            return $this->resourceRelationForeignKeyColumn;
        }

        if ($this->resourceRelation === null || $table === null || $table->dataSource() !== null) {
            return null;
        }

        $relationName = $this->resourceRelation;

        if (str_contains($relationName, '.')) {
            return null;
        }

        try {
            $model = $table->query()->getModel();

            if (! Column::isSafeRelationMethod($model, $relationName)) {
                return null;
            }

            $relation = Relation::noConstraints(static fn (): mixed => $model->{$relationName}());

            if ($relation instanceof BelongsTo && ! $relation instanceof MorphTo) {
                return $relation->getForeignKeyName();
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @param  class-string<UnitEnum>  $enumClass
     * @return list<array{
     *     key: string,
     *     label: string,
     *     capacity: float|null,
     *     tone: string|null,
     *     avatar: string|null,
     *     group: string|null,
     * }>
     */
    private function normalizeEnumResources(string $enumClass, Request $request): array
    {
        $items = [];

        foreach ($enumClass::cases() as $case) {
            $items[] = $this->normalizeEnumCase($case, $request);
        }

        return $items;
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     capacity: float|null,
     *     tone: string|null,
     *     avatar: string|null,
     *     group: string|null,
     * }
     */
    private function normalizeEnumCase(UnitEnum $case, Request $request): array
    {
        $key = ScalarNormalizer::toString($case, allowBool: false);
        $label = method_exists($case, 'label')
            ? (string) $case->label()
            : Str::headline($case->name);

        $tone = null;

        if (method_exists($case, 'tone')) {
            $rawTone = $case->tone();
            $tone = $rawTone instanceof BackedEnum
                ? ScalarNormalizer::toString($rawTone)
                : (is_string($rawTone) && $rawTone !== '' ? $rawTone : null);
        }

        return [
            'key' => $key,
            'label' => $label,
            'capacity' => $this->defaultCapacity instanceof Closure
                ? $this->evaluateCapacityClosure($key, $request)
                : null,
            'tone' => $tone,
            'avatar' => null,
            'group' => null,
        ];
    }

    private function evaluateCapacityClosure(string $resourceKey, Request $request): ?float
    {
        if (! $this->defaultCapacity instanceof Closure) {
            return null;
        }

        $value = ($this->defaultCapacity)($resourceKey, $request);

        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        $float = (float) $value;

        return is_finite($float) && $float >= 0.0 ? $float : null;
    }

    /**
     * @param  array<string, string>  $resourceLabels
     */
    private function resolveRowResourceLabel(mixed $row, string $resourceKey, array $resourceLabels): string
    {
        if ($resourceKey === '') {
            return $this->unassignedLabel;
        }

        if (isset($resourceLabels[$resourceKey]) && $resourceLabels[$resourceKey] !== '') {
            return $resourceLabels[$resourceKey];
        }

        if ($this->resourceRelation !== null) {
            $related = $this->resolveRelationValue($row, $this->resourceRelation);

            if (is_object($related) || is_array($related)) {
                $relLabel = ScalarNormalizer::toNullableString(
                    data_get($related, $this->resourceRelationLabelColumn),
                    allowBool: false,
                );

                if ($relLabel !== null && $relLabel !== '') {
                    return $relLabel;
                }
            }
        }

        if ($this->resourceLabelColumn !== null) {
            $colLabel = ScalarNormalizer::toNullableString(
                $this->extractAttributeValue($row, $this->resourceLabelColumn),
                allowBool: false,
            );

            if ($colLabel !== null && $colLabel !== '') {
                return $colLabel;
            }
        }

        return $resourceKey;
    }

    private function resolveIsMilestone(mixed $row, Request $request, string $timezone): bool
    {
        if ($this->milestoneCondition instanceof Closure) {
            return (bool) ($this->milestoneCondition)($row, $request);
        }

        if (! $this->milestoneCondition) {
            return false;
        }

        if ($this->endDateColumn === null) {
            return true;
        }

        $rawEnd = $this->extractAttributeValue($row, $this->endDateColumn);

        if ($rawEnd === null || $rawEnd === '') {
            return true;
        }

        $rawStart = $this->extractAttributeValue($row, $this->startDateColumn);
        $start = $this->parseDateInTimezone($rawStart, $timezone);
        $end = $this->parseDateInTimezone($rawEnd, $timezone);

        if ($start === null || $end === null) {
            return false;
        }

        return $start->toDateString() === $end->toDateString();
    }

    private function resolveProgress(mixed $row): ?float
    {
        if ($this->progressColumn === null) {
            return null;
        }

        $raw = $this->extractAttributeValue($row, $this->progressColumn);

        if (! is_numeric($raw)) {
            return null;
        }

        $float = (float) $raw;

        if (! is_finite($float)) {
            return null;
        }

        return round(min(100.0, max(0.0, $float)), 2);
    }

    private function resolveEffort(mixed $row): ?float
    {
        if ($this->effortColumn === null) {
            return null;
        }

        $raw = $this->extractAttributeValue($row, $this->effortColumn);

        if (! is_numeric($raw)) {
            return null;
        }

        $float = (float) $raw;

        return is_finite($float) ? $float : null;
    }

    /**
     * @param  array{
     *     encoder: RowKeyEncoder,
     *     tableScope: string,
     *     routeScope: string,
     *     actorScope: string|null,
     *     timezone: string,
     * }  $rowCtx
     * @return list<string>
     */
    private function resolveDependsOn(
        mixed $row,
        array $rowCtx,
        TableConfig $config,
        mixed $rowRawKey,
        string $rowEncodedKey,
    ): array {
        $candidates = [];

        if ($this->dependsOnRelation !== null) {
            $related = $this->resolveRelationValue($row, $this->dependsOnRelation, allowCollection: true);
            $items = [];

            if ($related instanceof Model || (is_object($related) && ! $related instanceof Traversable)) {
                $items = [$related];
            } elseif (is_iterable($related)) {
                foreach ($related as $entry) {
                    $items[] = $entry;
                }
            }

            $rowKeyCol = $config->getRowKey();

            foreach ($items as $item) {
                if ($this->dependsOnKeyColumn !== null) {
                    $candidates[] = data_get($item, $this->dependsOnKeyColumn);
                } elseif ($item instanceof Model) {
                    $candidates[] = $item->getAttribute($rowKeyCol) ?? $item->getKey();
                } else {
                    $candidates[] = data_get($item, $rowKeyCol);
                }
            }
        } elseif ($this->dependsOnColumn !== null) {
            $raw = $this->extractAttributeValue($row, $this->dependsOnColumn);

            if (is_string($raw)) {
                $trimmed = trim($raw);

                if ($trimmed !== '') {
                    if (str_starts_with($trimmed, '[')) {
                        $decoded = json_decode($trimmed, true);

                        if (is_array($decoded)) {
                            $candidates = $decoded;
                        }
                    } else {
                        $candidates = array_map('trim', explode(',', $trimmed));
                    }
                }
            } elseif (is_int($raw) || $raw instanceof BackedEnum) {
                $candidates = [$raw];
            } elseif (is_iterable($raw)) {
                foreach ($raw as $entry) {
                    $candidates[] = $entry;
                }
            }
        }

        if ($candidates === []) {
            return [];
        }

        $isIntRowKey = is_int($rowRawKey);
        $encoded = [];
        $seen = [];

        foreach ($candidates as $rawCandidate) {
            $rawId = ScalarNormalizer::enumValue($rawCandidate);

            if (is_string($rawId)) {
                $rawId = trim($rawId);

                if ($rawId === '') {
                    continue;
                }

                if (
                    $isIntRowKey
                    && preg_match('/^-?(?:0|[1-9][0-9]*)$/', $rawId) === 1
                    && filter_var($rawId, FILTER_VALIDATE_INT) !== false
                ) {
                    $rawId = (int) $rawId;
                } elseif ($isIntRowKey) {
                    continue;
                }
            } elseif (! is_int($rawId)) {
                continue;
            }

            if ($rawId === $rowRawKey) {
                continue;
            }

            $token = $rowCtx['encoder']->encode(
                $rawId,
                $rowCtx['tableScope'],
                $rowCtx['routeScope'],
                $rowCtx['actorScope'],
            );

            if ($token === $rowEncodedKey || isset($seen[$token])) {
                continue;
            }

            $seen[$token] = true;
            $encoded[] = $token;
        }

        return $encoded;
    }

    private function extractAttributeValue(mixed $row, string $attribute): mixed
    {
        $path = JsonPathSql::isJsonPath($attribute)
            ? str_replace('->', '.', $attribute)
            : $attribute;

        return data_get($row, $path);
    }

    private function resolveRelationValue(mixed $row, string $relationPath, bool $allowCollection = false): mixed
    {
        if (! $row instanceof Model) {
            return data_get($row, $relationPath);
        }

        $segments = explode('.', $relationPath);
        $lastIndex = count($segments) - 1;
        $current = $row;

        foreach ($segments as $index => $segment) {
            if (! $current instanceof Model || ! Column::isSafeRelationMethod($current, $segment)) {
                return null;
            }

            try {
                $next = $current->relationLoaded($segment)
                    ? $current->getRelation($segment)
                    : $current->getRelationValue($segment);
            } catch (Throwable) {
                return null;
            }

            if ($index === $lastIndex) {
                if (! $allowCollection && is_iterable($next) && ! $next instanceof Model) {
                    return null;
                }

                return $next;
            }

            if (! $next instanceof Model) {
                return null;
            }

            $current = $next;
        }

        return null;
    }

    private function normalizeResourceKey(mixed $raw): string
    {
        $unwrapped = ScalarNormalizer::enumValue($raw);

        if ($unwrapped === null || is_bool($unwrapped)) {
            return '';
        }

        $str = ScalarNormalizer::toString($unwrapped, allowBool: false);

        return $str;
    }

    private function parseDateInTimezone(mixed $value, string $timezone): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone($timezone);
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '') {
                return null;
            }

            try {
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
                    return CarbonImmutable::parse($trimmed, $timezone);
                }

                return CarbonImmutable::parse($trimmed, 'UTC')->setTimezone($timezone);
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function resolveRequestTimezone(Request $request): string
    {
        $timezone = $request->attributes->get('tabula.timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'UTC';
    }

    private function isRequestParameter(ReflectionParameter $param): bool
    {
        $type = $param->getType();

        if ($type instanceof ReflectionNamedType) {
            return ! $type->isBuiltin() && is_a($type->getName(), Request::class, true);
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && ! $member->isBuiltin() && is_a($member->getName(), Request::class, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function coerceDateParameter(?ReflectionParameter $param, string $value, string $timezone): CarbonImmutable|string
    {
        $type = $param?->getType();

        if ($type instanceof ReflectionNamedType && ! $type->isBuiltin() && is_a($type->getName(), DateTimeInterface::class, true)) {
            return CarbonImmutable::parse($value, $timezone);
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && ! $member->isBuiltin() && is_a($member->getName(), DateTimeInterface::class, true)) {
                    return CarbonImmutable::parse($value, $timezone);
                }
            }
        }

        return $value;
    }

    private function coerceResourceParameter(?ReflectionParameter $param, ?string $resourceValue): mixed
    {
        if ($resourceValue === null) {
            return null;
        }

        $type = $param?->getType();

        if ($resourceValue === '' && $param?->allowsNull() === true && $type instanceof ReflectionNamedType && enum_exists($type->getName())) {
            return null;
        }

        if ($type instanceof ReflectionNamedType && enum_exists($type->getName())) {
            $enumClass = $type->getName();

            if (is_a($enumClass, BackedEnum::class, true)) {
                $matched = $enumClass::tryFrom($resourceValue);

                if ($matched !== null) {
                    return $matched;
                }
            }
        }

        return $resourceValue;
    }
}
