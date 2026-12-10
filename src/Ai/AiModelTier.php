<?php

declare(strict_types=1);

namespace Tabula\Ai;

/**
 * Coarse cost/latency class for a server-side AI capability. Never exposed to the frontend.
 */
enum AiModelTier: string
{
    case Routing = 'routing';
    case Fast = 'fast';
    case Reasoning = 'reasoning';

    /**
     * Built-in default tier per canonical capability. Only consulted when a tier maps to a model.
     */
    public static function defaultFor(string $capability): self
    {
        return match (strtolower(trim($capability))) {
            'summarize', 'export_prefill', 'schedule_prefill', 'alert_prefill' => self::Fast,
            'what_if_simulation', 'outlier_investigation', 'chart_composer' => self::Reasoning,
            default => self::Routing,
        };
    }

    public static function tryFromLoose(string $value): ?self
    {
        $normalized = strtolower(trim($value));

        return $normalized !== '' ? self::tryFrom($normalized) : null;
    }
}
