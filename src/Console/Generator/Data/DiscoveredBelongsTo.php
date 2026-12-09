<?php

declare(strict_types=1);

namespace Tabula\Console\Generator\Data;

use Illuminate\Database\Eloquent\Model;

/**
 * Discovered BelongsTo relation metadata and target display column details.
 *
 * @internal
 */
final readonly class DiscoveredBelongsTo
{
    /**
     * @param  class-string<Model>  $relatedModel
     */
    public function __construct(
        public string $method,
        public string $foreignKey,
        public string $ownerKey,
        public string $relatedModel,
        public string $relatedTable,
        public string $displayColumn,
        public bool $displayColumnIndexed,
    ) {}
}
