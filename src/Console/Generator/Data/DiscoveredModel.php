<?php

declare(strict_types=1);

namespace Tabula\Console\Generator\Data;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * Discovered Eloquent model metadata, casts, visibility, and relations.
 *
 * @internal
 */
final readonly class DiscoveredModel
{
    /**
     * @param  class-string<Model>  $fqcn
     * @param  list<string>  $hidden
     * @param  array<string, class-string<BackedEnum>>  $enumCasts
     * @param  array<string, string>  $scalarCasts
     * @param  list<DiscoveredBelongsTo>  $belongsTo
     * @param  list<DiscoveredHasMany>  $hasMany
     */
    public function __construct(
        public string $fqcn,
        public string $table,
        public ?string $connection,
        public string $primaryKey,
        public bool $usesSoftDeletes,
        public bool $usesTimestamps,
        public bool $hasPolicy,
        public array $hidden,
        public array $enumCasts,
        public array $scalarCasts,
        public array $belongsTo,
        public array $hasMany,
    ) {}
}
