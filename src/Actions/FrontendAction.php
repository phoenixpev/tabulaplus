<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Tabula\Enums\ActionType;

/**
 * Zero-round-trip frontend Vue event action primitive ("frontend").
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Action<TRow>
 */
class FrontendAction extends Action
{
    protected function setUp(): void
    {
        $this->type = ActionType::Frontend;
    }
}
