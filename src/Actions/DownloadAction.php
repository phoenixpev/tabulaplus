<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Tabula\Enums\ActionType;

/**
 * Direct file stream / download action primitive ("download").
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Action<TRow>
 */
class DownloadAction extends Action
{
    protected function setUp(): void
    {
        $this->type = ActionType::Download;
    }
}
