<?php

declare(strict_types=1);

namespace Tabula\Actions\Merge;

use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\ActionContext;
use Tabula\TableConfig;

/**
 * Readonly transactional execution context passed to MergeRecordsAction::mergeUsing() and reparentUsing() handlers.
 */
final class MergeExecutionContext
{
    /** @var array<string, int>|null */
    private ?array $executedReparentCounts = null;

    private bool $fieldsApplied = false;

    private ?int $disposedCount = null;

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  EloquentCollection<int, Model>  $duplicates
     * @param  array<string, mixed>  $resolvedFields
     * @param  array<string, array{source: string, row_key: ?string, value?: mixed}>  $fieldChoices
     * @param  array<string, array<string, mixed>>  $plannedImpacts
     * @param  Closure(): void  $applyFieldsCallback
     * @param  Closure(): array<string, int>  $reparentCallback
     * @param  Closure(): int  $disposeCallback
     */
    public function __construct(
        public readonly AbstractTable $table,
        public readonly TableConfig $config,
        public readonly Request $request,
        public readonly ActionContext $actionContext,
        public readonly Model $master,
        public readonly EloquentCollection $duplicates,
        public readonly array $resolvedFields,
        public readonly array $fieldChoices,
        public readonly array $plannedImpacts,
        public readonly DuplicateDisposition $disposition,
        private readonly Closure $applyFieldsCallback,
        private readonly Closure $reparentCallback,
        private readonly Closure $disposeCallback,
    ) {}

    public function applyResolvedFieldsToMaster(): void
    {
        if ($this->fieldsApplied) {
            return;
        }

        ($this->applyFieldsCallback)();
        $this->fieldsApplied = true;
    }

    /**
     * @return array<string, int>
     */
    public function reparentDefaultRelations(): array
    {
        if ($this->executedReparentCounts !== null) {
            return $this->executedReparentCounts;
        }

        return $this->executedReparentCounts = ($this->reparentCallback)();
    }

    public function disposeDuplicates(): int
    {
        if ($this->disposedCount !== null) {
            return $this->disposedCount;
        }

        return $this->disposedCount = ($this->disposeCallback)();
    }

    /**
     * @return array<string, int>|null
     *
     * @internal
     */
    public function getExecutedReparentCounts(): ?array
    {
        return $this->executedReparentCounts;
    }
}
