<?php

declare(strict_types=1);

namespace App\Tables\Relationships;

use App\Models\CatalogCategory;
use App\Models\CatalogSubcategory;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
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
        return Product::query()->with(['categories.subcategories', 'subcategories']);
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

            // 34. Nested Parent (#1): Multi-select sync of parent categories + orphan subcategory cleanup
            TextColumn::make('categories', 'Categories')
                ->attribute('categories')
                ->with(['categories.subcategories', 'subcategories'])
                ->exportFormat(static fn (mixed $value, Product $product): string => $product->categories->pluck('name')->implode(', '))
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->maxVisibleTags(2)
                        ->modalTitle('Assigned Categories')
                        ->syncRelation('categories', lookupColumn: 'name')
                        ->options(static fn (): array => CatalogCategory::query()
                            ->orderBy('name')
                            ->pluck('name', 'name')
                            ->all())
                        ->authorize($canMutate)
                        ->saveUsing(static function (Product $product, mixed $value): void {
                            DB::transaction(static function () use ($product, $value): void {
                                $categoryNames = is_array($value)
                                    ? array_values(array_unique(array_map('strval', $value)))
                                    : [];

                                $categoryIds = $categoryNames === []
                                    ? []
                                    : CatalogCategory::query()
                                        ->whereIn('name', $categoryNames)
                                        ->pluck('id')
                                        ->map(static fn (mixed $id): int => (int) $id)
                                        ->all();

                                $product->categories()->sync($categoryIds);

                                if ($categoryIds === []) {
                                    $product->subcategories()->sync([]);
                                } else {
                                    $allowedSubcategoryIds = DB::table('catalog_category_subcategory')
                                        ->whereIn('catalog_category_id', $categoryIds)
                                        ->pluck('catalog_subcategory_id')
                                        ->map(static fn (mixed $id): int => (int) $id)
                                        ->unique()
                                        ->values()
                                        ->all();

                                    $currentSubcategoryIds = $product->subcategories()
                                        ->pluck('catalog_subcategories.id')
                                        ->map(static fn (mixed $id): int => (int) $id)
                                        ->all();

                                    $orphanIds = array_values(array_diff($currentSubcategoryIds, $allowedSubcategoryIds));

                                    if ($orphanIds !== []) {
                                        $product->subcategories()->detach($orphanIds);
                                    }
                                }

                                $product->unsetRelation('categories');
                                $product->unsetRelation('subcategories');
                            });
                        }),
                ),

            // 35. Nested Parent > Child (#2): Per-row category-scoped unsettable subcategories
            TextColumn::make('category_subcategories', 'Category > Subcategory')
                ->value(static fn (Product $product): array => self::formatProductSubcategoryTokens($product))
                ->with(['categories.subcategories', 'subcategories'])
                ->exportFormat(static fn (mixed $value, Product $product): string => implode(', ', self::formatProductSubcategoryTokens($product)))
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->maxVisibleTags(2)
                        ->modalTitle('Assigned Subcategories')
                        ->optionsForRow(static fn (Product $product): array => self::rowSubcategoryOptions($product))
                        ->authorize($canMutate)
                        ->saveUsing(static function (Product $product, mixed $value): void {
                            DB::transaction(static function () use ($product, $value): void {
                                $product->load(['categories.subcategories', 'subcategories']);

                                $selectedTokens = is_array($value)
                                    ? array_values(array_unique(array_map('strval', $value)))
                                    : [];

                                self::syncProductSubcategoriesFromTokens($product, $selectedTokens);
                            });
                        }),
                ),

            // 36. Nested Export / Pill Display (#3): Hierarchical pill list from assigned product subcategories
            TextColumn::make('hierarchy_path', 'Hierarchy Path')
                ->value(static fn (Product $product): string => implode(' | ', self::formatProductSubcategoryTokens($product)))
                ->with(['categories.subcategories', 'subcategories'])
                ->exportFormat(static fn (mixed $value, Product $product): string => implode(', ', self::formatProductSubcategoryTokens($product)))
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
                        detach: false,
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
            })
            ->afterRow(static function (Product $product, array $validatedRow, Request $request): void {
                if (! array_key_exists('category_subcategories', $validatedRow)) {
                    return;
                }

                $mapping = $request->input('mapping');

                if (is_array($mapping)) {
                    $mappedHeader = $mapping['category_subcategories'] ?? null;

                    if (! is_string($mappedHeader) || trim($mappedHeader) === '') {
                        return;
                    }
                }

                $product->load('categories.subcategories');
                $raw = $validatedRow['category_subcategories'] ?? null;

                if ($raw === null || $raw === '') {
                    $product->subcategories()->sync([]);
                    $product->unsetRelation('subcategories');

                    return;
                }

                $tokens = array_values(array_unique(array_filter(
                    array_map('trim', explode(',', (string) $raw)),
                    static fn (string $token): bool => $token !== '',
                )));

                self::syncProductSubcategoriesFromTokens($product, $tokens);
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
    private static function rowSubcategoryOptions(Product $product): array
    {
        $options = [];

        foreach ($product->categories->sortBy('name') as $category) {
            foreach ($category->subcategories->sortBy('name') as $subcategory) {
                $token = "{$category->name} > {$subcategory->name}";
                $options[$token] = $token;
            }
        }

        return $options;
    }

    /**
     * @return list<string>
     */
    private static function formatProductSubcategoryTokens(Product $product): array
    {
        $assignedIds = array_flip(
            $product->subcategories
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all(),
        );

        if ($assignedIds === []) {
            return [];
        }

        $tokens = [];

        foreach ($product->categories->sortBy('name') as $category) {
            foreach ($category->subcategories->sortBy('name') as $subcategory) {
                if (isset($assignedIds[(int) $subcategory->id])) {
                    $token = "{$category->name} > {$subcategory->name}";

                    if (! in_array($token, $tokens, true)) {
                        $tokens[] = $token;
                    }
                }
            }
        }

        return $tokens;
    }

    /**
     * @param  list<string>  $tokens
     */
    private static function syncProductSubcategoriesFromTokens(Product $product, array $tokens): void
    {
        $allowedByToken = [];

        foreach ($product->categories as $category) {
            foreach ($category->subcategories as $subcategory) {
                $allowedByToken["{$category->name} > {$subcategory->name}"] = (int) $subcategory->id;
            }
        }

        $subIds = [];

        foreach ($tokens as $token) {
            if (isset($allowedByToken[$token])) {
                $subIds[] = $allowedByToken[$token];
            }
        }

        $product->subcategories()->sync(array_values(array_unique($subIds)));
        $product->unsetRelation('subcategories');
    }
}
