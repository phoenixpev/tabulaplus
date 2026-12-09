<?php

declare(strict_types=1);

namespace Tabula\Alerts;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Declarative allowlisted aggregate metric definition for threshold and delta table alerts.
 */
final class AlertMetric
{
    /** @var array{type: 'number'|'money'|'percent', currency?: string, divisor?: int|float}|null */
    private ?array $format = null;

    /** @var list<string>|null */
    private readonly ?array $deferredColumnKeys;

    /**
     * @param  list<string>|null  $deferredColumnKeys
     */
    private function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $aggregate,
        public readonly ?string $column = null,
        public readonly ?Closure $customResolver = null,
        ?array $deferredColumnKeys = null,
    ) {
        $this->deferredColumnKeys = $deferredColumnKeys;
    }

    public static function rowCount(string $label = 'Row count'): self
    {
        return new self(
            key: 'row_count',
            label: $label,
            aggregate: 'count',
            column: null,
        );
    }

    public static function sum(string $column, ?string $label = null): self
    {
        return new self(
            key: "sum:{$column}",
            label: $label ?? 'Sum of '.Str::headline($column),
            aggregate: 'sum',
            column: $column,
        );
    }

    public static function avg(string $column, ?string $label = null): self
    {
        return new self(
            key: "avg:{$column}",
            label: $label ?? 'Average '.Str::headline($column),
            aggregate: 'avg',
            column: $column,
        );
    }

    public static function min(string $column, ?string $label = null): self
    {
        return new self(
            key: "min:{$column}",
            label: $label ?? 'Min '.Str::headline($column),
            aggregate: 'min',
            column: $column,
        );
    }

    public static function max(string $column, ?string $label = null): self
    {
        return new self(
            key: "max:{$column}",
            label: $label ?? 'Max '.Str::headline($column),
            aggregate: 'max',
            column: $column,
        );
    }

    public static function custom(string $key, string $label, Closure $resolver): self
    {
        return new self(
            key: $key,
            label: $label,
            aggregate: 'custom',
            column: null,
            customResolver: $resolver,
        );
    }

    /**
     * Expand declared Sum/Average/Min/Max/Count summarizers on visible columns at schema/evaluation time.
     *
     * @param  list<string>  $columnKeys
     * @return list<self>
     */
    public static function fromColumns(array $columnKeys): array
    {
        $normalized = array_values(array_unique(array_filter(
            array_map('strval', $columnKeys),
            static fn (string $k): bool => $k !== '',
        )));

        if ($normalized === []) {
            return [];
        }

        return [
            new self(
                key: '__from_columns__',
                label: '',
                aggregate: 'count',
                deferredColumnKeys: $normalized,
            ),
        ];
    }

    public function format(string $type, ?string $currency = null, int|float|null $divisor = null): self
    {
        $normalizedType = strtolower(trim($type));

        if (! in_array($normalizedType, ['number', 'money', 'percent'], true)) {
            throw new InvalidArgumentException("Unsupported alert metric format [{$type}].");
        }

        $format = ['type' => $normalizedType];

        if ($currency !== null && trim($currency) !== '') {
            $format['currency'] = strtoupper(trim($currency));
        }

        if ($divisor !== null && (float) $divisor != 0.0) {
            $format['divisor'] = $divisor;
        }

        $this->format = $format;

        return $this;
    }

    public function isDeferredColumnExpansion(): bool
    {
        return $this->deferredColumnKeys !== null;
    }

    /**
     * Expand a deferred fromColumns() marker into concrete AlertMetric instances for visible columns.
     *
     * @param  AbstractTable<mixed>  $table
     * @return list<self>
     */
    public function expandForTable(AbstractTable $table, TableConfig $config, Request $request): array
    {
        if ($this->deferredColumnKeys === null) {
            return [$this];
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $wanted = array_flip($this->deferredColumnKeys);
        $expanded = [];

        foreach ($builder->columns() as $column) {
            if (! ($column instanceof Column) || ! $column->isVisible($request)) {
                continue;
            }

            $colKey = $column->getKey();

            if (! isset($wanted[$colKey])) {
                continue;
            }

            foreach ($column->getSummarizers() as $summarizer) {
                if ($summarizer instanceof CustomSummary) {
                    throw new InvalidArgumentException(sprintf(
                        'CustomSummary on column [%s] cannot be exposed via AlertMetric::fromColumns(); wrap it explicitly with AlertMetric::custom().',
                        $colKey,
                    ));
                }

                $aggregate = match (true) {
                    $summarizer instanceof Sum => 'sum',
                    $summarizer instanceof Average => 'avg',
                    $summarizer instanceof Min => 'min',
                    $summarizer instanceof Max => 'max',
                    $summarizer instanceof Count => 'count',
                    default => null,
                };

                if ($aggregate === null) {
                    continue;
                }

                $targetColumn = $aggregate === 'count'
                    ? null
                    : ($column->getJsonPath() ?? $column->getAttribute());
                $metricKey = "{$aggregate}:{$colKey}";
                $label = $column->getLabel().' ('.$summarizer->getLabel().')';

                $metric = new self(
                    key: $metricKey,
                    label: $label,
                    aggregate: $aggregate,
                    column: $targetColumn,
                );

                $component = $column->getComponent();

                if ($aggregate === 'count') {
                    $metric->format('number');
                } elseif ($component instanceof MoneyCell) {
                    $metric->format(
                        'money',
                        currency: $component->getCurrency(),
                        divisor: $component->isInCents() ? 100 : 1,
                    );
                } elseif ($component instanceof NumberCell) {
                    $metric->format('number');
                }

                $expanded[] = $metric;
            }
        }

        return $expanded;
    }

    /**
     * @return array{type: 'number'|'money'|'percent', currency?: string, divisor?: int|float}|null
     */
    public function getFormat(): ?array
    {
        return $this->format;
    }

    public function formatValue(int|float|null $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $numeric = (float) $value;

        if ($this->format === null) {
            return $this->formatCleanNumber($numeric);
        }

        $divisor = (float) ($this->format['divisor'] ?? 1);
        $scaled = $divisor != 0.0 ? ($numeric / $divisor) : $numeric;

        return match ($this->format['type']) {
            'money' => $this->formatMoney($scaled, $this->format['currency'] ?? 'USD'),
            'percent' => $this->formatCleanNumber($scaled, 2).'%',
            'number' => $this->formatCleanNumber($scaled),
        };
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     aggregate: string,
     *     column: string|null,
     *     format?: array{type: string, currency?: string, divisor?: int|float}|null,
     * }
     */
    public function toSchema(): array
    {
        $schema = [
            'key' => $this->key,
            'label' => $this->label,
            'aggregate' => $this->aggregate,
            'column' => $this->column,
        ];

        if ($this->format !== null) {
            $schema['format'] = $this->format;
        }

        return $schema;
    }

    private function formatMoney(float $amount, string $currency): string
    {
        $symbol = match (strtoupper($currency)) {
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            default => strtoupper($currency).' ',
        };

        return ($amount < 0 ? '-' : '').$symbol.number_format(abs($amount), 2);
    }

    private function formatCleanNumber(float $value, int $maxDecimals = 4): string
    {
        if (fmod($value, 1.0) === 0.0) {
            return number_format($value, 0);
        }

        $formatted = number_format($value, $maxDecimals);

        return rtrim(rtrim($formatted, '0'), '.');
    }
}
