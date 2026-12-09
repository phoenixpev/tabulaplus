<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Illuminate\Http\Request;

/**
 * Field definition for inline QuickCreateConfig rows.
 */
class QuickCreateField extends ActionField
{
    protected bool $isMoney = false;

    protected ?string $currency = null;

    protected ?string $currencyField = null;

    protected ?bool $inMinorUnits = null;

    public static function money(
        string $name,
        ?string $label = null,
        ?string $currency = null,
        ?bool $inMinorUnits = null,
    ): static {
        $instance = new static($name, 'number', $label);
        $instance->isMoney = true;

        if ($currency !== null) {
            $instance->currency($currency);
        }

        if ($inMinorUnits !== null) {
            $instance->inMinorUnits($inMinorUnits);
        }

        return $instance;
    }

    public function currency(string $currency): static
    {
        $normalized = strtoupper(trim($currency));
        $this->currency = $normalized !== '' ? $normalized : null;

        return $this;
    }

    public function currencyField(?string $fieldName): static
    {
        $trimmed = $fieldName !== null ? trim($fieldName) : null;
        $this->currencyField = ($trimmed !== null && $trimmed !== '') ? $trimmed : null;

        return $this;
    }

    public function inMinorUnits(bool $inMinorUnits = true): static
    {
        $this->inMinorUnits = $inMinorUnits;

        return $this;
    }

    public function inCents(bool $inCents = true): static
    {
        return $this->inMinorUnits($inCents);
    }

    public function inMajorUnits(): static
    {
        return $this->inMinorUnits(false);
    }

    public function isMoney(): bool
    {
        return $this->isMoney;
    }

    public function getCurrency(): ?string
    {
        return $this->currency;
    }

    public function getCurrencyField(): ?string
    {
        return $this->currencyField;
    }

    public function getInMinorUnits(): ?bool
    {
        return $this->inMinorUnits;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchema(Request $request): array
    {
        $schema = parent::toSchema($request);

        if ($this->isMoney) {
            $schema['money'] = [
                'currency' => $this->currency,
                'currency_field' => $this->currencyField,
                'in_minor_units' => $this->inMinorUnits,
            ];
        }

        return $schema;
    }
}
