<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Closure;
use Tabula\Columns\Concerns\HasRelationAggregate;

/**
 * Relation existence column registering Eloquent withExists(["{$relation} as {$attribute}"]).
 *
 * @template TRow of \Illuminate\Database\Eloquent\Model = \Illuminate\Database\Eloquent\Model
 *
 * @extends BooleanColumn<TRow>
 */
class ExistsColumn extends BooleanColumn
{
    use HasRelationAggregate;

    public function relation(string $relation, ?Closure $constraint = null): static
    {
        return $this->setRelationAggregate($relation, $constraint);
    }

    protected function aggregateMethod(): string
    {
        return 'withExists';
    }
}
