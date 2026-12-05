<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Query\TableQueryContext;
use Tabula\Security\PolicyResolver;
use Tabula\TableConfig;

/**
 * Calendar agenda layout mode ("tabula:view-calendar") with timezone-aware range querying and optional event rescheduling.
 */
class CalendarView extends TableViewMode
{
    protected string $dateColumn = 'created_at';

    protected ?string $endDateColumn = null;

    protected ?string $titleColumn = null;

    protected ?string $toneColumn = null;

    protected string $defaultGranularity = 'month';

    protected ?Closure $onRescheduleHandler = null;

    protected bool|Closure $authorizeReschedule = true;

    protected bool $explicitAuthorizeReschedule = false;

    protected bool $transactionalReschedule = true;

    public static function make(): static
    {
        return new static;
    }

    public function key(): string
    {
        return 'calendar';
    }

    public function label(): string
    {
        return 'Calendar';
    }

    public function component(): string
    {
        return 'tabula:view-calendar';
    }

    public function icon(): ?string
    {
        return $this->customIcon ?? 'calendar';
    }

    public function dateColumn(string $column): static
    {
        $this->dateColumn = $column;

        return $this;
    }

    public function getDateColumn(): string
    {
        return $this->dateColumn;
    }

    public function endDateColumn(?string $column): static
    {
        $this->endDateColumn = $column;

        return $this;
    }

    public function titleColumn(?string $column): static
    {
        $this->titleColumn = $column;

        return $this;
    }

    public function toneColumn(?string $column): static
    {
        $this->toneColumn = $column;

        return $this;
    }

    public function defaultGranularity(string $granularity): static
    {
        $normalized = strtolower($granularity);

        if (! in_array($normalized, ['month', 'week', 'day'], true)) {
            throw new InvalidArgumentException("Invalid CalendarView granularity [{$granularity}]. Expected month, week, or day.");
        }

        $this->defaultGranularity = $normalized;

        return $this;
    }

    public function onReschedule(?Closure $handler, bool $transactional = true): static
    {
        $this->onRescheduleHandler = $handler;
        $this->transactionalReschedule = $transactional;

        return $this;
    }

    public function authorizeReschedule(bool|Closure $condition): static
    {
        $this->authorizeReschedule = $condition;
        $this->explicitAuthorizeReschedule = true;

        return $this;
    }

    public function hasExplicitAuthorizeReschedule(): bool
    {
        return $this->explicitAuthorizeReschedule;
    }

    public function hasRescheduleHandler(): bool
    {
        return $this->onRescheduleHandler !== null;
    }

    public function isTransactionalReschedule(): bool
    {
        return $this->transactionalReschedule;
    }

    public function isRescheduleAuthorized(Request $request, mixed $row = null): bool
    {
        if (is_bool($this->authorizeReschedule)) {
            return $this->authorizeReschedule;
        }

        $reflection = new ReflectionFunction($this->authorizeReschedule);
        $params = $reflection->getParameters();

        if ($row === null) {
            if (count($params) <= 1) {
                return (bool) ($this->authorizeReschedule)($request);
            }

            return true;
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && is_a($firstType->getName(), Model::class, true)) {
            return (bool) ($this->authorizeReschedule)($row, $request);
        }

        return (bool) ($this->authorizeReschedule)($request, $row);
    }

    public function executeReschedule(mixed $row, string $startDate, ?string $endDate, Request $request): ComponentInteractionResult
    {
        $handler = $this->onRescheduleHandler;

        if ($handler === null) {
            return ComponentInteractionResult::updated($row);
        }

        $timezone = $request->attributes->get('tabula.timezone');
        $tz = is_string($timezone) && $timezone !== '' ? $timezone : 'UTC';

        $reflection = new ReflectionFunction($handler);
        $params = $reflection->getParameters();

        $startArg = $this->coerceDateParameter($params[1] ?? null, $startDate, $tz);
        $endArg = $endDate !== null ? $this->coerceDateParameter($params[2] ?? null, $endDate, $tz) : null;
        $paramCount = count($params);

        if ($paramCount >= 4) {
            $result = $handler($row, $startArg, $endArg, $request);
        } elseif ($paramCount === 3) {
            $thirdType = $params[2]->getType();
            $expectsRequest = $thirdType instanceof ReflectionNamedType
                && ! $thirdType->isBuiltin()
                && is_a($thirdType->getName(), Request::class, true);
            $result = $handler($row, $startArg, $expectsRequest ? $request : $endArg);
        } else {
            $result = $handler($row, $startArg);
        }

        if ($result instanceof ComponentInteractionResult) {
            return $result;
        }

        return ComponentInteractionResult::updated($row);
    }

    public function modifyQuery(TableQueryContext $context): void
    {
        $query = $context->query();

        if (! $query instanceof EloquentBuilder && ! $query instanceof QueryBuilder) {
            return;
        }

        $start = $this->queryParam($context, 'calendar_start');
        $end = $this->queryParam($context, 'calendar_end');

        if ($start === null && $end === null) {
            return;
        }

        $tz = $context->state->timezone;
        $column = $query instanceof EloquentBuilder
            ? $query->getModel()->qualifyColumn($this->dateColumn)
            : $this->dateColumn;

        if ($start !== null) {
            try {
                $utcStart = CarbonImmutable::parse($start, $tz)->startOfDay()->utc();
                $query->where($column, '>=', $utcStart->toDateTimeString());
            } catch (\Throwable) {
                // Ignore unparseable range parameters.
            }
        }

        if ($end !== null) {
            try {
                $utcEnd = CarbonImmutable::parse($end, $tz)->endOfDay()->utc();
                $query->where($column, '<=', $utcEnd->toDateTimeString());
            } catch (\Throwable) {
                // Ignore unparseable range parameters.
            }
        }
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     */
    public function schemaProps(
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $canReschedule = $this->onRescheduleHandler !== null
            && ($table !== null && $config !== null
                ? PolicyResolver::authorizeCalendarRescheduleForSchema($this, $table, $config, $request)
                : $this->isRescheduleAuthorized($request));

        return [
            'date_column' => $this->dateColumn,
            'end_date_column' => $this->endDateColumn,
            'title_column' => $this->titleColumn,
            'tone_column' => $this->toneColumn,
            'default_granularity' => $this->defaultGranularity,
            'can_reschedule' => $canReschedule,
        ];
    }

    private function queryParam(TableQueryContext $context, string $key): ?string
    {
        $prefix = $context->config->getUrlParamPrefix();
        $raw = $prefix !== null && $prefix !== ''
            ? $context->request->query("{$prefix}.{$key}")
            : $context->request->query($key);

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function coerceDateParameter(?\ReflectionParameter $param, string $value, string $timezone): CarbonImmutable|string
    {
        $type = $param?->getType();

        if ($type instanceof ReflectionNamedType && is_a($type->getName(), DateTimeInterface::class, true)) {
            return CarbonImmutable::parse($value, $timezone);
        }

        return $value;
    }
}
