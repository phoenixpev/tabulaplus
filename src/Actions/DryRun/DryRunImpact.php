<?php

declare(strict_types=1);

namespace Tabula\Actions\DryRun;

use InvalidArgumentException;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Summaries\Count;
use Tabula\Summaries\Summarizer;

/**
 * Structured KPI impact metric returned inside a bulk-action dry-run preview.
 */
final class DryRunImpact
{
    private const array FORMATS = ['number', 'money', 'percent', 'text'];

    private const array TONES = ['neutral', 'info', 'success', 'warning', 'danger', 'muted'];

    /**
     * @param  int|float|string|array<string, int|float>|null  $value
     */
    private function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly int|float|string|array|null $value,
        private ?string $formatted = null,
        private ?string $format = null,
        private ?string $currency = null,
        private ?bool $inCents = null,
        private ?string $tone = null,
        private ?string $help = null,
    ) {}

    /**
     * @param  int|float|string|array<string, int|float>|null  $value
     */
    public static function metric(
        string $key,
        string $label,
        int|float|string|array|null $value,
        ?string $formatted = null,
    ): self {
        $format = match (true) {
            is_int($value) || is_float($value) => 'number',
            is_string($value) => 'text',
            default => null,
        };

        return new self($key, $label, $value, formatted: $formatted, format: $format);
    }

    /**
     * @param  int|float|array<string, int|float>  $amount
     */
    public static function money(
        string $key,
        string $label,
        int|float|array $amount,
        ?string $currency = null,
        bool $inCents = false,
    ): self {
        return new self(
            key: $key,
            label: $label,
            value: $amount,
            format: 'money',
            currency: is_array($amount) ? null : $currency,
            inCents: $inCents,
        );
    }

    public static function number(
        string $key,
        string $label,
        int|float|null $value,
        ?int $decimals = null,
    ): self {
        $formatted = ($decimals !== null && $value !== null)
            ? number_format((float) $value, max(0, $decimals))
            : null;

        return new self($key, $label, $value, formatted: $formatted, format: 'number');
    }

    public static function percent(
        string $key,
        string $label,
        int|float|null $value,
    ): self {
        return new self($key, $label, $value, format: 'percent');
    }

    /**
     * @param  Column<mixed>|null  $column
     */
    public static function fromSummarizer(
        string $columnKey,
        Summarizer $summarizer,
        mixed $value,
        ?string $formatted = null,
        ?Column $column = null,
    ): self {
        $key = "{$columnKey}.{$summarizer->getKey()}";
        $label = $summarizer->getLabel();
        $component = $column?->getComponent();

        if ($component instanceof MoneyCell && ! $summarizer instanceof Count) {
            return new self(
                key: $key,
                label: $label,
                value: is_array($value) || is_int($value) || is_float($value) || $value === null ? $value : (float) $value,
                formatted: $formatted,
                format: 'money',
                currency: $summarizer->isGroupByCurrency() || is_array($value) ? null : $component->getCurrency(),
                inCents: $component->isInCents(),
            );
        }

        if ($summarizer->isGroupByCurrency()) {
            return new self(
                key: $key,
                label: $label,
                value: is_array($value) || is_int($value) || is_float($value) || $value === null ? $value : [],
                formatted: $formatted,
                format: 'money',
                currency: is_array($value) ? null : 'USD',
                inCents: str_ends_with($columnKey, '_cents'),
            );
        }

        $normalized = is_int($value) || is_float($value) || is_string($value) || is_array($value) || $value === null
            ? $value
            : (is_scalar($value) ? (string) $value : null);

        return self::metric($key, $label, $normalized, $formatted);
    }

    public function tone(string $tone): self
    {
        if (! in_array($tone, self::TONES, true)) {
            throw new InvalidArgumentException("Unsupported dry-run impact tone [{$tone}].");
        }

        $this->tone = $tone;

        return $this;
    }

    public function formatted(?string $formatted): self
    {
        $this->formatted = $formatted;

        return $this;
    }

    public function format(string $format): self
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException("Unsupported dry-run impact format [{$format}].");
        }

        $this->format = $format;

        return $this;
    }

    public function currency(?string $currency): self
    {
        $this->currency = $currency;

        return $this;
    }

    public function inCents(bool $inCents = true): self
    {
        $this->inCents = $inCents;

        return $this;
    }

    public function help(?string $text): self
    {
        $this->help = $text;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $wireValue = $this->value === [] ? (object) [] : $this->value;

        $data = [
            'key' => $this->key,
            'label' => $this->label,
            'value' => $wireValue,
        ];

        if ($this->formatted !== null) {
            $data['formatted'] = $this->formatted;
        }

        if ($this->format !== null) {
            $data['format'] = $this->format;
        }

        if ($this->currency !== null) {
            $data['currency'] = $this->currency;
        }

        if ($this->inCents !== null) {
            $data['in_cents'] = $this->inCents;
        }

        if ($this->tone !== null) {
            $data['tone'] = $this->tone;
        }

        if ($this->help !== null) {
            $data['help'] = $this->help;
        }

        return $data;
    }
}
