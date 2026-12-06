<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\SQLiteGrammar;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Enums\ExecutionMode;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportRelationSpec;
use Tabula\Jobs\ImportTableRowsJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;
use Tabula\Support\EditableRelationSaver;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;
use ZipArchive;

final class NestedRelationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);
        $this->createNestedSchema();
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);
        DB::flushQueryLog();
        DB::disableQueryLog();

        parent::tearDown();
    }

    public function test_select_cell_sync_nested_relation_serializes_updates_enforces_scope_policy_and_rejects_malformed_tokens(): void
    {
        $this->expectInvalidArg(static fn () => SelectCell::make()->syncNestedRelation(''));
        $this->expectInvalidArg(static fn () => SelectCell::make()->syncNestedRelation('categories'));
        $this->expectInvalidArg(static fn () => SelectCell::make()->syncNestedRelation('a.b.c'));
        $this->expectInvalidArg(static fn () => SelectCell::make()->syncNestedRelation('categories.', 'name', 'name'));
        $this->expectInvalidArg(static fn () => SelectCell::make()->syncNestedRelation('.subcategories', 'name', 'name'));
        $this->expectInvalidArg(static fn () => SelectCell::make()->syncNestedRelation('categories.subcategories', 'name', 'name', ''));

        Gate::policy(NestProduct::class, NestProductPolicy::class);
        Gate::policy(NestCategory::class, NestCategoryPolicy::class);
        Gate::policy(NestSubcategory::class, NestSubcategoryPolicy::class);

        $electronics = NestCategory::create(['name' => 'Electronics', 'slug' => 'electronics', 'is_active' => true]);
        $home = NestCategory::create(['name' => 'Home', 'slug' => 'home', 'is_active' => true]);
        $accessories = NestCategory::create(['name' => 'Accessories', 'slug' => 'accessories', 'is_active' => true]);
        $hiddenCat = NestCategory::create(['name' => 'Hidden', 'slug' => 'hidden', 'is_active' => false]);
        $secretCat = NestCategory::create(['name' => 'SecretCat', 'slug' => 'secret-cat', 'is_active' => true]);

        $phones = NestSubcategory::create(['name' => 'Phones', 'slug' => 'phones']);
        $laptops = NestSubcategory::create(['name' => 'Laptops', 'slug' => 'laptops']);
        $tablets = NestSubcategory::create(['name' => 'Tablets', 'slug' => 'tablets']);
        $kitchen = NestSubcategory::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $chargers = NestSubcategory::create(['name' => 'Chargers', 'slug' => 'chargers']);
        $hiddenSub = NestSubcategory::create(['name' => 'HiddenItem', 'slug' => 'hidden-item']);
        $publicSub = NestSubcategory::create(['name' => 'PublicItem', 'slug' => 'public-item']);
        $secretSub = NestSubcategory::create(['name' => 'SecretSub', 'slug' => 'secret-sub']);

        $electronics->subcategories()->sync([$phones->id, $laptops->id, $tablets->id, $secretSub->id]);
        $home->subcategories()->sync([$kitchen->id]);
        $accessories->subcategories()->sync([$chargers->id]);
        $hiddenCat->subcategories()->sync([$hiddenSub->id]);
        $secretCat->subcategories()->sync([$publicSub->id]);

        $product = NestProduct::create(['sku' => 'PRD-1', 'name' => 'Phone Pro']);
        $product->categories()->sync([$electronics->id]);
        // Keep Electronics attached to Phones + Laptops initially (detach tablets & secretSub for initial state)
        $electronics->subcategories()->sync([$phones->id, $laptops->id]);

        // Second product to ensure zero N+1 query count on listing
        $product2 = NestProduct::create(['sku' => 'PRD-2', 'name' => 'Blender']);
        $product2->categories()->sync([$home->id]);

        Route::table('/nest/products-cell', NestProductsEditableTable::class)->name('nest.products_cell');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $this->actingAs($editor);

        Model::preventLazyLoading(true);
        $listRes = $this->getJson('/nest/products-cell')->assertOk();
        Model::preventLazyLoading(false);

        $rows = $listRes->json('data');
        $row1 = collect($rows)->firstWhere('cells.sku', 'PRD-1');
        $this->assertNotNull($row1);
        $this->assertSame(['Electronics > Phones', 'Electronics > Laptops'], $row1['cells']['subcategories']);
        // Column named 'categories' receives an EloquentCollection from extractValue(), yet must serialize nested paths
        $this->assertSame(['Electronics > Phones', 'Electronics > Laptops'], $row1['cells']['categories']);
        $this->assertContains('update', $row1['_interactions']['subcategories'] ?? []);

        // Restore Tablets & SecretSub under Electronics catalog for selection tests
        $electronics->subcategories()->sync([$phones->id, $laptops->id, $tablets->id, $secretSub->id]);

        // Malformed tokens (no options allowlist on 'subcategories_free' column -> EditableRelationSaver validates token format -> 422)
        foreach (['Electronics', 'Electronics > ', ' > Phones', 'Electronics > Phones > Extra', '>'] as $badToken) {
            $this->postJson('/nest/products-cell/set', [
                'operation' => 'component_interaction',
                'row_key' => $row1['_key'],
                'column' => 'subcategories_free',
                'interaction' => 'update',
                'payload' => ['value' => [$badToken]],
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['value'])
                ->assertJsonPath('errors.value.0', 'Please choose a valid option in Parent > Child format.');
        }

        // Out-of-$scope parent or child under wrong parent -> 422 related_record_not_found
        $this->postJson('/nest/products-cell/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'subcategories_free',
            'interaction' => 'update',
            'payload' => ['value' => ['Hidden > HiddenItem']],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['value'])
            ->assertJsonPath('errors.value.0', 'The selected option could not be found.');

        $this->postJson('/nest/products-cell/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'subcategories_free',
            'interaction' => 'update',
            'payload' => ['value' => ['Electronics > Kitchen']],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['value'])
            ->assertJsonPath('errors.value.0', 'The selected option could not be found.');

        // Policy-denied parent or child -> 403 and transaction rolled back
        $this->postJson('/nest/products-cell/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'subcategories_free',
            'interaction' => 'update',
            'payload' => ['value' => ['Home > Kitchen', 'SecretCat > PublicItem']],
        ])->assertStatus(403);

        $this->assertSame(['electronics'], $product->fresh()->categories->pluck('slug')->all());

        $this->postJson('/nest/products-cell/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'subcategories_free',
            'interaction' => 'update',
            'payload' => ['value' => ['Home > Kitchen', 'Electronics > SecretSub']],
        ])->assertStatus(403);

        $this->assertSame(['electronics'], $product->fresh()->categories->pluck('slug')->all());

        // Valid update with options allowlist and detach: true
        $updateRes = $this->postJson('/nest/products-cell/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'subcategories',
            'interaction' => 'update',
            'payload' => ['value' => ['Home > Kitchen']],
        ])->assertOk();

        $updateRes->assertJsonPath('row.cells.subcategories', ['Home > Kitchen'])
            ->assertJsonPath('row.cells.categories', ['Home > Kitchen']);
        $this->assertSame(['home'], $product->fresh()->categories->pluck('slug')->all());
        $this->assertSame(['kitchen'], $home->fresh()->subcategories->pluck('slug')->all());

        // detach: false appends without removing Home > Kitchen
        $appendRes = $this->postJson('/nest/products-cell/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'subcategories_append',
            'interaction' => 'update',
            'payload' => ['value' => ['Accessories > Chargers']],
        ])->assertOk();

        $this->assertEqualsCanonicalizing(
            ['Home > Kitchen', 'Accessories > Chargers'],
            $appendRes->json('row.cells.subcategories'),
        );

        // Batch edit: sync to Electronics > Phones then append Home > Kitchen on same row
        $batchRes = $this->postJson('/nest/products-cell/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $row1['_key'],
                    'column' => 'subcategories',
                    'interaction' => 'update',
                    'payload' => ['value' => ['Electronics > Phones']],
                ],
                [
                    'row_key' => $row1['_key'],
                    'column' => 'subcategories_append',
                    'interaction' => 'update',
                    'payload' => ['value' => ['Home > Kitchen']],
                ],
            ],
        ])->assertOk();

        $this->assertEqualsCanonicalizing(
            ['Electronics > Phones', 'Home > Kitchen'],
            $batchRes->json('updated_rows.0.cells.subcategories'),
        );

        // Empty array with detach: true clears attached parents
        $clearRes = $this->postJson('/nest/products-cell/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'subcategories',
            'interaction' => 'update',
            'payload' => ['value' => []],
        ])->assertOk();

        $clearRes->assertJsonPath('row.cells.subcategories', []);
        $this->assertCount(0, $product->fresh()->categories);

        // HasMany -> HasMany 2-level nested sync with nullable FK
        $directProd = NestProduct::create(['sku' => 'PRD-HM', 'name' => 'Direct Product']);
        $directCat1 = NestCategory::create(['nest_product_id' => $directProd->id, 'name' => 'Hardware', 'slug' => 'hardware', 'is_active' => true]);
        $directCat2 = NestCategory::create(['nest_product_id' => null, 'name' => 'Software', 'slug' => 'software', 'is_active' => true]);
        $directSub1 = NestSubcategory::create(['nest_category_id' => $directCat1->id, 'name' => 'Cables', 'slug' => 'cables']);
        $directSub2 = NestSubcategory::create(['nest_category_id' => $directCat2->id, 'name' => 'Licenses', 'slug' => 'licenses']);

        $hmRows = $this->getJson('/nest/products-cell')->assertOk()->json('data');
        $hmRow = collect($hmRows)->firstWhere('cells.sku', 'PRD-HM');
        $this->assertSame(['Hardware > Cables'], $hmRow['cells']['direct_hierarchy']);

        $hmUpdate = $this->postJson('/nest/products-cell/set', [
            'operation' => 'component_interaction',
            'row_key' => $hmRow['_key'],
            'column' => 'direct_hierarchy',
            'interaction' => 'update',
            'payload' => ['value' => ['Software > Licenses']],
        ])->assertOk();

        $hmUpdate->assertJsonPath('row.cells.direct_hierarchy', ['Software > Licenses']);
        $this->assertNull($directCat1->fresh()->nest_product_id);
        $this->assertSame($directProd->id, $directCat2->fresh()->nest_product_id);
        $this->assertSame($directCat2->id, $directSub2->fresh()->nest_category_id);
    }

    public function test_multi_hop_has_one_create_if_missing_creates_chain_and_enforces_create_policy(): void
    {
        Gate::policy(NestOrder::class, NestOrderPolicy::class);
        Gate::policy(NestOrderWithDefault::class, NestOrderPolicy::class);
        Gate::policy(NestProfile::class, NestProfilePolicy::class);
        Gate::policy(NestAddress::class, NestAddressPolicy::class);

        $orderBothMissing = NestOrder::create(['order_number' => 'ORD-BOTH-MISS']);
        $orderAddrMissing = NestOrder::create(['order_number' => 'ORD-ADDR-MISS']);
        NestProfile::create(['nest_order_id' => $orderAddrMissing->id, 'bio' => 'Existing bio']);
        $orderBatchMissing = NestOrder::create(['order_number' => 'ORD-BATCH-MISS']);
        $orderMorphMissing = NestOrder::create(['order_number' => 'ORD-MORPH-MISS']);

        Route::table('/nest/orders', NestOrdersTable::class)->name('nest.orders');
        Route::table('/nest/orders-default', NestOrdersWithDefaultTable::class)->name('nest.orders_default');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $noProfileCreate = new GenericUser(['id' => 2, 'role' => 'no_profile_create']);
        $noAddressCreate = new GenericUser(['id' => 3, 'role' => 'no_address_create']);

        // 1. Policy checks across missing intermediate and terminal hops in _interactions
        $noProfRows = $this->actingAs($noProfileCreate)->getJson('/nest/orders')->assertOk()->json('data');
        $noProfBoth = collect($noProfRows)->firstWhere('cells.order_number', 'ORD-BOTH-MISS');
        $noProfAddr = collect($noProfRows)->firstWhere('cells.order_number', 'ORD-ADDR-MISS');
        $this->assertNotContains('update', $noProfBoth['_interactions']['shipping_city'] ?? []);
        $this->assertContains('update', $noProfAddr['_interactions']['shipping_city'] ?? []);
        $this->assertContains('update', $noProfBoth['_interactions']['strict_city'] ?? []);

        $noAddrRows = $this->actingAs($noAddressCreate)->getJson('/nest/orders')->assertOk()->json('data');
        $noAddrBoth = collect($noAddrRows)->firstWhere('cells.order_number', 'ORD-BOTH-MISS');
        $noAddrOnly = collect($noAddrRows)->firstWhere('cells.order_number', 'ORD-ADDR-MISS');
        $this->assertNotContains('update', $noAddrBoth['_interactions']['shipping_city'] ?? []);
        $this->assertNotContains('update', $noAddrOnly['_interactions']['shipping_city'] ?? []);

        // 2. 403 BEFORE 409 when any missing hop denies 'create'
        $this->actingAs($noProfileCreate)->postJson('/nest/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $noProfBoth['_key'],
            'column' => 'shipping_city',
            'interaction' => 'update',
            'version' => 'stale-version',
            'payload' => ['value' => 'Blocked'],
        ])->assertStatus(403);
        $this->assertNull($orderBothMissing->fresh()->profile);

        $this->actingAs($noAddressCreate)->postJson('/nest/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $noAddrBoth['_key'],
            'column' => 'shipping_city',
            'interaction' => 'update',
            'version' => 'stale-version',
            'payload' => ['value' => 'Blocked'],
        ])->assertStatus(403);
        $this->assertNull($orderBothMissing->fresh()->profile);

        // 3. Strict column (without createIfMissing) preserves 409-before-422 and returns 422 related_record_missing
        $this->actingAs($noProfileCreate)->postJson('/nest/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $noProfBoth['_key'],
            'column' => 'strict_city',
            'interaction' => 'update',
            'version' => 'stale-version',
            'payload' => ['value' => 'Should 409'],
        ])->assertStatus(409);

        $this->actingAs($noProfileCreate)->postJson('/nest/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $noProfBoth['_key'],
            'column' => 'strict_city',
            'interaction' => 'update',
            'version' => $noProfBoth['_version'],
            'payload' => ['value' => 'Should 422'],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'There is no linked record to update yet.');

        // 4. Direct EditableRelationSaver::saveRelatedAttribute() rolls back intermediate insert when terminal 'create' fails policy
        $directConfig = (new NestOrdersTable)->resolveConfig();
        $deniedReq = Request::create('/nest/orders/set', 'POST');
        $deniedReq->setUserResolver(static fn () => $noAddressCreate);

        try {
            EditableRelationSaver::saveRelatedAttribute(
                row: $orderBothMissing->fresh(),
                relationPath: 'profile.address',
                attribute: 'city',
                value: 'RollbackCity',
                request: $deniedReq,
                config: $directConfig,
                explicitAuthorize: false,
                createIfMissing: true,
            );
            $this->fail('Expected AuthorizationException when terminal hop denies create.');
        } catch (AuthorizationException) {
            $this->assertNull($orderBothMissing->fresh()->profile);
            $this->assertSame(0, NestAddress::query()->count());
        }

        // 5. Editor creates both NestProfile and NestAddress in one edit (with preventLazyLoading active)
        $editorRows = $this->actingAs($editor)->getJson('/nest/orders')->assertOk()->json('data');
        $editorBoth = collect($editorRows)->firstWhere('cells.order_number', 'ORD-BOTH-MISS');
        $editorBatch = collect($editorRows)->firstWhere('cells.order_number', 'ORD-BATCH-MISS');
        $editorMorph = collect($editorRows)->firstWhere('cells.order_number', 'ORD-MORPH-MISS');
        $this->assertContains('update', $editorBoth['_interactions']['shipping_city'] ?? []);

        Model::preventLazyLoading(true);
        $singleCreateRes = $this->actingAs($editor)->postJson('/nest/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $editorBoth['_key'],
            'column' => 'shipping_city',
            'interaction' => 'update',
            'payload' => ['value' => 'Tokyo'],
        ])->assertOk();
        Model::preventLazyLoading(false);

        $singleCreateRes->assertJsonPath('row.cells.shipping_city', 'Tokyo');
        $createdProfile = $orderBothMissing->fresh()->profile;
        $this->assertNotNull($createdProfile);
        $this->assertSame('Tokyo', $createdProfile->address?->city);
        $this->assertSame('JP', $createdProfile->address?->country);

        // 6. Batch edit creating 2 attributes on same missing profile.address creates exactly 1 profile & 1 address
        $batchRes = $this->actingAs($editor)->postJson('/nest/orders/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $editorBatch['_key'],
                    'column' => 'shipping_city',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Osaka'],
                ],
                [
                    'row_key' => $editorBatch['_key'],
                    'column' => 'shipping_country',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Japan'],
                ],
            ],
        ])->assertOk();

        $batchRes->assertJsonPath('count', 1)
            ->assertJsonPath('updated_rows.0.cells.shipping_city', 'Osaka')
            ->assertJsonPath('updated_rows.0.cells.shipping_country', 'Japan');
        $this->assertSame(1, NestProfile::query()->where('nest_order_id', $orderBatchMissing->id)->count());
        $batchProfile = $orderBatchMissing->fresh()->profile;
        $this->assertSame(1, NestAddress::query()->where('nest_profile_id', $batchProfile->id)->count());
        $this->assertSame('Japan', $batchProfile->address?->country);

        // 7. HasOne -> MorphOne multi-hop chain creates both NestProfile and polymorphic NestAddress
        $morphRes = $this->actingAs($editor)->postJson('/nest/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $editorMorph['_key'],
            'column' => 'morph_city',
            'interaction' => 'update',
            'payload' => ['value' => 'Kyoto'],
        ])->assertOk();
        $morphRes->assertJsonPath('row.cells.morph_city', 'Kyoto');
        $morphProfile = $orderMorphMissing->fresh()->profile;
        $this->assertNotNull($morphProfile);
        $this->assertSame('Kyoto', $morphProfile->morphAddress?->city);
        $this->assertSame(NestProfile::class, $morphProfile->morphAddress?->addressable_type);

        // 8. Unsaved withDefault() intermediate HasOne creates real NestProfile + NestAddress
        $orderDefault = NestOrderWithDefault::create(['order_number' => 'ORD-DEF']);
        $defRows = $this->actingAs($editor)->getJson('/nest/orders-default')->assertOk()->json('data');
        $defRow = collect($defRows)->firstWhere('cells.order_number', 'ORD-DEF');

        $this->actingAs($editor)->postJson('/nest/orders-default/set', [
            'operation' => 'component_interaction',
            'row_key' => $defRow['_key'],
            'column' => 'shipping_city',
            'interaction' => 'update',
            'payload' => ['value' => 'Sapporo'],
        ])->assertOk()->assertJsonPath('row.cells.shipping_city', 'Sapporo');

        $this->assertSame('Sapporo', $orderDefault->fresh()->profile?->address?->city);
    }

    public function test_hierarchy_export_wildcard_nested_lookup_sheet_and_zero_n_plus_one(): void
    {
        $this->expectInvalidArg(static fn () => Column::make('c')->exportHierarchy('', 'name', 'name'));
        $this->expectInvalidArg(static fn () => Column::make('c')->exportHierarchy('categories', 'name', 'name'));
        $this->expectInvalidArg(static fn () => Column::make('c')->exportHierarchy('a.b.c', 'name', 'name'));
        $this->expectInvalidArg(static fn () => Column::make('c')->exportHierarchy('categories.subcategories', '', 'name'));
        $this->expectInvalidArg(static fn () => Column::make('c')->exportHierarchy('categories.subcategories', 'name', ''));
        $this->expectInvalidArg(static fn () => Column::make('c')->exportHierarchy('categories.subcategories', 'name', 'name', ''));
        $this->expectInvalidArg(static fn () => XlsxLookupSheet::fromNestedQuery('c', 'Subcategories', NestCategory::query(), 'delete', 'name', 'name'));
        $this->expectInvalidArg(static fn () => XlsxLookupSheet::fromNestedQuery('c', 'Subcategories', static fn (): string => 'bad', 'subcategories', 'name', 'name'));

        // Eager load registration avoids duplicates when ->with() is also specified
        $colWith = TextColumn::make('hier')->with(['categories.subcategories:id,name'])->exportHierarchy('categories.subcategories', 'name', 'name');
        $this->assertSame(['categories.subcategories:id,name'], $colWith->getEagerLoads());

        $colAuto = TextColumn::make('hier')->exportHierarchy('categories.subcategories', 'name', 'name');
        $this->assertSame(['categories.subcategories'], $colAuto->getEagerLoads());

        $evilCat = NestCategory::create(['name' => '=EvilCat', 'slug' => 'evil-cat']);
        $electronics = NestCategory::create(['name' => 'Electronics', 'slug' => 'electronics']);
        $home = NestCategory::create(['name' => 'Home', 'slug' => 'home']);

        $phones = NestSubcategory::create(['name' => 'Phones', 'slug' => 'phones']);
        $laptops = NestSubcategory::create(['name' => 'Laptops', 'slug' => 'laptops']);
        $kitchen = NestSubcategory::create(['name' => 'Kitchen', 'slug' => 'kitchen']);

        $evilCat->subcategories()->sync([$phones->id]);
        $electronics->subcategories()->sync([$phones->id, $laptops->id]);
        $home->subcategories()->sync([$kitchen->id]);

        // MaskedTextCell zero-leak guard runs before exportHierarchy
        $prod1 = NestProduct::create(['sku' => 'EXP-1', 'name' => 'Phone X']);
        $prod1->categories()->sync([$electronics->id, $home->id]);
        $prod2 = NestProduct::create(['sku' => 'EXP-2', 'name' => 'Evil Widget']);
        $prod2->categories()->sync([$evilCat->id]);
        NestProduct::create(['sku' => 'EXP-EMPTY', 'name' => 'Empty']);

        $loadedProd = NestProduct::query()->with('categories.subcategories')->findOrFail($prod1->id);
        $maskedCol = Column::make('sku')
            ->component(MaskedTextCell::make())
            ->exportHierarchy('categories.subcategories', 'name', 'name');
        $req = Request::create('/');
        $this->assertStringNotContainsString('Electronics', (string) $maskedCol->formatForExport($loadedProd, $req));
        $this->assertStringNotContainsString('EXP-1', (string) $maskedCol->formatForExport($loadedProd, $req));
        $this->assertStringContainsString('•', (string) $maskedCol->formatForExport($loadedProd, $req));

        $formattedCol = Column::make('sku')
            ->exportFormat(static fn (): string => 'CUSTOM')
            ->exportHierarchy('categories.subcategories', 'name', 'name');
        $this->assertSame('CUSTOM', $formattedCol->formatForExport($loadedProd, $req));

        // Direct XlsxLookupSheet::fromNestedQuery() selects minimal columns, enforces limit, and formula-sanitizes
        DB::flushQueryLog();
        DB::enableQueryLog();
        $sheet = XlsxLookupSheet::fromNestedQuery(
            columnKey: 'subcategories',
            sheetName: 'Subcategories',
            parentQuery: NestCategory::query()->orderBy('id'),
            childRelation: 'subcategories',
            parentColumn: 'name',
            childColumn: 'name',
            limit: 3,
        );
        $lookupQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(2, $lookupQueries);
        $this->assertStringNotContainsString('*', $lookupQueries[0]['query']);
        $this->assertStringNotContainsString('*', $lookupQueries[1]['query']);
        $this->assertSame(['Value'], $sheet->headers);
        $this->assertTrue($sheet->allowMultiple);
        $this->assertCount(3, $sheet->rows);
        $this->assertSame(["'=EvilCat > Phones"], $sheet->rows[0]);
        $this->assertSame(['Electronics > Phones'], $sheet->rows[1]);
        $this->assertSame(['Electronics > Laptops'], $sheet->rows[2]);

        Route::table('/nest/products-export', NestProductsExportTable::class)->name('nest.products_export');

        // CSV export with preventLazyLoading(true) and deferred lookup closure NOT executed
        Model::preventLazyLoading(true);
        NestProductsExportTable::$lookupExecuted = false;

        DB::flushQueryLog();
        DB::enableQueryLog();
        $csvRes3 = $this->postJson('/nest/products-export/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['sku', 'name', 'subcategories', 'wildcard_subs'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk();
        $queriesFor3 = count(DB::getQueryLog());
        $csv3 = $csvRes3->streamedContent();
        DB::disableQueryLog();

        $this->assertFalse(NestProductsExportTable::$lookupExecuted);
        $this->assertStringContainsString('Electronics > Phones | Electronics > Laptops | Home > Kitchen', $csv3);
        $this->assertStringContainsString('Phones, Laptops, Kitchen', $csv3);
        $this->assertStringContainsString("'=EvilCat > Phones", $csv3);

        // Add 6 more products (9 total) and verify identical query count (zero N+1!)
        Model::preventLazyLoading(false);
        for ($i = 3; $i <= 8; $i++) {
            $p = NestProduct::create(['sku' => "EXP-{$i}", 'name' => "Prod {$i}"]);
            $p->categories()->sync([$electronics->id]);
        }
        Model::preventLazyLoading(true);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $csvRes9 = $this->postJson('/nest/products-export/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['sku', 'name', 'subcategories', 'wildcard_subs'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk();
        $queriesFor9 = count(DB::getQueryLog());
        $csv9 = $csvRes9->streamedContent();
        DB::disableQueryLog();

        $this->assertSame($queriesFor3, $queriesFor9, 'Export query count must stay constant as rows grow from 3 to 9.');
        $this->assertStringContainsString('EXP-8', $csv9);

        // Multi-sheet XLSX export executes lookup sheet and injects Ref_Subcategories + OOXML <dataValidations>
        $xlsxRes = $this->postJson('/nest/products-export/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['sku', 'name', 'subcategories'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk();

        $this->assertTrue(NestProductsExportTable::$lookupExecuted);

        $tempXlsx = tempnam(sys_get_temp_dir(), 'tabula_nest_exp_').'.xlsx';
        file_put_contents($tempXlsx, $xlsxRes->streamedContent());

        try {
            $reader = new Reader;
            $reader->open($tempXlsx);
            $sheets = [];

            try {
                foreach ($reader->getSheetIterator() as $s) {
                    $sRows = [];
                    foreach ($s->getRowIterator() as $r) {
                        $sRows[] = $r->toArray();
                    }
                    $sheets[$s->getName()] = $sRows;
                }
            } finally {
                $reader->close();
            }

            $this->assertSame(['Nest Products Export', 'Ref_Subcategories'], array_keys($sheets));
            $this->assertSame(['SKU', 'Name', 'Subcategories'], $sheets['Nest Products Export'][0]);
            $this->assertSame('Electronics > Phones | Electronics > Laptops | Home > Kitchen', $sheets['Nest Products Export'][1][2]);
            $this->assertSame(['Value'], $sheets['Ref_Subcategories'][0]);
            $this->assertSame(["'=EvilCat > Phones"], $sheets['Ref_Subcategories'][1]);
            $this->assertSame(['Electronics > Phones'], $sheets['Ref_Subcategories'][2]);

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tempXlsx) === true);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();

            $this->assertIsString($xml);
            $dom = new DOMDocument;
            $this->assertTrue($dom->loadXML($xml));
            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $dv = $xpath->query('/x:worksheet/x:dataValidations/x:dataValidation')->item(0);
            $this->assertNotNull($dv);
            $this->assertSame('information', $dv->attributes?->getNamedItem('errorStyle')?->nodeValue);
            $this->assertSame('C2:C1001', $dv->attributes?->getNamedItem('sqref')?->nodeValue);
            $this->assertSame("'Ref_Subcategories'!\$A\$2:\$A\$5", $xpath->query('x:formula1', $dv)->item(0)?->nodeValue);
        } finally {
            @unlink($tempXlsx);
        }
    }

    public function test_nested_relation_import_preview_sync_queued_xlsx_roundtrip_and_create_if_missing(): void
    {
        // 1. Eager validation on ImportColumn::nestedRelation() & ImportRelationSpec
        $this->expectInvalidArg(static fn () => ImportColumn::make('c')->nestedRelation('', NestCategory::class, NestSubcategory::class));
        $this->expectInvalidArg(static fn () => ImportColumn::make('c')->nestedRelation('categories', NestCategory::class, NestSubcategory::class));
        $this->expectInvalidArg(static fn () => ImportColumn::make('c')->nestedRelation('a.b.c', NestCategory::class, NestSubcategory::class));
        $this->expectInvalidArg(static fn () => ImportColumn::make('c')->nestedRelation('categories.subcategories', \stdClass::class, NestSubcategory::class));
        $this->expectInvalidArg(static fn () => ImportColumn::make('c')->nestedRelation('categories.subcategories', NestCategory::class, \stdClass::class));
        $this->expectInvalidArg(static fn () => ImportColumn::make('c')->nestedRelation('categories.subcategories', NestCategory::class, NestSubcategory::class, parentLookup: ''));
        $this->expectInvalidArg(static fn () => ImportColumn::make('c')->nestedRelation('categories.subcategories', NestCategory::class, NestSubcategory::class, childLookup: ''));
        $this->expectInvalidArg(static fn () => ImportColumn::make('c')->nestedRelation('categories.subcategories', NestCategory::class, NestSubcategory::class, pathDelimiter: ''));
        $this->expectInvalidArg(static fn () => ImportColumn::make('c')->nestedRelation('categories.subcategories', NestCategory::class, NestSubcategory::class, separator: ''));

        $specCol = ImportColumn::make('subcategories')->nestedRelation('categories.subcategories', NestCategory::class, NestSubcategory::class);
        $this->assertSame(ImportRelationSpec::KIND_NESTED_RELATION, $specCol->getRelationSpec()?->kind);
        $this->assertFalse($specCol->getRelationSpec()?->isPreSave());
        $this->assertTrue($specCol->getRelationSpec()?->isPostSave());

        $electronics = NestCategory::create(['name' => 'Electronics', 'slug' => 'electronics', 'is_active' => true]);
        $home = NestCategory::create(['name' => 'Home', 'slug' => 'home', 'is_active' => true]);
        $hiddenCat = NestCategory::create(['name' => 'Hidden', 'slug' => 'hidden', 'is_active' => false]);

        $phones = NestSubcategory::create(['name' => 'Phones', 'slug' => 'phones']);
        $laptops = NestSubcategory::create(['name' => 'Laptops', 'slug' => 'laptops']);
        $kitchen = NestSubcategory::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $secretSub = NestSubcategory::create(['name' => 'Secret', 'slug' => 'secret']);

        $electronics->subcategories()->sync([$phones->id, $laptops->id]);
        $home->subcategories()->sync([$kitchen->id]);
        $hiddenCat->subcategories()->sync([$secretSub->id]);

        Route::table('/nest/products-import-strict', NestProductsStrictImportTable::class)->name('nest.products_import_strict');
        Route::table('/nest/products-import-append', NestProductsAppendImportTable::class)->name('nest.products_import_append');
        Route::table('/nest/products-import-create', NestProductsQueuedCreateImportTable::class)->name('nest.products_import_create');
        Route::table('/nest/products-import-has-many', NestProductsHasManyImportTable::class)->name('nest.products_import_hm');

        $actor = new GenericUser(['id' => 9, 'role' => 'editor']);
        $this->actingAs($actor);

        // 2. Strict dry-run preview: ZERO DB writes, batched prefetch (<=2 queries), scope + format + parent/child errors
        $strictCsv = UploadedFile::fake()->createWithContent(
            'nested_strict.csv',
            implode("\n", [
                'sku,name,subcategories',
                'IMP-1,Phone,"Electronics > Phones, Electronics > Laptops"',
                'IMP-2,Bad Format,"Electronics"',
                'IMP-3,Extra Delim,"Electronics > Phones > Extra"',
                'IMP-4,Out Scope & Ghost,"Hidden > Secret, Ghost > Item"',
                'IMP-5,Wrong Parent,"Electronics > Kitchen"',
            ]),
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $strictPreview = $this->postJson('/nest/products-import-strict/import/preview', [
            'file' => $strictCsv,
        ])->assertOk();
        $previewQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $writeQueries = array_filter(
            $previewQueries,
            static fn (array $q): bool => preg_match('/^\s*(insert|update|delete)\b/i', (string) $q['query']) === 1,
        );
        $this->assertCount(0, $writeQueries);

        $catSubSelects = array_filter(
            $previewQueries,
            static fn (array $q): bool => str_starts_with(strtolower(trim((string) $q['query'])), 'select')
                && (str_contains((string) $q['query'], 'nest_categories') || str_contains((string) $q['query'], 'nest_subcategories')),
        );
        $this->assertLessThanOrEqual(2, count($catSubSelects));

        $strictPreview
            ->assertJsonPath('total_rows', 5)
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 4)
            ->assertJsonPath('errors.0.row', 2)
            ->assertJsonPath('errors.0.field', 'subcategories')
            ->assertJsonPath('errors.1.row', 3)
            ->assertJsonPath('errors.2.row', 4)
            ->assertJsonPath('errors.4.row', 5);

        $this->assertStringContainsString('Invalid Subcategories format', (string) $strictPreview->json('errors.0.message'));
        $this->assertStringContainsString('Invalid Subcategories format', (string) $strictPreview->json('errors.1.message'));
        $this->assertStringContainsString("Unknown Subcategories parent 'Hidden'", (string) $strictPreview->json('errors.2.message'));
        $this->assertStringContainsString("Unknown Subcategories child 'Kitchen' under 'Electronics'", (string) $strictPreview->json('errors.4.message'));

        // 3. Commit strict import with skip_invalid_rows = true
        $this->postJson('/nest/products-import-strict/import', [
            'import_token' => $strictPreview->json('import_token'),
            'mapping' => $strictPreview->json('detected_mapping'),
            'skip_invalid_rows' => true,
        ])->assertOk()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('skipped', 4);

        $imp1 = NestProduct::query()->where('sku', 'IMP-1')->firstOrFail();
        $this->assertSame(['electronics'], $imp1->categories->pluck('slug')->all());
        $this->assertSame(['laptops', 'phones'], $electronics->fresh()->subcategories()->orderBy('slug')->pluck('slug')->all());

        // 4. Upsert with detach: true replaces IMP-1 categories with Home > Kitchen WITHOUT detaching Phones/Laptops from Electronics!
        $replaceCsv = UploadedFile::fake()->createWithContent(
            'nested_replace.csv',
            "sku,name,subcategories\nIMP-1,Phone Updated,\"Home > Kitchen\"\n",
        );
        $replacePreview = $this->postJson('/nest/products-import-strict/import/preview', [
            'file' => $replaceCsv,
        ])->assertOk()->assertJsonPath('valid_rows', 1);

        $this->postJson('/nest/products-import-strict/import', [
            'import_token' => $replacePreview->json('import_token'),
            'mapping' => $replacePreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $this->assertSame(['home'], $imp1->fresh()->categories->pluck('slug')->all());
        $this->assertSame(['laptops', 'phones'], $electronics->fresh()->subcategories()->orderBy('slug')->pluck('slug')->all());

        // 5. Upsert with detach: false appends Electronics > Phones without detaching Home > Kitchen
        $appendCsv = UploadedFile::fake()->createWithContent(
            'nested_append.csv',
            "sku,name,subcategories\nIMP-1,Phone Appended,\"Electronics > Phones\"\n",
        );
        $appendPreview = $this->postJson('/nest/products-import-append/import/preview', [
            'file' => $appendCsv,
        ])->assertOk()->assertJsonPath('valid_rows', 1);

        $this->postJson('/nest/products-import-append/import', [
            'import_token' => $appendPreview->json('import_token'),
            'mapping' => $appendPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $this->assertSame(['electronics', 'home'], $imp1->fresh()->categories()->orderBy('slug')->pluck('slug')->all());

        // 6. Round-trip multi-sheet XLSX export -> preview (ZERO writes, ZERO lookup queries for createIfMissing: true, still validates format!) -> queued ImportTableRowsJob!
        Route::table('/nest/products-roundtrip-export', NestProductsRoundTripExportTable::class)->name('nest.products_rt_export');

        $rtSource = NestProduct::create(['sku' => 'RT-1', 'name' => 'RoundTrip Item']);
        $rtSource->categories()->sync([$electronics->id]);

        $rtXlsx = $this->postJson('/nest/products-roundtrip-export/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['sku', 'name', 'subcategories'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();

        $rtPath = tempnam(sys_get_temp_dir(), 'tabula_nest_rt_').'.xlsx';
        file_put_contents($rtPath, $rtXlsx);

        try {
            $reader = new Reader;
            $reader->open($rtPath);
            $sheetNames = [];
            try {
                foreach ($reader->getSheetIterator() as $s) {
                    $sheetNames[] = $s->getName();
                }
            } finally {
                $reader->close();
            }
            $this->assertSame(['Nest Products Round Trip Export', 'Ref_Subcategories'], $sheetNames);

            $tplXlsx = $this->get('/nest/products-import-create/import/template?format=xlsx')->assertOk()->streamedContent();
            $this->assertNotEmpty($tplXlsx);

            $uploadedXlsx = new UploadedFile(
                path: $rtPath,
                originalName: 'roundtrip.xlsx',
                mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                test: true,
            );

            $catCountBefore = NestCategory::query()->count();
            $subCountBefore = NestSubcategory::query()->count();

            DB::flushQueryLog();
            DB::enableQueryLog();
            $rtPreview = $this->postJson('/nest/products-import-create/import/preview', [
                'file' => $uploadedXlsx,
            ])->assertOk();
            $createPreviewQueries = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertCount(0, $createPreviewQueries);
            $this->assertSame($catCountBefore, NestCategory::query()->count());
            $this->assertSame($subCountBefore, NestSubcategory::query()->count());
            $rtPreview->assertJsonPath('total_rows', 2)->assertJsonPath('valid_rows', 2)->assertJsonPath('invalid_rows', 0);

            $badFormatCreateCsv = UploadedFile::fake()->createWithContent(
                'bad_create.csv',
                "sku,name,subcategories\nBAD-1,Bad,\"NoDelimiter\"\n",
            );
            $this->postJson('/nest/products-import-create/import/preview', [
                'file' => $badFormatCreateCsv,
            ])->assertOk()
                ->assertJsonPath('valid_rows', 0)
                ->assertJsonPath('invalid_rows', 1);

            $createCsv = UploadedFile::fake()->createWithContent(
                'nested_create.csv',
                implode("\n", [
                    'sku,name,subcategories',
                    'NEW-1,Camera,"Photography > Mirrorless, Photography > Lenses"',
                    'NEW-2,Tripod,"Photography > Lenses, Studio > Lighting"',
                ]),
            );

            $createPreview = $this->postJson('/nest/products-import-create/import/preview', [
                'file' => $createCsv,
            ])->assertOk()->assertJsonPath('valid_rows', 2);

            Queue::fake();
            $commitRes = $this->actingAs($actor)->postJson('/nest/products-import-create/import', [
                'import_token' => $createPreview->json('import_token'),
                'mapping' => $createPreview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertStatus(202)->assertJsonPath('mode', 'queued');

            $token = (string) $createPreview->json('import_token');
            Queue::assertPushed(ImportTableRowsJob::class, static fn (ImportTableRowsJob $job): bool => $job->importId === $token);

            $tableInstance = new NestProductsQueuedCreateImportTable;
            $req = Request::create('/nest/products-import-create', 'POST');
            $req->setUserResolver(static fn () => $actor);

            $job = new ImportTableRowsJob(
                importId: $token,
                executionContext: TableExecutionContext::capture(
                    $tableInstance,
                    $tableInstance->resolveConfig(),
                    new TableQueryState,
                    $req,
                    'user:9',
                ),
                mapping: $createPreview->json('detected_mapping'),
                skipInvalidRows: false,
                chunkSize: 10,
            );
            $this->app->call([$job, 'handle']);

            $this->actingAs($actor)->getJson((string) $commitRes->json('status_url'))
                ->assertOk()
                ->assertJsonPath('status', 'completed')
                ->assertJsonPath('imported', 2);

            $photoCats = NestCategory::query()->where('name', 'Photography')->get();
            $this->assertCount(1, $photoCats);
            $this->assertSame('auto-Photography', $photoCats[0]->slug);
            $this->assertTrue($photoCats[0]->is_active);

            $this->assertSame(1, NestSubcategory::query()->where('name', 'Lenses')->count());
            $this->assertSame(
                ['Lenses', 'Mirrorless'],
                $photoCats[0]->subcategories()->orderBy('name')->pluck('name')->all(),
            );
            $this->assertSame('sub-Lenses', NestSubcategory::query()->where('name', 'Lenses')->firstOrFail()->slug);

            $new1 = NestProduct::query()->where('sku', 'NEW-1')->firstOrFail();
            $new2 = NestProduct::query()->where('sku', 'NEW-2')->firstOrFail();
            $this->assertSame(['Photography'], $new1->categories->pluck('name')->all());
            $this->assertSame(['Photography', 'Studio'], $new2->categories()->orderBy('name')->pluck('name')->all());

            $rtCommit = $this->actingAs($actor)->postJson('/nest/products-import-create/import', [
                'import_token' => $rtPreview->json('import_token'),
                'mapping' => $rtPreview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertStatus(202);
            $rtToken = (string) $rtPreview->json('import_token');
            $rtJob = new ImportTableRowsJob(
                importId: $rtToken,
                executionContext: TableExecutionContext::capture(
                    $tableInstance,
                    $tableInstance->resolveConfig(),
                    new TableQueryState,
                    $req,
                    'user:9',
                ),
                mapping: $rtPreview->json('detected_mapping'),
                skipInvalidRows: false,
                chunkSize: 10,
            );
            $this->app->call([$rtJob, 'handle']);
            $this->actingAs($actor)->getJson((string) $rtCommit->json('status_url'))
                ->assertOk()
                ->assertJsonPath('status', 'completed')
                ->assertJsonPath('updated', 2);
        } finally {
            @unlink($rtPath);
        }

        // 7. HasMany -> HasMany nestedRelation import with createIfMissing: true
        $hmCsv = UploadedFile::fake()->createWithContent(
            'nested_hm.csv',
            "sku,name,direct_subs\nHM-1,Direct Prod,\"Hardware > Cables, Hardware > Adapters\"\n",
        );
        $hmPreview = $this->postJson('/nest/products-import-has-many/import/preview', [
            'file' => $hmCsv,
        ])->assertOk()->assertJsonPath('valid_rows', 1);

        $this->postJson('/nest/products-import-has-many/import', [
            'import_token' => $hmPreview->json('import_token'),
            'mapping' => $hmPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $hmProd = NestProduct::query()->where('sku', 'HM-1')->firstOrFail();
        $hwCat = $hmProd->directCategories()->where('name', 'Hardware')->firstOrFail();
        $this->assertSame(['Adapters', 'Cables'], $hwCat->directSubcategories()->orderBy('name')->pluck('name')->all());
    }

    public function test_sync_nested_relation_blocks_cross_owner_and_cross_morph_type_idor_and_prefers_owned_duplicate_tokens(): void
    {
        $prodA = NestProduct::create(['sku' => 'IDOR-A', 'name' => 'Product A']);
        $prodB = NestProduct::create(['sku' => 'IDOR-B', 'name' => 'Product B']);
        $orderSameId = NestOrder::create(['id' => $prodA->id, 'order_number' => 'ORD-SAME-ID']);

        // HasMany owned vs cross-owner records
        $catA = NestCategory::create(['nest_product_id' => $prodA->id, 'name' => 'CatA', 'slug' => 'cat-a']);
        $subA = NestSubcategory::create(['nest_category_id' => $catA->id, 'name' => 'SubA', 'slug' => 'sub-a']);
        $catB = NestCategory::create(['nest_product_id' => $prodB->id, 'name' => 'CatB', 'slug' => 'cat-b']);
        $subB = NestSubcategory::create(['nest_category_id' => $catB->id, 'name' => 'SubB', 'slug' => 'sub-b']);

        // Duplicate token order invariance: owned created first (lower ID), unowned created second (higher ID)
        $ownedDupFirst = NestCategory::create(['nest_product_id' => $prodA->id, 'name' => 'OwnedFirstDup', 'slug' => 'owned-first-dup']);
        NestSubcategory::create(['nest_category_id' => $ownedDupFirst->id, 'name' => 'OwnedFirstChild', 'slug' => 'owned-first-child']);
        $unownedDupSecond = NestCategory::create(['nest_product_id' => null, 'name' => 'OwnedFirstDup', 'slug' => 'unowned-second-dup']);
        NestSubcategory::create(['nest_category_id' => $unownedDupSecond->id, 'name' => 'UnownedSecondChild', 'slug' => 'unowned-second-child']);
        // Duplicate token: unowned created first (lower ID), owned created second (higher ID)
        $unownedDup = NestCategory::create(['nest_product_id' => null, 'name' => 'SharedDup', 'slug' => 'shared-unowned']);
        NestSubcategory::create(['nest_category_id' => $unownedDup->id, 'name' => 'UnownedChild', 'slug' => 'unowned-child']);
        $ownedDup = NestCategory::create(['nest_product_id' => $prodA->id, 'name' => 'SharedDup', 'slug' => 'shared-owned']);
        NestSubcategory::create(['nest_category_id' => $ownedDup->id, 'name' => 'OwnedChild', 'slug' => 'owned-child']);

        // MorphMany records: cross-morph-type with SAME numeric ID, cross-owner, partial-nulls, and duplicate token
        $crossMorphGroup = NestMorphGroup::create([
            'ownerable_type' => NestOrder::class,
            'ownerable_id' => $prodA->id,
            'name' => 'MorphDup',
        ]);
        NestMorphItem::create(['nest_morph_group_id' => $crossMorphGroup->id, 'name' => 'CrossItem']);

        $otherOwnerMorphGroup = NestMorphGroup::create([
            'ownerable_type' => NestProduct::class,
            'ownerable_id' => $prodB->id,
            'name' => 'MorphOwnedByB',
        ]);
        NestMorphItem::create(['nest_morph_group_id' => $otherOwnerMorphGroup->id, 'name' => 'ItemB']);

        $partialNullTypeGroup = NestMorphGroup::create([
            'ownerable_type' => NestOrder::class,
            'ownerable_id' => null,
            'name' => 'PartialNullType',
        ]);
        NestMorphItem::create(['nest_morph_group_id' => $partialNullTypeGroup->id, 'name' => 'PartialItem1']);

        $partialNullIdGroup = NestMorphGroup::create([
            'ownerable_type' => null,
            'ownerable_id' => $prodA->id,
            'name' => 'PartialNullId',
        ]);
        NestMorphItem::create(['nest_morph_group_id' => $partialNullIdGroup->id, 'name' => 'PartialItem2']);

        $unownedMorphDup = NestMorphGroup::create([
            'ownerable_type' => null,
            'ownerable_id' => null,
            'name' => 'MorphDup',
        ]);
        NestMorphItem::create(['nest_morph_group_id' => $unownedMorphDup->id, 'name' => 'UnownedMorphItem']);

        $ownedMorphDup = NestMorphGroup::create([
            'ownerable_type' => NestProduct::class,
            'ownerable_id' => $prodA->id,
            'name' => 'MorphDup',
        ]);
        NestMorphItem::create(['nest_morph_group_id' => $ownedMorphDup->id, 'name' => 'OwnedMorphItem']);

        Route::table('/nest/idor-products', NestIdorProductsTable::class)->name('nest.idor_products');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $this->actingAs($editor);

        $rows = $this->getJson('/nest/idor-products')->assertOk()->json('data');
        $rowA = collect($rows)->firstWhere('cells.sku', 'IDOR-A');
        $this->assertNotNull($rowA);

        // 1. HasMany cross-owner IDOR must fail with 422 and leave Row B untouched
        $this->postJson('/nest/idor-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowA['_key'],
            'column' => 'direct_free',
            'interaction' => 'update',
            'payload' => ['value' => ['CatB > SubB']],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'The selected option could not be found.');

        $this->assertSame($prodB->id, $catB->fresh()->nest_product_id);
        $this->assertSame($prodA->id, $catA->fresh()->nest_product_id);
        $this->assertSame($catA->id, $subA->fresh()->nest_category_id);
        $this->assertSame($catB->id, $subB->fresh()->nest_category_id);

        // 2. HasMany duplicate token prefers owned record over unowned record regardless of ID order
        $this->postJson('/nest/idor-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowA['_key'],
            'column' => 'direct_free',
            'interaction' => 'update',
            'payload' => ['value' => ['SharedDup > OwnedChild', 'OwnedFirstDup > OwnedFirstChild']],
        ])->assertOk()
            ->assertJsonPath('row.cells.direct_free', ['OwnedFirstDup > OwnedFirstChild', 'SharedDup > OwnedChild']);

        $this->assertSame($prodA->id, $ownedDup->fresh()->nest_product_id);
        $this->assertNull($unownedDup->fresh()->nest_product_id);
        $this->assertSame($prodA->id, $ownedDupFirst->fresh()->nest_product_id);
        $this->assertNull($unownedDupSecond->fresh()->nest_product_id);

        // Selecting child of unowned duplicate fails 422 because duplicate tokens resolved to owned records
        $this->postJson('/nest/idor-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowA['_key'],
            'column' => 'direct_free',
            'interaction' => 'update',
            'payload' => ['value' => ['SharedDup > UnownedChild']],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'The selected option could not be found.');

        $this->postJson('/nest/idor-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowA['_key'],
            'column' => 'direct_free',
            'interaction' => 'update',
            'payload' => ['value' => ['OwnedFirstDup > UnownedSecondChild']],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'The selected option could not be found.');

        // 3. MorphMany rejects cross-owner, cross-morph-type (same numeric ID), and partial-null morph rows
        foreach (
            [
                'MorphOwnedByB > ItemB',
                'MorphDup > CrossItem',
                'PartialNullType > PartialItem1',
                'PartialNullId > PartialItem2',
                'MorphDup > UnownedMorphItem',
            ] as $forbiddenMorphToken
        ) {
            $this->postJson('/nest/idor-products/set', [
                'operation' => 'component_interaction',
                'row_key' => $rowA['_key'],
                'column' => 'morph_free',
                'interaction' => 'update',
                'payload' => ['value' => [$forbiddenMorphToken]],
            ])->assertStatus(422)
                ->assertJsonPath('errors.value.0', 'The selected option could not be found.');
        }

        $this->assertSame(NestOrder::class, $crossMorphGroup->fresh()->ownerable_type);
        $this->assertSame($orderSameId->id, $crossMorphGroup->fresh()->ownerable_id);
        $this->assertSame(NestProduct::class, $otherOwnerMorphGroup->fresh()->ownerable_type);
        $this->assertSame($prodB->id, $otherOwnerMorphGroup->fresh()->ownerable_id);
        $this->assertSame(NestOrder::class, $partialNullTypeGroup->fresh()->ownerable_type);
        $this->assertNull($partialNullTypeGroup->fresh()->ownerable_id);
        $this->assertNull($partialNullIdGroup->fresh()->ownerable_type);
        $this->assertSame($prodA->id, $partialNullIdGroup->fresh()->ownerable_id);

        // 4. MorphMany duplicate token strictly prefers owned record matching both FK and morphClass
        $this->postJson('/nest/idor-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowA['_key'],
            'column' => 'morph_free',
            'interaction' => 'update',
            'payload' => ['value' => ['MorphDup > OwnedMorphItem']],
        ])->assertOk()
            ->assertJsonPath('row.cells.morph_free', ['MorphDup > OwnedMorphItem']);

        $this->assertSame(NestOrder::class, $crossMorphGroup->fresh()->ownerable_type);
        $this->assertNull($unownedMorphDup->fresh()->ownerable_type);
        $this->assertNull($unownedMorphDup->fresh()->ownerable_id);
        $this->assertSame(NestProduct::class, $ownedMorphDup->fresh()->ownerable_type);
        $this->assertSame($prodA->id, $ownedMorphDup->fresh()->ownerable_id);

        // 5. Custom non-id localKey comparison and leading-zero isolation
        $tenant01 = NestTenant::create(['code' => '01', 'name' => 'Tenant Zero One']);
        $tenant1 = NestTenant::create(['code' => '1', 'name' => 'Tenant One']);
        $tenantAlpha = NestTenant::create(['code' => 'TENANT-ALPHA', 'name' => 'Tenant Alpha']);

        $ws01 = NestWorkspace::create(['tenant_code' => '01', 'name' => 'Ws01']);
        NestProject::create(['nest_workspace_id' => $ws01->id, 'name' => 'Proj01']);

        $ws1 = NestWorkspace::create(['tenant_code' => '1', 'name' => 'Ws1']);
        NestProject::create(['nest_workspace_id' => $ws1->id, 'name' => 'Proj1']);

        $wsNumericIdTrap = NestWorkspace::create(['tenant_code' => (string) $tenantAlpha->id, 'name' => 'TrapWs']);
        NestProject::create(['nest_workspace_id' => $wsNumericIdTrap->id, 'name' => 'TrapProj']);

        $wsFree = NestWorkspace::create(['tenant_code' => null, 'name' => 'WsFree']);
        NestProject::create(['nest_workspace_id' => $wsFree->id, 'name' => 'ProjFree']);

        Route::table('/nest/tenants', NestTenantsTable::class)->name('nest.tenants');
        $tenantRows = $this->getJson('/nest/tenants')->assertOk()->json('data');
        $rowT01 = collect($tenantRows)->firstWhere('cells.code', '===', '01');
        $rowT1 = collect($tenantRows)->firstWhere('cells.code', '===', '1');
        $rowAlpha = collect($tenantRows)->firstWhere('cells.code', '===', 'TENANT-ALPHA');

        // Numeric primary key trap must NOT match custom localKey 'code'
        $this->postJson('/nest/tenants/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowAlpha['_key'],
            'column' => 'workspaces',
            'interaction' => 'update',
            'payload' => ['value' => ['TrapWs > TrapProj']],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'The selected option could not be found.');
        $this->assertSame((string) $tenantAlpha->id, $wsNumericIdTrap->fresh()->tenant_code);

        // Leading-zero '01' vs '1' must NOT cross-match
        $this->postJson('/nest/tenants/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowT1['_key'],
            'column' => 'workspaces',
            'interaction' => 'update',
            'payload' => ['value' => ['Ws01 > Proj01']],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'The selected option could not be found.');
        $this->assertSame('01', $ws01->fresh()->tenant_code);

        // Owned localKey workspace stays linked without redundant update, while unassigned workspace adopts '01'
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->postJson('/nest/tenants/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowT01['_key'],
            'column' => 'workspaces',
            'interaction' => 'update',
            'payload' => ['value' => ['Ws01 > Proj01', 'WsFree > ProjFree']],
        ])->assertOk();
        $tenantQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame('01', $ws01->fresh()->tenant_code);
        $this->assertSame('01', $wsFree->fresh()->tenant_code);
        $ws01Updates = array_filter(
            $tenantQueries,
            static fn (array $q): bool => str_starts_with(strtolower(trim((string) $q['query'])), 'update')
                && str_contains((string) $q['query'], 'nest_workspaces')
                && ! str_contains(strtolower((string) $q['query']), 'not in')
                && in_array($ws01->id, $q['bindings'] ?? [], true),
        );
        $this->assertCount(0, $ws01Updates);
    }

    public function test_sync_nested_relation_enforces_delete_policy_for_non_nullable_has_many_and_morph_many(): void
    {
        Gate::policy(NestProduct::class, NestStrictProductPolicy::class);
        Gate::policy(NestStrictGroup::class, NestStrictGroupPolicy::class);
        Gate::policy(NestStrictMorphGroup::class, NestStrictMorphGroupPolicy::class);
        Gate::policy(NestStrictCatItem::class, NestStrictCatItemPolicy::class);

        $prod = NestProduct::create(['sku' => 'DEL-1', 'name' => 'Delete Policy Product']);
        $grpA = NestStrictGroup::create(['nest_product_id' => $prod->id, 'name' => 'GroupA']);
        NestStrictItem::create(['nest_strict_group_id' => $grpA->id, 'name' => 'ItemA']);
        $grpB = NestStrictGroup::create(['nest_product_id' => $prod->id, 'name' => 'GroupB']);
        NestStrictItem::create(['nest_strict_group_id' => $grpB->id, 'name' => 'ItemB']);
        $grpProtected = NestStrictGroup::create(['nest_product_id' => $prod->id, 'name' => 'Protected']);
        NestStrictItem::create(['nest_strict_group_id' => $grpProtected->id, 'name' => 'ProtectedItem']);

        $morphGrpA = NestStrictMorphGroup::create([
            'ownerable_type' => NestProduct::class,
            'ownerable_id' => $prod->id,
            'name' => 'MorphA',
        ]);
        NestStrictMorphItem::create(['nest_strict_morph_group_id' => $morphGrpA->id, 'name' => 'MorphItemA']);
        $morphGrpB = NestStrictMorphGroup::create([
            'ownerable_type' => NestProduct::class,
            'ownerable_id' => $prod->id,
            'name' => 'MorphB',
        ]);
        NestStrictMorphItem::create(['nest_strict_morph_group_id' => $morphGrpB->id, 'name' => 'MorphItemB']);

        $cat1 = NestCategory::create(['nest_product_id' => $prod->id, 'name' => 'StrictCat1', 'slug' => 'strict-cat-1']);
        $catItem1 = NestStrictCatItem::create(['nest_category_id' => $cat1->id, 'name' => 'CatItem1']);
        $catItem2 = NestStrictCatItem::create(['nest_category_id' => $cat1->id, 'name' => 'CatItem2']);
        $cat2 = NestCategory::create(['nest_product_id' => null, 'name' => 'StrictCat2', 'slug' => 'strict-cat-2']);
        NestStrictCatItem::create(['nest_category_id' => $cat2->id, 'name' => 'CatItem3']);

        Route::table('/nest/strict-delete-products', NestStrictDeleteProductsTable::class)->name('nest.strict_delete');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $deleter = new GenericUser(['id' => 2, 'role' => 'deleter']);

        $rows = $this->actingAs($editor)->getJson('/nest/strict-delete-products')->assertOk()->json('data');
        $row = collect($rows)->firstWhere('cells.sku', 'DEL-1');
        $this->assertNotNull($row);

        // 1. Level 1 non-nullable HasMany replacement & clear denied -> 403 and zero deletions
        $this->actingAs($editor)->postJson('/nest/strict-delete-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'strict_groups',
            'interaction' => 'update',
            'payload' => ['value' => ['GroupA > ItemA']],
        ])->assertStatus(403);
        $this->assertDatabaseHas('nest_strict_groups', ['id' => $grpB->id]);

        $this->actingAs($editor)->postJson('/nest/strict-delete-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'strict_groups',
            'interaction' => 'update',
            'payload' => ['value' => []],
        ])->assertStatus(403);
        $this->assertDatabaseHas('nest_strict_groups', ['id' => $grpA->id]);
        $this->assertDatabaseHas('nest_strict_groups', ['id' => $grpB->id]);

        // 2. Level 1 MorphMany where ownerable_id is nullable BUT ownerable_type is NOT NULL -> enforces delete policy -> 403
        $this->actingAs($editor)->postJson('/nest/strict-delete-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'strict_morph_groups',
            'interaction' => 'update',
            'payload' => ['value' => ['MorphA > MorphItemA']],
        ])->assertStatus(403);
        $this->assertDatabaseHas('nest_strict_morph_groups', ['id' => $morphGrpB->id]);

        // 3. Level 2 non-nullable HasMany detach denied -> 403 and rolls back Level 1 parent adoption!
        $this->actingAs($editor)->postJson('/nest/strict-delete-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'cat_strict_items',
            'interaction' => 'update',
            'payload' => ['value' => ['StrictCat1 > CatItem1', 'StrictCat2 > CatItem3']],
        ])->assertStatus(403);
        $this->assertDatabaseHas('nest_strict_cat_items', ['id' => $catItem2->id]);
        $this->assertNull($cat2->fresh()->nest_product_id);

        // 4. Deleter role allowed on GroupA/GroupB, denied on Protected -> partial clear rolls back without deleting GroupA
        $this->actingAs($deleter)->postJson('/nest/strict-delete-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'strict_groups',
            'interaction' => 'update',
            'payload' => ['value' => []],
        ])->assertStatus(403);
        $this->assertDatabaseHas('nest_strict_groups', ['id' => $grpA->id]);
        $this->assertDatabaseHas('nest_strict_groups', ['id' => $grpB->id]);
        $this->assertDatabaseHas('nest_strict_groups', ['id' => $grpProtected->id]);

        $this->actingAs($deleter)->postJson('/nest/strict-delete-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'strict_groups',
            'interaction' => 'update',
            'payload' => ['value' => ['GroupA > ItemA', 'Protected > ProtectedItem']],
        ])->assertOk();
        $this->assertDatabaseHas('nest_strict_groups', ['id' => $grpA->id]);
        $this->assertDatabaseHas('nest_strict_groups', ['id' => $grpProtected->id]);
        $this->assertDatabaseMissing('nest_strict_groups', ['id' => $grpB->id]);

        $this->actingAs($deleter)->postJson('/nest/strict-delete-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'strict_morph_groups',
            'interaction' => 'update',
            'payload' => ['value' => ['MorphA > MorphItemA']],
        ])->assertOk();
        $this->assertDatabaseHas('nest_strict_morph_groups', ['id' => $morphGrpA->id]);
        $this->assertDatabaseMissing('nest_strict_morph_groups', ['id' => $morphGrpB->id]);

        $this->actingAs($deleter)->postJson('/nest/strict-delete-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'cat_strict_items',
            'interaction' => 'update',
            'payload' => ['value' => ['StrictCat1 > CatItem1', 'StrictCat2 > CatItem3']],
        ])->assertOk();
        $this->assertDatabaseHas('nest_strict_cat_items', ['id' => $catItem1->id]);
        $this->assertDatabaseMissing('nest_strict_cat_items', ['id' => $catItem2->id]);
        $this->assertSame($prod->id, $cat2->fresh()->nest_product_id);

        // 5. Explicit authorize() overrides model delete policy (editor succeeds and deletes GroupA)
        $this->actingAs($editor)->postJson('/nest/strict-delete-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'strict_groups_explicit',
            'interaction' => 'update',
            'payload' => ['value' => []],
        ])->assertOk();
        $this->assertDatabaseMissing('nest_strict_groups', ['id' => $grpA->id]);
    }

    public function test_sync_nested_relation_caches_schema_qualified_nullable_fk_and_fails_closed_on_introspection_error(): void
    {
        Gate::policy(NestProduct::class, NestProductPolicy::class);
        Gate::policy(NestCategory::class, NestCategoryPolicy::class);
        Gate::policy(NestSubcategory::class, NestSubcategoryPolicy::class);
        Gate::policy(NestMainSchemaProduct::class, NestMainSchemaProductPolicy::class);

        // 1. Schema-qualified table ('main.nest_...') nullability detection + static caching across repeated syncs
        $mainProd = NestMainSchemaProduct::create(['sku' => 'MAIN-1', 'name' => 'Main Schema Product']);
        $mainCat1 = NestMainSchemaCategory::create(['nest_product_id' => $mainProd->id, 'name' => 'MainCat1', 'slug' => 'main-cat-1']);
        $mainSub1 = NestSubcategory::create(['name' => 'MainSub1', 'slug' => 'main-sub-1']);
        $mainCat1->subcategories()->sync([$mainSub1->id]);

        $mainCat2 = NestMainSchemaCategory::create(['nest_product_id' => null, 'name' => 'MainCat2', 'slug' => 'main-cat-2']);
        $mainSub2 = NestSubcategory::create(['name' => 'MainSub2', 'slug' => 'main-sub-2']);
        $mainCat2->subcategories()->sync([$mainSub2->id]);

        $mainCat3 = NestMainSchemaCategory::create(['nest_product_id' => null, 'name' => 'MainCat3', 'slug' => 'main-cat-3']);
        $mainSub3 = NestSubcategory::create(['name' => 'MainSub3', 'slug' => 'main-sub-3']);
        $mainCat3->subcategories()->sync([$mainSub3->id]);

        $morphGroup1 = NestMainSchemaMorphGroup::create([
            'ownerable_type' => NestMainSchemaProduct::class,
            'ownerable_id' => $mainProd->id,
            'name' => 'MainMorph1',
        ]);
        NestMorphItem::create(['nest_morph_group_id' => $morphGroup1->id, 'name' => 'MainMorphItem1']);
        $morphGroup2 = NestMainSchemaMorphGroup::create([
            'ownerable_type' => null,
            'ownerable_id' => null,
            'name' => 'MainMorph2',
        ]);
        NestMorphItem::create(['nest_morph_group_id' => $morphGroup2->id, 'name' => 'MainMorphItem2']);

        Route::table('/nest/main-schema-products', NestMainSchemaProductsTable::class)->name('nest.main_schema_products');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $this->actingAs($editor);

        $rows = $this->getJson('/nest/main-schema-products')->assertOk()->json('data');
        $row = collect($rows)->firstWhere('cells.sku', 'MAIN-1');
        $this->assertNotNull($row);

        EditableRelationSaver::clearNullableFkCache();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson('/nest/main-schema-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'main_hierarchy',
            'interaction' => 'update',
            'payload' => ['value' => ['MainCat2 > MainSub2']],
        ])->assertOk();

        $this->postJson('/nest/main-schema-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'main_hierarchy',
            'interaction' => 'update',
            'payload' => ['value' => ['MainCat3 > MainSub3']],
        ])->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $pragmaQueries = array_filter(
            $queries,
            static fn (array $q): bool => str_contains(strtolower((string) $q['query']), 'pragma_table_xinfo'),
        );
        $this->assertCount(1, $pragmaQueries);
        $this->assertNull($mainCat1->fresh()->nest_product_id);
        $this->assertNull($mainCat2->fresh()->nest_product_id);
        $this->assertSame($mainProd->id, $mainCat3->fresh()->nest_product_id);

        // MorphMany on schema-qualified table caches all columns in 1 pragma query (FK + morphType)
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson('/nest/main-schema-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'main_morph',
            'interaction' => 'update',
            'payload' => ['value' => ['MainMorph2 > MainMorphItem2']],
        ])->assertOk();

        $morphQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $morphPragma = array_filter(
            $morphQueries,
            static fn (array $q): bool => str_contains(strtolower((string) $q['query']), 'pragma_table_xinfo')
                && str_contains((string) $q['query'], 'nest_morph_groups'),
        );
        $this->assertCount(1, $morphPragma);
        $this->assertNull($morphGroup1->fresh()->ownerable_id);
        $this->assertNull($morphGroup1->fresh()->ownerable_type);
        $this->assertSame($mainProd->id, $morphGroup2->fresh()->ownerable_id);

        // Clearing static cache triggers a fresh pragma_table_xinfo lookup on next detach
        EditableRelationSaver::clearNullableFkCache();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson('/nest/main-schema-products/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'main_hierarchy',
            'interaction' => 'update',
            'payload' => ['value' => []],
        ])->assertOk();

        $afterClearQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $afterClearPragma = array_filter(
            $afterClearQueries,
            static fn (array $q): bool => str_contains(strtolower((string) $q['query']), 'pragma_table_xinfo'),
        );
        $this->assertCount(1, $afterClearPragma);
        $this->assertNull($mainCat3->fresh()->nest_product_id);

        // 2. Schema introspection failure fails closed with 403 when deleting would bypass authorization, and does NOT cache null
        EditableRelationSaver::clearNullableFkCache();

        $prod = NestProduct::create(['sku' => 'INTROSPECT-1', 'name' => 'Introspect Prod']);
        $cat = NestCategory::create(['nest_product_id' => $prod->id, 'name' => 'Hardware', 'slug' => 'hardware', 'is_active' => true]);
        NestSubcategory::create(['nest_category_id' => $cat->id, 'name' => 'Cables', 'slug' => 'cables']);

        Route::table('/nest/products-cell-introspect', NestProductsEditableTable::class)->name('nest.products_cell_introspect');
        $prodRows = $this->getJson('/nest/products-cell-introspect')->assertOk()->json('data');
        $prodRow = collect($prodRows)->firstWhere('cells.sku', 'INTROSPECT-1');
        $this->assertNotNull($prodRow);

        // 2a. Broken schema grammar (getColumns throws) -> 403, category preserved, failure NOT cached
        $conn = DB::connection();
        $conn->getSchemaBuilder();
        $originalGrammar = $conn->getSchemaGrammar();
        $conn->setSchemaGrammar(new class($conn) extends SQLiteGrammar
        {
            public function compileColumns($schema, $table): string
            {
                throw new RuntimeException('Simulated schema introspection failure');
            }
        });

        try {
            $this->postJson('/nest/products-cell-introspect/set', [
                'operation' => 'component_interaction',
                'row_key' => $prodRow['_key'],
                'column' => 'direct_hierarchy',
                'interaction' => 'update',
                'payload' => ['value' => []],
            ])->assertStatus(403);
        } finally {
            $conn->setSchemaGrammar($originalGrammar);
        }

        $this->assertDatabaseHas('nest_categories', ['id' => $cat->id, 'nest_product_id' => $prod->id]);

        // Restoring schema introspection WITHOUT clearing cache succeeds because null failures are never cached
        $this->postJson('/nest/products-cell-introspect/set', [
            'operation' => 'component_interaction',
            'row_key' => $prodRow['_key'],
            'column' => 'direct_hierarchy',
            'interaction' => 'update',
            'payload' => ['value' => []],
        ])->assertOk();
        $this->assertNull($cat->fresh()->nest_product_id);

        // 2b. getSchemaBuilder() itself throwing on connection -> 403 and preserves child row
        EditableRelationSaver::clearNullableFkCache();
        $basePdo = DB::connection()->getPdo();
        $originalDefault = DB::getDefaultConnection();

        DB::extend('broken_schema_sqlite', static fn (array $cfg, string $name): SQLiteConnection => new class($basePdo, ':memory:', '', $cfg) extends SQLiteConnection
        {
            public function getSchemaBuilder(): never
            {
                throw new RuntimeException('getSchemaBuilder unavailable');
            }
        });
        config()->set('database.connections.broken_schema_conn', [
            'driver' => 'broken_schema_sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('broken_schema_conn');

        $brokenProd = NestProduct::create(['sku' => 'BROKEN-1', 'name' => 'Broken Schema Prod']);
        $brokenCat = NestCategory::create(['nest_product_id' => $brokenProd->id, 'name' => 'Hardware', 'slug' => 'broken-cat', 'is_active' => true]);
        NestSubcategory::create(['nest_category_id' => $brokenCat->id, 'name' => 'Cables', 'slug' => 'broken-sub']);

        DB::setDefaultConnection('broken_schema_conn');

        try {
            $this->postJson('/nest/products-cell-introspect/set', [
                'operation' => 'component_interaction',
                'row_key' => collect($this->getJson('/nest/products-cell-introspect')->assertOk()->json('data'))
                    ->firstWhere('cells.sku', 'BROKEN-1')['_key'],
                'column' => 'direct_hierarchy',
                'interaction' => 'update',
                'payload' => ['value' => []],
            ])->assertStatus(403);
        } finally {
            DB::setDefaultConnection($originalDefault);
            DB::purge('broken_schema_conn');
        }

        $this->assertDatabaseHas('nest_categories', ['id' => $brokenCat->id, 'nest_product_id' => $brokenProd->id]);
    }

    public function test_sync_nested_relation_with_detach_children_false_preserves_shared_parent_children(): void
    {
        Gate::policy(NestProduct::class, NestProductPolicy::class);
        Gate::policy(NestCategory::class, NestCategoryPolicy::class);
        Gate::policy(NestSubcategory::class, NestSubcategoryPolicy::class);

        $electronics = NestCategory::create(['name' => 'Electronics', 'slug' => 'electronics', 'is_active' => true]);
        $home = NestCategory::create(['name' => 'Home', 'slug' => 'home', 'is_active' => true]);

        $phones = NestSubcategory::create(['name' => 'Phones', 'slug' => 'phones']);
        $laptops = NestSubcategory::create(['name' => 'Laptops', 'slug' => 'laptops']);
        $tablets = NestSubcategory::create(['name' => 'Tablets', 'slug' => 'tablets']);
        $kitchen = NestSubcategory::create(['name' => 'Kitchen', 'slug' => 'kitchen']);

        $electronics->subcategories()->sync([$phones->id, $laptops->id, $tablets->id]);
        $home->subcategories()->sync([$kitchen->id]);

        $product = NestProduct::create(['sku' => 'PRD-SHARED', 'name' => 'Shared Taxonomy Phone']);
        $product->categories()->sync([$electronics->id, $home->id]);

        $directProd = NestProduct::create(['sku' => 'PRD-SHARED-HM', 'name' => 'Direct Shared Prod']);
        $hardware = NestCategory::create(['nest_product_id' => $directProd->id, 'name' => 'Hardware', 'slug' => 'hardware', 'is_active' => true]);
        $software = NestCategory::create(['nest_product_id' => $directProd->id, 'name' => 'Software', 'slug' => 'software', 'is_active' => true]);
        $cables = NestSubcategory::create(['nest_category_id' => $hardware->id, 'name' => 'Cables', 'slug' => 'cables']);
        $adapters = NestSubcategory::create(['nest_category_id' => $hardware->id, 'name' => 'Adapters', 'slug' => 'adapters']);
        $licenses = NestSubcategory::create(['nest_category_id' => $software->id, 'name' => 'Licenses', 'slug' => 'licenses']);

        Route::table('/nest/products-preserve', NestProductsPreserveChildrenTable::class)->name('nest.products_preserve');

        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'editor']));

        $rows = $this->getJson('/nest/products-preserve')->assertOk()->json('data');
        $sharedRow = collect($rows)->firstWhere('cells.sku', 'PRD-SHARED');
        $directRow = collect($rows)->firstWhere('cells.sku', 'PRD-SHARED-HM');
        $this->assertNotNull($sharedRow);
        $this->assertNotNull($directRow);

        // BelongsToMany -> BelongsToMany: detaches omitted parent (Home), preserves sibling children on Electronics
        $this->postJson('/nest/products-preserve/set', [
            'operation' => 'component_interaction',
            'row_key' => $sharedRow['_key'],
            'column' => 'subcategories_preserve',
            'interaction' => 'update',
            'payload' => ['value' => ['Electronics > Phones']],
        ])->assertOk();

        $this->assertSame(['electronics'], $product->fresh()->categories()->orderBy('slug')->pluck('slug')->all());
        $this->assertSame(
            ['laptops', 'phones', 'tablets'],
            $electronics->fresh()->subcategories()->orderBy('slug')->pluck('slug')->all(),
        );
        $this->assertSame(['kitchen'], $home->fresh()->subcategories()->pluck('slug')->all());

        // HasMany -> HasMany: detaches omitted parent (Software), preserves sibling child (Adapters) on Hardware
        $this->postJson('/nest/products-preserve/set', [
            'operation' => 'component_interaction',
            'row_key' => $directRow['_key'],
            'column' => 'direct_hierarchy_preserve',
            'interaction' => 'update',
            'payload' => ['value' => ['Hardware > Cables']],
        ])->assertOk();

        $this->assertSame($directProd->id, $hardware->fresh()->nest_product_id);
        $this->assertNull($software->fresh()->nest_product_id);
        $this->assertSame($hardware->id, $cables->fresh()->nest_category_id);
        $this->assertSame($hardware->id, $adapters->fresh()->nest_category_id);
        $this->assertSame($software->id, $licenses->fresh()->nest_category_id);
    }

    private function expectInvalidArg(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    private function createNestedSchema(): void
    {
        EditableRelationSaver::clearNullableFkCache();
        Schema::dropAllTables();

        Schema::create('nest_products', static function (Blueprint $table): void {
            $table->id();
            $table->string('sku')->unique();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('nest_categories', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nest_product_id')->nullable()->constrained('nest_products')->nullOnDelete();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('nest_subcategories', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nest_category_id')->nullable()->constrained('nest_categories')->nullOnDelete();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->timestamps();
        });

        Schema::create('nest_category_product', static function (Blueprint $table): void {
            $table->foreignId('nest_product_id')->constrained('nest_products')->cascadeOnDelete();
            $table->foreignId('nest_category_id')->constrained('nest_categories')->cascadeOnDelete();
        });

        Schema::create('nest_category_subcategory', static function (Blueprint $table): void {
            $table->foreignId('nest_category_id')->constrained('nest_categories')->cascadeOnDelete();
            $table->foreignId('nest_subcategory_id')->constrained('nest_subcategories')->cascadeOnDelete();
        });

        Schema::create('nest_orders', static function (Blueprint $table): void {
            $table->id();
            $table->string('order_number')->unique();
            $table->timestamps();
        });

        Schema::create('nest_profiles', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nest_order_id')->constrained('nest_orders')->cascadeOnDelete();
            $table->string('bio')->nullable();
            $table->timestamps();
        });

        Schema::create('nest_addresses', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nest_profile_id')->nullable()->constrained('nest_profiles')->cascadeOnDelete();
            $table->string('addressable_type')->nullable();
            $table->unsignedBigInteger('addressable_id')->nullable();
            $table->string('city')->nullable();
            $table->string('country')->nullable();
            $table->timestamps();
        });

        Schema::create('nest_morph_groups', static function (Blueprint $table): void {
            $table->id();
            $table->string('ownerable_type')->nullable();
            $table->unsignedBigInteger('ownerable_id')->nullable();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('nest_morph_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nest_morph_group_id')->nullable()->constrained('nest_morph_groups')->nullOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('nest_tenants', static function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('nest_workspaces', static function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_code')->nullable();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('nest_projects', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nest_workspace_id')->nullable()->constrained('nest_workspaces')->nullOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('nest_strict_groups', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nest_product_id')->constrained('nest_products')->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('nest_strict_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nest_strict_group_id')->constrained('nest_strict_groups')->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('nest_strict_morph_groups', static function (Blueprint $table): void {
            $table->id();
            $table->string('ownerable_type');
            $table->unsignedBigInteger('ownerable_id')->nullable();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('nest_strict_morph_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nest_strict_morph_group_id')->constrained('nest_strict_morph_groups')->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('nest_strict_cat_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('nest_category_id')->constrained('nest_categories')->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });
    }
}

final class NestProduct extends Model
{
    protected $table = 'nest_products';

    protected $guarded = [];

    /**
     * @return BelongsToMany<NestCategory, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(NestCategory::class, 'nest_category_product', 'nest_product_id', 'nest_category_id');
    }

    /**
     * @return HasMany<NestCategory, $this>
     */
    public function directCategories(): HasMany
    {
        return $this->hasMany(NestCategory::class, 'nest_product_id');
    }

    /**
     * @return MorphMany<NestMorphGroup, $this>
     */
    public function morphGroups(): MorphMany
    {
        return $this->morphMany(NestMorphGroup::class, 'ownerable');
    }

    /**
     * @return HasMany<NestStrictGroup, $this>
     */
    public function strictGroups(): HasMany
    {
        return $this->hasMany(NestStrictGroup::class, 'nest_product_id');
    }

    /**
     * @return MorphMany<NestStrictMorphGroup, $this>
     */
    public function strictMorphGroups(): MorphMany
    {
        return $this->morphMany(NestStrictMorphGroup::class, 'ownerable');
    }
}

final class NestCategory extends Model
{
    protected $table = 'nest_categories';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<NestSubcategory, $this>
     */
    public function subcategories(): BelongsToMany
    {
        return $this->belongsToMany(NestSubcategory::class, 'nest_category_subcategory', 'nest_category_id', 'nest_subcategory_id');
    }

    /**
     * @return HasMany<NestSubcategory, $this>
     */
    public function directSubcategories(): HasMany
    {
        return $this->hasMany(NestSubcategory::class, 'nest_category_id');
    }

    /**
     * @return HasMany<NestStrictCatItem, $this>
     */
    public function strictItems(): HasMany
    {
        return $this->hasMany(NestStrictCatItem::class, 'nest_category_id');
    }

    /**
     * @return BelongsToMany<NestProduct, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(NestProduct::class, 'nest_category_product', 'nest_category_id', 'nest_product_id');
    }
}

final class NestSubcategory extends Model
{
    protected $table = 'nest_subcategories';

    protected $guarded = [];
}

final class NestOrder extends Model
{
    protected $table = 'nest_orders';

    protected $guarded = [];

    /**
     * @return HasOne<NestProfile, $this>
     */
    public function profile(): HasOne
    {
        return $this->hasOne(NestProfile::class, 'nest_order_id');
    }
}

final class NestProfile extends Model
{
    protected $table = 'nest_profiles';

    protected $guarded = [];

    /**
     * @return HasOne<NestAddress, $this>
     */
    public function address(): HasOne
    {
        return $this->hasOne(NestAddress::class, 'nest_profile_id');
    }

    /**
     * @return MorphOne<NestAddress, $this>
     */
    public function morphAddress(): MorphOne
    {
        return $this->morphOne(NestAddress::class, 'addressable');
    }
}

final class NestAddress extends Model
{
    protected $table = 'nest_addresses';

    protected $guarded = [];
}

final class NestProductPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return $user !== null;
    }

    public function view(?GenericUser $user, NestProduct $product): bool
    {
        return $user !== null;
    }

    public function update(GenericUser $user, NestProduct $product): bool
    {
        return $user->role === 'editor';
    }
}

final class NestCategoryPolicy
{
    public function view(GenericUser $user, NestCategory $category): bool
    {
        return $category->name !== 'SecretCat';
    }
}

final class NestSubcategoryPolicy
{
    public function view(GenericUser $user, NestSubcategory $subcategory): bool
    {
        return $subcategory->name !== 'SecretSub';
    }
}

final class NestProductsEditableTable extends AbstractTable
{
    public function query(): Builder
    {
        return NestProduct::query();
    }

    public function columns(): array
    {
        $options = [
            'Electronics > Phones' => 'Electronics > Phones',
            'Electronics > Laptops' => 'Electronics > Laptops',
            'Electronics > Tablets' => 'Electronics > Tablets',
            'Home > Kitchen' => 'Home > Kitchen',
            'Accessories > Chargers' => 'Accessories > Chargers',
        ];

        $activeScope = static fn (Builder $query) => $query->where('is_active', true);

        return [
            TextColumn::make('sku'),
            TextColumn::make('name'),
            Column::make('subcategories')
                ->component(
                    SelectCell::make()
                        ->options($options)
                        ->multiple()
                        ->syncNestedRelation('categories.subcategories', 'name', 'name', scope: $activeScope),
                ),
            Column::make('categories')
                ->component(
                    SelectCell::make()
                        ->options($options)
                        ->multiple()
                        ->syncNestedRelation('categories.subcategories', 'name', 'name', scope: $activeScope),
                ),
            Column::make('subcategories_free')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->syncNestedRelation('categories.subcategories', 'name', 'name', scope: $activeScope),
                ),
            Column::make('subcategories_append')
                ->component(
                    SelectCell::make()
                        ->options($options)
                        ->multiple()
                        ->syncNestedRelation('categories.subcategories', 'name', 'name', detach: false, scope: $activeScope),
                ),
            Column::make('direct_hierarchy')
                ->component(
                    SelectCell::make()
                        ->options([
                            'Hardware > Cables' => 'Hardware > Cables',
                            'Software > Licenses' => 'Software > Licenses',
                        ])
                        ->multiple()
                        ->syncNestedRelation('directCategories.directSubcategories', 'name', 'name'),
                ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(NestProductPolicy::class);
    }
}

final class NestOrderWithDefault extends Model
{
    protected $table = 'nest_orders';

    protected $guarded = [];

    /**
     * @return HasOne<NestProfile, $this>
     */
    public function profile(): HasOne
    {
        return $this->hasOne(NestProfile::class, 'nest_order_id')
            ->withDefault(['bio' => 'Default Bio']);
    }
}

final class NestOrderPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return $user !== null;
    }

    public function view(?GenericUser $user, Model $order): bool
    {
        return $user !== null;
    }

    public function update(GenericUser $user, Model $order): bool
    {
        return in_array($user->role, ['editor', 'no_profile_create', 'no_address_create'], true);
    }
}

