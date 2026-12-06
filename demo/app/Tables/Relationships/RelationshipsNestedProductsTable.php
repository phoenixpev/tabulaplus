<?php

declare(strict_types=1);

namespace App\Tables\Relationships;

use App\Models\CatalogCategory;
use App\Models\CatalogSubcategory;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Showcase table covering Nested/Hierarchical categories -> subcategories on Product with 3 live columns, Ref_Categories + Ref_Subcategories dropdowns, and round-trip import.
 *
 * @extends AbstractTable<Product>
 */
final class RelationshipsNestedProductsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return Builder<Product>
     */
    public function query(): Builder
    {
        return Product::query()->with(['categories.subcategories']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->inertiaPropName('relationshipsNestedProductsTable')
            ->routeNamePrefix('demo.relationships.nested-products')
            ->urlParamPrefix('rel_products')
            ->allowGuestMutations()
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['sku', 'name'])
            ->placeholder('Search product SKU or name...');
    }

    public function columns(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            TextColumn::make('sku', 'SKU')
                ->sortable()
                ->defaultSort('asc')
                ->searchable()
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('name', 'Product Name')
                ->sortable()
                ->searchable(),

            // 34. Nested Parent (#1): Multi-select sync of parent categories
            TextColumn::make('categories', 'Categories')
                ->attribute('categories')
                ->with(['categories'])
                ->exportFormat(static fn (mixed $value, Product $product): string => $product->categories->pluck('name')->implode(', '))
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->syncRelation('categories', lookupColumn: 'name')
                        ->options(static fn (): array => CatalogCategory::query()
                            ->orderBy('name')
                            ->pluck('name', 'name')
                            ->all())
                        ->authorize($canMutate),
                ),

            // 35. Nested Parent > Child (#2): Multi-select sync of 2-level hierarchy
            TextColumn::make('category_subcategories', 'Category > Subcategory')
                ->attribute('categories')
                ->with(['categories.subcategories'])
                ->exportHierarchy('categories.subcategories', 'name', 'name')
                ->exportSeparator(', ')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->syncNestedRelation('categories.subcategories', 'name', 'name', detachChildren: false)
                        ->options(static fn (): array => self::nestedCategoryOptions())
                        ->authorize($canMutate),
                ),

            // 36. Nested Export / Pill Display (#3): Hierarchical pill list + exportHierarchy
            TextColumn::make('hierarchy_path', 'Hierarchy Path')
                ->value(static fn (Product $product): string => ExportValueExtractor::extractHierarchy(
                    $product,
                    'categories.subcategories',
                    'name',
                    'name',
                    ' > ',
                    ' | ',
                ))
                ->with(['categories.subcategories'])
                ->exportHierarchy('categories.subcategories', 'name', 'name')
                ->exportSeparator(', ')
                ->component(TagListCell::make()->separator(' | ')->maxVisible(4)),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->includeRelationLookups(true)
            ->filename('tabula-relationships-nested-products')
            ->lookupSheets($this->sharedLookupSheets())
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
            ->upsertBy(['sku'])
            ->lookupSheets($this->sharedLookupSheets())
            ->columns([
                ImportColumn::make('sku', 'SKU')
                    ->required()
                    ->rules(['required', 'string', 'max:64'])
                    ->example('SKU-0001'),

                ImportColumn::make('name', 'Product Name')
                    ->required()
                    ->rules(['required', 'string', 'max:160'])
                    ->example('Imported Nested Product'),

                ImportColumn::make('categories', 'Categories')
                    ->nullable()
                    ->belongsToMany('categories', CatalogCategory::class, 'name')
                    ->example('Electronics'),

                ImportColumn::make('category_subcategories', 'Category > Subcategory')
                    ->nullable()
                    ->nestedRelation(
                        relationPath: 'categories.subcategories',
                        parentModelClass: CatalogCategory::class,
                        childModelClass: CatalogSubcategory::class,
                        parentLookup: 'name',
                        childLookup: 'name',
                        createIfMissing: false,
                        detach: true,
                    )
                    ->example('Electronics > Phones'),
            ])
            ->handleRow(static function (array $attributes, Request $request, ?Product $existing): Product {
                if ($existing instanceof Product) {
                    $existing->forceFill([
                        'name' => (string) $attributes['name'],
                    ])->save();

                    return $existing;
                }

                return Product::query()->create([
                    'sku' => strtoupper(trim((string) $attributes['sku'])),
                    'name' => trim((string) $attributes['name']),
                    'category' => 'hardware',
                    'unit_price_cents' => 19900,
                    'currency' => 'USD',
                    'stock_qty' => 25,
                    'max_stock' => 100,
                    'is_active' => true,
                    'sort_order' => ((int) Product::query()->max('sort_order')) + 1,
                ]);
            });
    }

    /**
     * @return list<callable(Request): XlsxLookupSheet>
     */
    private function sharedLookupSheets(): array
    {
        return [
            static fn (): XlsxLookupSheet => XlsxLookupSheet::fromQuery(
                columnKey: 'categories',
                sheetName: 'Ref_Categories',
                query: CatalogCategory::query()->orderBy('name'),
                valueColumn: 'name',
                labelColumn: 'slug',
                allowMultiple: true,
            ),
            static fn (): XlsxLookupSheet => XlsxLookupSheet::fromNestedQuery(
                columnKey: 'category_subcategories',
                sheetName: 'Ref_Subcategories',
                parentQuery: CatalogCategory::query()->orderBy('name'),
                childRelation: 'subcategories',
                parentColumn: 'name',
                childColumn: 'name',
                allowMultiple: true,
            ),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function nestedCategoryOptions(): array
    {
        $options = [];
        $categories = CatalogCategory::query()
            ->with(['subcategories' => static fn ($q) => $q->orderBy('name')])
            ->orderBy('name')
            ->get();

        foreach ($categories as $category) {
            foreach ($category->subcategories as $subcategory) {
                $token = "{$category->name} > {$subcategory->name}";
                $options[$token] = $token;
            }
        }

        return $options;
    }
}
