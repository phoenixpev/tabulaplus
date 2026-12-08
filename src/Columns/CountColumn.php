<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Closure;
use Tabula\Columns\Concerns\HasRelationAggregate;

/**
 * Relation count column registering Eloquent withCount(["{$relation} as {$attribute}"]).
 *
 * @template TRow of \Illuminate\Database\Eloquent\Model = \Illuminate\Database\Eloquent\Model
 *
 * @extends NumberColumn<TRow>
 */
class CountColumn extends NumberColumn
{
    use HasRelationAggregate;

    public function relation(string $relation, ?Closure $constraint = null): static
    {
        return $this->setRelationAggregate($relation, $constraint);
    }

    protected function aggregateMethod(): string
    {
        return 'withCount';
    }
}