final class NestProfilePolicy
{
    public function create(GenericUser $user): bool
    {
        return in_array($user->role, ['editor', 'no_address_create'], true);
    }

    public function update(GenericUser $user, NestProfile $profile): bool
    {
        return in_array($user->role, ['editor', 'no_profile_create', 'no_address_create'], true);
    }
}

final class NestAddressPolicy
{
    public function create(GenericUser $user): bool
    {
        return in_array($user->role, ['editor', 'no_profile_create'], true);
    }

    public function update(GenericUser $user, NestAddress $address): bool
    {
        return in_array($user->role, ['editor', 'no_profile_create', 'no_address_create'], true);
    }
}

final class NestOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return NestOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('shipping_city')
                ->attribute('profile.address.city')
                ->with(['profile.address'])
                ->component(EditableTextCell::make()->createIfMissing(['country' => 'JP'])),
            Column::make('shipping_country')
                ->attribute('profile.address.country')
                ->with(['profile.address'])
                ->component(EditableTextCell::make()->createIfMissing()),
            Column::make('morph_city')
                ->attribute('profile.morphAddress.city')
                ->with(['profile.morphAddress'])
                ->component(EditableTextCell::make()->createIfMissing()),
            Column::make('strict_city')
                ->attribute('profile.address.city')
                ->with(['profile.address'])
                ->component(EditableTextCell::make()->allowRelationSave()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(NestOrderPolicy::class);
    }
}

