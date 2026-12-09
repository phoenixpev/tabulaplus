<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Components\CellComponent;

/**
 * Compact multi-stage approval status, quorum progress, SLA badge, and external reference link cell ("tabula:approval-status").
 *
 * @template TRow of mixed = Model
 *
 * @extends CellComponent<TRow>
 */
class ApprovalStatusCell extends CellComponent
{
    protected ?ApprovalChain $approvalChain = null;

    protected bool $showSlaBadge = true;

    protected bool $showQuorumCount = true;

    protected bool $compact = false;

    public static function make(?ApprovalChain $chain = null): static
    {
        $instance = new static;

        if ($chain !== null) {
            $instance->chain($chain);
        }

        return $instance;
    }

    public function chain(?ApprovalChain $chain): static
    {
        $this->approvalChain = $chain;

        return $this;
    }

    public function getChain(): ?ApprovalChain
    {
        return $this->approvalChain;
    }

    public function showSlaBadge(bool $show = true): static
    {
        $this->showSlaBadge = $show;

        return $this;
    }

    public function showQuorumCount(bool $show = true): static
    {
        $this->showQuorumCount = $show;

        return $this;
    }

    public function compact(bool $compact = true): static
    {
        $this->compact = $compact;

        return $this;
    }

    public function component(): string
    {
        return 'tabula:approval-status';
    }

    /**
     * @return array{
     *     show_sla_badge: bool,
     *     show_quorum_count: bool,
     *     compact: bool,
     *     stage_count: int,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            'show_sla_badge' => $this->showSlaBadge,
            'show_quorum_count' => $this->showQuorumCount,
            'compact' => $this->compact,
            'stage_count' => $this->approvalChain !== null ? count($this->approvalChain->getStages()) : 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        if ($this->approvalChain === null || ! $row instanceof Model) {
            return [];
        }

        return ApprovalEngine::resolveInstance()->buildCellValue($this->approvalChain, $row, $request);
    }
}
