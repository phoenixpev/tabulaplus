<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\AccountManager;
use App\Models\AuditLog;
use App\Models\CatalogCategory;
use App\Models\CatalogLabel;
use App\Models\CatalogSubcategory;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderAttachment;
use App\Models\OrderComment;
use App\Models\OrderItem;
use App\Models\OrderNote;
use App\Models\PlanningTask;
use App\Models\Product;
use App\Models\ShipmentProfile;
use App\Models\Tag;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\DemoRelationshipsSeeder;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DemoShowcaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_showcase_migrations_roll_back_and_re_apply_cleanly_on_sqlite(): void
    {
        $this->assertTrue(Schema::hasTable('teams'));
        $this->assertTrue(Schema::hasTable('customers'));
        $this->assertTrue(Schema::hasTable('products'));
        $this->assertTrue(Schema::hasTable('order_items'));
        $this->assertTrue(Schema::hasTable('invoices'));
        $this->assertTrue(Schema::hasTable('tags'));
        $this->assertTrue(Schema::hasTable('order_tag'));
        $this->assertTrue(Schema::hasTable('audit_logs'));
        $this->assertTrue(Schema::hasColumns('users', ['role', 'team_id']));
        $this->assertTrue(Schema::hasColumns('orders', [
            'team_id',
            'customer_id',
            'currency',
            'shipped_at',
            'notes',
            'metadata',
            'sort_order',
            'deleted_at',
        ]));

        $this->assertTrue(Schema::hasTable('tabula_user_preferences'));
        $this->assertTrue(Schema::hasTable('tabula_saved_views'));
        $this->assertTrue(Schema::hasTable('tabula_user_states'));
        $this->assertTrue(Schema::hasTable('tabula_shareable_snapshots'));
        $this->assertTrue(Schema::hasColumn('order_tag', 'role'));
        $this->assertTrue(Schema::hasTable('shipment_profiles'));
        $this->assertTrue(Schema::hasTable('account_managers'));
        $this->assertTrue(Schema::hasTable('order_attachments'));
        $this->assertTrue(Schema::hasTable('order_notes'));
        $this->assertTrue(Schema::hasTable('order_comments'));
        $this->assertTrue(Schema::hasTable('catalog_labels'));
        $this->assertTrue(Schema::hasTable('catalog_labelables'));
        $this->assertTrue(Schema::hasTable('catalog_categories'));
        $this->assertTrue(Schema::hasTable('catalog_subcategories'));
        $this->assertTrue(Schema::hasTable('catalog_category_product'));
        $this->assertTrue(Schema::hasTable('catalog_category_subcategory'));
        $this->assertTrue(Schema::hasTable('catalog_product_subcategory'));
        $this->assertTrue(Schema::hasTable('tabula_export_audits'));
        $this->assertTrue(Schema::hasTable('tabula_export_approvals'));
        $this->assertTrue(Schema::hasTable('tabula_export_quota_events'));
        $this->assertTrue(Schema::hasTable('tabula_approval_requests'));
        $this->assertTrue(Schema::hasTable('tabula_approval_steps'));
        $this->assertTrue(Schema::hasTable('tabula_scheduled_exports'));
        $this->assertTrue(Schema::hasTable('tabula_table_alerts'));
        $this->assertTrue(Schema::hasTable('tabula_alert_runs'));
        $this->assertTrue(Schema::hasTable('tabula_custom_fields'));
        $this->assertTrue(Schema::hasTable('tabula_formula_columns'));
        $this->assertTrue(Schema::hasTable('tabula_ai_prompt_templates'));
        $this->assertTrue(Schema::hasTable('tabula_ai_token_usage'));
        $this->assertTrue(Schema::hasTable('demo_planning_tasks'));
        $this->assertTrue(Schema::hasTable('tabula_change_history'));
        $this->assertTrue(Schema::hasTable('tabula_frozen_snapshots'));
        $this->assertTrue(Schema::hasTable('tabula_pii_reveal_audits'));
        $this->assertTrue(Schema::hasTable('tabula_comments'));
        $this->assertTrue(Schema::hasTable('tabula_comment_mentions'));
        $this->assertTrue(Schema::hasTable('tabula_comment_reads'));
        $this->assertTrue(Schema::hasTable('tabula_import_mapping_profiles'));
        $this->assertTrue(Schema::hasColumn('orders', 'documents'));

        // SQLite DDL inside RefreshDatabase transaction rollback test: ensure 8 FEAT-36..48 + 13 FEAT + 2 relationships + 4 tabula_* + 9 showcase migrations roll back and re-run.
        $this->artisan('migrate:rollback', ['--step' => 36])->assertExitCode(0);

        $this->assertFalse(Schema::hasColumn('orders', 'documents'));
        $this->assertFalse(Schema::hasTable('tabula_import_mapping_profiles'));
        $this->assertFalse(Schema::hasTable('tabula_comment_reads'));
        $this->assertFalse(Schema::hasTable('tabula_comment_mentions'));
        $this->assertFalse(Schema::hasTable('tabula_comments'));
        $this->assertFalse(Schema::hasTable('tabula_pii_reveal_audits'));
        $this->assertFalse(Schema::hasTable('tabula_frozen_snapshots'));
        $this->assertFalse(Schema::hasTable('tabula_change_history'));
        $this->assertFalse(Schema::hasTable('demo_planning_tasks'));
        $this->assertFalse(Schema::hasTable('tabula_ai_token_usage'));
        $this->assertFalse(Schema::hasTable('tabula_ai_prompt_templates'));
        $this->assertFalse(Schema::hasTable('tabula_formula_columns'));
        $this->assertFalse(Schema::hasTable('tabula_custom_fields'));
        $this->assertFalse(Schema::hasTable('tabula_alert_runs'));
        $this->assertFalse(Schema::hasTable('tabula_table_alerts'));
        $this->assertFalse(Schema::hasTable('tabula_scheduled_exports'));
        $this->assertFalse(Schema::hasTable('tabula_approval_steps'));
        $this->assertFalse(Schema::hasTable('tabula_approval_requests'));
        $this->assertFalse(Schema::hasTable('tabula_export_quota_events'));
        $this->assertFalse(Schema::hasTable('tabula_export_approvals'));
        $this->assertFalse(Schema::hasTable('tabula_export_audits'));
        $this->assertFalse(Schema::hasTable('catalog_product_subcategory'));
        $this->assertFalse(Schema::hasTable('catalog_category_subcategory'));
        $this->assertFalse(Schema::hasTable('catalog_category_product'));
        $this->assertFalse(Schema::hasTable('catalog_subcategories'));
        $this->assertFalse(Schema::hasTable('catalog_categories'));
        $this->assertFalse(Schema::hasTable('catalog_labelables'));
        $this->assertFalse(Schema::hasTable('catalog_labels'));
        $this->assertFalse(Schema::hasTable('order_comments'));
        $this->assertFalse(Schema::hasTable('order_notes'));
        $this->assertFalse(Schema::hasTable('order_attachments'));
        $this->assertFalse(Schema::hasTable('account_managers'));
        $this->assertFalse(Schema::hasTable('shipment_profiles'));
        $this->assertFalse(Schema::hasTable('tabula_shareable_snapshots'));
        $this->assertFalse(Schema::hasTable('tabula_user_states'));
        $this->assertFalse(Schema::hasTable('tabula_saved_views'));
        $this->assertFalse(Schema::hasTable('tabula_user_preferences'));
        $this->assertFalse(Schema::hasTable('audit_logs'));
        $this->assertFalse(Schema::hasTable('order_tag'));
        $this->assertFalse(Schema::hasTable('tags'));
        $this->assertFalse(Schema::hasTable('invoices'));
        $this->assertFalse(Schema::hasTable('order_items'));
        $this->assertFalse(Schema::hasTable('products'));
        $this->assertFalse(Schema::hasTable('customers'));
        $this->assertFalse(Schema::hasTable('teams'));
        $this->assertFalse(Schema::hasColumns('users', ['role', 'team_id']));
        $this->assertFalse(Schema::hasColumn('orders', 'team_id'));
        $this->assertFalse(Schema::hasColumn('orders', 'customer_id'));
        $this->assertFalse(Schema::hasColumn('orders', 'currency'));
        $this->assertFalse(Schema::hasColumn('orders', 'deleted_at'));
        $this->assertTrue(Schema::hasColumns('orders', [
            'id',
            'order_number',
            'customer_name',
            'customer_email',
            'category',
            'status',
            'items_count',
            'amount_cents',
            'ordered_at',
        ]));

        $this->artisan('migrate')->assertExitCode(0);

        $this->assertTrue(Schema::hasTable('audit_logs'));
        $this->assertTrue(Schema::hasTable('tabula_user_preferences'));
        $this->assertTrue(Schema::hasTable('tabula_saved_views'));
        $this->assertTrue(Schema::hasTable('tabula_user_states'));
        $this->assertTrue(Schema::hasTable('tabula_shareable_snapshots'));
        $this->assertTrue(Schema::hasColumn('orders', 'currency'));
        $this->assertTrue(Schema::hasColumn('order_tag', 'role'));
        $this->assertTrue(Schema::hasTable('shipment_profiles'));
        $this->assertTrue(Schema::hasTable('account_managers'));
        $this->assertTrue(Schema::hasTable('order_attachments'));
        $this->assertTrue(Schema::hasTable('order_notes'));
        $this->assertTrue(Schema::hasTable('order_comments'));
        $this->assertTrue(Schema::hasTable('catalog_labels'));
        $this->assertTrue(Schema::hasTable('catalog_labelables'));
        $this->assertTrue(Schema::hasTable('catalog_categories'));
        $this->assertTrue(Schema::hasTable('catalog_subcategories'));
        $this->assertTrue(Schema::hasTable('catalog_category_product'));
        $this->assertTrue(Schema::hasTable('catalog_category_subcategory'));
        $this->assertTrue(Schema::hasTable('catalog_product_subcategory'));
        $this->assertTrue(Schema::hasTable('tabula_export_audits'));
        $this->assertTrue(Schema::hasTable('tabula_export_approvals'));
        $this->assertTrue(Schema::hasTable('tabula_export_quota_events'));
        $this->assertTrue(Schema::hasTable('tabula_approval_requests'));
        $this->assertTrue(Schema::hasTable('tabula_approval_steps'));
        $this->assertTrue(Schema::hasTable('tabula_scheduled_exports'));
        $this->assertTrue(Schema::hasTable('tabula_table_alerts'));
        $this->assertTrue(Schema::hasTable('tabula_alert_runs'));
        $this->assertTrue(Schema::hasTable('tabula_custom_fields'));
        $this->assertTrue(Schema::hasTable('tabula_formula_columns'));
        $this->assertTrue(Schema::hasTable('tabula_ai_prompt_templates'));
        $this->assertTrue(Schema::hasTable('tabula_ai_token_usage'));
        $this->assertTrue(Schema::hasTable('demo_planning_tasks'));
        $this->assertTrue(Schema::hasTable('tabula_change_history'));
        $this->assertTrue(Schema::hasTable('tabula_frozen_snapshots'));
        $this->assertTrue(Schema::hasTable('tabula_pii_reveal_audits'));
        $this->assertTrue(Schema::hasTable('tabula_comments'));
        $this->assertTrue(Schema::hasTable('tabula_comment_mentions'));
        $this->assertTrue(Schema::hasTable('tabula_comment_reads'));
        $this->assertTrue(Schema::hasTable('tabula_import_mapping_profiles'));
        $this->assertTrue(Schema::hasColumn('orders', 'documents'));
    }

    public function test_factories_work_with_zero_arguments_and_models_wire_relationships(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create();
        $customer = Customer::factory()->create();
        $product = Product::factory()->create();
        $order = Order::factory()->create();
        $orderItem = OrderItem::factory()->create();
        $invoice = Invoice::factory()->create();
        $tag = Tag::factory()->create();
        $auditLog = AuditLog::factory()->create();

        $this->assertSame(UserRole::Viewer, $user->role);
        $this->assertNull($order->team_id);
        $this->assertNull($order->customer_id);
        $this->assertSame('USD', $order->currency);
        $this->assertSame(0, $order->sort_order);
        $this->assertNull(AuditLog::UPDATED_AT);

        $scopedOrder = Order::factory()->forCustomer($customer)->create();
        $scopedOrder->tags()->attach($tag->id);

        $this->assertSame($customer->team_id, $scopedOrder->team_id);
        $this->assertSame($customer->id, $scopedOrder->customer_id);
        $this->assertTrue($scopedOrder->tags->contains($tag));
        $this->assertTrue($customer->orders->contains($scopedOrder));
        $this->assertNotNull($team->id);
        $this->assertNotNull($product->id);
        $this->assertNotNull($orderItem->order);
        $this->assertNotNull($invoice->customer);
        $this->assertNull($auditLog->order_id);
    }

    public function test_demo_showcase_seeder_is_idempotent_and_meets_exact_counts_and_invariants(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        $this->seed(DemoShowcaseSeeder::class);

        $this->assertSame(4, Team::query()->count());
        $this->assertSame(3, User::query()->count());
        $this->assertSame(60, Customer::withTrashed()->count());
        $this->assertSame(56, Customer::query()->count());
        $this->assertSame(4, Customer::onlyTrashed()->count());
        $this->assertSame(40, Product::query()->count());
        $this->assertSame(250, Order::withTrashed()->count());
        $this->assertSame(238, Order::query()->count());
        $this->assertSame(12, Order::onlyTrashed()->count());
        $this->assertSame(750, OrderItem::query()->count());
        $this->assertSame(180, Invoice::query()->count());
        $this->assertSame(16, Tag::query()->count());
        $this->assertSame(300, AuditLog::query()->count());

        // Persona users
        $this->assertSame(UserRole::Admin, User::query()->where('email', 'admin@tabula.test')->firstOrFail()->role);
        $this->assertSame(UserRole::Manager, User::query()->where('email', 'manager@tabula.test')->firstOrFail()->role);
        $this->assertSame(UserRole::Viewer, User::query()->where('email', 'viewer@tabula.test')->firstOrFail()->role);

        // Customers invariants
        $this->assertSame(0, Customer::withTrashed()->whereNull('tax_id')->count());
        $this->assertSame(0, Customer::withTrashed()->whereNull('latitude')->count());
        $this->assertSame(0, Customer::withTrashed()->whereNull('longitude')->count());
        $this->assertGreaterThan(0, Customer::withTrashed()->whereNull('avatar_url')->count());
        $this->assertGreaterThan(0, Customer::withTrashed()->whereNotNull('avatar_url')->count());

        // Products contiguous sort_order 1..40
        $this->assertSame(range(1, 40), Product::query()->orderBy('sort_order')->pluck('sort_order')->all());

        // Orders invariants
        foreach (OrderStatus::cases() as $status) {
            $this->assertGreaterThan(0, Order::query()->where('status', $status)->count());
        }

        foreach (OrderCategory::cases() as $category) {
            $this->assertGreaterThan(0, Order::query()->where('category', $category)->count());
        }

        foreach (['USD', 'EUR', 'JPY', 'KWD'] as $currency) {
            $this->assertGreaterThan(0, Order::query()->where('currency', $currency)->count());
        }

        $this->assertGreaterThan(0, Order::query()->whereNull('shipped_at')->count());
        $this->assertGreaterThan(0, Order::query()->whereNotNull('shipped_at')->count());
        $this->assertGreaterThan(0, Order::query()->whereNull('notes')->count());
        $this->assertGreaterThan(0, Order::query()->whereNotNull('notes')->count());
        $this->assertSame(range(1, 250), Order::withTrashed()->orderBy('sort_order')->pluck('sort_order')->all());

        $orders = Order::withTrashed()->with(['customer', 'items', 'tags'])->get();
        $zeroTagCount = 0;
        $fourTagCount = 0;

        foreach ($orders as $order) {
            $this->assertNotNull($order->customer);
            $this->assertSame($order->customer->team_id, $order->team_id);

            if (! $order->trashed()) {
                $this->assertFalse($order->customer->trashed());
            }

            $this->assertIsArray($order->metadata);
            $this->assertArrayHasKey('priority_tier', $order->metadata);
            $this->assertArrayHasKey('channel', $order->metadata);
            $this->assertArrayHasKey('warehouse', $order->metadata);

            $lineCount = $order->items->count();
            $this->assertGreaterThanOrEqual(2, $lineCount);
            $this->assertLessThanOrEqual(4, $lineCount);

            $computedItemsCount = $order->items->sum('quantity');
            $computedAmountCents = $order->items->sum(
                static fn (OrderItem $item): int => $item->quantity * $item->unit_price_cents,
            );
            $this->assertSame($computedItemsCount, $order->items_count);
            $this->assertSame($computedAmountCents, $order->amount_cents);

            $tagCount = $order->tags->count();
            if ($tagCount === 0) {
                $zeroTagCount++;
            }
            if ($tagCount === 4) {
                $fourTagCount++;
            }
        }

        $this->assertGreaterThan(0, $zeroTagCount);
        $this->assertGreaterThan(0, $fourTagCount);

        // Invoices invariants
        $this->assertSame(180, Invoice::query()->distinct('order_id')->count('order_id'));
        foreach (InvoiceStatus::cases() as $invoiceStatus) {
            $this->assertGreaterThan(0, Invoice::query()->where('status', $invoiceStatus)->count());
        }
        $this->assertSame(
            0,
            Invoice::query()->where('status', InvoiceStatus::Paid)->whereNull('paid_at')->count(),
        );
        $this->assertSame(
            0,
            Invoice::query()->where('status', '!=', InvoiceStatus::Paid)->whereNotNull('paid_at')->count(),
        );

        // Audit logs include nullable order_id and user_id entries
        $this->assertGreaterThan(0, AuditLog::query()->whereNull('order_id')->count());
        $this->assertGreaterThan(0, AuditLog::query()->whereNull('user_id')->count());
        $this->assertGreaterThan(0, AuditLog::query()->whereNotNull('order_id')->whereNotNull('user_id')->count());

        // Relationships showcase invariants
        $this->assertSame(60, AccountManager::query()->count());
        $this->assertSame(175, ShipmentProfile::query()->count());
        $this->assertSame(175, OrderAttachment::query()->count());
        $this->assertSame(60, OrderNote::query()->count());
        $this->assertSame(30, OrderNote::query()->where('notable_type', Order::class)->count());
        $this->assertSame(30, OrderNote::query()->where('notable_type', Customer::class)->count());
        $this->assertSame(499, OrderComment::query()->count());
        $this->assertSame(6, CatalogLabel::query()->count());
        $this->assertSame(4, CatalogCategory::query()->count());
        $this->assertSame(12, CatalogSubcategory::query()->count());
        $this->assertSame(0, DB::table('order_tag')->whereNull('role')->count());
        $this->assertSame(0, Product::query()->doesntHave('categories')->count());
        $this->assertSame(0, Product::query()->doesntHave('subcategories')->count());

        $seededProducts = Product::query()->with(['categories.subcategories', 'subcategories'])->orderBy('id')->get();
        $hasSingleSub = false;
        $hasOverflowSub = false;

        foreach ($seededProducts as $seededProduct) {
            $allowedSubIds = $seededProduct->categories
                ->flatMap(static fn (CatalogCategory $cat) => $cat->subcategories->pluck('id'))
                ->unique()
                ->all();

            foreach ($seededProduct->subcategories as $sub) {
                $this->assertContains($sub->id, $allowedSubIds);
            }

            $subCount = $seededProduct->subcategories->count();

            if ($subCount === 1) {
                $hasSingleSub = true;
            }

            if ($subCount >= 3) {
                $hasOverflowSub = true;
            }
        }

        $this->assertTrue($hasSingleSub);
        $this->assertTrue($hasOverflowSub);

        // Re-running DemoRelationshipsSeeder repopulates empty product subcategories independently of existing categories
        DB::table('catalog_product_subcategory')->delete();
        $this->seed(DemoRelationshipsSeeder::class);
        $this->assertSame(0, Product::query()->doesntHave('subcategories')->count());

        // FEAT-01..35 DemoPlanningAndGovernanceSeeder exact counts & relational invariants
        $this->assertSame(24, PlanningTask::query()->count());
        $this->assertSame(4, PlanningTask::query()->whereNull('parent_id')->count());
        $this->assertSame(2, PlanningTask::query()->where('is_milestone', true)->count());

        $allTasks = PlanningTask::query()->get()->keyBy('id');
        foreach ($allTasks as $task) {
            if ($task->parent_id !== null) {
                $this->assertNotSame($task->id, $task->parent_id);
                $this->assertTrue($allTasks->has($task->parent_id));
            }
            if ($task->depends_on_id !== null) {
                $this->assertNotSame($task->id, $task->depends_on_id);
                $this->assertTrue($allTasks->has($task->depends_on_id));
            }
            $this->assertNotNull($task->team_id);
            $this->assertNotNull($task->assignee_id);
            $this->assertNotNull($task->starts_at);
            $this->assertNotNull($task->ends_at);
            $this->assertLessThanOrEqual($task->ends_at->getTimestamp(), $task->starts_at->getTimestamp());
            if ($task->is_milestone) {
                $this->assertSame($task->starts_at->format('Y-m-d H:i:s'), $task->ends_at->format('Y-m-d H:i:s'));
            }
        }

        $this->assertSame(4, DB::table('tabula_export_audits')->count());
        $this->assertSame(2, DB::table('tabula_export_approvals')->count());
        $this->assertSame(2, DB::table('tabula_export_quota_events')->count());
        $this->assertSame(6, DB::table('tabula_approval_requests')->count());
        $this->assertSame(5, DB::table('tabula_approval_steps')->count());
        $this->assertSame(2, DB::table('tabula_scheduled_exports')->count());
        $this->assertSame(2, DB::table('tabula_table_alerts')->count());
        $this->assertSame(4, DB::table('tabula_alert_runs')->count());
        $this->assertSame(3, DB::table('tabula_custom_fields')->count());
        $this->assertSame(2, DB::table('tabula_formula_columns')->where('table_name', 'automation_schema_orders')->count());
        $this->assertSame(2, DB::table('tabula_formula_columns')->where('table_name', 'ai_assistant_showcase')->count());
        $this->assertSame(4, DB::table('tabula_ai_prompt_templates')->count());
        $this->assertSame(4, DB::table('tabula_ai_token_usage')->count());

        // FEAT-36..48 DemoAuditAnalyticsSeeder exact counts & invariants
        $this->assertSame(6, DB::table('tabula_change_history')->where('table_name', 'audit_collab_orders')->count());
        $this->assertSame(2, DB::table('tabula_frozen_snapshots')->where('table_name', 'audit_collab_orders')->count());
        $this->assertSame(3, DB::table('tabula_pii_reveal_audits')->where('table_name', 'audit_collab_orders')->count());
        $this->assertSame(5, DB::table('tabula_comments')->where('table_name', 'audit_collab_orders')->count());
        $this->assertSame(2, DB::table('tabula_comment_mentions')->where('table_name', 'audit_collab_orders')->count());
        $this->assertSame(2, DB::table('tabula_comment_reads')->where('table_name', 'audit_collab_orders')->count());
        $this->assertSame(2, DB::table('tabula_import_mapping_profiles')->where('table_name', 'analytics_ingestion_orders')->count());

        $docOrders = Order::query()->whereNotNull('documents')->get();
        $this->assertSame(6, $docOrders->count());
        $this->assertSame(8, $docOrders->sum(static fn (Order $o): int => count($o->documents ?? [])));
    }

    public function test_demo_showcase_seeder_is_deterministic_across_fresh_database_runs(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $firstSnapshot = [
            'customers' => Customer::withTrashed()->orderBy('email')->pluck('name', 'email')->all(),
            'orders' => Order::withTrashed()->orderBy('order_number')->get(['order_number', 'currency', 'amount_cents', 'items_count', 'shipped_at', 'notes', 'metadata'])->toArray(),
            'items' => OrderItem::query()->orderBy('sku')->orderBy('quantity')->orderBy('currency')->orderBy('unit_price_cents')->get(['sku', 'name', 'quantity', 'unit_price_cents', 'currency'])->toArray(),
            'audit_events' => AuditLog::query()->orderBy('created_at')->orderBy('event')->get(['event', 'actor_name', 'description'])->toArray(),
            'shipments' => ShipmentProfile::query()->orderBy('tracking_code')->get(['tracking_code', 'carrier', 'signature_required'])->toArray(),
            'attachments' => OrderAttachment::query()->orderBy('label')->get(['label', 'url', 'is_public'])->toArray(),
            'notes' => OrderNote::query()->orderBy('title')->get(['title', 'notable_type', 'body'])->toArray(),
            'labels' => CatalogLabel::query()->orderBy('slug')->pluck('name', 'slug')->all(),
            'categories' => CatalogCategory::query()->orderBy('slug')->pluck('name', 'slug')->all(),
            'product_subcategories' => Product::query()->with('subcategories')->orderBy('sku')->get()->mapWithKeys(
                static fn (Product $p): array => [$p->sku => $p->subcategories->pluck('slug')->sort()->values()->all()],
            )->all(),
            'planning_tasks' => PlanningTask::query()->orderBy('wbs_code')->get(['wbs_code', 'title', 'phase', 'status', 'is_milestone', 'estimated_hours', 'budget_cents'])->toArray(),
            'custom_fields' => DB::table('tabula_custom_fields')->orderBy('key')->pluck('label', 'key')->all(),
            'formulas' => DB::table('tabula_formula_columns')->orderBy('table_name')->orderBy('key')->pluck('expression', 'key')->all(),
            'ai_prompts' => DB::table('tabula_ai_prompt_templates')->orderBy('id')->pluck('template', 'title')->all(),
            'change_history' => DB::table('tabula_change_history')->orderBy('id')->get(['id', 'event', 'reason', 'changed_fields'])->map(static fn (object $r): array => (array) $r)->all(),
            'frozen_snapshots' => DB::table('tabula_frozen_snapshots')->orderBy('id')->get(['id', 'period_label', 'status', 'row_count', 'masked_mode'])->map(static fn (object $r): array => (array) $r)->all(),
            'pii_audits' => DB::table('tabula_pii_reveal_audits')->orderBy('id')->get(['id', 'event_type', 'outcome', 'reason_code'])->map(static fn (object $r): array => (array) $r)->all(),
            'comments' => DB::table('tabula_comments')->orderBy('id')->get(['id', 'column_key', 'body', 'is_resolved'])->map(static fn (object $r): array => (array) $r)->all(),
            'import_profiles' => DB::table('tabula_import_mapping_profiles')->orderBy('id')->get(['id', 'name', 'visibility', 'match_mode'])->map(static fn (object $r): array => (array) $r)->all(),
            'order_documents' => Order::query()->whereNotNull('documents')->orderBy('order_number')->get(['order_number', 'documents'])->mapWithKeys(
                static fn (Order $o): array => [
                    $o->order_number => array_map(
                        static fn (array $doc): array => array_diff_key($doc, ['uploaded_by' => true]),
                        $o->documents ?? [],
                    ),
                ],
            )->all(),
        ];

        DB::table('tabula_import_mapping_profiles')->delete();
        DB::table('tabula_comment_reads')->delete();
        DB::table('tabula_comment_mentions')->delete();
        DB::table('tabula_comments')->delete();
        DB::table('tabula_pii_reveal_audits')->delete();
        DB::table('tabula_frozen_snapshots')->delete();
        DB::table('tabula_change_history')->delete();
        DB::table('tabula_ai_token_usage')->delete();
        DB::table('tabula_ai_prompt_templates')->delete();
        DB::table('tabula_formula_columns')->delete();
        DB::table('tabula_custom_fields')->delete();
        DB::table('tabula_alert_runs')->delete();
        DB::table('tabula_table_alerts')->delete();
        DB::table('tabula_scheduled_exports')->delete();
        DB::table('tabula_approval_steps')->delete();
        DB::table('tabula_approval_requests')->delete();
        DB::table('tabula_export_quota_events')->delete();
        DB::table('tabula_export_approvals')->delete();
        DB::table('tabula_export_audits')->delete();
        PlanningTask::query()->delete();
        DB::table('catalog_product_subcategory')->delete();
        DB::table('catalog_category_product')->delete();
        DB::table('catalog_category_subcategory')->delete();
        CatalogSubcategory::query()->delete();
        CatalogCategory::query()->delete();
        DB::table('catalog_labelables')->delete();
        CatalogLabel::query()->delete();
        OrderComment::query()->delete();
        OrderNote::query()->delete();
        OrderAttachment::query()->delete();
        AccountManager::query()->delete();
        ShipmentProfile::query()->delete();
        AuditLog::query()->delete();
        DB::table('order_tag')->delete();
        Tag::query()->delete();
        Invoice::query()->delete();
        OrderItem::query()->delete();
        Order::withTrashed()->forceDelete();
        Product::query()->delete();
        Customer::withTrashed()->forceDelete();
        User::query()->delete();
        Team::query()->delete();

        $this->seed(DemoShowcaseSeeder::class);

        $secondSnapshot = [
            'customers' => Customer::withTrashed()->orderBy('email')->pluck('name', 'email')->all(),
            'orders' => Order::withTrashed()->orderBy('order_number')->get(['order_number', 'currency', 'amount_cents', 'items_count', 'shipped_at', 'notes', 'metadata'])->toArray(),
            'items' => OrderItem::query()->orderBy('sku')->orderBy('quantity')->orderBy('currency')->orderBy('unit_price_cents')->get(['sku', 'name', 'quantity', 'unit_price_cents', 'currency'])->toArray(),
            'audit_events' => AuditLog::query()->orderBy('created_at')->orderBy('event')->get(['event', 'actor_name', 'description'])->toArray(),
            'shipments' => ShipmentProfile::query()->orderBy('tracking_code')->get(['tracking_code', 'carrier', 'signature_required'])->toArray(),
            'attachments' => OrderAttachment::query()->orderBy('label')->get(['label', 'url', 'is_public'])->toArray(),
            'notes' => OrderNote::query()->orderBy('title')->get(['title', 'notable_type', 'body'])->toArray(),
            'labels' => CatalogLabel::query()->orderBy('slug')->pluck('name', 'slug')->all(),
            'categories' => CatalogCategory::query()->orderBy('slug')->pluck('name', 'slug')->all(),
            'product_subcategories' => Product::query()->with('subcategories')->orderBy('sku')->get()->mapWithKeys(
                static fn (Product $p): array => [$p->sku => $p->subcategories->pluck('slug')->sort()->values()->all()],
            )->all(),
            'planning_tasks' => PlanningTask::query()->orderBy('wbs_code')->get(['wbs_code', 'title', 'phase', 'status', 'is_milestone', 'estimated_hours', 'budget_cents'])->toArray(),
            'custom_fields' => DB::table('tabula_custom_fields')->orderBy('key')->pluck('label', 'key')->all(),
            'formulas' => DB::table('tabula_formula_columns')->orderBy('table_name')->orderBy('key')->pluck('expression', 'key')->all(),
            'ai_prompts' => DB::table('tabula_ai_prompt_templates')->orderBy('id')->pluck('template', 'title')->all(),
            'change_history' => DB::table('tabula_change_history')->orderBy('id')->get(['id', 'event', 'reason', 'changed_fields'])->map(static fn (object $r): array => (array) $r)->all(),
            'frozen_snapshots' => DB::table('tabula_frozen_snapshots')->orderBy('id')->get(['id', 'period_label', 'status', 'row_count', 'masked_mode'])->map(static fn (object $r): array => (array) $r)->all(),
            'pii_audits' => DB::table('tabula_pii_reveal_audits')->orderBy('id')->get(['id', 'event_type', 'outcome', 'reason_code'])->map(static fn (object $r): array => (array) $r)->all(),
            'comments' => DB::table('tabula_comments')->orderBy('id')->get(['id', 'column_key', 'body', 'is_resolved'])->map(static fn (object $r): array => (array) $r)->all(),
            'import_profiles' => DB::table('tabula_import_mapping_profiles')->orderBy('id')->get(['id', 'name', 'visibility', 'match_mode'])->map(static fn (object $r): array => (array) $r)->all(),
            'order_documents' => Order::query()->whereNotNull('documents')->orderBy('order_number')->get(['order_number', 'documents'])->mapWithKeys(
                static fn (Order $o): array => [
                    $o->order_number => array_map(
                        static fn (array $doc): array => array_diff_key($doc, ['uploaded_by' => true]),
                        $o->documents ?? [],
                    ),
                ],
            )->all(),
        ];

        $this->assertSame($firstSnapshot, $secondSnapshot);
    }
}