final class NestOrdersWithDefaultTable extends AbstractTable
{
    public function query(): Builder
    {
        return NestOrderWithDefault::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('shipping_city')
                ->attribute('profile.address.city')
                ->with(['profile.address'])
                ->component(EditableTextCell::make()->createIfMissing(['country' => 'JP'])),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(NestOrderPolicy::class);
    }
}

final class NestProductsExportTable extends AbstractTable
{
    public static bool $lookupExecuted = false;

    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return NestProduct::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku', 'SKU'),
            TextColumn::make('name', 'Name'),
            TextColumn::make('subcategories', 'Subcategories')
                ->exportHierarchy('categories.subcategories', 'name', 'name')
                ->exportSeparator(' | '),
            TextColumn::make('wildcard_subs', 'Wildcard')
                ->attribute('categories.*.subcategories.*.name'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->lookupSheet(static function (): XlsxLookupSheet {
                self::$lookupExecuted = true;

                return XlsxLookupSheet::fromNestedQuery(
                    columnKey: 'subcategories',
                    sheetName: 'Subcategories',
                    parentQuery: NestCategory::query()->orderBy('id'),
                    childRelation: 'subcategories',
                    parentColumn: 'name',
                    childColumn: 'name',
                );
            });
    }
}

final class NestProductsRoundTripExportTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return NestProduct::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku', 'SKU'),
            TextColumn::make('name', 'Name'),
            TextColumn::make('subcategories', 'Subcategories')
                ->exportHierarchy('categories.subcategories', 'name', 'name'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['xlsx'])
            ->mode(ExecutionMode::Sync)
            ->lookupSheet(static fn (): XlsxLookupSheet => XlsxLookupSheet::fromNestedQuery(
                columnKey: 'subcategories',
                sheetName: 'Subcategories',
                parentQuery: NestCategory::query()->orderBy('id'),
                childRelation: 'subcategories',
                parentColumn: 'name',
                childColumn: 'name',
            ));
    }
}

