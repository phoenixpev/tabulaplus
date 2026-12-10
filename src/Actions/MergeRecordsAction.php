<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use Tabula\Actions\DryRun\DryRunConfig;
use Tabula\Actions\Merge\DuplicateDisposition;
use Tabula\Actions\Merge\MergeConflict;
use Tabula\Actions\Merge\MergeExecutionContext;
use Tabula\Actions\Merge\MergeField;
use Tabula\Actions\Merge\MergeMasterStrategy;
use Tabula\Actions\Merge\MergeRelationImpact;
use Tabula\Approvals\ApprovalChain;
use Tabula\Enums\ActionType;
use Tabula\Enums\DetailPresentation;

/**
 * Strictly opt-in bulk action opening a side-by-side record merge & deduplication wizard across 2..6 rows.
 *
 * @template TRow of Model = Model
 *
 * @extends BulkAction<TRow>
 */
class MergeRecordsAction extends BulkAction
{
    public const int MIN_ALLOWED_ROWS = 2;

    public const int MAX_ALLOWED_ROWS = 6;

    protected int $minRowsCount = 2;

    protected int $maxRowsCount = 4;

    /** @var list<MergeField> */
    protected array $mergeFields = [];

    /** @var list<MergeRelationImpact> */
    protected array $relationImpacts = [];

    protected MergeMasterStrategy|Closure $masterStrategy = MergeMasterStrategy::Oldest;

    protected ?Closure $displayLabelResolver = null;

    /** @var list<Closure> */
    protected array $conflictCheckers = [];

    protected DuplicateDisposition $disposition = DuplicateDisposition::SoftDelete;

    /** @var array<string, mixed>|Closure|null */
    protected array|Closure|null $archiveAttrs = null;

    protected ?Closure $disposeDuplicateCallback = null;

    protected ?Closure $mergeHandler = null;

    protected ?string $dangerConfirmPhrase = null;

    protected ?string $dangerConfirmTitle = null;

    protected ?string $dangerConfirmMessage = null;

    protected ?ApprovalChain $mergeApprovalChain = null;

    protected ?Closure $mergeApprovalCondition = null;

    protected bool $revalidateOnApprovalCommit = true;

    protected int $previewTokenTtlSeconds = 300;

    protected bool $respectRowLocks = true;

    protected bool $differencesOnlyDefault = false;

    protected bool $includeTrashedRecords = false;

    public static function make(string $key = 'merge_records', ?string $label = 'Merge Records'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->icon = 'git-merge';
        $this->transactional = true;
        $this->allowPartialFailures = false;
        $this->maxRecords($this->maxRowsCount);
        $this->modal(
            component: 'tabula:merge-records',
            presentation: DetailPresentation::Modal,
            props: $this->buildModalProps(),
            drawerWidth: '2xl',
        );
    }

