<?php

declare(strict_types=1);

namespace Tabula\Actions;

/**
 * Single-row action placement wrapper.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Action<TRow>
 */
class RowAction extends Action {}