final class NestProductsStrictImportTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return NestProduct::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            TextColumn::make('name'),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->upsertBy(['sku'])
            ->columns([
                ImportColumn::make('sku')->required(),
                ImportColumn::make('name')->required(),
                ImportColumn::make('subcategories', 'Subcategories')
                    ->nestedRelation(
                        relationPath: 'categories.subcategories',
                        parentModelClass: NestCategory::class,
                        childModelClass: NestSubcategory::class,
                        parentLookup: 'name',
                        childLookup: 'name',
                        createIfMissing: false,
                        detach: true,
                        scope: static fn (Builder $q) => $q->where('is_active', true),
                    ),
            ]);
    }
}

final class NestProductsAppendImportTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return NestProduct::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            TextColumn::make('name'),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->upsertBy(['sku'])
            ->columns([
                ImportColumn::make('sku')->required(),
                ImportColumn::make('name')->required(),
                ImportColumn::make('subcategories', 'Subcategories')
                    ->nestedRelation(
                        relationPath: 'categories.subcategories',
                        parentModelClass: NestCategory::class,
                        childModelClass: NestSubcategory::class,
                        parentLookup: 'name',
                        childLookup: 'name',
                        createIfMissing: false,
                        detach: false,
                    ),
            ]);
    }
}

final class NestProductsQueuedCreateImportTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return NestProduct::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            TextColumn::make('name'),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Queued)
            ->chunkSize(10)
            ->upsertBy(['sku'])
            ->columns([
                ImportColumn::make('sku')->required()->example('RT-EXAMPLE'),
                ImportColumn::make('name')->required()->example('Example Product'),
                ImportColumn::make('subcategories', 'Subcategories')
                    ->example('Electronics > Phones')
                    ->nestedRelation(
                        relationPath: 'categories.subcategories',
                        parentModelClass: NestCategory::class,
                        childModelClass: NestSubcategory::class,
                        parentLookup: 'name',
                        childLookup: 'name',
                        createIfMissing: true,
                        detach: true,
                        parentDefaults: static fn (string $token): array => ['slug' => 'auto-'.$token, 'is_active' => true],
                        childDefaults: static fn (string $token): array => ['slug' => 'sub-'.$token],
                    ),
            ])
            ->lookupSheet(static fn (): XlsxLookupSheet => XlsxLookupSheet::fromNestedQuery(
                columnKey: 'subcategories',
                sheetName: 'Subcategories',
                parentQuery: NestCategory::query()->orderBy('id'),
                childRelation: 'subcategories',
                parentColumn: 'name',
                childColumn: 'name',
            ));
    }
}

