<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\CatalogCategory;
use App\Models\CatalogLabel;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderAttachment;
use App\Models\OrderNote;
use App\Models\Product;
use App\Models\ShipmentProfile;
use App\Models\Tag;
use App\Models\Team;
use App\Models\User;
use App\Tables\Relationships\RelationshipsLabelsTable;
use App\Tables\Relationships\RelationshipsNestedProductsTable;
use App\Tables\Relationships\RelationshipsNotesTable;
use App\Tables\Relationships\RelationshipsOrdersTable;
use App\Tables\Relationships\RelationshipsXlsxModesTable;
use Database\Seeders\DemoShowcaseSeeder;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;
use ZipArchive;

class DemoRelationshipsShowcaseTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);

        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_relationships_page_and_all_four_tables_render_36_relation_columns_without_n_plus_one(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Relationships.vue'));
        $importExportShouldExist = is_file(resource_path('js/Pages/Demo/ImportExport.vue'));

        $this->get('/demo/relationships')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($shouldExist): void {
                $page->component('Demo/Relationships', shouldExist: $shouldExist)
                    ->has('demoNav', 43)
                    ->where('demoNav.18', [
                        'key' => 'relationships',
                        'group' => 'relationships-io',
                        'label' => 'Eloquent Relationships',
                        'href' => '/demo/relationships',
                        'description' => 'All 12 Eloquent relationships, nested dot-notation & labels',
                        'active' => true,
                    ])
                    ->where('demoNav.24.key', 'security')
                    ->where('demoNav.24.active', false)
                    ->where('demoNav.20.key', 'theming')
                    ->where('demoNav.20.active', false)
                    ->where('demoNav.39.key', 'stress-test')
                    ->where('demoNav.39.active', false)
                    ->where('demoNav.1.key', 'infinite-scroll')
                    ->where('demoNav.1.active', false)
                    ->where('demoNav.3.key', 'unpaginated')
                    ->where('demoNav.3.active', false)
                    ->where('demoNav.37.key', 'ai-assistant')
                    ->where('demoNav.37.active', false)
                    ->where('relationshipsOrdersTable.schema.inertia_prop', 'relationshipsOrdersTable')
                    ->where('relationshipsOrdersTable.schema.url_param_prefix', 'rel_orders')
                    ->has('relationshipsOrdersTable.schema.columns', 28)
                    ->where('notesTable.schema.inertia_prop', 'relationshipsNotesTable')
                    ->where('notesTable.schema.url_param_prefix', 'rel_notes')
                    ->has('notesTable.schema.columns', 5)
                    ->where('labelsTable.schema.inertia_prop', 'relationshipsLabelsTable')
                    ->where('labelsTable.schema.url_param_prefix', 'rel_labels')
                    ->has('labelsTable.schema.columns', 6)
                    ->where('nestedProductsTable.schema.inertia_prop', 'relationshipsNestedProductsTable')
                    ->where('nestedProductsTable.schema.url_param_prefix', 'rel_products')
                    ->has('nestedProductsTable.schema.columns', 5);
            });

        $this->get('/demo/import-export')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($importExportShouldExist): void {
                $page->component('Demo/ImportExport', shouldExist: $importExportShouldExist)
                    ->where('demoNav.19.key', 'import-export')
                    ->where('demoNav.19.active', true)
                    ->where('importExportTable.schema.name', 'import_export_orders')
                    ->where('importExportTable.schema.inertia_prop', 'importExportTable')
                    ->where('importExportTable.schema.url_param_prefix', 'import_export')
                    ->where('relationshipsXlsxModesTable.schema.name', 'relationships_xlsx_modes')
                    ->where('relationshipsXlsxModesTable.schema.inertia_prop', 'relationshipsXlsxModesTable')
                    ->where('relationshipsXlsxModesTable.schema.url_param_prefix', 'rel_xlsx')
                    ->where('relationshipsXlsxModesTable.endpoints.get', '/demo/relationships/xlsx-modes');
            });

        // Cross-table query param isolation on /demo/relationships
        $this->get('/demo/relationships?rel_orders[page]=2&rel_orders[search]=ORD-2026')
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $page->where('relationshipsOrdersTable.state.page', 2)
                    ->where('relationshipsOrdersTable.state.search', 'ORD-2026')
                    ->where('notesTable.state.page', 1)
                    ->where('notesTable.state.search', '')
                    ->where('labelsTable.state.page', 1)
                    ->where('labelsTable.state.search', '')
                    ->where('nestedProductsTable.state.page', 1)
                    ->where('nestedProductsTable.state.search', '');
            });

        $ordersData = $this->getJson('/demo/relationships/data')->assertOk();
        $orderColumnKeys = array_column($ordersData->json('schema.columns'), 'key');
        $this->assertSame([
            'order_number',
            'shipment_tracking',
            'shipment_eta',
            'shipment_signature',
            'customer_company',
            'team_name',
            'customer_email_rel',
            'primary_item_qty',
            'quick_add_item_sku',
            'item_skus',
            'tags',
            'primary_tag_role',
            'tag_pivot_roles',
            'manager_name',
            'manager_region',
            'manager_vip',
            'primary_product_name',
            'primary_product_price',
            'product_skus',
            'attachment_label',
            'attachment_url',
            'attachment_public',
            'latest_comment',
            'quick_add_comment',
            'all_comments',
            'morph_labels',
            'primary_label_priority',
            'morph_label_priorities',
        ], $orderColumnKeys);

        $notesData = $this->getJson('/demo/relationships/notes')->assertOk();
        $this->assertSame(60, $notesData->json('meta.total'));

        $labelsData = $this->getJson('/demo/relationships/labels')->assertOk();
        $this->assertSame(6, $labelsData->json('meta.total'));

        $nestedData = $this->getJson('/demo/relationships/nested-products')->assertOk();
        $this->assertSame(40, $nestedData->json('meta.total'));

        // ExpandableRow sub-table (OrderLineItemsTable) on RelationshipsOrdersTable
        $orderWithItems = Order::query()->whereHas('items')->firstOrFail();
        $details = $this->table(RelationshipsOrdersTable::class)
            ->rowDetails($orderWithItems)
            ->assertOk();

        $scopedEndpoint = (string) $details->json('sub_tables.items.endpoints.get');
        $this->assertStringContainsString('/demo/relationships/scoped/tb_sc_', $scopedEndpoint);
        $this->assertSame(
            $orderWithItems->items()->count(),
            $details->json('sub_tables.items.meta.total'),
        );
    }

    public function test_persona_permissions_block_guest_and_viewer_mutations_while_allowing_manager_and_admin(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $order = Order::query()->whereHas('customer')->firstOrFail();
        $note = OrderNote::query()->firstOrFail();
        $label = CatalogLabel::query()->firstOrFail();
        $product = Product::query()->firstOrFail();

        // Guest: blocked on cell edits & imports across all 4 tables, allowed read + template? No, import template forbidden.
        $this->table(RelationshipsOrdersTable::class)->interact($order, 'customer_company', 'update', ['value' => 'Blocked Co'])->assertForbidden();
        $this->table(RelationshipsNotesTable::class)->interact($note, 'notable_summary', 'update', ['value' => 'Blocked'])->assertForbidden();
        $this->table(RelationshipsLabelsTable::class)->interact($label, 'first_labeled_priority', 'update', ['value' => 3])->assertForbidden();
        $this->table(RelationshipsNestedProductsTable::class)->interact($product, 'categories', 'update', ['value' => ['Electronics']])->assertForbidden();
        $this->getJson('/demo/relationships/import/template')->assertForbidden();
        $this->getJson('/demo/relationships/notes/import/template')->assertForbidden();
        $this->getJson('/demo/relationships/labels/import/template')->assertForbidden();
        $this->getJson('/demo/relationships/nested-products/import/template')->assertForbidden();

        // Viewer: same read-only restrictions
        $viewer = User::query()->where('role', UserRole::Viewer)->firstOrFail();
        $this->actingAs($viewer);

        $this->table(RelationshipsOrdersTable::class)->interact($order, 'customer_company', 'update', ['value' => 'Viewer Blocked'])->assertForbidden();
        $this->table(RelationshipsNotesTable::class)->interact($note, 'notable', 'update', ['value' => null])->assertForbidden();
        $this->getJson('/demo/relationships/import/template')->assertForbidden();

        // Admin & Manager: allowed
        foreach ([UserRole::Manager, UserRole::Admin] as $idx => $role) {
            $actor = User::query()->where('role', $role)->firstOrFail();
            $this->actingAs($actor);

            $this->get('/demo/relationships/import/template')->assertOk();
            $this->table(RelationshipsOrdersTable::class)
                ->interact($order, 'customer_company', 'update', ['value' => "Updated By Role {$idx}"])
                ->assertOk();
        }
    }

    public function test_live_inline_edits_on_relationships_orders_table_cover_all_27_relation_cells(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        $manager = User::query()->where('role', UserRole::Manager)->firstOrFail();
        $this->actingAs($manager);

        $missingShipmentOrders = Order::query()
            ->whereDoesntHave('shipmentProfile')
            ->orderBy('id')
            ->limit(3)
            ->get();
        $this->assertCount(3, $missingShipmentOrders);

        // 1-3. HasOne (shipmentProfile): createIfMissing(['carrier' => 'UPS']) across tracking, eta, signature
        $this->table(RelationshipsOrdersTable::class)
            ->interact($missingShipmentOrders[0], 'shipment_tracking', 'update', ['value' => 'TRK-UPS-NEW999'])
            ->assertOk();
        $createdTracking = ShipmentProfile::query()->where('order_id', $missingShipmentOrders[0]->id)->firstOrFail();
        $this->assertSame('UPS', $createdTracking->carrier);
        $this->assertSame('TRK-UPS-NEW999', $createdTracking->tracking_code);

        $this->table(RelationshipsOrdersTable::class)
            ->interact($missingShipmentOrders[1], 'shipment_eta', 'update', ['value' => '2026-12-22'])
            ->assertOk();
        $createdEta = ShipmentProfile::query()->where('order_id', $missingShipmentOrders[1]->id)->firstOrFail();
        $this->assertSame('UPS', $createdEta->carrier);
        $this->assertSame('2026-12-22', $createdEta->estimated_delivery_at?->toDateString());

        $this->table(RelationshipsOrdersTable::class)
            ->interact($missingShipmentOrders[2], 'shipment_signature', 'toggle', ['value' => true])
            ->assertOk();
        $createdSig = ShipmentProfile::query()->where('order_id', $missingShipmentOrders[2]->id)->firstOrFail();
        $this->assertSame('UPS', $createdSig->carrier);
        $this->assertTrue($createdSig->signature_required);

        // Pick a rich active order that has items, tags, morphLabels, comments, accountManager
        $order = Order::query()
            ->with(['customer.accountManager', 'team', 'items', 'tags', 'products', 'comments', 'morphLabels'])
            ->whereHas('items')
            ->whereHas('tags')
            ->whereHas('comments')
            ->whereHas('morphLabels')
            ->whereHas('accountManager')
            ->firstOrFail();

        // 4-6. BelongsTo (customer, team): custom validation messages + inline save
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'customer_company', 'update', ['value' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value'])
            ->baseResponse()
            ->assertJsonFragment(['Please enter a company name.']);

        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'customer_company', 'update', ['value' => 'Acme Logistics Corp'])
            ->assertOk();
        $this->assertSame('Acme Logistics Corp', $order->customer->fresh()?->company);

        $otherTeam = Team::query()->whereKeyNot($order->team_id)->orderBy('id')->firstOrFail();
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'team_name', 'update', ['value' => $otherTeam->slug])
            ->assertOk();
        $this->assertSame($otherTeam->id, $order->fresh()?->team_id);

        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'customer_email_rel', 'update', ['value' => 'not-an-email'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value'])
            ->baseResponse()
            ->assertJsonFragment(['Please enter a valid customer email address.']);

        $otherCustomer = Customer::query()->whereKeyNot($order->customer_id)->orderBy('id')->firstOrFail();
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'customer_email_rel', 'update', ['value' => $otherCustomer->email])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value'])
            ->baseResponse()
            ->assertJsonFragment(['That email address is already used by another customer.']);

        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'customer_email_rel', 'update', ['value' => $order->customer->email])
            ->assertOk();

        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'customer_email_rel', 'update', ['value' => 'updated-contact@tabula.test'])
            ->assertOk();
        $this->assertSame('updated-contact@tabula.test', $order->customer->fresh()?->email);

        // 7-9. HasMany (items): edit quantity + quick add SKU + wildcard item_skus
        $firstItem = $order->items()->orderBy('id')->firstOrFail();
        $targetQty = $firstItem->quantity === 5 ? 6 : 5;
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'primary_item_qty', 'update', ['value' => $targetQty])
            ->assertOk();
        $this->assertSame($targetQty, $firstItem->fresh()?->quantity);

        $itemCountBefore = $order->items()->count();
        $extraProduct = Product::query()->whereNotIn('sku', $order->items->pluck('sku'))->firstOrFail();
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'quick_add_item_sku', 'update', ['value' => 'SKU-NO-SUCH-PRODUCT'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value']);

        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'quick_add_item_sku', 'update', ['value' => strtolower($extraProduct->sku)])
            ->assertOk();
        $this->assertSame($itemCountBefore + 1, $order->items()->count());
        $this->assertTrue($order->items()->where('sku', $extraProduct->sku)->exists());

        $rowAfterItems = $this->table(RelationshipsOrdersTable::class)
            ->search($order->order_number)
            ->get()
            ->assertOk()
            ->rows()[0];
        $this->assertContains($extraProduct->sku, array_column($rowAfterItems['cells']['item_skus'], 'value'));

        // 10-12. BelongsToMany (tags): multi-select sync + pivot role edit + wildcard tag_pivot_roles
        $twoTags = Tag::query()->orderBy('id')->limit(2)->get();
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'tags', 'update', ['value' => $twoTags->pluck('slug')->all()])
            ->assertOk();
        $this->assertSame(
            $twoTags->pluck('slug')->sort()->values()->all(),
            $order->tags()->orderBy('slug')->pluck('slug')->all(),
        );

        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'primary_tag_role', 'update', ['value' => 'escalated'])
            ->assertOk();
        $firstAttachedTag = $order->tags()->orderBy('tags.id')->firstOrFail();
        $this->assertSame('escalated', $firstAttachedTag->pivot?->role);

        $rowAfterTags = $this->table(RelationshipsOrdersTable::class)
            ->search($order->order_number)
            ->get()
            ->assertOk()
            ->rows()[0];
        $this->assertContains('escalated', array_column($rowAfterTags['cells']['tag_pivot_roles'], 'value'));

        // 13-15. HasOneThrough (accountManager): name, region select, vip toggle
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'manager_name', 'update', ['value' => 'Morgan Ellis'])
            ->assertOk();
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'manager_region', 'update', ['value' => 'APAC'])
            ->assertOk();
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'manager_vip', 'toggle', ['value' => true])
            ->assertOk();

        $freshManager = $order->fresh(['accountManager'])->accountManager;
        $this->assertNotNull($freshManager);
        $this->assertSame('Morgan Ellis', $freshManager->name);
        $this->assertSame('APAC', $freshManager->region);
        $this->assertTrue($freshManager->is_vip_handler);

        // 16-18. HasManyThrough (products): name, unit_price_cents, product_skus wildcard
        $firstThroughProduct = $order->products()->orderBy('products.id')->firstOrFail();
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'primary_product_name', 'update', ['value' => 'Enterprise Gateway Router'])
            ->assertOk();
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'primary_product_price', 'update', ['value' => 24999])
            ->assertOk();

        $this->assertSame('Enterprise Gateway Router', $firstThroughProduct->fresh()?->name);
        $this->assertSame(24999, $firstThroughProduct->fresh()?->unit_price_cents);
        $this->assertContains($firstThroughProduct->sku, array_column($rowAfterTags['cells']['product_skus'], 'value'));

        // 19-21. MorphOne (primaryAttachment): createIfMissing() across label, url, is_public
        $missingAttachments = Order::query()
            ->whereDoesntHave('primaryAttachment')
            ->orderBy('id')
            ->limit(3)
            ->get();
        $this->assertCount(3, $missingAttachments);

        $this->table(RelationshipsOrdersTable::class)
            ->interact($missingAttachments[0], 'attachment_label', 'update', ['value' => 'Signed Manifest'])
            ->assertOk();
        $att0 = OrderAttachment::query()->where('attachable_id', $missingAttachments[0]->id)->firstOrFail();
        $this->assertSame('Signed Manifest', $att0->label);
        $this->assertSame('https://example.test/doc', $att0->url);

        $this->table(RelationshipsOrdersTable::class)
            ->interact($missingAttachments[1], 'attachment_url', 'update', ['value' => 'https://cdn.tabula.test/customs.pdf'])
            ->assertOk();
        $att1 = OrderAttachment::query()->where('attachable_id', $missingAttachments[1]->id)->firstOrFail();
        $this->assertSame('Packing Slip', $att1->label);
        $this->assertSame('https://cdn.tabula.test/customs.pdf', $att1->url);

        $this->table(RelationshipsOrdersTable::class)
            ->interact($missingAttachments[2], 'attachment_public', 'toggle', ['value' => true])
            ->assertOk();
        $att2 = OrderAttachment::query()->where('attachable_id', $missingAttachments[2]->id)->firstOrFail();
        $this->assertSame('Packing Slip', $att2->label);
        $this->assertSame('https://example.test/doc', $att2->url);
        $this->assertTrue($att2->is_public);

        // 22-24. MorphMany (comments): edit latest + quick add + wildcard
        $commentCountBefore = $order->comments()->count();
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'latest_comment', 'update', ['value' => 'Updated manifest note'])
            ->assertOk();
        $latestComment = $order->comments()->orderByDesc('id')->firstOrFail();
        $this->assertSame('Updated manifest note', $latestComment->body);

        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'quick_add_comment', 'update', ['value' => 'Second verification added'])
            ->assertOk();
        $this->assertSame($commentCountBefore + 1, $order->comments()->count());

        $rowAfterComments = $this->table(RelationshipsOrdersTable::class)
            ->search($order->order_number)
            ->get()
            ->assertOk()
            ->rows()[0];
        $commentValues = array_column($rowAfterComments['cells']['all_comments'], 'value');
        $this->assertContains('Updated manifest note', $commentValues);
        $this->assertContains('Second verification added', $commentValues);

        // 25-27. MorphToMany (morphLabels): sync + pivot priority + wildcard morph_label_priorities
        $twoLabels = CatalogLabel::query()->orderBy('id')->limit(2)->get();
        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'morph_labels', 'update', ['value' => $twoLabels->pluck('slug')->all()])
            ->assertOk();
        $this->assertSame(
            $twoLabels->pluck('slug')->sort()->values()->all(),
            $order->morphLabels()->orderBy('slug')->pluck('slug')->all(),
        );

        $this->table(RelationshipsOrdersTable::class)
            ->interact($order, 'primary_label_priority', 'update', ['value' => 9])
            ->assertOk();
        $firstMorphLabel = $order->morphLabels()->orderBy('catalog_labels.id')->firstOrFail();
        $this->assertSame(9, (int) $firstMorphLabel->pivot?->priority);

        $rowAfterMorph = $this->table(RelationshipsOrdersTable::class)
            ->search($order->order_number)
            ->get()
            ->assertOk()
            ->rows()[0];
        $this->assertContains('9', array_map('strval', array_column($rowAfterMorph['cells']['morph_label_priorities'], 'value')));
    }

    public function test_live_inline_edits_on_notes_labels_and_nested_products_tables(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        $manager = User::query()->where('role', UserRole::Manager)->firstOrFail();
        $this->actingAs($manager);

        // 10. MorphTo (RelationshipsNotesTable)
        $order = Order::query()->with('customer')->whereHas('customer')->firstOrFail();
        $customer = Customer::query()->orderByDesc('id')->firstOrFail();
        $note = OrderNote::query()->where('notable_type', Customer::class)->firstOrFail();

        // Switch Customer -> Order
        $this->table(RelationshipsNotesTable::class)
            ->interact($note, 'notable', 'update', ['value' => "order:{$order->id}"])
            ->assertOk();
        $note->refresh();
        $this->assertSame(Order::class, $note->notable_type);
        $this->assertSame($order->id, $note->notable_id);

        // Nested withMorph() + allowRelationSave() updates order->customer->company
        $this->table(RelationshipsNotesTable::class)
            ->interact($note, 'notable_customer_company', 'update', ['value' => 'MorphTarget Holdings'])
            ->assertOk();
        $this->assertSame('MorphTarget Holdings', $order->customer->fresh()?->company);

        // Notable summary updates Order::notes on Order target
        $this->table(RelationshipsNotesTable::class)
            ->interact($note, 'notable_summary', 'update', ['value' => 'Updated order notable summary'])
            ->assertOk();
        $this->assertSame('Updated order notable summary', $order->fresh()?->notes);

        // Null dissociation works cleanly
        $this->table(RelationshipsNotesTable::class)
            ->interact($note, 'notable', 'update', ['value' => null])
            ->assertOk();
        $note->refresh();
        $this->assertNull($note->notable_type);
        $this->assertNull($note->notable_id);

        // Switch -> Customer
        $this->table(RelationshipsNotesTable::class)
            ->interact($note, 'notable', 'update', ['value' => "customer:{$customer->id}"])
            ->assertOk();
        $note->refresh();
        $this->assertSame(Customer::class, $note->notable_type);
        $this->assertSame($customer->id, $note->notable_id);

        // Notable summary updates Customer::company on Customer target
        $this->table(RelationshipsNotesTable::class)
            ->interact($note, 'notable_summary', 'update', ['value' => 'Customer Summary Corp'])
            ->assertOk();
        $this->assertSame('Customer Summary Corp', $customer->fresh()?->company);

        // Targeting notable.customer.company on a Customer note fails validation cleanly without 500
        $this->table(RelationshipsNotesTable::class)
            ->interact($note, 'notable_customer_company', 'update', ['value' => 'Should Reject'])
            ->assertUnprocessable();

        // 11. MorphedByMany (RelationshipsLabelsTable)
        $label = CatalogLabel::query()->firstOrFail();
        $targetOrders = Order::query()->orderBy('order_number')->limit(2)->get();

        $this->table(RelationshipsLabelsTable::class)
            ->interact($label, 'labeled_orders', 'update', ['value' => $targetOrders->pluck('order_number')->all()])
            ->assertOk();
        $this->assertSame(
            $targetOrders->pluck('order_number')->all(),
            $label->labeledOrders()->orderBy('order_number')->pluck('order_number')->all(),
        );

        $this->table(RelationshipsLabelsTable::class)
            ->interact($label, 'first_labeled_priority', 'update', ['value' => 8])
            ->assertOk();
        $firstInverseOrder = $label->labeledOrders()->orderBy('orders.id')->firstOrFail();
        $this->assertSame(8, (int) $firstInverseOrder->pivot?->priority);

        $labelRow = $this->table(RelationshipsLabelsTable::class)
            ->search($label->slug)
            ->get()
            ->assertOk()
            ->rows()[0];
        $this->assertSame(2, $labelRow['cells']['labeled_orders_count']);
        $this->assertSame(
            $targetOrders->pluck('order_number')->sort()->values()->all(),
            collect(array_column($labelRow['cells']['order_numbers'], 'value'))->sort()->values()->all(),
        );

        // 12. Nested categories -> per-product category-scoped subcategories (RelationshipsNestedProductsTable)
        $products = Product::query()->orderBy('sku')->limit(2)->get();
        $product = $products[0];
        $siblingProduct = $products[1];

        $this->table(RelationshipsNestedProductsTable::class)
            ->interact($product, 'categories', 'update', ['value' => ['Electronics']])
            ->assertOk();
        $this->assertSame(
            ['Electronics'],
            $product->categories()->orderBy('name')->pluck('name')->all(),
        );

        // Product 1 with Electronics only receives Electronics subcategories in row._component_props and rejects Home > Lighting with 422
        $productRowBefore = $this->table(RelationshipsNestedProductsTable::class)
            ->search($product->sku)
            ->get()
            ->assertOk()
            ->rows()[0];
        $this->assertSame([
            ['value' => 'Electronics > Audio', 'label' => 'Electronics > Audio'],
            ['value' => 'Electronics > Laptops', 'label' => 'Electronics > Laptops'],
            ['value' => 'Electronics > Phones', 'label' => 'Electronics > Phones'],
        ], $productRowBefore['_component_props']['category_subcategories']['options'] ?? null);

        $this->table(RelationshipsNestedProductsTable::class)
            ->interact($product, 'category_subcategories', 'update', ['value' => ['Home > Lighting']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value.0']);

        // Ensure sibling product has Electronics > Phones attached so we prove unsetting on Product 1 never touches sibling or CatalogCategory
        $this->table(RelationshipsNestedProductsTable::class)
            ->interact($siblingProduct, 'categories', 'update', ['value' => ['Electronics']])
            ->assertOk();
        $this->table(RelationshipsNestedProductsTable::class)
            ->interact($siblingProduct, 'category_subcategories', 'update', ['value' => ['Electronics > Phones']])
            ->assertOk();

        // Set 2 subcategories on Product 1, then unset Phones -> Phones removed from Product 1 only
        $this->table(RelationshipsNestedProductsTable::class)
            ->interact($product, 'category_subcategories', 'update', ['value' => ['Electronics > Phones', 'Electronics > Laptops']])
            ->assertOk();
        $this->assertSame(
            ['Laptops', 'Phones'],
            $product->subcategories()->orderBy('name')->pluck('name')->all(),
        );

        $this->table(RelationshipsNestedProductsTable::class)
            ->interact($product, 'category_subcategories', 'update', ['value' => ['Electronics > Laptops']])
            ->assertOk();
        $this->assertSame(
            ['Laptops'],
            $product->subcategories()->orderBy('name')->pluck('name')->all(),
        );
        $this->assertSame(
            ['Phones'],
            $siblingProduct->subcategories()->orderBy('name')->pluck('name')->all(),
        );

        $electronicsCategory = CatalogCategory::query()->where('name', 'Electronics')->firstOrFail();
        $this->assertSame(
            ['Audio', 'Laptops', 'Phones'],
            $electronicsCategory->subcategories()->orderBy('name')->pluck('name')->all(),
        );

        // Clearing all subcategories ([]) on Product 1 persists cleanly
        $this->table(RelationshipsNestedProductsTable::class)
            ->interact($product, 'category_subcategories', 'update', ['value' => []])
            ->assertOk()
            ->baseResponse()
            ->assertJsonPath('row.cells.category_subcategories', [])
            ->assertJsonPath('row.cells.hierarchy_path', []);
        $this->assertSame([], $product->subcategories()->pluck('name')->all());

        // Assign two categories + subcategories from both, then remove Home -> orphaned Home > Lighting auto-detached
        $this->table(RelationshipsNestedProductsTable::class)
            ->interact($product, 'categories', 'update', ['value' => ['Electronics', 'Home']])
            ->assertOk();
        $this->table(RelationshipsNestedProductsTable::class)
            ->interact($product, 'category_subcategories', 'update', ['value' => ['Electronics > Phones', 'Home > Lighting']])
            ->assertOk();
        $this->assertSame(
            ['Lighting', 'Phones'],
            $product->subcategories()->orderBy('name')->pluck('name')->all(),
        );

        $this->table(RelationshipsNestedProductsTable::class)
            ->interact($product, 'categories', 'update', ['value' => ['Electronics']])
            ->assertOk();
        $this->assertSame(
            ['Phones'],
            $product->subcategories()->orderBy('name')->pluck('name')->all(),
        );

        $productRow = $this->table(RelationshipsNestedProductsTable::class)
            ->search($product->sku)
            ->get()
            ->assertOk()
            ->rows()[0];
        $this->assertSame(['Electronics > Phones'], $productRow['cells']['category_subcategories']);
        $hierarchyValues = array_column($productRow['cells']['hierarchy_path'], 'value');
        $this->assertSame(['Electronics > Phones'], $hierarchyValues);

        // Overflow truncation schema props across /demo/relationships tables
        $ordersSchemaCols = collect($this->getJson('/demo/relationships/data')->assertOk()->json('schema.columns'))->keyBy('key');
        $this->assertSame(2, $ordersSchemaCols['tags']['component']['props']['max_visible_tags']);
        $this->assertSame(2, $ordersSchemaCols['morph_labels']['component']['props']['max_visible_tags']);

        $labelsSchemaCols = collect($this->getJson('/demo/relationships/labels')->assertOk()->json('schema.columns'))->keyBy('key');
        $this->assertSame(2, $labelsSchemaCols['labeled_orders']['component']['props']['max_visible_tags']);

        $nestedSchemaCols = collect($this->getJson('/demo/relationships/nested-products')->assertOk()->json('schema.columns'))->keyBy('key');
        $this->assertSame(2, $nestedSchemaCols['categories']['component']['props']['max_visible_tags']);
        $this->assertSame('Assigned Categories', $nestedSchemaCols['categories']['component']['props']['modal_title']);
        $this->assertSame(2, $nestedSchemaCols['category_subcategories']['component']['props']['max_visible_tags']);
        $this->assertSame('Assigned Subcategories', $nestedSchemaCols['category_subcategories']['component']['props']['modal_title']);
    }

    public function test_csv_and_multi_sheet_xlsx_exports_with_lookups_and_data_validations_across_all_four_tables(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $cases = [
            [
                'endpoint' => '/demo/relationships/export',
                'sheets' => ['Relationships Orders', 'Ref_Teams', 'Ref_Customers', 'Ref_Tags', 'Ref_ManagerRegion', 'Ref_Labels'],
                'formulas' => ["'Ref_Teams'!\$A\$2:", "'Ref_Customers'!\$A\$2:", "'Ref_Tags'!\$A\$2:", "'Ref_Labels'!\$A\$2:", "'Ref_ManagerRegion'!\$A\$2:"],
                'csvContains' => ['TRK-', 'north-america', ' | '],
            ],
            [
                'endpoint' => '/demo/relationships/notes/export',
                'sheets' => ['Relationships Notes', 'Ref_Notable'],
                'formulas' => ["'Ref_Notable'!\$A\$2:"],
                'csvContains' => ['Note-001', 'order:', 'customer:'],
            ],
            [
                'endpoint' => '/demo/relationships/labels/export',
                'sheets' => ['Relationships Labels', 'Ref_Orders'],
                'formulas' => ["'Ref_Orders'!\$A\$2:"],
                'csvContains' => ['express-sla', 'ORD-2026-'],
            ],
            [
                'endpoint' => '/demo/relationships/nested-products/export',
                'sheets' => ['Relationships Nested Products', 'Ref_Categories', 'Ref_Subcategories'],
                'formulas' => ["'Ref_Categories'!\$A\$2:", "'Ref_Subcategories'!\$A\$2:"],
                'csvContains' => ['SKU-0001', ' > '],
            ],
        ];

        foreach ($cases as $case) {
            // CSV verification
            $csvRes = $this->post($case['endpoint'], [
                'format' => 'csv',
                'scope' => 'filtered',
            ])->assertOk();

            $csv = $csvRes->streamedContent();
            $this->assertStringNotContainsString('[{"', $csv);
            $this->assertStringNotContainsString('"pivot":', $csv);
            foreach ($case['csvContains'] as $needle) {
                $this->assertStringContainsString($needle, $csv);
            }

            // XLSX verification (sheets + Ref_* + OOXML <dataValidations>)
            $xlsxRes = $this->post($case['endpoint'], [
                'format' => 'xlsx',
                'scope' => 'filtered',
            ])->assertOk();

            $this->assertSame(
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                $xlsxRes->headers->get('Content-Type'),
            );

            $xlsxData = $this->inspectXlsx($xlsxRes->streamedContent());
            $this->assertSame($case['sheets'], $xlsxData['sheets']);

            $validations = $this->extractDataValidationFormulas($xlsxData['sheet1_xml']);
            $this->assertCount(count($case['formulas']), $validations);

            foreach ($case['formulas'] as $expectedPrefix) {
                $matched = array_filter(
                    $validations,
                    static fn (string $formula): bool => str_starts_with($formula, $expectedPrefix),
                );
                $this->assertNotEmpty($matched, "Expected dataValidation formula starting with {$expectedPrefix} in {$case['endpoint']}");
            }
        }
    }

    public function test_csv_and_xlsx_round_trip_imports_for_all_four_tables(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Storage::fake('local');

        $manager = User::query()->where('role', UserRole::Manager)->firstOrFail();
        $this->actingAs($manager);

        // 1. All 4 ?format=xlsx import templates generate Ref_* sheets, OOXML dropdowns, and preview ONLY Sheet 1 cleanly
        $templates = [
            [
                'base' => '/demo/relationships',
                'sheets' => ['Relationships Orders', 'Ref_Teams', 'Ref_Customers', 'Ref_Tags', 'Ref_Labels'],
            ],
            [
                'base' => '/demo/relationships/notes',
                'sheets' => ['Relationships Notes', 'Ref_Notable'],
            ],
            [
                'base' => '/demo/relationships/labels',
                'sheets' => ['Relationships Labels', 'Ref_Orders'],
            ],
            [
                'base' => '/demo/relationships/nested-products',
                'sheets' => ['Relationships Nested Products', 'Ref_Categories', 'Ref_Subcategories'],
            ],
        ];

        $initialOrderCount = Order::withTrashed()->count();
        $initialNoteCount = OrderNote::query()->count();
        $initialLabelCount = CatalogLabel::query()->count();
        $initialProductCount = Product::query()->count();

        foreach ($templates as $tpl) {
            $tplRes = $this->get($tpl['base'].'/import/template?format=xlsx')->assertOk();
            $inspected = $this->inspectXlsx($tplRes->streamedContent());
            $this->assertSame($tpl['sheets'], $inspected['sheets']);
            $this->assertNotEmpty($this->extractDataValidationFormulas($inspected['sheet1_xml']));

            $upload = $this->makeXlsxUploadedFileFromBinary('template.xlsx', $tplRes->streamedContent());
            $this->postJson($tpl['base'].'/import/preview', ['file' => $upload])
                ->assertOk()
                ->assertJsonPath('total_rows', 1)
                ->assertJsonPath('valid_rows', 1)
                ->assertJsonPath('invalid_rows', 0);
        }

        // Assert dry-run previews made zero writes
        $this->assertSame($initialOrderCount, Order::withTrashed()->count());
        $this->assertSame($initialNoteCount, OrderNote::query()->count());
        $this->assertSame($initialLabelCount, CatalogLabel::query()->count());
        $this->assertSame($initialProductCount, Product::query()->count());

        // 2. Orders multi-sheet XLSX & CSV round-trip import across belongsTo, hasOne, morphOne, belongsToMany, morphToMany, hasMany, morphMany
        $europe = Team::query()->where('slug', 'europe')->firstOrFail();
        $customer = Customer::query()->orderBy('id')->firstOrFail();
        $existingOrder = Order::query()->where('order_number', 'ORD-2026-0001')->firstOrFail();

        $ordersXlsx = $this->buildMultiSheetXlsx([
            'Orders' => [
                ['order_number', 'team_name', 'customer_email_rel', 'shipment_tracking', 'attachment_label', 'tags', 'morph_labels', 'item_skus', 'all_comments'],
                ['ORD-REL-IMP-901', $europe->slug, $customer->email, 'TRK-IMP-778899', 'Customs Bond', 'vip, urgent', 'express-sla, audit-check', 'SKU-0001 | SKU-0002', 'Packaged for air freight · QC passed'],
                [$existingOrder->order_number, $europe->slug, $customer->email, 'TRK-UPD-0001', 'Updated Slip', 'vip', 'partner-sync', 'SKU-0003', 'Updated via XLSX round-trip'],
            ],
            'Ref_Teams' => [
                ['Value', 'Label'],
                [$europe->slug, $europe->name],
            ],
        ]);

        $ordersPreview = $this->postJson('/demo/relationships/import/preview', [
            'file' => $ordersXlsx,
        ])->assertOk();
        $ordersPreview->assertJsonPath('total_rows', 2)->assertJsonPath('valid_rows', 2)->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/import', [
            'import_token' => (string) $ordersPreview->json('import_token'),
            'mapping' => (array) $ordersPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1)->assertJsonPath('updated', 1);

        $createdOrder = Order::query()
            ->with(['team', 'customer', 'shipmentProfile', 'primaryAttachment', 'tags', 'morphLabels', 'items', 'comments'])
            ->where('order_number', 'ORD-REL-IMP-901')
            ->firstOrFail();
        $this->assertSame($europe->id, $createdOrder->team_id);
        $this->assertSame($customer->id, $createdOrder->customer_id);
        $this->assertSame('TRK-IMP-778899', $createdOrder->shipmentProfile?->tracking_code);
        $this->assertSame('UPS', $createdOrder->shipmentProfile?->carrier);
        $this->assertSame('Customs Bond', $createdOrder->primaryAttachment?->label);
        $this->assertSame(['urgent', 'vip'], $createdOrder->tags->pluck('slug')->sort()->values()->all());
        $this->assertSame(['audit-check', 'express-sla'], $createdOrder->morphLabels->pluck('slug')->sort()->values()->all());
        $this->assertSame(['SKU-0001', 'SKU-0002'], $createdOrder->items->pluck('sku')->sort()->values()->all());
        $this->assertSame(['Packaged for air freight', 'QC passed'], $createdOrder->comments->pluck('body')->sort()->values()->all());

        $existingOrder->refresh();
        $this->assertSame('TRK-UPD-0001', $existingOrder->shipmentProfile?->tracking_code);
        $this->assertSame(['SKU-0003'], $existingOrder->items()->pluck('sku')->all());

        // CSV round-trip upload from actual RelationshipsOrdersTable CSV export (first 2 rows)
        $exportedCsv = $this->post('/demo/relationships/export', ['format' => 'csv', 'scope' => 'filtered'])->assertOk()->streamedContent();
        $csvLines = array_slice(explode("\n", trim($exportedCsv)), 0, 3);
        $csvUpload = UploadedFile::fake()->createWithContent('orders-roundtrip.csv', implode("\n", $csvLines));
        $csvPreview = $this->postJson('/demo/relationships/import/preview', ['file' => $csvUpload])->assertOk();
        $this->assertSame(2, $csvPreview->json('total_rows'));
        $this->assertSame(2, $csvPreview->json('valid_rows'));

        // 3. Notes XLSX round-trip (MorphTo: Order + Customer)
        $notesXlsx = $this->buildMultiSheetXlsx([
            'Notes' => [
                ['title', 'body', 'notable'],
                ['Note-901: Imported Order Check', 'Order morph target check', "order:{$createdOrder->id}"],
                ['Note-902: Imported Customer Check', 'Customer morph target check', "customer:{$customer->id}"],
            ],
            'Ref_Notable' => [
                ['Target', 'Description'],
                ["order:{$createdOrder->id}", $createdOrder->order_number],
            ],
        ]);
        $notesPreview = $this->postJson('/demo/relationships/notes/import/preview', ['file' => $notesXlsx])
            ->assertOk()
            ->assertJsonPath('valid_rows', 2);

        $this->postJson('/demo/relationships/notes/import', [
            'import_token' => (string) $notesPreview->json('import_token'),
            'mapping' => (array) $notesPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 2);

        $impOrderNote = OrderNote::query()->where('title', 'Note-901: Imported Order Check')->firstOrFail();
        $this->assertSame(Order::class, $impOrderNote->notable_type);
        $this->assertSame($createdOrder->id, $impOrderNote->notable_id);

        $impCustomerNote = OrderNote::query()->where('title', 'Note-902: Imported Customer Check')->firstOrFail();
        $this->assertSame(Customer::class, $impCustomerNote->notable_type);
        $this->assertSame($customer->id, $impCustomerNote->notable_id);

        // 4. Labels CSV/XLSX round-trip (MorphedByMany)
        $labelsCsv = UploadedFile::fake()->createWithContent('labels.csv', implode("\n", [
            'slug,name,color,labeled_orders',
            "priority-customs,Priority Customs,teal,\"{$existingOrder->order_number}, {$createdOrder->order_number}\"",
        ]));
        $labelsPreview = $this->postJson('/demo/relationships/labels/import/preview', ['file' => $labelsCsv])
            ->assertOk()
            ->assertJsonPath('valid_rows', 1);

        $this->postJson('/demo/relationships/labels/import', [
            'import_token' => (string) $labelsPreview->json('import_token'),
            'mapping' => (array) $labelsPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $importedLabel = CatalogLabel::query()->where('slug', 'priority-customs')->firstOrFail();
        $this->assertSame(
            collect([$existingOrder->order_number, $createdOrder->order_number])->sort()->values()->all(),
            $importedLabel->labeledOrders()->orderBy('order_number')->pluck('order_number')->all(),
        );

        // 5. Nested Products XLSX round-trip (belongsToMany + nestedRelation + invalid child validation)
        $nestedXlsx = $this->buildMultiSheetXlsx([
            'Products' => [
                ['sku', 'name', 'categories', 'category_subcategories'],
                ['SKU-NESTED-901', 'Imported Hierarchy Product', 'Home', 'Electronics > Phones, Office > Desks'],
                ['SKU-NESTED-BAD', 'Invalid Child Pair', 'Electronics', 'Electronics > Desks'],
            ],
            'Ref_Categories' => [
                ['Value', 'Label'],
                ['Electronics', 'electronics'],
            ],
        ]);
        $nestedPreview = $this->postJson('/demo/relationships/nested-products/import/preview', ['file' => $nestedXlsx])
            ->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 1);

        $this->assertStringContainsString(
            "Unknown Category > Subcategory child 'Desks' under 'Electronics'.",
            (string) $nestedPreview->json('errors.0.message'),
        );

        $this->postJson('/demo/relationships/nested-products/import', [
            'import_token' => (string) $nestedPreview->json('import_token'),
            'mapping' => (array) $nestedPreview->json('detected_mapping'),
            'skip_invalid_rows' => true,
        ])->assertOk()->assertJsonPath('imported', 1)->assertJsonPath('skipped', 1);

        $importedNested = Product::query()->where('sku', 'SKU-NESTED-901')->firstOrFail();
        $this->assertSame(
            ['Electronics', 'Home', 'Office'],
            $importedNested->categories()->orderBy('name')->pluck('name')->all(),
        );
        $this->assertSame(
            ['Desks', 'Phones'],
            $importedNested->subcategories()->orderBy('name')->pluck('name')->all(),
        );
        $this->assertSame(0, Product::query()->where('sku', 'SKU-NESTED-BAD')->count());
        $this->assertGreaterThan(0, CatalogCategory::query()->count());

        // CSV export -> round-trip re-import for RelationshipsNestedProductsTable syncs Product::subcategories
        $nestedCsv = UploadedFile::fake()->createWithContent('nested-roundtrip.csv', implode("\n", [
            'sku,name,categories,category_subcategories',
            'SKU-NESTED-901,Updated Roundtrip Product,Electronics,"Electronics > Phones, Electronics > Laptops"',
            'SKU-NESTED-902,Cleared Subcategories Product,Home,',
        ]));
        $nestedCsvPreview = $this->postJson('/demo/relationships/nested-products/import/preview', ['file' => $nestedCsv])
            ->assertOk()
            ->assertJsonPath('total_rows', 2)
            ->assertJsonPath('valid_rows', 2)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/nested-products/import', [
            'import_token' => (string) $nestedCsvPreview->json('import_token'),
            'mapping' => (array) $nestedCsvPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1)->assertJsonPath('updated', 1);

        $importedNested->refresh();
        $this->assertSame(['Electronics'], $importedNested->categories()->orderBy('name')->pluck('name')->all());
        $this->assertSame(['Laptops', 'Phones'], $importedNested->subcategories()->orderBy('name')->pluck('name')->all());

        $clearedNested = Product::query()->where('sku', 'SKU-NESTED-902')->firstOrFail();
        $this->assertSame(['Home'], $clearedNested->categories()->orderBy('name')->pluck('name')->all());
        $this->assertSame([], $clearedNested->subcategories()->pluck('name')->all());
    }

    public function test_nested_products_import_preserves_categories_without_subcategories_and_unmapped_columns(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $manager = User::query()->where('role', UserRole::Manager)->firstOrFail();
        $this->actingAs($manager);

        $initialCsv = UploadedFile::fake()->createWithContent('nested-preserve.csv', implode("\n", [
            'sku,name,categories,category_subcategories',
            'SKU-NESTED-PRESERVE-1,Multi Category Preserve,"Electronics, Home",Electronics > Phones',
        ]));

        $preview = $this->postJson('/demo/relationships/nested-products/import/preview', ['file' => $initialCsv])
            ->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/nested-products/import', [
            'import_token' => (string) $preview->json('import_token'),
            'mapping' => (array) $preview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $product = Product::query()->where('sku', 'SKU-NESTED-PRESERVE-1')->firstOrFail();
        $this->assertSame(
            ['Electronics', 'Home'],
            $product->categories()->orderBy('name')->pluck('name')->all(),
        );
        $this->assertSame(
            ['Phones'],
            $product->subcategories()->orderBy('name')->pluck('name')->all(),
        );

        // Re-import without category_subcategories mapped: existing subcategories must stay intact
        $partialCsv = UploadedFile::fake()->createWithContent('nested-partial.csv', implode("\n", [
            'sku,name,categories',
            'SKU-NESTED-PRESERVE-1,Multi Category Updated,"Electronics, Home"',
        ]));

        $partialPreview = $this->postJson('/demo/relationships/nested-products/import/preview', ['file' => $partialCsv])
            ->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $partialMapping = (array) $partialPreview->json('detected_mapping');
        $this->assertArrayNotHasKey('category_subcategories', $partialMapping);

        $this->postJson('/demo/relationships/nested-products/import', [
            'import_token' => (string) $partialPreview->json('import_token'),
            'mapping' => $partialMapping,
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $product->refresh();
        $this->assertSame('Multi Category Updated', $product->name);
        $this->assertSame(
            ['Electronics', 'Home'],
            $product->categories()->orderBy('name')->pluck('name')->all(),
        );
        $this->assertSame(
            ['Phones'],
            $product->subcategories()->orderBy('name')->pluck('name')->all(),
        );
    }

    public function test_feat11_xlsx_multi_select_slots_child_sheet_and_matrix_exports_and_round_trip(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $slotsRes = $this->post('/demo/relationships/xlsx-modes/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'slots',
        ])->assertOk();

        $slotsXlsx = $this->inspectXlsx($slotsRes->streamedContent());
        $this->assertContains('Ref_Tags', $slotsXlsx['sheets']);
        $this->assertContains('Ref_Teams', $slotsXlsx['sheets']);

        $childSheetRes = $this->post('/demo/relationships/xlsx-modes/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'child_sheet',
        ])->assertOk();

        $childSheetXlsx = $this->inspectXlsx($childSheetRes->streamedContent());
        $this->assertContains('Rel_OrderItems', $childSheetXlsx['sheets']);
        $this->assertContains('Rel_OrderTags', $childSheetXlsx['sheets']);

        $matrixRes = $this->post('/demo/relationships/xlsx-modes/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'matrix',
        ])->assertOk();

        $matrixXlsx = $this->inspectXlsx($matrixRes->streamedContent());
        $this->assertContains('Matrix_Tags', $matrixXlsx['sheets']);
        $this->assertContains('Ref_Teams', $matrixXlsx['sheets']);

        // Round-trip XLSX import via Slots + ChildSheet (Rel_OrderItems)
        $manager = User::query()->where('role', UserRole::Manager)->firstOrFail();
        $this->actingAs($manager);

        $team = Team::query()->where('slug', 'europe')->firstOrFail();
        $product = Product::query()->orderBy('id')->firstOrFail();

        $roundTripXlsx = $this->buildMultiSheetXlsx([
            'Relationships Xlsx Modes' => [
                ['order_number', 'team_id', 'customer_name', 'customer_email', 'category', 'status', 'items_count', 'amount_cents', 'Order Tags [1]', 'Order Tags [2]', 'Order Tags [3]'],
                ['ORD-XLSX-MODES-901', $team->slug, 'MultiMode Co', 'modes@tabula.test', 'software', 'processing', 2, 50000, 'vip', 'urgent', null],
            ],
            'Rel_OrderItems' => [
                ['Order #', 'Product', 'Item SKU', 'Item Name', 'Quantity', 'Unit Price (Cents)'],
                ['ORD-XLSX-MODES-901', $product->sku, $product->sku, $product->name, 2, 25000],
            ],
        ]);

        $preview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $roundTripXlsx,
        ])->assertOk();

        $preview->assertJsonPath('total_rows', 1)
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $preview->json('import_token'),
            'mapping' => (array) $preview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $imported = Order::query()
            ->with(['tags', 'items'])
            ->where('order_number', 'ORD-XLSX-MODES-901')
            ->firstOrFail();

        $this->assertSame(['urgent', 'vip'], $imported->tags->pluck('slug')->sort()->values()->all());
        $this->assertCount(1, $imported->items);
        $this->assertSame($product->sku, $imported->items->first()?->sku);
    }

    public function test_feat11_xlsx_modes_auth_boundaries_delimited_matrix_round_trip_preserves_team_and_rejects_bad_sku(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        // 1. Guest can read data & export, but is denied template/preview/import (403)
        $this->getJson('/demo/relationships/xlsx-modes')->assertOk();
        $this->post('/demo/relationships/xlsx-modes/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'delimited',
        ])->assertOk();
        $this->getJson('/demo/relationships/xlsx-modes/import/template')->assertForbidden();
        $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('guest.csv', "order_number\nORD-GUEST-1\n"),
        ])->assertForbidden();
        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => 'fake-token',
            'mapping' => ['order_number' => 'order_number'],
        ])->assertForbidden();

        // 2. Viewer can inspect data/export, but is denied import (403)
        $viewer = User::query()->where('role', UserRole::Viewer)->firstOrFail();
        $this->actingAs($viewer);

        $this->getJson('/demo/relationships/xlsx-modes/import/template')->assertForbidden();
        $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('viewer.csv', "order_number\nORD-VIEWER-1\n"),
        ])->assertForbidden();

        // 3. Invalid xlsx_layout returns 422 on both Orders & XlsxModes tables
        $this->postJson('/demo/relationships/xlsx-modes/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'invalid_mode',
        ])->assertUnprocessable();

        $this->postJson('/demo/relationships/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'invalid_mode',
        ])->assertUnprocessable();

        // Delimited mode should omit child & matrix sheets while keeping lookup sheets
        $delimitedRes = $this->post('/demo/relationships/xlsx-modes/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'delimited',
        ])->assertOk();

        $delimitedXlsx = $this->inspectXlsx($delimitedRes->streamedContent());
        $this->assertNotContains('Rel_OrderTags', $delimitedXlsx['sheets']);
        $this->assertNotContains('Matrix_Tags', $delimitedXlsx['sheets']);
        $this->assertContains('Ref_Teams', $delimitedXlsx['sheets']);

        // Companion RelationshipsOrdersTable also honors multi-select layout modes
        $ordersChildSheetRes = $this->post('/demo/relationships/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'child_sheet',
        ])->assertOk();
        $ordersChildXlsx = $this->inspectXlsx($ordersChildSheetRes->streamedContent());
        $this->assertContains('Ref_Teams', $ordersChildXlsx['sheets']);

        // 4. Manager Matrix_Tags round-trip sync + Rel_OrderItems bad-SKU validation
        $manager = User::query()->where('role', UserRole::Manager)->firstOrFail();
        $naTeam = Team::query()->where('slug', 'north-america')->firstOrFail();
        $europeTeam = Team::query()->where('slug', 'europe')->firstOrFail();
        $manager->forceFill(['team_id' => $naTeam->id])->save();
        $this->actingAs($manager);

        $product = Product::query()->orderBy('id')->firstOrFail();

        $matrixXlsx = $this->buildMultiSheetXlsx([
            'Relationships Xlsx Modes' => [
                ['order_number', 'team_id', 'customer_name', 'customer_email', 'category', 'status', 'items_count', 'amount_cents'],
                ['ORD-XLSX-MATRIX-902', $europeTeam->slug, 'Matrix Roundtrip Co', 'matrix@tabula.test', 'furniture', 'completed', 3, 42000],
            ],
            'Matrix_Tags' => [
                ['Order #', 'vip', 'urgent'],
                ['ORD-XLSX-MATRIX-902', 'Yes', ''],
            ],
            'Rel_OrderItems' => [
                ['Order #', 'Product', 'Item SKU', 'Item Name', 'Quantity', 'Unit Price (Cents)'],
                ['ORD-XLSX-MATRIX-902', $product->sku, $product->sku, $product->name, 1, 42000],
            ],
        ]);

        $matrixPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $matrixXlsx,
        ])->assertOk()
            ->assertJsonPath('total_rows', 1)
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $matrixPreview->json('import_token'),
            'mapping' => (array) $matrixPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $matrixOrder = Order::query()
            ->with(['tags', 'items'])
            ->where('order_number', 'ORD-XLSX-MATRIX-902')
            ->firstOrFail();

        $this->assertSame($europeTeam->id, $matrixOrder->team_id);
        $this->assertSame(['vip'], $matrixOrder->tags->pluck('slug')->all());
        $this->assertCount(1, $matrixOrder->items);

        // Invalid SKU in Rel_OrderItems must fail validation rather than attaching corrupt items
        $badChildXlsx = $this->buildMultiSheetXlsx([
            'Relationships Xlsx Modes' => [
                ['order_number', 'team_id', 'customer_name', 'customer_email', 'category', 'status', 'items_count', 'amount_cents'],
                ['ORD-XLSX-BADSKU-903', $europeTeam->slug, 'Bad Child SKU Co', 'badsku@tabula.test', 'software', 'processing', 1, 15000],
            ],
            'Rel_OrderItems' => [
                ['Order #', 'Product', 'Item SKU', 'Item Name', 'Quantity', 'Unit Price (Cents)'],
                ['ORD-XLSX-BADSKU-903', 'SKU-DOES-NOT-EXIST-999', 'SKU-DOES-NOT-EXIST-999', 'Ghost Item', 1, 15000],
            ],
        ]);

        $badChildPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $badChildXlsx,
        ])->assertOk();

        $this->assertGreaterThan(0, (int) $badChildPreview->json('invalid_rows'));

        // 5. Partial update omitting team_id column MUST preserve the order's existing Europe team_id
        $partialCsv = UploadedFile::fake()->createWithContent('partial-update.csv', implode("\n", [
            'order_number,customer_name',
            'ORD-XLSX-MATRIX-902,Matrix Updated Name Only',
        ]));

        $partialPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $partialCsv,
        ])->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $partialPreview->json('import_token'),
            'mapping' => (array) $partialPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $matrixOrder->refresh();
        $this->assertSame('Matrix Updated Name Only', $matrixOrder->customer_name);
        $this->assertSame(
            $europeTeam->id,
            $matrixOrder->team_id,
            'Partial import omitting team_id must preserve existing Europe team_id rather than falling back to actor team_id.',
        );
        $this->assertSame('matrix@tabula.test', $matrixOrder->customer_email);
        $this->assertSame(OrderCategory::Furniture, $matrixOrder->category);
        $this->assertSame(OrderStatus::Completed, $matrixOrder->status);
        $this->assertSame(3, $matrixOrder->items_count);
        $this->assertSame(42000, $matrixOrder->amount_cents);
    }

    public function test_feat11_xlsx_modes_import_template_round_trips_to_preview_with_zero_invalid_rows(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Storage::fake('local');

        $manager = User::query()->where('role', UserRole::Manager)->firstOrFail();
        $this->actingAs($manager);

        $tplRes = $this->get('/demo/relationships/xlsx-modes/import/template?format=xlsx')->assertOk();
        $tplBinary = $tplRes->streamedContent();
        $inspected = $this->inspectXlsx($tplBinary);
        $this->assertContains('Rel_OrderItems', $inspected['sheets']);
        $this->assertContains('Rel_OrderTags', $inspected['sheets']);
        $this->assertContains('Ref_Teams', $inspected['sheets']);
        $this->assertContains('Ref_Tags', $inspected['sheets']);
        $this->assertNotEmpty($this->extractDataValidationFormulas($inspected['sheet1_xml']));

        $tplSheets = $this->readXlsxSheets($tplBinary);
        $this->assertSame(['Order #', 'Slug'], $tplSheets['Rel_OrderTags'][0] ?? null);
        $this->assertSame(['ORD-2026-0001', 'vip'], $tplSheets['Rel_OrderTags'][1] ?? null);
        $tagsValidations = $this->extractDataValidationFormulas($this->extractSheetXml($tplBinary, 'Rel_OrderTags'));
        $this->assertNotEmpty($tagsValidations);
        $this->assertStringContainsString('Ref_Tags', implode('|', $tagsValidations));

        $upload = $this->makeXlsxUploadedFileFromBinary('xlsx-modes-template.xlsx', $tplBinary);
        $this->postJson('/demo/relationships/xlsx-modes/import/preview', ['file' => $upload])
            ->assertOk()
            ->assertJsonPath('total_rows', 1)
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);
    }

    public function test_feat11_xlsx_modes_child_sheet_export_round_trip_syncs_tags_items_and_preserves_omitted_fields(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Storage::fake('local');
        Model::preventLazyLoading(true);

        $manager = User::query()->where('role', UserRole::Manager)->firstOrFail();
        $this->actingAs($manager);

        $importSchema = app(RelationshipsXlsxModesTable::class)->import()->toSchema();
        $companionsBySheet = [];
        foreach ($importSchema['companion_sheets'] ?? [] as $companion) {
            $companionsBySheet[$companion['sheet_name']] = $companion;
        }
        $this->assertSame('items', $companionsBySheet['Rel_OrderItems']['key'] ?? null);
        $this->assertSame('child', $companionsBySheet['Rel_OrderItems']['role'] ?? null);
        $this->assertSame('tags', $companionsBySheet['Rel_OrderTags']['key'] ?? null);
        $this->assertSame('child', $companionsBySheet['Rel_OrderTags']['role'] ?? null);
        $this->assertSame('tags', $companionsBySheet['Matrix_Tags']['key'] ?? null);
        $this->assertSame('matrix', $companionsBySheet['Matrix_Tags']['role'] ?? null);

        $targetOrder = Order::query()->where('order_number', 'ORD-2026-0002')->firstOrFail();
        $vipTag = Tag::query()->where('slug', 'vip')->firstOrFail();
        $targetOrder->forceFill([
            'customer_email' => 'keep-roundtrip@example.test',
            'category' => OrderCategory::Furniture,
            'status' => OrderStatus::Completed,
            'items_count' => 7,
            'amount_cents' => 54321,
        ])->save();
        $targetOrder->tags()->sync([$vipTag->id]);

        $exportRes = $this->post('/demo/relationships/xlsx-modes/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'child_sheet',
        ])->assertOk();

        $exportedBinary = $exportRes->streamedContent();
        $sheets = $this->readXlsxSheets($exportedBinary);

        $this->assertArrayHasKey('Relationships Xlsx Modes', $sheets);
        $this->assertArrayHasKey('Rel_OrderTags', $sheets);
        $this->assertArrayHasKey('Rel_OrderItems', $sheets);
        $this->assertArrayHasKey('Ref_Teams', $sheets);
        $this->assertArrayHasKey('Ref_Tags', $sheets);

        $primaryHeaders = $sheets['Relationships Xlsx Modes'][0] ?? [];
        $this->assertSame(['Order #', 'Team', 'Customer', 'Status', 'Amount', 'Order Tags'], $primaryHeaders);
        $this->assertNotContains('Customer Email', $primaryHeaders);
        $this->assertNotContains('Category', $primaryHeaders);
        $this->assertNotContains('Items Count', $primaryHeaders);
        $this->assertSame(['Order #', 'Slug'], $sheets['Rel_OrderTags'][0] ?? null);
        $this->assertSame(['Order #', 'Product', 'Item SKU', 'Item Name', 'Quantity', 'Unit Price (Cents)'], $sheets['Rel_OrderItems'][0] ?? null);

        $replacementProduct = Product::query()->orderByDesc('id')->firstOrFail();

        $primaryRows = $sheets['Relationships Xlsx Modes'];
        foreach ($primaryRows as $idx => $row) {
            if ($idx > 0 && ($row[0] ?? null) === $targetOrder->order_number) {
                $primaryRows[$idx][5] = 'enterprise';
            }
        }

        $tagRows = array_values(array_filter(
            $sheets['Rel_OrderTags'],
            static fn (array $row, int $idx): bool => $idx === 0 || ($row[0] ?? null) !== $targetOrder->order_number,
            ARRAY_FILTER_USE_BOTH,
        ));
        $tagRows[] = [$targetOrder->order_number, 'urgent'];
        $tagRows[] = [$targetOrder->order_number, 'renewal'];

        $itemRows = array_values(array_filter(
            $sheets['Rel_OrderItems'],
            static fn (array $row, int $idx): bool => $idx === 0 || ($row[0] ?? null) !== $targetOrder->order_number,
            ARRAY_FILTER_USE_BOTH,
        ));
        $itemRows[] = [$targetOrder->order_number, $replacementProduct->sku, $replacementProduct->sku, 'ChildSheet Synced Item', 4, 15000];

        $modifiedWorkbook = $this->buildMultiSheetXlsx([
            'Relationships Xlsx Modes' => $primaryRows,
            'Rel_OrderItems' => $itemRows,
            'Rel_OrderTags' => $tagRows,
        ]);

        $preview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $modifiedWorkbook,
        ])->assertOk()
            ->assertJsonPath('invalid_rows', 0)
            ->assertJsonPath('detected_layout', 'child_sheet');

        $expectedRowCount = count($primaryRows) - 1;
        $preview->assertJsonPath('total_rows', $expectedRowCount)
            ->assertJsonPath('valid_rows', $expectedRowCount);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $preview->json('import_token'),
            'mapping' => (array) $preview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()
            ->assertJsonPath('updated', $expectedRowCount)
            ->assertJsonPath('skipped', 0);

        $targetOrder->refresh()->load(['tags', 'items']);
        $this->assertSame(['renewal', 'urgent'], $targetOrder->tags->pluck('slug')->sort()->values()->all());
        $this->assertCount(1, $targetOrder->items);
        $this->assertSame($replacementProduct->sku, $targetOrder->items->first()?->sku);
        $this->assertSame('ChildSheet Synced Item', $targetOrder->items->first()?->name);
        $this->assertSame(4, $targetOrder->items->first()?->quantity);
        $this->assertSame(15000, $targetOrder->items->first()?->unit_price_cents);

        $this->assertSame('keep-roundtrip@example.test', $targetOrder->customer_email);
        $this->assertSame(OrderCategory::Furniture, $targetOrder->category);
        $this->assertSame(OrderStatus::Completed, $targetOrder->status);
        $this->assertSame(7, $targetOrder->items_count);
        $this->assertSame(54321, $targetOrder->amount_cents);

        // Partial update omitting status and amount_cents (plus email/category/items_count) also preserves them
        $partialWorkbook = $this->buildMultiSheetXlsx([
            'Relationships Xlsx Modes' => [
                ['Order #', 'Customer'],
                [$targetOrder->order_number, 'Partial Preserved Customer'],
            ],
        ]);

        $partialPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $partialWorkbook,
        ])->assertOk()
            ->assertJsonPath('total_rows', 1)
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $partialPreview->json('import_token'),
            'mapping' => (array) $partialPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $targetOrder->refresh();
        $this->assertSame('Partial Preserved Customer', $targetOrder->customer_name);
        $this->assertSame('keep-roundtrip@example.test', $targetOrder->customer_email);
        $this->assertSame(OrderCategory::Furniture, $targetOrder->category);
        $this->assertSame(OrderStatus::Completed, $targetOrder->status);
        $this->assertSame(7, $targetOrder->items_count);
        $this->assertSame(54321, $targetOrder->amount_cents);

        // Invalid tag slug in Rel_OrderTags must fail preview validation on sheet Rel_OrderTags
        $badTagWorkbook = $this->buildMultiSheetXlsx([
            'Relationships Xlsx Modes' => [
                ['Order #', 'Customer'],
                [$targetOrder->order_number, 'Bad Tag Customer'],
            ],
            'Rel_OrderTags' => [
                ['Order #', 'Slug'],
                [$targetOrder->order_number, 'unknown-tag-slug-999'],
            ],
        ]);

        $badTagPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $badTagWorkbook,
        ])->assertOk();

        $this->assertGreaterThan(0, (int) $badTagPreview->json('invalid_rows'));
        $this->assertTrue(
            collect((array) $badTagPreview->json('errors'))
                ->contains(static fn (array $err): bool => ($err['sheet'] ?? null) === 'Rel_OrderTags'),
            'Expected validation error on Rel_OrderTags sheet for unknown tag slug.',
        );

        // Creating a brand-new order with omitted optional columns still applies handleRow() creation fallbacks
        $newOrderCsv = UploadedFile::fake()->createWithContent('new-order-fallbacks.csv', implode("\n", [
            'order_number',
            'ORD-NEW-FALLBACK-999',
        ]));

        $createPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $newOrderCsv,
        ])->assertOk()
            ->assertJsonPath('total_rows', 1)
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $createPreview->json('import_token'),
            'mapping' => (array) $createPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $createdOrder = Order::query()->where('order_number', 'ORD-NEW-FALLBACK-999')->firstOrFail();
        $this->assertSame('Imported Account', $createdOrder->customer_name);
        $this->assertSame('ops@tabula.test', $createdOrder->customer_email);
        $this->assertSame(OrderCategory::Software, $createdOrder->category);
        $this->assertSame(OrderStatus::Pending, $createdOrder->status);
        $this->assertSame(1, $createdOrder->items_count);
        $this->assertSame(10000, $createdOrder->amount_cents);
        $this->assertSame('USD', $createdOrder->currency);
    }

    public function test_feat11_xlsx_modes_import_commit_enforces_viewer_and_cross_actor_token_boundaries(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Storage::fake('local');
        Model::preventLazyLoading(true);

        $manager = User::query()->where('role', UserRole::Manager)->firstOrFail();
        $viewer = User::query()->where('role', UserRole::Viewer)->firstOrFail();
        $admin = User::query()->where('role', UserRole::Admin)->firstOrFail();

        $targetOrder = Order::query()->where('order_number', 'ORD-2026-0001')->firstOrFail();
        $originalCustomerName = $targetOrder->customer_name;

        $this->actingAs($manager);
        $preview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('token-auth.csv', implode("\n", [
                'order_number,customer_name',
                'ORD-2026-0001,Owner Commit Only',
            ])),
        ])->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $token = (string) $preview->json('import_token');
        $mapping = (array) $preview->json('detected_mapping');

        // Viewer cannot commit a previewed import token (403)
        $this->actingAs($viewer);
        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => $token,
            'mapping' => $mapping,
            'skip_invalid_rows' => false,
        ])->assertForbidden();

        // A different mutating actor (Admin) cannot commit Manager's import_token (403)
        $this->actingAs($admin);
        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => $token,
            'mapping' => $mapping,
            'skip_invalid_rows' => false,
        ])->assertForbidden();

        $targetOrder->refresh();
        $this->assertSame($originalCustomerName, $targetOrder->customer_name);

        // Token owner (Manager) commits successfully, and replay is rejected with 409
        $this->actingAs($manager);
        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => $token,
            'mapping' => $mapping,
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $targetOrder->refresh();
        $this->assertSame('Owner Commit Only', $targetOrder->customer_name);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => $token,
            'mapping' => $mapping,
            'skip_invalid_rows' => false,
        ])->assertStatus(409)
            ->assertJsonPath('code', 'import_already_committed');
    }

    public function test_feat11_xlsx_modes_partial_updates_preserve_omitted_or_blank_fields_and_validate_invalid_values(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Storage::fake('local');
        Model::preventLazyLoading(true);

        $manager = User::query()->where('role', UserRole::Manager)->firstOrFail();
        $naTeam = Team::query()->where('slug', 'north-america')->firstOrFail();
        $europeTeam = Team::query()->where('slug', 'europe')->firstOrFail();
        $apacTeam = Team::query()->where('slug', 'apac')->firstOrFail();
        $manager->forceFill(['team_id' => $naTeam->id])->save();
        $this->actingAs($manager);

        $vipTag = Tag::query()->where('slug', 'vip')->firstOrFail();
        $urgentTag = Tag::query()->where('slug', 'urgent')->firstOrFail();

        $order = Order::query()->with('items')->where('order_number', 'ORD-2026-0003')->firstOrFail();
        $order->forceFill([
            'team_id' => $europeTeam->id,
            'customer_name' => 'Preserved Custom Name',
            'customer_email' => 'keep-custom@example.test',
            'category' => OrderCategory::Electronics,
            'status' => OrderStatus::Cancelled,
            'items_count' => 8,
            'amount_cents' => 77700,
            'currency' => 'EUR',
        ])->save();
        $order->tags()->sync([$vipTag->id, $urgentTag->id]);
        $originalItemIds = $order->items->pluck('id')->sort()->values()->all();
        $this->assertNotEmpty($originalItemIds);

        // 1. Partial CSV omitting customer_name itself (only order_number,status) must preserve customer_name & all omitted fields
        $statusOnlyPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('status-only.csv', implode("\n", [
                'order_number,status',
                'ORD-2026-0003,processing',
            ])),
        ])->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $statusOnlyPreview->json('import_token'),
            'mapping' => (array) $statusOnlyPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $order->refresh()->load(['tags', 'items']);
        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertSame('Preserved Custom Name', $order->customer_name);
        $this->assertSame($europeTeam->id, $order->team_id);
        $this->assertSame('keep-custom@example.test', $order->customer_email);
        $this->assertSame(OrderCategory::Electronics, $order->category);
        $this->assertSame(8, $order->items_count);
        $this->assertSame(77700, $order->amount_cents);
        $this->assertSame('EUR', $order->currency);
        $this->assertSame(['urgent', 'vip'], $order->tags->pluck('slug')->sort()->values()->all());
        $this->assertSame($originalItemIds, $order->items->pluck('id')->sort()->values()->all());

        // 2. Full-header CSV with explicitly blank cells ("") for unchanged fields preserves every blank field & tags
        $blankCellsPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('blank-cells.csv', implode("\n", [
                'order_number,team_id,customer_name,customer_email,category,status,items_count,amount_cents,tags',
                'ORD-2026-0003,,Updated With Blank Sibling Cells,,,,,,',
            ])),
        ])->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $blankCellsPreview->json('import_token'),
            'mapping' => (array) $blankCellsPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $order->refresh()->load(['tags', 'items']);
        $this->assertSame('Updated With Blank Sibling Cells', $order->customer_name);
        $this->assertSame($europeTeam->id, $order->team_id);
        $this->assertSame('keep-custom@example.test', $order->customer_email);
        $this->assertSame(OrderCategory::Electronics, $order->category);
        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertSame(8, $order->items_count);
        $this->assertSame(77700, $order->amount_cents);
        $this->assertSame('EUR', $order->currency);
        $this->assertSame(['urgent', 'vip'], $order->tags->pluck('slug')->sort()->values()->all());
        $this->assertSame($originalItemIds, $order->items->pluck('id')->sort()->values()->all());

        // 3. Partial CSV using aliases (order_no, team_slug, amount) updates targeted fields only
        $aliasPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('aliases-partial.csv', implode("\n", [
                'order_no,team_slug,amount',
                'ORD-2026-0003,apac,88800',
            ])),
        ])->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $aliasPreview->json('import_token'),
            'mapping' => (array) $aliasPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $order->refresh()->load('tags');
        $this->assertSame($apacTeam->id, $order->team_id);
        $this->assertSame(88800, $order->amount_cents);
        $this->assertSame('Updated With Blank Sibling Cells', $order->customer_name);
        $this->assertSame('keep-custom@example.test', $order->customer_email);
        $this->assertSame(OrderCategory::Electronics, $order->category);
        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertSame(8, $order->items_count);
        $this->assertSame(['urgent', 'vip'], $order->tags->pluck('slug')->sort()->values()->all());

        // 4. Newly imported order (customer_id=null => exported Customer cell is empty) round-trips without overwriting customer_name or omitted columns
        $createNoCustomerPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('new-no-cust.csv', implode("\n", [
                'order_number,team_id,customer_name,customer_email,category,status,items_count,amount_cents',
                'ORD-NO-CUST-997,europe,Standalone Imported Corp,standalone@example.test,services,completed,5,33300',
            ])),
        ])->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $createNoCustomerPreview->json('import_token'),
            'mapping' => (array) $createNoCustomerPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $noCustOrder = Order::query()->where('order_number', 'ORD-NO-CUST-997')->firstOrFail();
        $this->assertNull($noCustOrder->customer_id);

        $filteredExportRes = $this->post('/demo/relationships/xlsx-modes/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'child_sheet',
            'query' => ['search' => 'ORD-NO-CUST-997'],
        ])->assertOk();

        $exportedBinary = $filteredExportRes->streamedContent();
        $exportedSheets = $this->readXlsxSheets($exportedBinary);
        $exportedPrimary = $exportedSheets['Relationships Xlsx Modes'] ?? [];
        $this->assertCount(2, $exportedPrimary);
        $this->assertSame('ORD-NO-CUST-997', $exportedPrimary[1][0] ?? null);
        $this->assertSame('', $exportedPrimary[1][2] ?? null);

        $reimportUpload = $this->makeXlsxUploadedFileFromBinary('roundtrip-no-cust.xlsx', $exportedBinary);
        $reimportPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $reimportUpload,
        ])->assertOk()
            ->assertJsonPath('total_rows', 1)
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $reimportPreview->json('import_token'),
            'mapping' => (array) $reimportPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $noCustOrder->refresh();
        $this->assertSame('Standalone Imported Corp', $noCustOrder->customer_name);
        $this->assertSame('standalone@example.test', $noCustOrder->customer_email);
        $this->assertSame(OrderCategory::Services, $noCustOrder->category);
        $this->assertSame(OrderStatus::Completed, $noCustOrder->status);
        $this->assertSame(5, $noCustOrder->items_count);
        $this->assertSame(33300, $noCustOrder->amount_cents);

        // 5. Invalid non-null values on nullable columns & blank order_number / unknown team_id still fail preview validation
        $invalidCsv = UploadedFile::fake()->createWithContent('invalid-values.csv', implode("\n", [
            'order_number,team_id,customer_email,status,items_count,amount_cents',
            ',europe,valid@example.test,pending,2,500',
            'ORD-2026-0003,mars-colony,valid@example.test,pending,2,500',
            'ORD-2026-0003,europe,not-an-email,pending,2,500',
            'ORD-2026-0003,europe,valid@example.test,shipped,2,500',
            'ORD-2026-0003,europe,valid@example.test,pending,0,500',
            'ORD-2026-0003,europe,valid@example.test,pending,2,50',
        ]));

        $invalidPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $invalidCsv,
        ])->assertOk()
            ->assertJsonPath('total_rows', 6)
            ->assertJsonPath('valid_rows', 0)
            ->assertJsonPath('invalid_rows', 6);

        $errorFields = collect((array) $invalidPreview->json('errors'))
            ->pluck('field')
            ->unique()
            ->values()
            ->all();
        foreach (['order_number', 'team_id', 'customer_email', 'status', 'items_count', 'amount_cents'] as $expectedField) {
            $this->assertContains($expectedField, $errorFields);
        }
    }

    public function test_feat11_xlsx_modes_rel_order_tags_edge_cases_empty_replace_duplicates_atomic_skip_create_and_template_commit(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Storage::fake('local');
        Model::preventLazyLoading(true);

        $manager = User::query()->where('role', UserRole::Manager)->firstOrFail();
        $firstTeam = Team::query()->orderBy('id')->firstOrFail();
        $this->actingAs($manager);

        $vipTag = Tag::query()->where('slug', 'vip')->firstOrFail();
        $urgentTag = Tag::query()->where('slug', 'urgent')->firstOrFail();

        $order4 = Order::query()->with('items')->where('order_number', 'ORD-2026-0004')->firstOrFail();
        $order4->tags()->sync([$vipTag->id, $urgentTag->id]);
        $order4ItemIds = $order4->items->pluck('id')->sort()->values()->all();
        $this->assertNotEmpty($order4ItemIds);

        // 1. Presence of empty Rel_OrderTags sheet triggers authoritative replace sync to [], overriding stale primary Order Tags while preserving items
        $emptyTagsSheetXlsx = $this->buildMultiSheetXlsx([
            'Relationships Xlsx Modes' => [
                ['Order #', 'Customer', 'Order Tags'],
                ['ORD-2026-0004', 'Cleared Tags Customer', 'vip'],
            ],
            'Rel_OrderTags' => [
                ['Order #', 'Slug'],
            ],
        ]);

        $emptyPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $emptyTagsSheetXlsx,
        ])->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0)
            ->assertJsonPath('detected_layout', 'child_sheet');

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $emptyPreview->json('import_token'),
            'mapping' => (array) $emptyPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $order4->refresh()->load(['tags', 'items']);
        $this->assertSame('Cleared Tags Customer', $order4->customer_name);
        $this->assertSame([], $order4->tags->pluck('slug')->all());
        $this->assertSame($order4ItemIds, $order4->items->pluck('id')->sort()->values()->all());

        // 2. Duplicate tag slugs for the same parent in Rel_OrderTags deduplicate cleanly
        $duplicateTagsXlsx = $this->buildMultiSheetXlsx([
            'Relationships Xlsx Modes' => [
                ['Order #'],
                ['ORD-2026-0004'],
            ],
            'Rel_OrderTags' => [
                ['Order #', 'Slug'],
                ['ORD-2026-0004', 'renewal'],
                ['ORD-2026-0004', 'renewal'],
                ['ORD-2026-0004', 'vip'],
            ],
        ]);

        $dupPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $duplicateTagsXlsx,
        ])->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $dupPreview->json('import_token'),
            'mapping' => (array) $dupPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $order4->refresh()->load('tags');
        $this->assertSame(['renewal', 'vip'], $order4->tags->pluck('slug')->sort()->values()->all());

        // 3. Malformed Rel_OrderTags scenarios report sheet-qualified errors on Rel_OrderTags
        $malformedTagRowXlsx = $this->buildMultiSheetXlsx([
            'Relationships Xlsx Modes' => [
                ['Order #'],
                ['ORD-2026-0004'],
            ],
            'Rel_OrderTags' => [
                ['Order #', 'Slug'],
                ['ORD-2026-0004', ''],
                ['', 'vip'],
                ['ORD-2026-0005', 'vip'],
            ],
        ]);

        $malformedPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $malformedTagRowXlsx,
        ])->assertOk();

        $this->assertGreaterThan(0, (int) $malformedPreview->json('invalid_rows'));
        $malformedErrors = collect((array) $malformedPreview->json('errors'))
            ->where('sheet', 'Rel_OrderTags');
        $this->assertTrue($malformedErrors->contains(static fn (array $e): bool => ($e['field'] ?? null) === 'slug'));
        $this->assertTrue($malformedErrors->contains(static fn (array $e): bool => ($e['field'] ?? null) === 'order_number'));

        $missingHeaderXlsx = $this->buildMultiSheetXlsx([
            'Relationships Xlsx Modes' => [
                ['Order #'],
                ['ORD-2026-0004'],
            ],
            'Rel_OrderTags' => [
                ['Wrong Parent Header', 'Slug'],
                ['ORD-2026-0004', 'vip'],
            ],
        ]);

        $missingHeaderPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $missingHeaderXlsx,
        ])->assertOk();

        $this->assertGreaterThan(0, (int) $missingHeaderPreview->json('invalid_rows'));
        $this->assertTrue(
            collect((array) $missingHeaderPreview->json('errors'))
                ->contains(static fn (array $e): bool => ($e['sheet'] ?? null) === 'Rel_OrderTags' && ($e['field'] ?? null) === 'order_number'),
        );

        // 4. Mixed valid + invalid orders across Rel_OrderTags: skip_invalid_rows=false is atomic (422), skip_invalid_rows=true commits only valid row
        $order5 = Order::query()->where('order_number', 'ORD-2026-0005')->firstOrFail();
        $order4->forceFill(['customer_name' => 'Before Valid Sibling'])->save();
        $order4->tags()->sync([$vipTag->id]);
        $order5->forceFill(['customer_name' => 'Before Invalid Sibling'])->save();
        $order5->tags()->sync([$urgentTag->id]);

        $mixedXlsx = $this->buildMultiSheetXlsx([
            'Relationships Xlsx Modes' => [
                ['Order #', 'Customer'],
                ['ORD-2026-0004', 'After Valid Sibling'],
                ['ORD-2026-0005', 'Should Not Apply Invalid'],
            ],
            'Rel_OrderTags' => [
                ['Order #', 'Slug'],
                ['ORD-2026-0004', 'renewal'],
                ['ORD-2026-0005', 'nonexistent-tag-slug'],
            ],
        ]);

        $mixedPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $mixedXlsx,
        ])->assertOk()
            ->assertJsonPath('total_rows', 2)
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 1);

        $mixedToken = (string) $mixedPreview->json('import_token');
        $mixedMapping = (array) $mixedPreview->json('detected_mapping');

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => $mixedToken,
            'mapping' => $mixedMapping,
            'skip_invalid_rows' => false,
        ])->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['sheets.Rel_OrderTags.3.slug']]);

        $order4->refresh()->load('tags');
        $order5->refresh()->load('tags');
        $this->assertSame('Before Valid Sibling', $order4->customer_name);
        $this->assertSame(['vip'], $order4->tags->pluck('slug')->all());
        $this->assertSame('Before Invalid Sibling', $order5->customer_name);
        $this->assertSame(['urgent'], $order5->tags->pluck('slug')->all());

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => $mixedToken,
            'mapping' => $mixedMapping,
            'skip_invalid_rows' => true,
        ])->assertOk()
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('skipped', 1);

        $order4->refresh()->load('tags');
        $order5->refresh()->load('tags');
        $this->assertSame('After Valid Sibling', $order4->customer_name);
        $this->assertSame(['renewal'], $order4->tags->pluck('slug')->all());
        $this->assertSame('Before Invalid Sibling', $order5->customer_name);
        $this->assertSame(['urgent'], $order5->tags->pluck('slug')->all());

        // 5. Creating a brand-new order via child_sheet XLSX with omitted optional columns and actor team_id=null applies fallbacks + syncs Rel_OrderTags & Rel_OrderItems
        $product = Product::query()->orderBy('id')->firstOrFail();
        $manager->forceFill(['team_id' => null])->save();
        $this->actingAs($manager);

        $createChildXlsx = $this->buildMultiSheetXlsx([
            'Relationships Xlsx Modes' => [
                ['Order #'],
                ['ORD-NEW-CHILD-998'],
            ],
            'Rel_OrderTags' => [
                ['Order #', 'Slug'],
                ['ORD-NEW-CHILD-998', 'vip'],
                ['ORD-NEW-CHILD-998', 'urgent'],
            ],
            'Rel_OrderItems' => [
                ['Order #', 'Product', 'Item SKU', 'Item Name', 'Quantity', 'Unit Price (Cents)'],
                ['ORD-NEW-CHILD-998', $product->sku, $product->sku, $product->name, 3, 14000],
            ],
        ]);

        $createChildPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $createChildXlsx,
        ])->assertOk()
            ->assertJsonPath('total_rows', 1)
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0)
            ->assertJsonPath('detected_layout', 'child_sheet');

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $createChildPreview->json('import_token'),
            'mapping' => (array) $createChildPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $createdChildOrder = Order::query()
            ->with(['tags', 'items'])
            ->where('order_number', 'ORD-NEW-CHILD-998')
            ->firstOrFail();

        $this->assertSame($firstTeam->id, $createdChildOrder->team_id);
        $this->assertSame('Imported Account', $createdChildOrder->customer_name);
        $this->assertSame('ops@tabula.test', $createdChildOrder->customer_email);
        $this->assertSame(OrderCategory::Software, $createdChildOrder->category);
        $this->assertSame(OrderStatus::Pending, $createdChildOrder->status);
        $this->assertSame(1, $createdChildOrder->items_count);
        $this->assertSame(10000, $createdChildOrder->amount_cents);
        $this->assertSame('USD', $createdChildOrder->currency);
        $this->assertSame(['urgent', 'vip'], $createdChildOrder->tags->pluck('slug')->sort()->values()->all());
        $this->assertCount(1, $createdChildOrder->items);
        $this->assertSame($product->sku, $createdChildOrder->items->first()?->sku);
        $this->assertSame(3, $createdChildOrder->items->first()?->quantity);

        // 6. Full commit of downloaded XLSX template uses Rel_OrderTags (['vip']) authoritatively over primary Order Tags [1..2] (['vip', 'urgent'])
        $tplBinary = $this->get('/demo/relationships/xlsx-modes/import/template?format=xlsx')
            ->assertOk()
            ->streamedContent();
        $tplUpload = $this->makeXlsxUploadedFileFromBinary('xlsx-modes-template-commit.xlsx', $tplBinary);

        $tplPreview = $this->postJson('/demo/relationships/xlsx-modes/import/preview', [
            'file' => $tplUpload,
        ])->assertOk()
            ->assertJsonPath('total_rows', 1)
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 0);

        $this->postJson('/demo/relationships/xlsx-modes/import', [
            'import_token' => (string) $tplPreview->json('import_token'),
            'mapping' => (array) $tplPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $order1 = Order::query()
            ->with(['tags', 'items'])
            ->where('order_number', 'ORD-2026-0001')
            ->firstOrFail();

        $this->assertSame(['vip'], $order1->tags->pluck('slug')->all());
        $this->assertCount(1, $order1->items);
        $this->assertSame('SKU-0001', $order1->items->first()?->sku);
        $this->assertSame(2, $order1->items->first()?->quantity);
        $this->assertSame(12500, $order1->items->first()?->unit_price_cents);
    }

    /**
     * @return array<string, list<list<scalar|null>>>
     */
    private function readXlsxSheets(string $binary): array
    {
        $path = tempnam(sys_get_temp_dir(), 'tabula_rel_read_').'.xlsx';
        file_put_contents($path, $binary);

        try {
            $reader = new XlsxReader;
            $reader->open($path);
            $sheets = [];

            try {
                foreach ($reader->getSheetIterator() as $sheet) {
                    $rows = [];

                    foreach ($sheet->getRowIterator() as $row) {
                        $rows[] = array_map(
                            static fn (mixed $cell): string|int|float|bool|null => is_scalar($cell) || $cell === null
                                ? $cell
                                : (string) $cell,
                            $row->toArray(),
                        );
                    }

                    $sheets[$sheet->getName()] = $rows;
                }
            } finally {
                $reader->close();
            }

            return $sheets;
        } finally {
            @unlink($path);
        }
    }

    private function extractSheetXml(string $binary, string $sheetName): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tabula_rel_xml_').'.xlsx';
        file_put_contents($path, $binary);

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path) === true);

            try {
                $workbookXml = $zip->getFromName('xl/workbook.xml');
                $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
                $this->assertIsString($workbookXml);
                $this->assertIsString($relsXml);

                $wbDoc = new DOMDocument;
                $this->assertTrue($wbDoc->loadXML($workbookXml));
                $wbXpath = new DOMXPath($wbDoc);
                $wbXpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $wbXpath->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

                $sheetNodes = $wbXpath->query('//s:sheets/s:sheet');
                $relId = null;

                if ($sheetNodes !== false) {
                    foreach ($sheetNodes as $node) {
                        if ($node instanceof DOMElement && $node->getAttribute('name') === $sheetName) {
                            $relId = $node->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');

                            break;
                        }
                    }
                }

                $this->assertNotNull($relId, "Worksheet [{$sheetName}] not found in workbook.xml.");

                $relsDoc = new DOMDocument;
                $this->assertTrue($relsDoc->loadXML($relsXml));
                $relsXpath = new DOMXPath($relsDoc);
                $relsXpath->registerNamespace('p', 'http://schemas.openxmlformats.org/package/2006/relationships');

                $target = null;
                $relNodes = $relsXpath->query('//p:Relationship');

                if ($relNodes !== false) {
                    foreach ($relNodes as $node) {
                        if ($node instanceof DOMElement && $node->getAttribute('Id') === $relId) {
                            $target = ltrim($node->getAttribute('Target'), '/');

                            break;
                        }
                    }
                }

                $this->assertNotNull($target, "Relationship [{$relId}] for [{$sheetName}] not found.");
                $entryPath = str_starts_with($target, 'xl/') ? $target : "xl/{$target}";
                $xml = $zip->getFromName($entryPath);
                $this->assertIsString($xml);

                return $xml;
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return array{sheets: list<string>, sheet1_xml: string}
     */
    private function inspectXlsx(string $binary): array
    {
        $path = tempnam(sys_get_temp_dir(), 'tabula_rel_test_').'.xlsx';
        file_put_contents($path, $binary);

        try {
            $reader = new XlsxReader;
            $reader->open($path);
            $sheets = [];

            try {
                foreach ($reader->getSheetIterator() as $sheet) {
                    $sheets[] = $sheet->getName();
                }
            } finally {
                $reader->close();
            }

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path) === true);
            $sheet1Xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();

            $this->assertIsString($sheet1Xml);

            return [
                'sheets' => $sheets,
                'sheet1_xml' => $sheet1Xml,
            ];
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return list<string>
     */
    private function extractDataValidationFormulas(string $sheet1Xml): array
    {
        $doc = new DOMDocument;
        $this->assertTrue($doc->loadXML($sheet1Xml));

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $formulas = [];
        $nodes = $xpath->query('//s:dataValidations/s:dataValidation/s:formula1');

        if ($nodes !== false) {
            foreach ($nodes as $node) {
                $formulas[] = (string) $node->textContent;
            }
        }

        return $formulas;
    }

    /**
     * @param  array<string, list<list<scalar|null>>>  $sheetsData
     */
    private function buildMultiSheetXlsx(array $sheetsData): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'tabula_rel_up_').'.xlsx';
        $writer = new XlsxWriter;
        $writer->openToFile($path);

        $isFirst = true;

        foreach ($sheetsData as $sheetName => $rows) {
            $sheet = $isFirst ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($sheetName);
            $isFirst = false;

            foreach ($rows as $rowValues) {
                $writer->addRow(Row::fromValues($rowValues));
            }
        }

        $writer->close();

        $binary = (string) file_get_contents($path);
        @unlink($path);

        return $this->makeXlsxUploadedFileFromBinary('upload.xlsx', $binary);
    }

    private function makeXlsxUploadedFileFromBinary(string $name, string $binary): UploadedFile
    {
        $path = sys_get_temp_dir().'/'.uniqid('tabula_rel_bin_', true).'.xlsx';
        file_put_contents($path, $binary);
        $this->tempFiles[] = $path;

        return new UploadedFile(
            path: $path,
            originalName: $name,
            mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            test: true,
        );
    }
}
