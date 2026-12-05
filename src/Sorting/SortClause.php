<?php

declare(strict_types=1);

namespace Tabula\Sorting;

/**
 * Immutable sort instruction pairing a column key with an asc/desc direction.
 */
final readonly class SortClause
{
    public string $direction;

    public function __construct(
        public string $column,
        string $direction = 'asc',
    ) {
        $normalized = strtolower($direction);
        $this->direction = $normalized === 'desc' ? 'desc' : 'asc';
    }

    /**
     * @return array{column: string, direction: string}
     */
    public function toArray(): array
    {
        return [
            'column' => $this->column,
            'direction' => $this->direction,
        ];
    }
}