final class NestProductsHasManyImportTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return NestProduct::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            TextColumn::make('name'),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->columns([
                ImportColumn::make('sku')->required(),
                ImportColumn::make('name')->required(),
                ImportColumn::make('direct_subs', 'Direct Subcategories')
                    ->nestedRelation(
                        relationPath: 'directCategories.directSubcategories',
                        parentModelClass: NestCategory::class,
                        childModelClass: NestSubcategory::class,
                        parentLookup: 'name',
                        childLookup: 'name',
                        createIfMissing: true,
                        detach: true,
                    ),
            ]);
    }
}

final class NestMorphGroup extends Model
{
    protected $table = 'nest_morph_groups';

    protected $guarded = [];

    /**
     * @return HasMany<NestMorphItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(NestMorphItem::class, 'nest_morph_group_id');
    }
}

final class NestMorphItem extends Model
{
    protected $table = 'nest_morph_items';

    protected $guarded = [];
}

final class NestTenant extends Model
{
    protected $table = 'nest_tenants';

    protected $guarded = [];

    /**
     * @return HasMany<NestWorkspace, $this>
     */
    public function workspaces(): HasMany
    {
        return $this->hasMany(NestWorkspace::class, 'tenant_code', 'code');
    }
}

final class NestWorkspace extends Model
{
    protected $table = 'nest_workspaces';

