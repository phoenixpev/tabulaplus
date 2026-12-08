<?php

declare(strict_types=1);

namespace Tabula\Filters;

use Illuminate\Database\Eloquent\Model;

/**
 * Multi-value allowlisted filter applying whereIn() with optional async, query-derived, and cascading options.
 *
 * @template TRow of Model = Model
 *
 * @extends SelectFilter<TRow>
 */
class MultiSelectFilter extends SelectFilter
{
    protected bool $multiple = true;
}
