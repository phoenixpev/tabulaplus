<?php

declare(strict_types=1);

namespace Tabula\Automations\RowTriggers;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Enums\RowTriggerEvent;

/**
 * Immutable evaluation context passed to RowTrigger condition callbacks and RowTriggerEngine.
 */
final readonly class RowTriggerContext
{
    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  array<string, mixed>|null  $before
     * @param  list<string>  $changedColumns
     * @param  list<string>  $visitedChain
     */
    public function __construct(
        public string $tableName,
        public string $tableClass,
        public RowTriggerEvent $event,
        public string $rowId,
        public string $rowKey,
        public ?array $before,
        public array $changedColumns,
        public ?Authenticatable $actor,
        public ?Request $request,
        public ?string $tenantScope,
        public CarbonImmutable $now,
        public int $depth = 0,
        public array $visitedChain = [],
        public bool $isDryRun = false,
    ) {}
}