    protected $guarded = [];

    /**
     * @return HasMany<NestProject, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(NestProject::class, 'nest_workspace_id');
    }
}

final class NestProject extends Model
{
    protected $table = 'nest_projects';

    protected $guarded = [];
}

final class NestStrictGroup extends Model
{
    protected $table = 'nest_strict_groups';

    protected $guarded = [];

    /**
     * @return HasMany<NestStrictItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(NestStrictItem::class, 'nest_strict_group_id');
    }
}

final class NestStrictItem extends Model
{
    protected $table = 'nest_strict_items';

    protected $guarded = [];
}

final class NestStrictMorphGroup extends Model
{
    protected $table = 'nest_strict_morph_groups';

    protected $guarded = [];

    /**
     * @return HasMany<NestStrictMorphItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(NestStrictMorphItem::class, 'nest_strict_morph_group_id');
    }
}

final class NestStrictMorphItem extends Model
{
    protected $table = 'nest_strict_morph_items';

    protected $guarded = [];
}

final class NestMainSchemaProduct extends Model
{
    protected $table = 'main.nest_products';

    protected $guarded = [];

    /**
     * @return HasMany<NestMainSchemaCategory, $this>
     */
    public function directCategories(): HasMany
    {
        return $this->hasMany(NestMainSchemaCategory::class, 'nest_product_id');
    }

