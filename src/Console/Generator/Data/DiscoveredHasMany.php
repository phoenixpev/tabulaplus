<?php

declare(strict_types=1);

namespace Tabula\Console\Generator\Data;

use Illuminate\Database\Eloquent\Model;

/**
 * Discovered HasMany relation metadata for optional CountColumn aggregate generation.
 *
 * @internal
 */
final readonly class DiscoveredHasMany
{
    /**
     * @param  class-string<Model>  $relatedModel
     */
    public function __construct(
        public string $method,
        public string $foreignKey,
        public string $relatedModel,
        public string $relatedTable,
    ) {}
}
