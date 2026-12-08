<?php

declare(strict_types=1);

namespace Tabula\Imports;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-chunk precomputed invariants and prefetched lookup/upsert maps for batched import persistence.
 *
 * @internal
 */
final class ImportChunkContext
{
    /** @var array<string, Model> */
    public array $existingByUpsertKey = [];

    /** @var array<string, true> */
    public array $checkedUpsertKeys = [];

    /** @var array<string, true> */
    public array $untrackedUpsertKeys = [];

    /** @var array<string, true> */
    public array $prefetchedBelongsToColumns = [];

    /** @var array<string, array<string, Model>> */
    public array $belongsToMaps = [];

    /** @var array<string, true> */
    public array $prefetchedMorphToColumns = [];

    /** @var array<string, array<string, array<string, array{0: string, 1: mixed}>>> */
    public array $morphToMaps = [];

    /** @var array<string, true> */
    public array $prefetchedBelongsToManyColumns = [];

    /** @var array<string, array<string, mixed>> */
    public array $belongsToManyMaps = [];

    /** @var array<string, string> */
    public array $relationFkCache = [];

    /** @var array<string, array{0: string, 1: string}> */
    public array $morphToColumnCache = [];

    /**
     * @param  array<string, mixed>  $scopeAttributes
     */
    public function __construct(
        public bool $hasRelations = false,
        public ?Model $rootModel = null,
        public array $scopeAttributes = [],
        public ?string $upsertColumn = null,
    ) {}
}