    /**
     * @return MorphMany<NestMainSchemaMorphGroup, $this>
     */
    public function morphGroups(): MorphMany
    {
        return $this->morphMany(NestMainSchemaMorphGroup::class, 'ownerable');
    }
}

final class NestMainSchemaCategory extends Model
{
    protected $table = 'main.nest_categories';

    protected $guarded = [];

    /**
     * @return BelongsToMany<NestSubcategory, $this>
     */
    public function subcategories(): BelongsToMany
    {
        return $this->belongsToMany(NestSubcategory::class, 'nest_category_subcategory', 'nest_category_id', 'nest_subcategory_id');
    }
}

final class NestMainSchemaMorphGroup extends Model
{
    protected $table = 'main.nest_morph_groups';

    protected $guarded = [];

    /**
     * @return HasMany<NestMorphItem, $this>
     */
    public function directItems(): HasMany
    {
        return $this->hasMany(NestMorphItem::class, 'nest_morph_group_id');
    }
}

final class NestMainSchemaProductPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return $user !== null;
    }

    public function view(?GenericUser $user, NestMainSchemaProduct $product): bool
    {
        return $user !== null;
    }

    public function update(GenericUser $user, NestMainSchemaProduct $product): bool
    {
        return $user->role === 'editor';
    }
}

