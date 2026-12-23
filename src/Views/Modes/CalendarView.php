<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Http\Request;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Query\DateWindowResolver;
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

    public function viewType(): string
    {
        return 'calendar';
    }

    /**
     * @return list<string>
     */
    public function supportedDatePeriods(): array
    {
        return ['day', 'week', 'month'];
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

    public function toneColumn(?string $column): static
    {
        $this->toneColumn = $column;

        return $this;
    }

    public function getToneColumn(): ?string
    {
        return $this->toneColumn;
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
        return $this->authorizeRowCallback($this->authorizeReschedule, $request, $row);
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

    public function isDatePaginated(): bool
    {
        return true;
    }

    public function defaultSortColumn(): ?string
    {
        return $this->dateColumn;
    }

    public function defaultSortDirection(): string
    {
        return 'asc';
    }

    public function getDefaultDatePeriod(): string
    {
        return $this->defaultGranularity;
    }

    public function aiViewMetadata(
        Request $request,
        array $sensitivityContext,
        int $maxEnumOptions = 50,
    ): array {
        $metadata = [
            'default_date_period' => $this->defaultGranularity,
        ];

        if (! $this->isColumnSensitiveOrHidden($this->dateColumn, $sensitivityContext)) {
            $metadata['date_column'] = $this->dateColumn;
        }

        if ($this->endDateColumn !== null
            && $this->endDateColumn !== ''
            && ! $this->isColumnSensitiveOrHidden($this->endDateColumn, $sensitivityContext)) {
            $metadata['end_date_column'] = $this->endDateColumn;
        }

        return $metadata;
    }

    public function modifyQuery(TableQueryContext $context): void
    {
        DateWindowResolver::applyRangeToQuery($context->query(), $context, $this);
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
            'date_paginated' => true,
            'date_column' => $this->dateColumn,
            'end_date_column' => $this->endDateColumn,
            'title_column' => $this->titleColumn,
            'tone_column' => $this->toneColumn,
            'default_granularity' => $this->defaultGranularity,
            'can_reschedule' => $canReschedule,
        ];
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
