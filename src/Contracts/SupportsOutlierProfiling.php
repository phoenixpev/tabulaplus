<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiColumnProfileSpec;
use Tabula\Ai\DTO\AiDistributionProfile;
use Tabula\Query\TableQueryContext;

/**
 * Optional DataSource contract for computing bounded, zero-PII column distribution
 * statistics under TableGuardrails enforcement.
 */
interface SupportsOutlierProfiling
{
    /**
     * Compute aggregate distribution stats for the given allowlisted column specs.
     *
     * @param  list<AiColumnProfileSpec>  $columnSpecs
     * @param  list<array{enum_key: string, enum_attribute: string, enum_values: list<string>, target_key: string, target_attribute: string}>  $crossNullPairs
     */
    public function profileOutlierDistributions(
        TableQueryContext $context,
        array $columnSpecs,
        array $crossNullPairs,
        int $rowScanCap,
        float $sigmaThreshold,
        ?int $maxExecutionMs = null,
    ): AiDistributionProfile;
}