final class NestMainSchemaProductsTable extends AbstractTable
{
    public function query(): Builder
    {
        return NestMainSchemaProduct::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            Column::make('main_hierarchy')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->syncNestedRelation('directCategories.subcategories', 'name', 'name'),
                ),
            Column::make('main_morph')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->syncNestedRelation('morphGroups.directItems', 'name', 'name'),
                ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(NestMainSchemaProductPolicy::class);
    }
}

final class NestStrictCatItem extends Model
{
    protected $table = 'nest_strict_cat_items';

    protected $guarded = [];
}

final class NestStrictProductPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return $user !== null;
    }

    public function view(?GenericUser $user, NestProduct $product): bool
    {
        return $user !== null;
    }

    public function update(GenericUser $user, NestProduct $product): bool
    {
        return in_array($user->role, ['editor', 'deleter'], true);
    }
}

final class NestStrictGroupPolicy
{
    public function view(?GenericUser $user, NestStrictGroup $group): bool
    {
        return $user !== null;
    }

    public function delete(GenericUser $user, NestStrictGroup $group): bool
    {
        return $user->role === 'deleter' && $group->name !== 'Protected';
    }
}

final class NestStrictMorphGroupPolicy
{
    public function view(?GenericUser $user, NestStrictMorphGroup $group): bool
    {
        return $user !== null;
    }

    public function delete(GenericUser $user, NestStrictMorphGroup $group): bool
    {
        return $user->role === 'deleter';
    }
}

final class NestStrictCatItemPolicy
{
    public function view(?GenericUser $user, NestStrictCatItem $item): bool
    {
        return $user !== null;
    }

    public function delete(GenericUser $user, NestStrictCatItem $item): bool
    {
        return $user->role === 'deleter';
    }
}

final class NestIdorProductsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return NestProduct::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            Column::make('direct_free')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->syncNestedRelation('directCategories.directSubcategories', 'name', 'name'),
                ),
            Column::make('morph_free')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->syncNestedRelation('morphGroups.items', 'name', 'name'),
                ),
        ];
    }
}

final class NestTenantsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return NestTenant::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('code'),
            Column::make('workspaces')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->syncNestedRelation('workspaces.projects', 'name', 'name'),
                ),
        ];
    }
}

final class NestStrictDeleteProductsTable extends AbstractTable
{
    public function query(): Builder
    {
        return NestProduct::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            Column::make('strict_groups')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->syncNestedRelation('strictGroups.items', 'name', 'name'),
                ),
            Column::make('strict_groups_explicit')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->authorize(static fn (): bool => true)
                        ->syncNestedRelation('strictGroups.items', 'name', 'name'),
                ),
            Column::make('strict_morph_groups')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->syncNestedRelation('strictMorphGroups.items', 'name', 'name'),
                ),
            Column::make('cat_strict_items')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->syncNestedRelation('directCategories.strictItems', 'name', 'name'),
                ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(NestStrictProductPolicy::class);
    }
}

final class NestProductsPreserveChildrenTable extends AbstractTable
{
    public function query(): Builder
    {
        return NestProduct::query()->with(['categories.subcategories', 'directCategories.directSubcategories']);
    }

    public function columns(): array
    {
        $activeScope = static fn (Builder $query) => $query->where('is_active', true);

        return [
            TextColumn::make('sku'),
            Column::make('subcategories_preserve')
                ->component(
                    SelectCell::make()
                        ->options([
                            'Electronics > Phones' => 'Electronics > Phones',
                            'Electronics > Laptops' => 'Electronics > Laptops',
                            'Electronics > Tablets' => 'Electronics > Tablets',
                            'Home > Kitchen' => 'Home > Kitchen',
                        ])
                        ->multiple()
                        ->syncNestedRelation('categories.subcategories', 'name', 'name', detach: true, scope: $activeScope, detachChildren: false),
                ),
            Column::make('direct_hierarchy_preserve')
                ->component(
                    SelectCell::make()
                        ->options([
                            'Hardware > Cables' => 'Hardware > Cables',
                            'Hardware > Adapters' => 'Hardware > Adapters',
                            'Software > Licenses' => 'Software > Licenses',
                        ])
                        ->multiple()
                        ->syncNestedRelation('directCategories.directSubcategories', 'name', 'name', detach: true, detachChildren: false),
                ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(NestProductPolicy::class);
    }
}
