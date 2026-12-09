<?php

declare(strict_types=1);

namespace Tests\Feature;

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
use Database\Seeders\DemoShowcaseSeeder;
use DOMDocument;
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

        $this->get('/demo/relationships')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($shouldExist): void {
                $page->component('Demo/Relationships', shouldExist: $shouldExist)
                    ->has('demoNav', 18)
                    ->where('demoNav.11', [
                        'key' => 'relationships',
                        'label' => 'Relationships',
                        'href' => '/demo/relationships',
                        'milestone' => 'M8',
                        'description' => 'All 12 Eloquent Relationships, XLSX Lookups & Import',
                        'status' => 'live',
                        'active' => true,
                    ])
                    ->where('demoNav.12.key', 'enterprise')
                    ->where('demoNav.12.active', false)
                    ->where('demoNav.13.key', 'theming')
                    ->where('demoNav.13.active', false)
                    ->where('demoNav.14.key', 'stress-test')
                    ->where('demoNav.14.active', false)
                    ->where('demoNav.15.key', 'infinite-scroll')
                    ->where('demoNav.15.active', false)
                    ->where('demoNav.16.key', 'unpaginated')
                    ->where('demoNav.16.active', false)
                    ->where('demoNav.17.key', 'ai-assistant')
                    ->where('demoNav.17.active', false)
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
                'sheets' => ['Relationships Orders', 'Ref_Teams', 'Ref_Customers', 'Ref_Tags', 'Ref_Labels', 'Ref_ManagerRegion'],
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
