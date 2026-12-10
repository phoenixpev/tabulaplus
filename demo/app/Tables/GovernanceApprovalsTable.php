<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Team;
use Illuminate\Http\Request;
use Tabula\Actions\SubmitForApprovalAction;
use Tabula\Actions\WithdrawApprovalAction;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalStage;
use Tabula\Approvals\RejectionBehavior;
use Tabula\Columns\DateColumn;
use Tabula\Filters\SelectFilter;
use Tabula\Plugins\ApprovalPlugin;
use Tabula\TableConfig;

/**
 * Showcases FEAT-03: Multi-stage approval chains (manager_review -> finance_director)
 * with maker-checker self-approval guard, SLA deadlines, and Submit/Withdraw actions.
 */
final class GovernanceApprovalsTable extends AbstractDemoOrderTable
{
    public static function approvalChain(): ApprovalChain
    {
        return ApprovalChain::make('order_discount_approval')
            ->store('database')
            ->submissionDriver('chain', [
                'from_states' => [OrderStatus::Processing->value, OrderStatus::Cancelled->value],
                'withdraw_to_status' => OrderStatus::Processing->value,
                'allow_resubmit' => true,
            ])
            ->statusColumn('status')
            ->pendingStatus(OrderStatus::Pending->value)
            ->approvedStatus(OrderStatus::Completed->value)
            ->rejectedStatus(OrderStatus::Cancelled->value)
            ->cancelledStatus(OrderStatus::Processing->value)
            ->onReject(RejectionBehavior::RejectRequest)
            ->stages([
                ApprovalStage::make('manager_review', 'Manager Review')
                    ->authorize(static fn (Request $request): bool => in_array(
                        $request->user()?->role,
                        [UserRole::Manager, UserRole::Admin],
                        true,
                    ))
                    ->minApprovals(1)
                    ->slaHours(24)
                    ->requireCommentOnApprove(false)
                    ->requireCommentOnReject(true),

                ApprovalStage::make('finance_director', 'Finance Director')
                    ->authorize(static fn (Request $request): bool => $request->user()?->role === UserRole::Admin)
                    ->minApprovals(1)
                    ->slaHours(48)
                    ->allowReturnToPrevious(true)
                    ->requireCommentOnApprove(false)
                    ->requireCommentOnReject(true),
            ])
            ->preventSelfApproval(creatorColumn: null, modifierColumn: null);
    }

    public function authorize(Request $request): bool
    {
        return true;
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $config
            ->inertiaPropName('governanceApprovalsTable')
            ->routeNamePrefix('demo.governance.approvals')
            ->urlParamPrefix('gov_approvals')
            ->allowRowSelection(true, allowSelectAllMatching: false)
            ->allowGuestMutations(false)
            ->plugin(
                (new ApprovalPlugin(chain: self::approvalChain()))
                    ->withSubmitAction(
                        static fn (SubmitForApprovalAction $action): SubmitForApprovalAction => $action
                            ->requireNote(false)
                            ->allowResubmit(true)
                            ->authorize(static fn (Request $request): bool => $request->user() !== null),
                    )
                    ->withWithdrawAction(
                        static fn (WithdrawApprovalAction $action): WithdrawApprovalAction => $action
                            ->withdrawTo(OrderStatus::Processing->value),
                    ),
            );
    }

    public function columns(): array
    {
        return [
            ...$this->orderIdentityColumns(),

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc')
                ->format('date'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')
                ->options(OrderStatus::options()),

            SelectFilter::make('category', 'Category')
                ->options(OrderCategory::options()),

            SelectFilter::make('team_id', 'Team')
                ->options(static fn (): array => Team::query()
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->mapWithKeys(static fn (string $name, int|string $id): array => [(string) $id => $name])
                    ->all()),
        ];
    }
}