    public function transactional(bool $enabled = true): static
    {
        if (! $enabled) {
            throw new LogicException('MergeRecordsAction must always execute transactionally.');
        }

        $this->transactional = true;

        return $this;
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function allowPartialFailures(bool $enabled = true): static
    {
        if ($enabled) {
            throw new LogicException('MergeRecordsAction is strictly atomic and does not support partial failures.');
        }

        $this->allowPartialFailures = false;

        return $this;
    }

    public function allowsPartialFailures(): bool
    {
        return false;
    }

    public function dryRun(bool|Closure|DryRunConfig $config = true): static
    {
        if ($config !== false) {
            throw new LogicException('MergeRecordsAction uses its dedicated two-phase merge preview instead of generic dryRun().');
        }

        return $this;
    }

    public function minRows(int $min = 2): static
    {
        $this->minRowsCount = max(self::MIN_ALLOWED_ROWS, min(self::MAX_ALLOWED_ROWS, $min));

        if ($this->maxRowsCount < $this->minRowsCount) {
            $this->maxRowsCount = $this->minRowsCount;
            $this->maxRecords($this->maxRowsCount);
        }

        return $this->syncModalConfig();
    }

    public function maxRows(int $max = 4): static
    {
        $this->maxRowsCount = max($this->minRowsCount, min(self::MAX_ALLOWED_ROWS, $max));
        $this->maxRecords($this->maxRowsCount);

        return $this->syncModalConfig();
    }

    /**
     * @param  list<MergeField|string>  $fields
     */
    public function mergeableFields(array $fields): static
    {
        $normalized = [];
        $seen = [];

        foreach ($fields as $field) {
            $obj = is_string($field) ? MergeField::make($field) : $field;

            if (! $obj instanceof MergeField) {
                throw new InvalidArgumentException('mergeableFields() expects instances of '.MergeField::class.' or field name strings.');
            }

            $name = $obj->getName();

            if (! isset($seen[$name])) {
                $seen[$name] = true;
                $normalized[] = $obj;
            }
        }

        $this->mergeFields = $normalized;

        return $this;
    }

    public function defaultMasterStrategy(MergeMasterStrategy|string|Closure $strategy): static
    {
        $this->masterStrategy = is_string($strategy) ? MergeMasterStrategy::from($strategy) : $strategy;

        return $this;
    }

    public function displayLabelUsing(Closure $callback): static
    {
        $this->displayLabelResolver = $callback;

        return $this;
    }

    /**
     * @param  list<MergeRelationImpact|string>  $relations
     */
    public function impactRelations(array $relations): static
    {
        $normalized = [];

        foreach ($relations as $relation) {
            $obj = is_string($relation) ? MergeRelationImpact::make($relation) : $relation;

            if (! $obj instanceof MergeRelationImpact) {
                throw new InvalidArgumentException('impactRelations() expects instances of '.MergeRelationImpact::class.' or relation name strings.');
            }

            $normalized[] = $obj;
        }

        $this->relationImpacts = $normalized;

        return $this;
    }

    /**
     * @param  Closure(TRow, Collection<int, TRow>, array<string, mixed>, Request, array<string, array<string, mixed>>): iterable<MergeConflict>  $callback
     */
    public function validateMergeUsing(Closure $callback): static
    {
        $this->conflictCheckers[] = $callback;

        return $this;
    }

    public function duplicateDisposition(DuplicateDisposition|string $disposition = DuplicateDisposition::SoftDelete): static
    {
        $this->disposition = is_string($disposition) ? DuplicateDisposition::from($disposition) : $disposition;

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure(TRow, TRow, Request): array<string, mixed>  $attributes
     */
    public function archiveAttributes(array|Closure $attributes): static
    {
        $this->archiveAttrs = $attributes;

        return $this;
    }

    /**
     * @param  Closure(TRow, TRow, Request, MergeExecutionContext): void  $callback
     */
    public function disposeDuplicateUsing(Closure $callback): static
    {
        $this->disposeDuplicateCallback = $callback;

        return $this;
    }

    /**
     * @param  Closure(MergeExecutionContext): (?ActionResult)  $handler
     */
    public function mergeUsing(Closure $handler): static
    {
        $this->mergeHandler = $handler;

        return $this;
    }

    public function dangerConfirm(string $phrase, ?string $title = null, ?string $message = null): static
    {
        $trimmed = trim((string) (preg_replace('/[\x00-\x1F\x7F]+/u', '', $phrase) ?? $phrase));

        if ($trimmed === '') {
            throw new InvalidArgumentException('dangerConfirm() requires a non-empty confirmation phrase.');
        }

        $this->dangerConfirmPhrase = $trimmed;
        $this->dangerConfirmTitle = $title;
        $this->dangerConfirmMessage = $message;

        return $this;
    }

    public function requireApproval(
        ApprovalChain $chain,
        ?Closure $when = null,
        bool $revalidateOnCommit = true,
    ): static {
        $this->mergeApprovalChain = $chain;
        $this->mergeApprovalCondition = $when;
        $this->revalidateOnApprovalCommit = $revalidateOnCommit;

        return $this;
    }

    public function previewTtl(int $seconds = 300): static
    {
        $this->previewTokenTtlSeconds = max(30, min(1800, $seconds));

        return $this;
    }

    public function respectRowLocks(bool $enabled = true): static
    {
        $this->respectRowLocks = $enabled;

        return $this;
    }

    public function highlightDifferencesOnly(bool $default = true): static
    {
        $this->differencesOnlyDefault = $default;

        return $this->syncModalConfig();
    }

    public function includeTrashed(bool $enabled = true): static
    {
        $this->includeTrashedRecords = $enabled;

        return $this;
    }

    public function includesTrashed(): bool
    {
        return $this->includeTrashedRecords;
    }

    public function getMinRows(): int
    {
        return $this->minRowsCount;
    }

    public function getMaxRows(): int
    {
        return $this->maxRowsCount;
    }

    /**
     * @return list<MergeField>
     */
    public function getMergeFields(): array
    {
        return $this->mergeFields;
    }

    public function getMasterStrategy(): MergeMasterStrategy|Closure
    {
        return $this->masterStrategy;
    }

    public function getDisplayLabelResolver(): ?Closure
    {
        return $this->displayLabelResolver;
    }

    /**
     * @return list<MergeRelationImpact>
     */
    public function getRelationImpacts(): array
    {
        return $this->relationImpacts;
    }

    /**
     * @return list<Closure>
     */
    public function getConflictCheckers(): array
    {
        return $this->conflictCheckers;
    }

    public function getDisposition(): DuplicateDisposition
    {
        return $this->disposition;
    }

    /**
     * @return array<string, mixed>|Closure|null
     */
    public function getArchiveAttributes(): array|Closure|null
    {
        return $this->archiveAttrs;
    }

    public function getDisposeDuplicateCallback(): ?Closure
    {
        return $this->disposeDuplicateCallback;
    }

    public function getMergeHandler(): ?Closure
    {
        return $this->mergeHandler;
    }

    public function getDangerConfirmPhrase(): ?string
    {
        return $this->dangerConfirmPhrase;
    }

    public function getDangerConfirmTitle(): ?string
    {
        return $this->dangerConfirmTitle;
    }

    public function getDangerConfirmMessage(): ?string
    {
        return $this->dangerConfirmMessage;
    }

    public function getMergeApprovalChain(): ?ApprovalChain
    {
        return $this->mergeApprovalChain;
    }

    public function getMergeApprovalCondition(): ?Closure
    {
        return $this->mergeApprovalCondition;
    }

    public function shouldRevalidateOnApprovalCommit(): bool
    {
        return $this->revalidateOnApprovalCommit;
    }

    public function getPreviewTtlSeconds(): int
    {
        return $this->previewTokenTtlSeconds;
    }

    public function respectsRowLocks(): bool
    {
        return $this->respectRowLocks;
    }

    public function highlightsDifferencesOnly(): bool
    {
        return $this->differencesOnlyDefault;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchema(Request $request, bool $forBulk = false): array
    {
        $schema = parent::toSchema($request, $forBulk);
        $schema['min_rows'] = $this->minRowsCount;
        $schema['max_rows'] = $this->maxRowsCount;
        $schema['max_records'] = $this->maxRowsCount;
        $schema['merge_config'] = [
            'min_rows' => $this->minRowsCount,
            'max_rows' => $this->maxRowsCount,
            'differences_only_default' => $this->differencesOnlyDefault,
            'disposition' => $this->disposition->value,
            'has_danger_confirm' => $this->dangerConfirmPhrase !== null,
            'danger_confirm_phrase' => $this->dangerConfirmPhrase,
            'danger_confirm_title' => $this->dangerConfirmTitle,
            'danger_confirm_message' => $this->dangerConfirmMessage,
            'has_approval_gate' => $this->mergeApprovalChain !== null,
        ];

        return $schema;
    }

    private function syncModalConfig(): static
    {
        if ($this->type === ActionType::Modal) {
            $this->modalProps = $this->buildModalProps();
        }

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildModalProps(): array
    {
        return [
            'min_rows' => $this->minRowsCount,
            'max_rows' => $this->maxRowsCount,
            'differences_only_default' => $this->differencesOnlyDefault,
        ];
    }
}
