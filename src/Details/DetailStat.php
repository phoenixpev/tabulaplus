<?php

declare(strict_types=1);

namespace Tabula\Details;

/**
 * Compact KPI statistic rendered inside an expanded row detail panel.
 */
final class DetailStat
{
    private ?string $tone = null;

    private ?string $icon = null;

    private ?string $description = null;

    private function __construct(
        private readonly string $label,
        private readonly string $value,
    ) {}

    public static function make(string $label, string|int|float $value): self
    {
        return new self($label, (string) $value);
    }

    public function tone(?string $tone): self
    {
        $this->tone = $tone;

        return $this;
    }

    public function icon(?string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    public function description(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /**
     * @return array{
     *     label: string,
     *     value: string,
     *     tone: string|null,
     *     icon: string|null,
     *     description: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'value' => $this->value,
            'tone' => $this->tone,
            'icon' => $this->icon,
            'description' => $this->description,
        ];
    }
}
