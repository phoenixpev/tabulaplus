<?php

declare(strict_types=1);

namespace Tabula\Console\Generator\Data;

/**
 * Incoming foreign key reference pointing to the introspected table from another table.
 *
 * @internal
 */
final readonly class IncomingForeignKey
{
    public function __construct(
        public ?string $name,
        public string $localTable,
        public string $localColumn,
        public string $foreignColumn,
    ) {}
}
