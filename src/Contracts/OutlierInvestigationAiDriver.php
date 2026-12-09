<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiOutlierInvestigationDriverResponse;
use Tabula\Ai\DTO\AiOutlierInvestigationRequest;

/**
 * Optional capability interface for TableAiDriver implementations that support
 * aggregate-only outlier & data-quality investigation filter card generation.
 */
interface OutlierInvestigationAiDriver extends TableAiDriver
{
    /**
     * Propose 0-N explainable investigative filter cards from server-computed distribution profiles.
     */
    public function investigateOutliers(
        AiOutlierInvestigationRequest $request,
    ): AiOutlierInvestigationDriverResponse;
}
