<?php

declare(strict_types=1);

namespace App\Tables;

use App\Models\Order;
use App\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\Actions\ActionResult;
use Tabula\Actions\EmptyState;
use Tabula\Actions\FunctionAction;
use Tabula\Actions\ModalAction;
use Tabula\Actions\OpenDetailAction;
use Tabula\Actions\TableModalAction;
use Tabula\Actions\ToggleAction;
use Tabula\Columns\NumberColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\DetailStat;
use Tabula\Details\RowDetail;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExpandMode;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Showcase table for ExpandableRow (inline/slide-over, lazy/eager), sub-tables,
 * TableModalAction, and row-click team drilldown.
 */
final class DetailsAndQueryingTable extends AbstractDemoOrderTable
{
    public const SESSION_KEY = 'tabula_demo.detail_presentation';

    public const SESSION_EXPAND_MODE_KEY = 'tabula_demo.details.expand_mode';

    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query()->with(['team', 'customer', 'tags']);
    }

    public function resolveExpandMode(?Request $request = null): ExpandMode
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $raw = $resolvedRequest?->query('expand_mode');
        $fromQuery = is_string($raw) ? ExpandMode::tryFrom($raw) : null;

        if ($fromQuery !== null) {
            if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
                $resolvedRequest->session()->put(self::SESSION_EXPAND_MODE_KEY, $fromQuery->value);
            }

            return $fromQuery;
        }

        if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
            $stored = $resolvedRequest->session()->get(self::SESSION_EXPAND_MODE_KEY);
            $fromSession = is_string($stored) ? ExpandMode::tryFrom($stored) : null;

            if ($fromSession !== null) {
                return $fromSession;
            }
        }

        return ExpandMode::Lazy;
    }

    public function resolvePresentation(?Request $request = null): DetailPresentation
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $fromQuery = $this->parseAllowedPresentation($resolvedRequest?->query('presentation'));

        if ($fromQuery !== null) {
            if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
                $resolvedRequest->session()->put(self::SESSION_KEY, $fromQuery->value);
            }

            return $fromQuery;
        }

        if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
            $fromSession = $this->parseAllowedPresentation($resolvedRequest->session()->get(self::SESSION_KEY));

            if ($fromSession !== null) {
                return $fromSession;
            }
        }

        return DetailPresentation::Inline;
    }

    private function parseAllowedPresentation(mixed $value): ?DetailPresentation
    {
        return match ($value) {
            DetailPresentation::Inline->value => DetailPresentation::Inline,
            DetailPresentation::SlideOver->value => DetailPresentation::SlideOver,
            default => null,
        };
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $config
            ->inertiaPropName('detailsTable')
            ->routeNamePrefix('demo.details');
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email', 'notes'])
            ->placeholder('Search order #, customer, email, or notes...');
    }

    public function columns(): array
    {
        return [
            ...$this->orderIdentityColumns(),
            $this->orderCategoryColumn(),
            $this->orderAmountColumn(),
            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->unindexedOk()
                ->alignRight(),
            $this->orderOrderedAtColumn()->defaultSort('desc'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('team_id', 'Team')
                ->options(static fn (): array => Team::query()
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->mapWithKeys(static fn (string $name, int|string $id): array => [(string) $id => $name])
                    ->all()),
            ...$this->orderStatusCategoryFilters(),
        ];
    }

    public function rowComponent(): ?RowComponent
    {
        $canMutate = fn (Request $request): bool => $this->canMutate($request);
        $request = $this->resolveCurrentRequest();

        return ExpandableRow::make()
            ->mode($this->resolveExpandMode($request))
            ->presentation($this->resolvePresentation($request))
            ->drawerWidth('xl')
            ->allowMultiple(true)
            ->detail(static function (RowDetail $detail, Order $order) use ($canMutate): void {
                $metadata = is_array($order->metadata) ? $order->metadata : [];

                $detail
                    ->heading("Order {$order->order_number}")
                    ->stats([
                        DetailStat::make('Amount', sprintf('%s %.2f', $order->currency, $order->amount_cents / 100))
                            ->tone('info'),
                        DetailStat::make('Items', $order->items_count),
                        DetailStat::make('Tag Count', $order->tags->count()),
                    ])
                    ->tabs([
                        'overview' => static function (RowDetail $tab) use ($order, $metadata): void {
                            $tab->keyValue([
                                'Customer' => $order->customer_name,
                                'Email' => $order->customer_email,
                                'Team' => $order->team?->name ?? 'Unassigned',
                                'Priority Tier' => (string) ($metadata['priority_tier'] ?? 'standard'),
                                'Channel' => (string) ($metadata['channel'] ?? 'web'),
                                'Warehouse' => (string) ($metadata['warehouse'] ?? 'us-east-1'),
                                'Notes' => $order->notes ?? '—',
                            ], heading: 'Fulfillment Metadata');
                        },
                        'line_items' => static function (RowDetail $tab): void {
                            $tab->subTable('items', OrderLineItemsTable::class, heading: 'Order Line Items');
                        },
                        'audit_notes' => static function (RowDetail $tab) use ($order): void {
                            $tab->keyValue([
                                'Status' => $order->status->label(),
                                'Ordered At' => $order->ordered_at?->toIso8601String() ?? '—',
                                'Shipped At' => $order->shipped_at?->toIso8601String() ?? 'Unshipped',
                                'Service Tier' => (string) ($order->metadata['service_tier'] ?? 'standard'),
                            ], heading: 'Timeline & Fulfillment');
                        },
                    ])
                    ->actions([
                        FunctionAction::make('mark_vip_tier', 'Promote to VIP')
                            ->icon('sparkles')
                            ->authorize($canMutate)
                            ->handle(static function (Order $target): ActionResult {
                                $meta = is_array($target->metadata) ? $target->metadata : [];
                                $meta['priority_tier'] = 'vip';
                                $target->forceFill(['metadata' => $meta])->save();

                                return ActionResult::success("Promoted {$target->order_number} to VIP.")
                                    ->refreshRow($target->fresh(['team', 'customer', 'tags']) ?? $target);
                            }),

                        ToggleAction::make('detail_toggle_shipped', 'Toggle Shipped')
                            ->attribute('shipped_at')
                            ->asTimestamp(true)
                            ->trueLabel('Mark Unshipped')
                            ->falseLabel('Mark Shipped')
                            ->authorize($canMutate),

                        ModalAction::make('inspect_detail_json', 'JSON Snapshot')
                            ->icon('code-bracket')
                            ->modal(
                                component: 'demo:order-payload-modal',
                                presentation: DetailPresentation::Modal,
                                props: static fn (Order $target): array => [
                                    'order_number' => $target->order_number,
                                    'status' => $target->status->value,
                                ],
                                lazyProps: static fn (Order $target): array => [
                                    'payload' => [
                                        'order_number' => $target->order_number,
                                        'amount_cents' => $target->amount_cents,
                                        'currency' => $target->currency,
                                        'metadata' => $target->metadata ?? [],
                                    ],
                                ],
                            )
                            ->authorize(true),
                    ]);
            });
    }

    public function rowActions(): array
    {
        return [
            OpenDetailAction::make('open_detail', 'Inspect Details')
                ->presentation($this->resolvePresentation($this->resolveCurrentRequest()))
                ->authorize(true),

            TableModalAction::make('order_audit_logs', 'Audit Trail')
                ->icon('clock')
                ->table(OrderAuditLogsTable::class, presentation: DetailPresentation::Modal)
                ->authorize(true),
        ];
    }

    public function rowUrl(mixed $row, Request $request): ?string
    {
        if ($row instanceof Order && $row->team instanceof Team) {
            return route('demo.teams.orders.page', ['team' => $row->team->slug], false);
        }

        return null;
    }

    public function emptyState(): ?EmptyState
    {
        return EmptyState::make()
            ->heading('No matching operational orders')
            ->description('Try adjusting your search query or status filter.')
            ->filteredHeading('No orders match the current query')
            ->filteredDescription('Clear one or more active filters to view all orders.')
            ->icon('magnifying-glass');
    }
}
