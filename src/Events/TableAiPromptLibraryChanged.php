<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Audit and observability event dispatched when a stored AI prompt template is created, updated, or deleted.
 */
final class TableAiPromptLibraryChanged
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  'created'|'updated'|'deleted'  $action
     * @param  'personal'|'team'  $scope
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $action,
        public readonly string $templateId,
        public readonly string $scope,
        public readonly string $actorId,
        public readonly mixed $user = null,
    ) {}
}
