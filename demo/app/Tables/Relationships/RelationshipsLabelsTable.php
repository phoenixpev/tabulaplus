<?php

declare(strict_types=1);

namespace App\Tables\Relationships;

use App\Models\CatalogLabel;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\CountColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Showcase table covering MorphedByMany (CatalogLabel -> labeledOrders) with 3 live columns, CountColumn, Ref_Orders dropdown, and round-trip import.
 *
 * @extends AbstractTable<CatalogLabel>
 */
final class RelationshipsLabelsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return Builder<CatalogLabel>
     */
    public function query(): Builder
    {
        return CatalogLabel::query()->with(['labeledOrders']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->inertiaPropName('relationshipsLabelsTable')
            ->routeNamePrefix('demo.relationships.labels')
            ->urlParamPrefix('rel_labels')
            ->allowGuestMutations()
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['slug', 'name'])
            ->placeholder('Search label slug or name...');
    }

    public function columns(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            TextColumn::make('slug', 'Slug')
                ->sortable()
                ->defaultSort('asc')
                ->searchable()
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('name', 'Label Name')
                ->sortable()
                ->searchable(),

            CountColumn::make('labeled_orders_count', 'Orders Count')
                ->relation('labeledOrders')
                ->sortable()
                ->unindexedOk()
                ->alignRight(),

            // 31. MorphedByMany (#1): Multi-select sync of inverse polymorphic orders
            TextColumn::make('labeled_orders', 'Labeled Orders')
                ->attribute('labeledOrders')
                ->with(['labeledOrders'])
                ->exportFormat(static fn (mixed $value, CatalogLabel $label): string => $label->labeledOrders->pluck('order_number')->implode(', '))
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->maxVisibleTags(2)
                        ->syncRelation('labeledOrders', lookupColumn: 'order_number')
                        ->options(static fn (): array => Order::query()
                            ->orderBy('order_number')
                            ->get(['order_number', 'customer_name'])
                            ->mapWithKeys(static fn (Order $order): array => [
                                $order->order_number => "{$order->order_number} ({$order->customer_name})",
                            ])
                            ->all())
                        ->authorize($canMutate),
                ),

            // 32. MorphedByMany (#2): Inline inverse pivot priority update
            NumberColumn::make('first_labeled_priority', 'First Label Priority')
                ->value(static fn (CatalogLabel $label): ?int => $label->labeledOrders->sortBy('id')->first()?->pivot?->priority)
                ->with(['labeledOrders'])
                ->alignRight()
                ->component(
                    EditableNumberCell::make()
                        ->min(1)
                        ->max(10)
                        ->authorize($canMutate)
                        ->saveUsing(static function (CatalogLabel $label, mixed $value): void {
                            $firstOrder = $label->labeledOrders()->orderBy('orders.id')->first();

                            if (! $firstOrder instanceof Order) {
                                throw ValidationException::withMessages([
                                    'value' => ['Attach at least one order before updating pivot priority.'],
                                ]);
                            }

                            $label->labeledOrders()->updateExistingPivot($firstOrder->id, [
                                'priority' => (int) $value,
                            ]);
                        }),
                ),

            // 33. MorphedByMany (#3): Wildcard export/display of attached order numbers
            TextColumn::make('order_numbers', 'Order Numbers')
                ->attribute('labeledOrders.*.order_number')
                ->exportSeparator(' | ')
                ->component(TagListCell::make()->maxVisible(4)),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->includeRelationLookups(true)
            ->filename('tabula-relationships-labels')
            ->lookupSheets([$this->ordersLookupSheet()])
            ->authorize(true);
    }

    public function import(): ?ImportConfig
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->includeRelationLookups(true)
            ->withTemplateExampleRow(true)
            ->authorize($canMutate)
            ->upsertBy(['slug'])
            ->lookupSheets([$this->ordersLookupSheet()])
            ->columns([
                ImportColumn::make('slug', 'Slug')
                    ->required()
                    ->rules(['required', 'string', 'max:64'])
                    ->example('express-sla'),

                ImportColumn::make('name', 'Label Name')
                    ->required()
                    ->rules(['required', 'string', 'max:120'])
                    ->example('Express SLA'),

                ImportColumn::make('color', 'Color')
                    ->default('indigo')
                    ->rules(['nullable', 'string', 'max:32'])
                    ->example('indigo'),

                ImportColumn::make('labeled_orders', 'Labeled Orders')
                    ->nullable()
                    ->morphedByMany('labeledOrders', Order::class, 'order_number')
                    ->example('ORD-2026-0001, ORD-2026-0002'),
            ]);
    }

    /**
     * @return callable(Request): XlsxLookupSheet
     */
    private function ordersLookupSheet(): callable
    {
        return static fn (): XlsxLookupSheet => XlsxLookupSheet::fromQuery(
            columnKey: 'labeled_orders',
            sheetName: 'Ref_Orders',
            query: Order::query()->orderBy('order_number'),
            valueColumn: 'order_number',
            labelColumn: 'customer_name',
            allowMultiple: true,
        );
    }
}
