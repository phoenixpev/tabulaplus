<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Tabula\Enums\ActionType;

/**
 * Managed Vue component modal / slide-over drawer action primitive ("modal").
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Action<TRow>
 */
class ModalAction extends Action
{
    protected function setUp(): void
    {
        $this->type = ActionType::Modal;
    }
}
