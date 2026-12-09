<?php

declare(strict_types=1);

namespace Tabula\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Query\TableQueryContext;

/**
 * Approval workflow filter supporting select mode (status, pending_my_approval, overdue, stage:*) and boolean toggle mode.
 *
 * @template TRow of Model = Model
 *
 * @extends Filter<TRow>
 */
class ApprovalFilter extends Filter
{
    protected ?ApprovalChain $approvalChain = null;

    protected bool $booleanMode = false;

    public static function make(
        string $key,
        ApprovalChain|string|null $chainOrLabel = null,
        ApprovalChain|string|null $labelOrChain = null,
    ): static {
        $chain = $chainOrLabel instanceof ApprovalChain
            ? $chainOrLabel
            : ($labelOrChain instanceof ApprovalChain ? $labelOrChain : null);

        $label = is_string($chainOrLabel)
            ? $chainOrLabel
            : (is_string($labelOrChain) ? $labelOrChain : trans('tabula::tabula.approvals.approval_status'));

        $instance = new static($key, $label);

        if ($chain !== null) {
            $instance->chain($chain);
        }

        return $instance;
    }

    public static function pendingMyApproval(
        ApprovalChain $chain,
        string $key = 'pending_my_approval',
        ?string $label = null,
    ): static {
        $instance = new static($key, $label ?? trans('tabula::tabula.approvals.pending_my_approval'));
        $instance->chain($chain);
        $instance->booleanMode = true;

        return $instance;
    }

    public function chain(ApprovalChain $chain): static
    {
        $this->approvalChain = $chain;

        return $this;
    }

    public function getChain(): ?ApprovalChain
    {
        return $this->approvalChain;
    }

    public function isBooleanMode(): bool
    {
        return $this->booleanMode;
    }

    public function type(): string
    {
        return $this->booleanMode ? 'boolean' : 'select';
    }

    public function validationRules(Request $request): array
    {
        if ($this->booleanMode) {
            return [
                '' => ['nullable', Rule::in([true, false, 1, 0, '1', '0', 'true', 'false'])],
            ];
        }

        $values = array_column($this->buildOptions(), 'value');

        return [
            '' => ['nullable', 'string', Rule::in($values)],
        ];
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        if ($this->approvalChain === null || $value === null || $value === '') {
            return;
        }

        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $value, $context);

            return;
        }

        $engine = ApprovalEngine::resolveInstance();

        if ($this->booleanMode) {
            if ($this->isTruthyToggle($value)) {
                $engine->applyPendingMyApprovalFilter($query, $this->approvalChain, $context->request);
            }

            return;
        }

        if (! is_string($value)) {
            return;
        }

        $engine->applyApprovalFilter($query, $this->approvalChain, $value, $context->request);
    }

    public function toSchema(Request $request): array
    {
        $schema = parent::toSchema($request);

        if (! $this->booleanMode) {
            $schema['options'] = $this->buildOptions();
        }

        return $schema;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function buildOptions(): array
    {
        $options = [
            ['value' => 'pending_my_approval', 'label' => trans('tabula::tabula.approvals.pending_my_approval')],
            ['value' => 'pending_any', 'label' => trans('tabula::tabula.approvals.pending_any')],
            ['value' => 'overdue', 'label' => trans('tabula::tabula.approvals.overdue')],
            ['value' => 'approved', 'label' => trans('tabula::tabula.approvals.approved')],
            ['value' => 'rejected', 'label' => trans('tabula::tabula.approvals.rejected')],
        ];

        if ($this->approvalChain !== null) {
            foreach ($this->approvalChain->getStages() as $stage) {
                $options[] = [
                    'value' => 'stage:'.$stage->getKey(),
                    'label' => $stage->getLabel(),
                ];
            }
        }

        return $options;
    }

    private function isTruthyToggle(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true'], true);
        }

        return false;
    }
}
