<?php

declare(strict_types=1);

namespace Tabula\Formatting;

/**
 * Immutable allowlisted style value object for conditional formatting rules.
 */
final readonly class ConditionalFormattingStyle
{
    /** @var list<string> */
    public const array TONES = ['neutral', 'info', 'success', 'warning', 'danger', 'muted'];

    /** @var list<string> */
    public const array PALETTES = ['emerald', 'sky', 'amber', 'rose', 'indigo', 'violet', 'teal', 'slate'];

    /** @var list<string> */
    public const array EMPHASES = ['subtle', 'tinted', 'border_start'];

    /** @var list<string> */
    public const array FONT_WEIGHTS = ['normal', 'medium', 'semibold', 'bold'];

    /** @var list<string> */
    public const array TEXT_DECORATIONS = ['none', 'line_through', 'underline'];

    /** @var list<string> */
    public const array INDICATOR_TYPES = ['dot', 'icon', 'badge'];

    /** @var list<string> */
    public const array INDICATOR_ICONS = [
        'alertCircle',
        'check',
        'info',
        'clock',
        'sparkles',
        'lock',
        'pin',
        'arrowUp',
        'arrowDown',
    ];

    /** @var list<string> */
    public const array ALLOWED_STYLE_KEYS = [
        'tone',
        'palette',
        'emphasis',
        'font_weight',
        'text_decoration',
        'indicator',
        'tooltip',
    ];

    /** @var list<string> */
    public const array ALLOWED_INDICATOR_KEYS = ['type', 'icon', 'label'];

    /**
     * @param  array{type: string, icon?: string|null, label?: string|null}|null  $indicator
     */
    public function __construct(
        public ?string $tone = null,
        public ?string $palette = null,
        public string $emphasis = 'subtle',
        public ?string $fontWeight = null,
        public ?string $textDecoration = null,
        public ?array $indicator = null,
        public ?string $tooltip = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawIndicator = isset($data['indicator']) && is_array($data['indicator']) ? $data['indicator'] : null;
        $indicator = null;

        if ($rawIndicator !== null && is_string($rawIndicator['type'] ?? null)) {
            $indicator = [
                'type' => $rawIndicator['type'],
                'icon' => is_string($rawIndicator['icon'] ?? null) ? $rawIndicator['icon'] : null,
                'label' => is_string($rawIndicator['label'] ?? null) ? $rawIndicator['label'] : null,
            ];
        }

        return new self(
            tone: is_string($data['tone'] ?? null) ? $data['tone'] : null,
            palette: is_string($data['palette'] ?? null) ? $data['palette'] : null,
            emphasis: is_string($data['emphasis'] ?? null) ? $data['emphasis'] : 'subtle',
            fontWeight: is_string($data['font_weight'] ?? null) ? $data['font_weight'] : null,
            textDecoration: is_string($data['text_decoration'] ?? null) ? $data['text_decoration'] : null,
            indicator: $indicator,
            tooltip: is_string($data['tooltip'] ?? null) ? $data['tooltip'] : null,
        );
    }

    public function withTone(?string $tone): self
    {
        return new self(
            tone: $tone,
            palette: $tone !== null ? null : $this->palette,
            emphasis: $this->emphasis,
            fontWeight: $this->fontWeight,
            textDecoration: $this->textDecoration,
            indicator: $this->indicator,
            tooltip: $this->tooltip,
        );
    }

    public function withPalette(?string $palette): self
    {
        return new self(
            tone: $palette !== null ? null : $this->tone,
            palette: $palette,
            emphasis: $this->emphasis,
            fontWeight: $this->fontWeight,
            textDecoration: $this->textDecoration,
            indicator: $this->indicator,
            tooltip: $this->tooltip,
        );
    }

    public function withEmphasis(string $emphasis): self
    {
        return new self(
            tone: $this->tone,
            palette: $this->palette,
            emphasis: $emphasis,
            fontWeight: $this->fontWeight,
            textDecoration: $this->textDecoration,
            indicator: $this->indicator,
            tooltip: $this->tooltip,
        );
    }

    public function withFontWeight(?string $fontWeight): self
    {
        return new self(
            tone: $this->tone,
            palette: $this->palette,
            emphasis: $this->emphasis,
            fontWeight: $fontWeight,
            textDecoration: $this->textDecoration,
            indicator: $this->indicator,
            tooltip: $this->tooltip,
        );
    }

    public function withTextDecoration(?string $textDecoration): self
    {
        return new self(
            tone: $this->tone,
            palette: $this->palette,
            emphasis: $this->emphasis,
            fontWeight: $this->fontWeight,
            textDecoration: $textDecoration,
            indicator: $this->indicator,
            tooltip: $this->tooltip,
        );
    }

    /**
     * @param  array{type: string, icon?: string|null, label?: string|null}|null  $indicator
     */
    public function withIndicator(?array $indicator): self
    {
        return new self(
            tone: $this->tone,
            palette: $this->palette,
            emphasis: $this->emphasis,
            fontWeight: $this->fontWeight,
            textDecoration: $this->textDecoration,
            indicator: $indicator,
            tooltip: $this->tooltip,
        );
    }

    public function withTooltip(?string $tooltip): self
    {
        return new self(
            tone: $this->tone,
            palette: $this->palette,
            emphasis: $this->emphasis,
            fontWeight: $this->fontWeight,
            textDecoration: $this->textDecoration,
            indicator: $this->indicator,
            tooltip: $tooltip,
        );
    }

    public function hasVisualEffect(): bool
    {
        return $this->tone !== null
            || $this->palette !== null
            || $this->fontWeight !== null
            || ($this->textDecoration !== null && $this->textDecoration !== 'none')
            || $this->indicator !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'tone' => $this->tone,
            'palette' => $this->palette,
            'emphasis' => $this->emphasis,
            'font_weight' => $this->fontWeight,
            'text_decoration' => $this->textDecoration,
            'indicator' => $this->indicator,
            'tooltip' => $this->tooltip,
        ];
    }
}
