<?php

declare(strict_types=1);

namespace Tabula\Formatting;

use OpenSpout\Common\Entity\Style\Style;

/**
 * Static 6-char RGB hex color & OpenSpout Style lookup palette for server-side conditional formatting exports.
 */
final class ExportStylePalette
{
    /** @var array<string, array{fill: string, tinted_fill: string, font: string}> */
    public const array TONES = [
        'danger' => ['fill' => 'FFF1F2', 'tinted_fill' => 'FFE4E6', 'font' => '9F1239'],
        'warning' => ['fill' => 'FFFBEB', 'tinted_fill' => 'FEF3C7', 'font' => '92400E'],
        'success' => ['fill' => 'ECFDF5', 'tinted_fill' => 'D1FAE5', 'font' => '065F46'],
        'info' => ['fill' => 'F0F9FF', 'tinted_fill' => 'E0F2FE', 'font' => '075985'],
        'neutral' => ['fill' => 'F8FAFC', 'tinted_fill' => 'F1F5F9', 'font' => '1E293B'],
        'muted' => ['fill' => 'F9FAFB', 'tinted_fill' => 'F3F4F6', 'font' => '4B5563'],
    ];

    /** @var array<string, array{fill: string, tinted_fill: string, font: string}> */
    public const array PALETTES = [
        'emerald' => ['fill' => 'ECFDF5', 'tinted_fill' => 'D1FAE5', 'font' => '065F46'],
        'sky' => ['fill' => 'F0F9FF', 'tinted_fill' => 'E0F2FE', 'font' => '075985'],
        'amber' => ['fill' => 'FFFBEB', 'tinted_fill' => 'FEF3C7', 'font' => '92400E'],
        'rose' => ['fill' => 'FFF1F2', 'tinted_fill' => 'FFE4E6', 'font' => '9F1239'],
        'indigo' => ['fill' => 'EEF2FF', 'tinted_fill' => 'E0E7FF', 'font' => '3730A3'],
        'violet' => ['fill' => 'F5F3FF', 'tinted_fill' => 'EDE9FE', 'font' => '5B21B6'],
        'teal' => ['fill' => 'F0FDFA', 'tinted_fill' => 'CCFBF1', 'font' => '115E59'],
        'slate' => ['fill' => 'F8FAFC', 'tinted_fill' => 'F1F5F9', 'font' => '1E293B'],
    ];

    /**
     * @return array{fill: string, tinted_fill: string, font: string}|null
     */
    public static function resolveColors(?string $tone, ?string $palette): ?array
    {
        if ($palette !== null && isset(self::PALETTES[$palette])) {
            return self::PALETTES[$palette];
        }

        if ($tone !== null && isset(self::TONES[$tone])) {
            return self::TONES[$tone];
        }

        return null;
    }

    /**
     * Build an immutable OpenSpout Style from a resolved conditional formatting style array, or null if no effect.
     *
     * @param  array<string, mixed>  $resolvedStyle
     */
    public static function toOpenSpoutStyle(array $resolvedStyle): ?Style
    {
        if (! class_exists(Style::class)) {
            return null;
        }

        $tone = is_string($resolvedStyle['tone'] ?? null) ? $resolvedStyle['tone'] : null;
        $palette = is_string($resolvedStyle['palette'] ?? null) ? $resolvedStyle['palette'] : null;
        $emphasis = is_string($resolvedStyle['emphasis'] ?? null) ? $resolvedStyle['emphasis'] : 'subtle';
        $fontWeight = is_string($resolvedStyle['font_weight'] ?? null) ? $resolvedStyle['font_weight'] : null;
        $textDecoration = is_string($resolvedStyle['text_decoration'] ?? null) ? $resolvedStyle['text_decoration'] : null;

        $style = new Style;
        $hasEffect = false;

        $colors = self::resolveColors($tone, $palette);

        if ($colors !== null) {
            $fill = $emphasis === 'tinted' ? $colors['tinted_fill'] : $colors['fill'];
            $style = $style->withBackgroundColor($fill)->withFontColor($colors['font']);
            $hasEffect = true;
        }

        if (in_array($fontWeight, ['semibold', 'bold'], true)) {
            $style = $style->withFontBold(true);
            $hasEffect = true;
        }

        if ($textDecoration === 'underline') {
            $style = $style->withFontUnderline(true);
            $hasEffect = true;
        } elseif ($textDecoration === 'line_through') {
            $style = $style->withFontStrikethrough(true);
            $hasEffect = true;
        }

        return $hasEffect ? $style : null;
    }
}
