<?php

declare(strict_types=1);

namespace Tabula\Plugins;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\SubmitForApprovalAction;
use Tabula\Actions\WithdrawApprovalAction;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalSubmissionManager;
use Tabula\Columns\Column;
use Tabula\Components\Cells\ApprovalStatusCell;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Contracts\TablePlugin;
use Tabula\Filters\ApprovalFilter;
use Tabula\TableBuilder;
use Tabula\Tabs\TableTab;

/**
 * Opt-in plugin wiring ApprovalStatusCell, Pending My Approval tab, ApprovalFilter, and review/submit/withdraw actions.
 */
final class ApprovalPlugin implements TablePlugin
{
    private ?Closure $submitConfigure = null;

    private bool $attachSubmitAction = false;

    private bool $attachSubmitBulk = true;

    private string $submitActionKey = 'submit_approval';

    private ?Closure $withdrawConfigure = null;

    private bool $attachWithdrawAction = false;

    private string $withdrawActionKey = 'withdraw_approval';

    public function __construct(
        public readonly ApprovalChain $chain,
        public readonly bool $statusColumn = true,
        public readonly bool $pendingMyApprovalTab = true,
        public readonly bool $approvalFilter = true,
        public readonly bool $rowAction = true,
        public readonly bool $bulkAction = true,
        public readonly bool $allowBulkPartialFailures = true,
        public readonly string $columnKey = 'approval_status',
        public readonly string $actionKey = 'review_approval',
    ) {}

    /**
     * Opt-in attachment of SubmitForApprovalAction (row and optionally bulk) using the chain's or custom driver.
     *
     * @param  Closure(SubmitForApprovalAction): void|null  $configure
     */
    public function withSubmitAction(
        ?Closure $configure = null,
        bool $bulk = true,
        string $key = 'submit_approval',
    ): self {
        $this->attachSubmitAction = true;
        $this->submitConfigure = $configure;
        $this->attachSubmitBulk = $bulk;
        $this->submitActionKey = $key;

        return $this;
    }

    /**
     * Opt-in attachment of WithdrawApprovalAction when the active submission driver supports withdrawal.
     *
     * @param  Closure(WithdrawApprovalAction): void|null  $configure
     */
    public function withWithdrawAction(
        ?Closure $configure = null,
        string $key = 'withdraw_approval',
    ): self {
        $this->attachWithdrawAction = true;
        $this->withdrawConfigure = $configure;
        $this->withdrawActionKey = $key;

        return $this;
    }

    public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void
    {
        if ($this->statusColumn) {
            $builder->addColumn(
                Column::make($this->columnKey, trans('tabula::tabula.approvals.approval_status'))
                    ->component(ApprovalStatusCell::make($this->chain)),
            );
        }

        if ($this->pendingMyApprovalTab) {
            $builder->addTab(TableTab::pendingMyApproval($this->chain));
        }

        if ($this->approvalFilter) {
            $builder->addFilter(
                ApprovalFilter::make('approval_status', $this->chain, trans('tabula::tabula.approvals.approval_status')),
            );
        }

        if ($this->attachSubmitAction) {
            $submitRow = $this->chain->toSubmitAction($this->submitActionKey);

            if ($this->submitConfigure !== null) {
                ($this->submitConfigure)($submitRow);
            }

            $builder->addRowAction($submitRow);

            if ($this->attachSubmitBulk) {
                $submitBulk = $this->chain->toSubmitAction($this->submitActionKey)
                    ->allowPartialFailures($this->allowBulkPartialFailures);

                if ($this->submitConfigure !== null) {
                    ($this->submitConfigure)($submitBulk);
                }

                $builder->addBulkAction($submitBulk);
            }
        }

        if ($this->attachWithdrawAction && $this->driverSupportsWithdraw()) {
            $withdraw = $this->chain->toWithdrawAction($this->withdrawActionKey);

            if ($this->withdrawConfigure !== null) {
                ($this->withdrawConfigure)($withdraw);
            }

            $builder->addRowAction($withdraw);
        }

        if ($this->rowAction) {
            $builder->addRowAction($this->chain->toAction($this->actionKey));
        }

        if ($this->bulkAction) {
            $bulk = $this->chain->toAction($this->actionKey);

            if ($this->allowBulkPartialFailures) {
                $bulk->allowPartialFailures(true);
            }

            $builder->addBulkAction($bulk);
        }
    }

    private function driverSupportsWithdraw(): bool
    {
        $configured = $this->chain->getSubmissionDriver();

        if ($configured instanceof ApprovalSubmissionDriver) {
            return $configured->supportsWithdraw();
        }

        $container = Container::getInstance();
        $manager = $container->bound(ApprovalSubmissionManager::class)
            ? $container->make(ApprovalSubmissionManager::class)
            : new ApprovalSubmissionManager;

        return $manager->driver(
            is_string($configured) ? $configured : null,
            $this->chain->getSubmissionDriverOptions(),
        )->supportsWithdraw();
    }
}
