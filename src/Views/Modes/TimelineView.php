<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Tabula\Enums\DateBucket;
use Tabula\Enums\TimelineOrientation;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableQueryContext;
use Tabula\TableBuilder;

/**
 * Chronological vertical activity stream or horizontal Gantt schedule layout mode ("tabula:view-timeline").
 */
class TimelineView extends TableViewMode
{
    protected string $startDateColumn = 'created_at';

    protected ?string $endDateColumn = null;

    protected ?string $titleColumn = null;

    protected ?string $subtitleColumn = null;

    protected ?string $toneColumn = null;

    protected DateBucket $groupBucket = DateBucket::Day;

    protected TimelineOrientation $orientation = TimelineOrientation::Vertical;

    protected ?string $defaultPeriod = null;

    protected bool $allowOrientationSwitch = false;

    public static function make(): static
    {
        return new static;
    }

    public function key(): string
    {
        return 'timeline';
    }

    public function label(): string
    {
        return 'Timeline';
    }

    public function component(): string
    {
        return 'tabula:view-timeline';
    }

    public function icon(): ?string
    {
        return $this->customIcon ?? 'clock';
    }

    public function viewType(): string
    {
        return 'timeline';
    }

    /**
     * @return list<string>
     */
    public function supportedDatePeriods(): array
    {
        return DateWindowResolver::PERIODS;
    }

    public function dateColumn(string $column): static
    {
        $this->startDateColumn = $column;

        return $this;
    }

    public function startDateColumn(string $column): static
    {
        $this->startDateColumn = $column;

        return $this;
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

    public function subtitleColumn(?string $column): static
    {
        $this->subtitleColumn = $column;

        return $this;
    }

    public function toneColumn(?string $column): static
    {
        $this->toneColumn = $column;

        return $this;
    }

    public function groupBucket(DateBucket $bucket): static
    {
        $this->groupBucket = $bucket;

        return $this;
    }

    public function orientation(TimelineOrientation $orientation): static
    {
        $this->orientation = $orientation;

        return $this;
    }

    public function defaultPeriod(string $period): static
    {
        $normalized = strtolower(trim($period));

        if (! in_array($normalized, ['day', 'week', 'month', 'quarter'], true)) {
            throw new InvalidArgumentException("Invalid TimelineView period [{$period}]. Expected day, week, month, or quarter.");
        }

        $this->defaultPeriod = $normalized;

        return $this;
    }

    public function allowOrientationSwitch(bool $enabled = true): static
    {
        $this->allowOrientationSwitch = $enabled;

        return $this;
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
        if ($this->defaultPeriod !== null) {
            return $this->defaultPeriod;
        }

        return $this->groupBucket === DateBucket::Quarter ? 'quarter' : 'month';
    }

    public function aiViewMetadata(
        Request $request,
        array $sensitivityContext,
        int $maxEnumOptions = 50,
    ): array {
        $metadata = [
            'default_date_period' => $this->getDefaultDatePeriod(),
            'orientation' => $this->orientation->value,
            'group_bucket' => $this->groupBucket->value,
        ];

        if (! $this->isColumnSensitiveOrHidden($this->startDateColumn, $sensitivityContext)) {
            $metadata['date_column'] = $this->startDateColumn;
        }

        if ($this->endDateColumn !== null
            && $this->endDateColumn !== ''
            && ! $this->isColumnSensitiveOrHidden($this->endDateColumn, $sensitivityContext)) {
            $metadata['end_date_column'] = $this->endDateColumn;
        }

        return $metadata;
    }

    public function viewOptionValidationRules(TableBuilder $builder, Request $request): array
    {
        if (! $this->allowOrientationSwitch) {
            return [];
        }

        return [
            'orientation' => [
                'nullable',
                'string',
                Rule::in([TimelineOrientation::Vertical->value, TimelineOrientation::Horizontal->value]),
            ],
        ];
    }

    public function aiViewOptionSchema(
        TableBuilder $builder,
        Request $request,
        array $sensitivityContext,
        int $maxEnumOptions = 50,
    ): array {
        if (! $this->allowOrientationSwitch) {
            return [];
        }

        return [
            'orientation' => [
                'type' => ['string', 'null'],
                'enum' => [TimelineOrientation::Vertical->value, TimelineOrientation::Horizontal->value, null],
                'description' => 'Timeline layout orientation ("vertical" or "horizontal").',
            ],
        ];
    }

    public function modifyQuery(TableQueryContext $context): void
    {
        DateWindowResolver::applyRangeToQuery($context->query(), $context, $this);
    }

    public function schemaProps(Request $request): array
    {
        return [
            'date_paginated' => true,
            'date_column' => $this->startDateColumn,
            'start_date_column' => $this->startDateColumn,
            'end_date_column' => $this->endDateColumn,
            'title_column' => $this->titleColumn,
            'subtitle_column' => $this->subtitleColumn,
            'tone_column' => $this->toneColumn,
            'group_bucket' => $this->groupBucket->value,
            'orientation' => $this->orientation->value,
            'default_period' => $this->getDefaultDatePeriod(),
        ];
    }
}
