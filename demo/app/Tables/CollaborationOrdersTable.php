<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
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
use Tabula\Columns\EnumColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Comments\CommentsConfig;
use Tabula\Comments\DTO\MentionCandidate;
use Tabula\Comments\DTO\MentionContext;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Filters\CommentsFilter;
use Tabula\TableConfig;

/**
 * Showcases FEAT-39 (Contextual Row/Cell Comments & @Mentions) and FEAT-43 (Two-Phase Record Merge & Deduplication).
 */
final class CollaborationOrdersTable extends AbstractDemoOrderTable
{
    public const string TABLE_NAME = 'collaboration_orders';

    public function name(): string
    {
        return self::TABLE_NAME;
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $canMutate = fn (Request $request): bool => $this->canMutate($request);
        $isSignedIn = static fn (Request $request): bool => $request->user() !== null;

        $config
            ->inertiaPropName('collaborationTable')
            ->routeNamePrefix('demo.collaboration')
            ->urlParamPrefix('collab')
            ->allowGuestMutations(false)
            ->allowRowSelection(true, allowSelectAllMatching: true)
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

    public function columns(): array
    {
        $canMutate = fn (Request $request): bool => $this->canMutate($request);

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

            $this->orderAmountColumn(),

            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->unindexedOk()
                ->alignRight(),

            TextColumn::make('notes', 'Ops Notes')
                ->searchable()
                ->component(
                    EditableTextCell::make()
                        ->placeholder('Add ops note...')
                        ->nullable()
                        ->rules(['nullable', 'string', 'max:500'])
                        ->authorize($canMutate),
                ),

            $this->orderOrderedAtColumn()->defaultSort('desc'),
        ];
    }

    public function filters(): array
    {
        return [
            ...$this->orderStatusCategoryFilters(),
            CommentsFilter::make('comments', 'Comments'),
            CommentsFilter::hasUnresolved(),
            CommentsFilter::mentionedMe(),
        ];
    }

    public function rowActions(): array
    {
        $canMutate = fn (Request $request): bool => $this->canMutate($request);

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
        $canMutate = fn (Request $request): bool => $this->canMutate($request);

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
