<?php

declare(strict_types=1);

namespace App\Tables;

use App\Models\AuditLog;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Nested modal audit trail table opened via TableModalAction.
 *
 * @extends AbstractTable<AuditLog>
 */
final class OrderAuditLogsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return Builder<AuditLog>
     */
    public function query(): Builder
    {
        $query = AuditLog::query()->with(['order', 'user']);
        $parent = $this->context()->parent('order');

        if ($parent instanceof Order) {
            $query->where('order_id', $parent->id);
        }

        return $query;
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->versionColumn(null)
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::Fetch)
            ->inertiaPropName('orderAuditLogsTable')
            ->routeNamePrefix('demo.details-and-querying.audit-logs')
            ->perPageOptions([5, 10, 25])
            ->defaultPerPage(5);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['event', 'actor_name', 'description'])
            ->placeholder('Search audit events or actors...');
    }

    public function columns(): array
    {
        return [
            BadgeColumn::make('event', 'Event')
                ->sortable()
                ->searchable()
                ->component(
                    BadgeCell::make()->colors([
                        'order.created' => 'info',
                        'order.status_updated' => 'warning',
                        'order.shipped' => 'success',
                        'order.exported' => 'neutral',
                        'order.bulk_updated' => 'info',
                        'customer.tax_id_revealed' => 'danger',
                        'view.locked' => 'warning',
                        'system.scheduled_prune' => 'muted',
                    ]),
                ),

            TextColumn::make('order_number', 'Order #')
                ->attribute('order.order_number')
                ->with(['order'])
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('actor_name', 'Actor')
                ->sortable()
                ->unindexedOk()
                ->searchable(),

            TextColumn::make('description', 'Description')
                ->searchable()
                ->component(TruncatedTextCell::make()->maxLength(48)->expandable(true)),

            DateColumn::make('created_at', 'Recorded At')
                ->sortable()
                ->defaultSort('desc')
                ->format('datetime'),
        ];
    }
}
