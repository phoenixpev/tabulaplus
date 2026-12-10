<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\DryRun\DryRunConfig;
use Tabula\Actions\DryRun\DryRunContext;
use Tabula\Actions\DryRun\DryRunImpact;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\RedactionStrategy;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\Governance\ExportApprovalConfig;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Governance\ExportQuotaConfig;
use Tabula\Exports\Governance\ExportReasonConfig;
use Tabula\Exports\Governance\ExportRedactionProfile;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;

/**
 * Showcases FEAT-01 (Export Governance, DLP Redaction, Quotas, Reason & Approval)
 * and FEAT-02 (Bulk-Action Dry-Run & Impact Preview).
 */
final class GovernanceOrdersTable extends AbstractDemoOrderTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $config
            ->inertiaPropName('governanceOrdersTable')
            ->routeNamePrefix('demo.governance')
            ->urlParamPrefix('gov_orders')
            ->allowRowSelection(true, allowSelectAllMatching: true)
            ->allowGuestMutations(false);
    }

    public function columns(): array
    {
        return [
            ...$this->orderIdentityColumns(),

            EnumColumn::make('category', 'Category')
                ->sortable()
                ->component(
                    EnumCell::make()
                        ->enum(OrderCategory::class)
                        ->colors([
                            'electronics' => 'info',
                            'software' => 'success',
                            'furniture' => 'warning',
                            'services' => 'neutral',
                        ]),
                ),

            TextColumn::make('currency', 'Currency')
                ->sortable(),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true),

            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->unindexedOk()
                ->alignRight(),

            TextColumn::make('customer_email', 'Customer Email')
                ->searchable()
                ->sensitive()
                ->component(
                    MaskedTextCell::make()
                        ->revealable(static fn (Request $request): bool => $request->user()?->role?->canMutate() === true)
                        ->exportUnmasked(static fn (Request $request): bool => $request->user()?->role === UserRole::Admin),
                ),

            TextColumn::make('customer.tax_id', 'Tax ID (DLP)')
                ->sensitive()
                ->component(
                    MaskedTextCell::make()
                        ->revealable(static fn (Request $request): bool => $request->user()?->role === UserRole::Admin)
                        ->exportUnmasked(static fn (Request $request): bool => $request->user()?->role === UserRole::Admin),
                ),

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

    public function bulkActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            BulkAction::make('bulk_reprice_high_value', 'Apply Loyalty Rebate (Dry-Run)')
                ->icon('percent')
                ->fields([
                    ActionField::number('discount_pct', 'Rebate Percentage (%)')
                        ->default(5)
                        ->min(1)
                        ->max(25)
                        ->required(),
                ])
                ->confirm(
                    'Preview & Apply Loyalty Rebate',
                    'Review eligible volume, skipped cancelled orders, and warnings before committing.',
                    'Commit Rebate',
                )
                ->dryRun(
                    DryRunConfig::make()
                        ->impact(static function (DryRunContext $context): array {
                            $pct = max(1.0, min(25.0, (float) $context->input('discount_pct', 5)));
                            $totalVolumeCents = (int) $context->sum('amount_cents');
                            $rebateCents = (int) round($totalVolumeCents * ($pct / 100));

                            return [
                                DryRunImpact::number('eligible_orders', 'Eligible Orders', $context->eligibleCount()),
                                DryRunImpact::money('order_volume', 'Eligible Volume', $totalVolumeCents, 'USD', inCents: true),
                                DryRunImpact::money('estimated_rebate', 'Rebate Reduction', $rebateCents, 'USD', inCents: true)
                                    ->tone($pct >= 15.0 ? 'warning' : 'success'),
                            ];
                        })
                        ->skipWhen(
                            static fn (Order $order): bool => $order->status === OrderStatus::Cancelled,
                            'Cancelled orders are excluded from loyalty rebates.',
                            'cancelled_order',
                        )
                        ->warnWhen(
                            static fn (DryRunContext $context): bool => (float) $context->input('discount_pct', 5) >= 15.0,
                            'Rebates >= 15% trigger finance audit trail review.',
                            'high_rebate_threshold',
                        )
                        ->blockWhen(
                            static fn (DryRunContext $context): bool => $context->eligibleCount() > 150,
                            'Split rebate batches larger than 150 orders into smaller runs.',
                            'batch_too_large',
                        )
                        ->livePreview(true, 250)
                        ->requirePreview(true)
                        ->sampleLimit(5)
                        ->sampleColumns(['order_number', 'customer_name', 'status', 'amount_cents']),
                )
                ->skipIneligible(true)
                ->authorize($canMutate)
                ->handle(static function (Collection $orders, array $input): ActionResult {
                    $pct = max(1.0, min(25.0, (float) ($input['discount_pct'] ?? 5)));
                    $factor = 1.0 - ($pct / 100.0);

                    foreach ($orders as $order) {
                        if ($order->status === OrderStatus::Cancelled) {
                            continue;
                        }

                        $order->update([
                            'amount_cents' => max(100, (int) round($order->amount_cents * $factor)),
                        ]);
                    }

                    return ActionResult::success(sprintf(
                        'Applied %.1f%% loyalty rebate across %d order(s).',
                        $pct,
                        $orders->count(),
                    ));
                }),

            BulkAction::make('bulk_expedite_orders', 'Expedite Pending Orders')
                ->icon('rocket')
                ->confirm(
                    'Expedite Active Orders',
                    'Moves pending orders to processing status after dry-run impact check.',
                    'Expedite Batch',
                )
                ->dryRun(
                    DryRunConfig::make()
                        ->impact(static fn (DryRunContext $context): array => [
                            DryRunImpact::number('to_expedite', 'Orders to Expedite', $context->eligibleCount()),
                            DryRunImpact::number('total_units', 'Total Line Items', (int) $context->sum('items_count')),
                        ])
                        ->skipWhen(
                            static fn (Order $order): bool => in_array($order->status, [OrderStatus::Completed, OrderStatus::Cancelled], true),
                            'Completed and cancelled orders cannot be expedited.',
                            'terminal_status',
                        )
                        ->requirePreview(true)
                        ->sampleLimit(5)
                        ->sampleColumns(['order_number', 'customer_name', 'status', 'items_count']),
                )
                ->skipIneligible(true)
                ->authorize($canMutate)
                ->handle(static function (Collection $orders): ActionResult {
                    $updated = 0;

                    foreach ($orders as $order) {
                        if (in_array($order->status, [OrderStatus::Completed, OrderStatus::Cancelled], true)) {
                            continue;
                        }

                        if ($order->status === OrderStatus::Pending) {
                            $order->update(['status' => OrderStatus::Processing]);
                            $updated++;
                        }
                    }

                    return ActionResult::success("Expedited {$updated} pending order(s) to Processing.");
                }),
        ];
    }

    public function export(): ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->authorize(static fn (Request $request): bool => $request->user() !== null)
            ->allowColumnSelection(true)
            ->allowScopeSelection(true)
            ->withMetadataHeader(true)
            ->governance(
                ExportGovernanceConfig::make()
                    ->reason(
                        ExportReasonConfig::make()
                            ->required(true)
                            ->minLength(8)
                            ->maxLength(300)
                            ->presets([
                                'customer_support' => 'Customer Support Escalation',
                                'finance_close' => 'Month-End Finance Close',
                                'compliance_audit' => 'Compliance & SOC2 Audit',
                                'operations_review' => 'Operations Review',
                            ])
                            ->allowCustomReason(true)
                            ->requireNoteWhenPreset(['compliance_audit', 'custom'])
                            ->includeInMetadataHeader(true),
                    )
                    ->redactionProfiles([
                        ExportRedactionProfile::make('standard')
                            ->label('Standard Masked (DLP Safe)')
                            ->authorize(true)
                            ->defaultForSensitive(RedactionStrategy::PartialMask)
                            ->columns([
                                'customer_email' => RedactionStrategy::Mask,
                                'customer.tax_id' => RedactionStrategy::Omit,
                            ])
                            ->maskMaskedCells(true)
                            ->placeholder('[REDACTED]'),
                        ExportRedactionProfile::make('privileged')
                            ->label('Privileged Unmasked (Admin)')
                            ->authorize(static fn (Request $request): bool => $request->user()?->role === UserRole::Admin)
                            ->defaultForSensitive(RedactionStrategy::Allow)
                            ->allowUnmaskingMaskedCells(true),
                    ])
                    ->resolveRedactionProfile(
                        static fn (Request $request): string => $request->user()?->role === UserRole::Admin
                            ? 'privileged'
                            : 'standard',
                    )
                    ->quota(
                        ExportQuotaConfig::make()
                            ->perActor(maxRowsPerHour: 2500, maxRowsPerDay: 10000, maxJobsPerDay: 25)
                            ->perTenant(maxRowsPerDay: 50000, maxJobsPerDay: 100)
                            ->showInModal(true),
                    )
                    ->approval(
                        ExportApprovalConfig::make()
                            ->rowThreshold(25)
                            ->whenUnmaskedSensitiveColumns(true)
                            ->authorizeApprover(static fn (Request $request): bool => $request->user()?->role?->canMutate() === true)
                            ->disallowSelfApproval(true)
                            ->requireRejectionReason(true)
                            ->ttlMinutes(1440),
                    )
                    ->audit(enabled: true, store: 'database', includeFilterSnapshot: true),
            );
    }
}
