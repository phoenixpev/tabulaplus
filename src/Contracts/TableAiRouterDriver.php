<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiIntentRouteDriverResponse;
use Tabula\Ai\DTO\AiIntentRouteRequest;

/**
 * Optional capability interface for TableAiDriver implementations that can classify a
 * natural-language prompt into one or more Tabula AI capability tokens (FEAT-44, stage 1).
 *
 * Implementations MUST NOT be trusted: PHP re-intersects every returned token with the
 * actor's gated capability set before dispatch.
 */
interface TableAiRouterDriver extends TableAiDriver
{
    public function routeIntent(AiIntentRouteRequest $request): AiIntentRouteDriverResponse;
}
