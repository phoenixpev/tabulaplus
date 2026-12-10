<?php

declare(strict_types=1);

namespace Tabula\Filters;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Tabula\Enums\DatePreset;
use Tabula\Query\TableQueryContext;
use Tabula\Support\JsonPathSql;

/**
 * Date range filter supporting explicit {from, to} bounds and timezone-aware rolling DatePresets converted to UTC.
 *
 * @template TRow of Model = Model
 *
 * @extends Filter<TRow>
 */
class DateRangeFilter extends Filter
{
    /** @var list<DatePreset> */
    protected array $presets = [];

    protected bool $useWhereDate = false;

    protected function setUp(): void
    {
        $this->presets = DatePreset::cases();
    }

    public function type(): string
    {
        return 'date_range';
    }

    /**
     * @param  list<DatePreset>  $presets
     */
    public function withPresets(array $presets): static
    {
        $this->presets = array_values($presets);

        return $this;
    }

    public function whereDate(bool $enabled = true): static
    {
        $this->useWhereDate = $enabled;

        return $this;
    }

    public function usesWhereDate(): bool
    {
        return $this->useWhereDate;
    }

    public function validationRules(Request $request): array
    {
        $presetValues = array_map(
            static fn (DatePreset $preset): string => $preset->value,
            $this->presets,
        );

        return [
            '' => [
                'nullable',
                'array',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }

                    $from = $value['from'] ?? null;
                    $to = $value['to'] ?? null;

                    if (is_string($from) && $from !== '' && is_string($to) && $to !== '' && $to < $from) {
                        $fail('The end date must be a date after or equal to the start date.');
                    }
                },
            ],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'preset' => ['nullable', 'string', Rule::in($presetValues)],
        ];
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        if (! is_array($value) || $value === []) {
            return;
        }

        $timezone = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
        [$startLocal, $endLocal] = $this->resolveLocalBounds($value, $context->state->now, $timezone);

        if ($startLocal === null && $endLocal === null) {
            return;
        }

        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $value, $context);

            return;
        }

        $useWhereDate = $this->useWhereDate;
        $applyBounds = static function (Builder $q, mixed $target) use ($startLocal, $endLocal, $useWhereDate): void {
            if ($useWhereDate) {
                if ($startLocal !== null) {
                    $q->whereDate($target, '>=', $startLocal->toDateString());
                }

                if ($endLocal !== null) {
                    $q->whereDate($target, '<=', $endLocal->toDateString());
                }

                return;
            }

            if ($startLocal !== null) {
                $q->where($target, '>=', $startLocal->setMicrosecond(0)->utc());
            }

            if ($endLocal !== null) {
                $q->where($target, '<=', $endLocal->setMicrosecond(0)->utc());
            }
        };

        if ($this->jsonPath !== null) {
            $applyBounds($query, JsonPathSql::expression($query, $this->jsonPath));

            return;
        }

        $this->applyQualifiedColumn($query, static function (Builder $q, string $qualifiedColumn) use ($applyBounds): void {
            $applyBounds($q, $qualifiedColumn);
        });
    }

    public function toSchema(Request $request): array
    {
        return [
            ...parent::toSchema($request),
            'presets' => array_map(
                static fn (DatePreset $preset): array => [
                    'value' => $preset->value,
                    'label' => trans("tabula::tabula.filters.presets.{$preset->value}"),
                ],
                $this->presets,
            ),
        ];
    }

    /**
     * Resolve local actor-timezone [start, end] Carbon bounds from explicit {from, to} or preset filter input.
     *
     * @param  array<string, mixed>  $value
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    public function resolveLocalBounds(array $value, string $frozenNow, string $timezone): array
    {
        $presetRaw = $value['preset'] ?? null;

        if (is_string($presetRaw) && $presetRaw !== '') {
            $preset = DatePreset::tryFrom($presetRaw);

            if ($preset === null || ! in_array($preset, $this->presets, true)) {
                return [null, null];
            }

            $now = CarbonImmutable::parse($frozenNow !== '' ? $frozenNow : 'now', 'UTC')
                ->setTimezone($timezone);

            return match ($preset) {
                DatePreset::Today => [$now->startOfDay(), $now->endOfDay()],
                DatePreset::Yesterday => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay()],
                DatePreset::Last7Days => [$now->subDays(6)->startOfDay(), $now->endOfDay()],
                DatePreset::Last30Days => [$now->subDays(29)->startOfDay(), $now->endOfDay()],
                DatePreset::ThisMonth => [$now->startOfMonth()->startOfDay(), $now->endOfMonth()->endOfDay()],
                DatePreset::LastMonth => [
                    $now->subMonthNoOverflow()->startOfMonth()->startOfDay(),
                    $now->subMonthNoOverflow()->endOfMonth()->endOfDay(),
                ],
                DatePreset::ThisQuarter => [$now->startOfQuarter()->startOfDay(), $now->endOfQuarter()->endOfDay()],
                DatePreset::YearToDate => [$now->startOfYear()->startOfDay(), $now->endOfDay()],
            };
        }

        $fromRaw = $value['from'] ?? null;
        $toRaw = $value['to'] ?? null;

        $from = is_string($fromRaw) && $fromRaw !== ''
            ? CarbonImmutable::createFromFormat('Y-m-d', $fromRaw, $timezone)?->startOfDay()
            : null;
        $to = is_string($toRaw) && $toRaw !== ''
            ? CarbonImmutable::createFromFormat('Y-m-d', $toRaw, $timezone)?->endOfDay()
            : null;

        return [$from, $to];
    }
}
