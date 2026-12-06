<?php

declare(strict_types=1);

namespace App\Tables\Relationships;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderNote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TruncatedTextCell;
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
 * Showcase table covering MorphTo (notable -> Order | Customer) with 3 live inline editable columns, XLSX Ref_Notable dropdown, and round-trip import.
 *
 * @extends AbstractTable<OrderNote>
 */
final class RelationshipsNotesTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return Builder<OrderNote>
     */
    public function query(): Builder
    {
        return OrderNote::query()->with(['notable']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->inertiaPropName('relationshipsNotesTable')
            ->routeNamePrefix('demo.relationships.notes')
            ->urlParamPrefix('rel_notes')
            ->allowGuestMutations()
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['title', 'body'])
            ->placeholder('Search note title or body...');
    }

    public function columns(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;
        $morphMap = [
            'order' => Order::class,
            'customer' => Customer::class,
        ];

        return [
            TextColumn::make('title', 'Title')
                ->sortable()
                ->defaultSort('asc')
                ->searchable()
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('body', 'Body')
                ->searchable()
                ->component(TruncatedTextCell::make()->maxLength(42)),

            // 28. MorphTo (#1): Inline switcher + nullable dissociation + lossless alias:id export
            TextColumn::make('notable', 'Notable Target')
                ->attribute('notable')
                ->with(['notable'])
                ->exportFormat(static function (mixed $value, OrderNote $note): string {
                    if ($note->notable_type === null || $note->notable_id === null) {
                        return '';
                    }

                    $resolved = Relation::getMorphedModel($note->notable_type) ?? $note->notable_type;
                    $alias = match ($resolved) {
                        Order::class => 'order',
                        Customer::class => 'customer',
                        default => strtolower(class_basename($resolved)),
                    };

                    return "{$alias}:{$note->notable_id}";
                })
                ->component(
                    SelectCell::make()
                        ->nullable()
                        ->saveMorphRelation('notable', $morphMap)
                        ->options(static fn (): array => self::notableOptions())
                        ->authorize($canMutate),
                ),

            // 29. MorphTo (#2): Inline polymorphic target summary edit
            TextColumn::make('notable_summary', 'Target Summary')
                ->with(['notable'])
                ->value(static function (OrderNote $note): ?string {
                    $target = $note->notable;

                    if ($target instanceof Order) {
                        return $target->notes;
                    }

                    if ($target instanceof Customer) {
                        return $target->company;
                    }

                    return null;
                })
                ->component(
                    EditableTextCell::make()
                        ->nullable(true)
                        ->placeholder('Edit Order notes or Customer company...')
                        ->rules(['nullable', 'string', 'max:500'])
                        ->authorize($canMutate)
                        ->saveUsing(static function (OrderNote $note, mixed $value): void {
                            $target = $note->notable;

                            if ($target instanceof Order) {
                                $target->forceFill([
                                    'notes' => $value !== null && trim((string) $value) !== '' ? trim((string) $value) : null,
                                ])->save();

                                return;
                            }

                            if ($target instanceof Customer) {
                                $company = trim((string) ($value ?? ''));

                                if ($company === '') {
                                    throw ValidationException::withMessages([
                                        'value' => ['Please enter a company name.'],
                                    ]);
                                }

                                $target->forceFill(['company' => $company])->save();

                                return;
                            }

                            throw ValidationException::withMessages([
                                'value' => ['Attach a notable Order or Customer first.'],
                            ]);
                        }),
                ),

            // 30. MorphTo (#3): Unloaded-safe nested MorphTo path with withMorph() + allowRelationSave()
            TextColumn::make('notable_customer_company', 'Notable Order Customer Company')
                ->attribute('notable.customer.company')
                ->withMorph('notable', [Order::class => ['customer']])
                ->component(
                    EditableTextCell::make()
                        ->placeholder('Order targets only')
                        ->allowRelationSave()
                        ->rules(['required', 'string', 'max:120'])
                        ->authorize($canMutate),
                ),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->includeRelationLookups(true)
            ->filename('tabula-relationships-notes')
            ->lookupSheets([$this->notableLookupSheet()])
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
            ->upsertBy(['title'])
            ->lookupSheets([$this->notableLookupSheet()])
            ->columns([
                ImportColumn::make('title', 'Title')
                    ->required()
                    ->rules(['required', 'string', 'max:200'])
                    ->example('Note-901: Imported Order Check'),

                ImportColumn::make('body', 'Body')
                    ->nullable()
                    ->rules(['nullable', 'string', 'max:1000'])
                    ->example('Imported polymorphic verification note'),

                ImportColumn::make('notable', 'Notable Target')
                    ->nullable()
                    ->morphTo('notable', [
                        'order' => Order::class,
                        'customer' => Customer::class,
                    ])
                    ->example(static fn (): string => self::defaultNotableExample()),
            ]);
    }

    /**
     * @return callable(Request): XlsxLookupSheet
     */
    private function notableLookupSheet(): callable
    {
        return static fn (): XlsxLookupSheet => XlsxLookupSheet::make(
            columnKey: 'notable',
            sheetName: 'Ref_Notable',
            options: self::notableOptions(),
            valueHeader: 'Target',
            labelHeader: 'Description',
        );
    }

    /**
     * @return array<string, string>
     */
    private static function notableOptions(): array
    {
        $options = [];

        foreach (Order::query()->orderBy('id')->get(['id', 'order_number', 'customer_name']) as $order) {
            $options["order:{$order->id}"] = "Order: {$order->order_number} ({$order->customer_name})";
        }

        foreach (Customer::query()->orderBy('id')->get(['id', 'name', 'company']) as $customer) {
            $options["customer:{$customer->id}"] = "Customer: {$customer->name} ({$customer->company})";
        }

        return $options;
    }

    private static function defaultNotableExample(): string
    {
        $firstOrderId = Order::query()->orderBy('id')->value('id');

        return $firstOrderId !== null ? "order:{$firstOrderId}" : 'order:1';
    }
}
