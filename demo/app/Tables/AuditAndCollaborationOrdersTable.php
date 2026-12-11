<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\EditAction;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\DetailStat;
use Tabula\Details\RowDetail;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ExpandMode;
use Tabula\FrozenSnapshots\Enums\MaskedColumnPolicy;
use Tabula\FrozenSnapshots\FrozenSnapshotConfig;
use Tabula\History\ChangeHistoryConfig;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;
use Tabula\TableConfig;

/**
 * Showcases FEAT-36 (Change History & Field Revert), FEAT-37 (Frozen Snapshots & Sign-Off),
 * and FEAT-38 (Break-Glass PII Reveal).
 */
final class AuditAndCollaborationOrdersTable extends AbstractDemoOrderTable
{
    public const string TABLE_NAME = 'audit_orders';

    public function name(): string
    {
        return self::TABLE_NAME;
    }

    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query()->with(['customer', 'team', 'items', 'tags']);
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;
        $isAdmin = static fn (Request $request): bool => $request->user()?->role === UserRole::Admin;

        $config
            ->inertiaPropName('auditTable')
            ->routeNamePrefix('demo.audit')
            ->urlParamPrefix('audit_orders')
            ->allowGuestMutations(false)
            ->allowRowSelection(true, allowSelectAllMatching: true)
            ->allowBatchCellEditing(true, transactional: true, maxChangesPerBatch: 50)
            ->changeHistory(static function (ChangeHistoryConfig $history) use ($canMutate, $isAdmin): void {
                $history
                    ->driver('database')
                    ->allowFieldRevert(['status', 'notes', 'items_count', 'amount_cents'])
                    ->allowVersionRestore(true)
                    ->requireRevertReason(true, minLength: 5)
                    ->viewAuthorize(true)
                    ->revertAuthorize($canMutate)
                    ->allowUnredactedHistory($isAdmin)
                    ->showIp(false)
                    ->showUserAgent(false);
            })
            ->frozenSnapshots(
                FrozenSnapshotConfig::make()
                    ->storeDriver('database')
                    ->blobDriver('filesystem')
                    ->disk('local')
                    ->mode(ExecutionMode::Sync)
                    ->requirePeriodLabel(true)
                    ->requireAttestationNote(true)
                    ->signOffRoles(['manager', 'admin'])
                    ->requiredSignOffs(1)
                    ->maskedColumnPolicy(MaskedColumnPolicy::Redacted)
                    ->allowExport(true, ['csv', 'xlsx'])
                    ->allowLiveDiff(true)
                    ->authorizeView(true)
                    ->authorizeCreate($canMutate)
                    ->authorizeSignOff($canMutate)
                    ->authorizeDelete($isAdmin),
            );
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()
            ->mode(ExpandMode::Lazy)
            ->allowMultiple(true)
            ->detail(static function (RowDetail $detail, Order $order): void {
                $detail
                    ->heading("Order {$order->order_number}")
                    ->stats([
                        DetailStat::make('Amount', '$'.number_format($order->amount_cents / 100, 2)),
                        DetailStat::make('Line Items', $order->items->count()),
                        DetailStat::make('Tags', $order->tags->count()),
                    ])
                    ->keyValue([
                        'Customer' => $order->customer_name,
                        'Email' => $order->customer_email,
                        'Team' => $order->team?->name ?? 'Unassigned',
                        'Category' => $order->category->label(),
                        'Status' => $order->status->label(),
                        'Notes' => $order->notes ?? '—',
                    ], heading: 'Order Overview')
                    ->changeHistory(
                        heading: 'Field Change History',
                        perPage: 20,
                        showPointInTimeDiff: true,
                    );
            });
    }

    public function columns(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            ...$this->orderIdentityColumns(),

            TextColumn::make('tax_id', 'Customer Tax ID')
                ->attribute('customer.tax_id')
                ->with(['customer'])
                ->sensitive()
                ->component(
                    MaskedTextCell::make()
                        ->monospace(true)
                        ->breakGlassReveal(static function (BreakGlassRevealConfig $bg) use ($canMutate): void {
                            $bg
                                ->authorize($canMutate)
                                ->ttlSeconds(30)
                                ->reasonRequired(true)
                                ->reasonMinLength(10)
                                ->allowCopy(true, auditCopy: true)
                                ->auditStore('database')
                                ->rateLimit(20, 3600, 'user_table');
                        }),
                ),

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
                ->alignRight()
                ->component(
                    EditableNumberCell::make()
                        ->min(1)
                        ->max(999)
                        ->authorize($canMutate),
                ),

            TextColumn::make('notes', 'Ops Notes')
                ->searchable()
                ->component(
                    EditableTextCell::make()
                        ->placeholder('Add ops note...')
                        ->nullable()
                        ->rules(['nullable', 'string', 'max:500'])
                        ->authorize($canMutate),
                ),

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc')
                ->format('date'),
        ];
    }

    public function filters(): array
    {
        return $this->orderStatusCategoryFilters();
    }

    public function rowActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            EditAction::make()
                ->authorize($canMutate)
                ->fields([
                    ActionField::select('status', 'Status')
                        ->options(OrderStatus::options())
                        ->required(),
                    ActionField::number('items_count', 'Items Count')
                        ->min(1)
                        ->max(999)
                        ->required(),
                    ActionField::textarea('notes', 'Ops Notes')
                        ->rules(['nullable', 'string', 'max:500']),
                ])
                ->handle(static function (Order $order, array $input): ActionResult {
                    $order->update([
                        'status' => OrderStatus::from((string) $input['status']),
                        'items_count' => (int) $input['items_count'],
                        'notes' => $input['notes'] !== '' ? $input['notes'] : null,
                    ]);

                    return ActionResult::success("Updated {$order->order_number}.");
                }),
        ];
    }
}
