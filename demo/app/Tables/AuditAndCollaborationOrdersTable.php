<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\EditAction;
use Tabula\Actions\Merge\DuplicateDisposition;
use Tabula\Actions\Merge\MergeField;
use Tabula\Actions\Merge\MergeFieldStrategy;
use Tabula\Actions\Merge\MergeMasterStrategy;
use Tabula\Actions\Merge\MergeRelationImpact;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Comments\CommentsConfig;
use Tabula\Comments\DTO\MentionCandidate;
use Tabula\Comments\DTO\MentionContext;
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
use Tabula\Filters\CommentsFilter;
use Tabula\Filters\SelectFilter;
use Tabula\FrozenSnapshots\Enums\MaskedColumnPolicy;
use Tabula\FrozenSnapshots\FrozenSnapshotConfig;
use Tabula\History\ChangeHistoryConfig;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;
use Tabula\TableConfig;

/**
 * Showcases FEAT-36 (Change History & Field Revert), FEAT-37 (Frozen Snapshots & Sign-Off),
 * FEAT-38 (Break-Glass PII Reveal), FEAT-39 (Contextual Row/Cell Comments & @Mentions),
 * and FEAT-43 (Two-Phase Record Merge & Deduplication).
 */
final class AuditAndCollaborationOrdersTable extends AbstractDemoOrderTable
{
    public function name(): string
    {
        return 'audit_collab_orders';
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
        $isSignedIn = static fn (Request $request): bool => $request->user() !== null;

        $config
            ->inertiaPropName('auditCollaborationTable')
            ->routeNamePrefix('demo.audit_and_collaboration')
            ->urlParamPrefix('audit_collab')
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
            )
            ->comments(
                CommentsConfig::make()
                    ->driver('database')
                    ->allowCellComments(true)
                    ->allowReplies(true)
                    ->allowResolve(true)
                    ->trackUnread(true)
                    ->allowEditWindowMinutes(15)
                    ->allowAuthorDelete(true)
                    ->allowModeratorEdit(true)
                    ->mentions(static function (string $query, MentionContext $context, int $limit): array {
                        $usersQuery = User::query()->orderBy('name');

                        if ($query !== '') {
                            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query);
                            $term = '%'.$escaped.'%';
                            $usersQuery->where(static function (Builder $sub) use ($term): void {
                                $sub->where('name', 'like', $term)
                                    ->orWhere('email', 'like', $term);
                            });
                        }

                        return $usersQuery
                            ->limit($limit)
                            ->get()
                            ->map(static fn (User $user): MentionCandidate => new MentionCandidate(
                                id: (string) $user->id,
                                label: $user->name,
                                handle: Str::before($user->email, '@'),
                                subtitle: $user->role->label(),
                            ))
                            ->all();
                    })
                    ->authorizeView(true)
                    ->authorizeCreate($isSignedIn)
                    ->authorizeResolve($isSignedIn)
                    ->authorizeModerate($canMutate),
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
        return [
            SelectFilter::make('status', 'Status')
                ->options(OrderStatus::options()),

            SelectFilter::make('category', 'Category')
                ->options(OrderCategory::options()),

            CommentsFilter::make('comments', 'Comments'),

            CommentsFilter::hasUnresolved(),

            CommentsFilter::mentionedMe(),
        ];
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

    public function bulkActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            MergeRecordsAction::make('merge_orders', 'Merge Duplicate Orders')
                ->minRows(2)
                ->maxRows(4)
                ->defaultMasterStrategy(MergeMasterStrategy::Oldest)
                ->displayLabelUsing(static fn (Order $order): string => "{$order->order_number} ({$order->customer_name})")
                ->mergeableFields([
                    MergeField::make('customer_name', 'Customer Name')->rules(['required', 'string', 'max:120']),
                    MergeField::make('customer_email', 'Customer Email')->rules(['required', 'email', 'max:190']),
                    MergeField::make('status', 'Status'),
                    MergeField::make('category', 'Category'),
                    MergeField::make('items_count', 'Items Count')->strategy(MergeFieldStrategy::Max),
                    MergeField::make('amount_cents', 'Amount (Cents)')->strategy(MergeFieldStrategy::Max),
                    MergeField::make('notes', 'Ops Notes')
                        ->strategy(MergeFieldStrategy::ConcatUnique)
                        ->separator(' | ')
                        ->allowCustomInput(),
                ])
                ->impactRelations([
                    MergeRelationImpact::make('items', 'Line Items'),
                    MergeRelationImpact::make('invoices', 'Invoices'),
                    MergeRelationImpact::make('tags', 'Tags')->onPivotConflict('deduplicate'),
                ])
                ->duplicateDisposition(DuplicateDisposition::SoftDelete)
                ->dangerConfirm(
                    'MERGE',
                    'Confirm Order Consolidation',
                    'Type MERGE to consolidate the selected duplicate orders into the chosen master record and soft-delete duplicates.',
                )
                ->authorize($canMutate),
        ];
    }
}
