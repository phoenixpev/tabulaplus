<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Tabula\Enums\ActionType;

/**
 * Laravel route / URL navigation or dispatch action primitive ("route").
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Action<TRow>
 */
class RouteAction extends Action
{
    protected function setUp(): void
    {
        $this->type = ActionType::Route;
    }
}
