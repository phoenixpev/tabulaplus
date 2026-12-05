<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Tabula\Enums\ActionType;

/**
 * Executable PHP function action primitive ("function").
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Action<TRow>
 */
class FunctionAction extends Action
{
    protected function setUp(): void
    {
        $this->type = ActionType::Function;
    }
}
