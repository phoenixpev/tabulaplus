<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiWhatIfSimulationDriverResponse;
use Tabula\Ai\DTO\AiWhatIfSimulationRequest;

/**
 * Opt-in companion AI driver contract for schema-constrained "What-If" impact simulation translation.
 */
interface TableAiSimulationDriver extends TableAiDriver
{
    /**
     * Translate a natural-language what-if prompt into a closed-world simulation specification.
     * Implementations MUST NOT return SQL, PHP expressions, or mutate any state.
     */
    public function proposeWhatIfSimulation(AiWhatIfSimulationRequest $request): AiWhatIfSimulationDriverResponse;
}
