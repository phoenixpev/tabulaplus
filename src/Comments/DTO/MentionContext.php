<?php

declare(strict_types=1);

namespace Tabula\Comments\DTO;

use Illuminate\Http\Request;
use Tabula\AbstractTable;

/**
 * Tenant, table, row, and actor context passed to MentionCandidateResolver.
 */
final readonly class MentionContext
{
    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public string $tableName,
        public string $tableClass,
        public mixed $row,
        public ?string $tenantScope,
        public Request $request,
        public mixed $actor,
    ) {}
}
