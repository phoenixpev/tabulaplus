<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ActionResult;
use Tabula\Actions\RowAction;
use Tabula\Actions\SelectionConfig;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Enums\DateBucket;
use Tabula\Enums\FullTextDisplay;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\Modes\TimelineView;

final class UxPolishHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        Schema::create('ux_order_profiles', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->integer('score')->default(0);
            $table->integer('budget_cents')->default(0);
            $table->date('follow_up_at')->nullable();
            $table->boolean('is_verified')->default(false);
            $table->boolean('is_flagged')->default(false);
            $table->timestamps();
        });
    }

    public function test_ellipsis_row_actions_menu_url_history_pin_selected_and_truncated_text_over_http_and_embed(): void
    {
        $order = Order::create([
            'order_number' => 'ORD-UX-1',
            'status' => 'pending',
            'notes' => str_repeat('Long order note segment. ', 5),
        ]);

        Route::table('/ux-menu-orders', UxMenuAndConfigTable::class)->name('ux.menu.orders');
        Route::table('/ux-button-menu-orders', UxButtonMenuConfigTable::class)->name('ux.button_menu.orders');
        Route::table('/ux-default-orders', UxDefaultConfigTable::class)->name('ux.default.orders');
        Route::table('/ux-empty-menu-orders', UxAllUnauthorizedMenuTable::class)->name('ux.empty_menu.orders');

        // 1. Custom UX config over GET JSON
        $res = $this->getJson('/ux-menu-orders')->assertOk();
        $res->assertJsonPath('schema.url_history_mode', 'push')
            ->assertJsonPath('schema.selection.pin_selected_rows', false)
            ->assertJsonPath('schema.row_actions_menu', [
                'enabled' => true,
                'label' => 'More Actions',
                'trigger_style' => 'ellipsis',
            ]);

        $rowActions = $res->json('schema.row_actions');
        $this->assertCount(1, $rowActions);
        $this->assertSame('group', $rowActions[0]['type']);
        $this->assertSame('row_actions_menu', $rowActions[0]['key']);
        $this->assertSame('More Actions', $rowActions[0]['label']);
        $this->assertSame('ellipsis', $rowActions[0]['trigger_style']);
        $this->assertTrue($rowActions[0]['icon_only']);
        $this->assertSame(['inspect', 'nested_a'], array_column($rowActions[0]['actions'], 'key'));
        $this->assertSame(['inspect', 'nested_a'], $res->json('data.0._actions'));

        $notesCol = collect($res->json('schema.columns'))->firstWhere('key', 'notes');
        $this->assertSame([
            'monospace' => false,
            'copyable' => false,
            'empty_text' => '—',
            'max_length' => 30,
            'show_tooltip' => true,
            'tooltip' => true,
            'expandable' => false,
            'info_button' => true,
            'full_text_display' => 'modal',
            'modal_title' => 'Order Notes',
        ], $notesCol['component']['props']);

        // 1b. Button-style row actions menu emits trigger_style='button' and icon_only=false
        $buttonRes = $this->getJson('/ux-button-menu-orders')->assertOk();
        $buttonRes->assertJsonPath('schema.row_actions_menu', [
            'enabled' => true,
            'label' => 'Row Actions',
            'trigger_style' => 'button',
        ]);
        $this->assertSame('button', $buttonRes->json('schema.row_actions.0.trigger_style'));
        $this->assertFalse($buttonRes->json('schema.row_actions.0.icon_only'));

        // 2. Defaults table emits defaults from config/tabula.php & null selection fallback
        $defaultRes = $this->getJson('/ux-default-orders')->assertOk();
        $defaultRes->assertJsonPath('schema.url_history_mode', 'replace')
            ->assertJsonPath('schema.selection.pin_selected_rows', true)
            ->assertJsonPath('schema.row_actions_menu', [
                'enabled' => false,
                'label' => null,
                'trigger_style' => 'ellipsis',
            ]);

        // 3. When all row actions are unauthorized, schema.row_actions stays empty (never wraps an empty group)
        $emptyMenuRes = $this->getJson('/ux-empty-menu-orders')->assertOk();
        $this->assertSame([], $emptyMenuRes->json('schema.row_actions'));
        $this->assertTrue($emptyMenuRes->json('schema.row_actions_menu.enabled'));

        // 4. Signed embed strips row_actions, resets row_actions_menu, and resets selection.pin_selected_rows
        $signedUrl = UxMenuAndConfigTable::signedEmbedUrl(ttlMinutes: 15);
        $embedRes = $this->getJson($signedUrl)->assertOk();
        $this->assertSame([], $embedRes->json('schema.row_actions'));
        $this->assertSame([
            'enabled' => false,
            'label' => null,
            'trigger_style' => 'ellipsis',
        ], $embedRes->json('schema.row_actions_menu'));
        $this->assertFalse($embedRes->json('schema.selection.pin_selected_rows'));
    }

    public function test_all_seven_editable_cells_batch_save_custom_save_using_null_relation_and_constrained_eager_load(): void
    {
        $acme = Customer::create(['name' => 'Acme Corp', 'email' => 'ops@acme.test', 'country' => 'US']);
        $beta = Customer::create(['name' => 'Beta LLC', 'email' => 'ops@beta.test', 'country' => 'UK']);

        $o1 = Order::create([
            'customer_id' => $acme->id,
            'order_number' => 'ORD-E1',
            'status' => 'pending',
        ]);
        UxOrderProfile::create([
            'order_id' => $o1->id,
            'score' => 10,
            'budget_cents' => 1500,
            'follow_up_at' => '2026-12-01',
            'is_verified' => false,
            'is_flagged' => false,
        ]);

        $o2 = Order::create([
            'customer_id' => $beta->id,
            'order_number' => 'ORD-E2',
            'status' => 'pending',
        ]);
        UxOrderProfile::create([
            'order_id' => $o2->id,
            'score' => 20,
            'budget_cents' => 2500,
            'follow_up_at' => '2026-12-02',
            'is_verified' => false,
            'is_flagged' => false,
        ]);

        $orphan = Order::create([
            'customer_id' => null,
            'order_number' => 'ORD-ORPHAN',
            'status' => 'pending',
        ]);

        Route::table('/ux-editable-rel', UxSevenEditableCellsRelationTable::class)->name('ux.editable.rel');
        Route::table('/ux-constrained-rel', UxConstrainedRelationTable::class)->name('ux.constrained.rel');
        Route::table('/ux-multi-hop-rel', UxMultiHopItemsTable::class)->name('ux.multi_hop.rel');

        $list = $this->getJson('/ux-editable-rel')->assertOk()->json('data');
        $row1 = collect($list)->firstWhere('cells.order_number', 'ORD-E1');
        $row2 = collect($list)->firstWhere('cells.order_number', 'ORD-E2');
        $rowOrphan = collect($list)->firstWhere('cells.order_number', 'ORD-ORPHAN');

        $this->assertNotNull($row1);
        $this->assertSame('Acme Corp', $row1['cells']['customer_name']);

        // 1. EditableTextCell with allowRelationSave() updates BelongsTo customer.name and reloads relation
        $res1 = $this->postJson('/ux-editable-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'customer_name',
            'interaction' => 'update',
            'payload' => ['value' => 'Acme Renamed'],
        ])->assertOk();
        $res1->assertJsonPath('row.cells.customer_name', 'Acme Renamed');
        $this->assertSame('Acme Renamed', $acme->fresh()->name);

        // 2. SelectCell with allowRelationSave() updates BelongsTo customer.country
        $this->postJson('/ux-editable-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'customer_country',
            'interaction' => 'update',
            'payload' => ['value' => 'CA'],
        ])->assertOk()->assertJsonPath('row.cells.customer_country', 'CA');
        $this->assertSame('CA', $acme->fresh()->country);

        // 3. EditableNumberCell, EditableMoneyCell, EditableDateCell, ToggleCell, CheckboxCell on HasOne profile
        $this->postJson('/ux-editable-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'profile_score',
            'interaction' => 'update',
            'payload' => ['value' => 95],
        ])->assertOk()->assertJsonPath('row.cells.profile_score', 95);

        $this->postJson('/ux-editable-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'profile_budget',
            'interaction' => 'update',
            'payload' => ['value' => 4200],
        ])->assertOk()->assertJsonPath('row.cells.profile_budget', 4200);

        $this->postJson('/ux-editable-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'profile_follow_up',
            'interaction' => 'update',
            'payload' => ['value' => '2026-12-20'],
        ])->assertOk()->assertJsonPath('row.cells.profile_follow_up', '2026-12-20 00:00:00');

        $this->postJson('/ux-editable-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'profile_verified',
            'interaction' => 'toggle',
            'payload' => ['value' => true],
        ])->assertOk()->assertJsonPath('row.cells.profile_verified', true);

        $this->postJson('/ux-editable-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'profile_flagged',
            'interaction' => 'toggle',
            'payload' => ['value' => true],
        ])->assertOk()->assertJsonPath('row.cells.profile_flagged', true);

        $profile1 = UxOrderProfile::query()->where('order_id', $o1->id)->firstOrFail();
        $this->assertSame(95, $profile1->score);
        $this->assertSame(4200, $profile1->budget_cents);
        $this->assertSame('2026-12-20 00:00:00', $profile1->follow_up_at);
        $this->assertTrue((bool) $profile1->is_verified);
        $this->assertTrue((bool) $profile1->is_flagged);

        // 4. Custom saveUsing() reloads dot-relation field in returned HTTP JSON row
        $this->postJson('/ux-editable-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'customer_email',
            'interaction' => 'update',
            'payload' => ['value' => 'reloaded@acme.test'],
        ])->assertOk()->assertJsonPath('row.cells.customer_email', 'reloaded@acme.test');

        // 5. Batch component interaction atomically saves related models & reloads updated_rows
        $batchRes = $this->postJson('/ux-editable-rel/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $row1['_key'],
                    'column' => 'customer_name',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Acme Batch'],
                ],
                [
                    'row_key' => $row2['_key'],
                    'column' => 'customer_name',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Beta Batch'],
                ],
            ],
        ])->assertOk();
        $batchRes->assertJsonPath('count', 2)
            ->assertJsonPath('updated_rows.0.cells.customer_name', 'Acme Batch')
            ->assertJsonPath('updated_rows.1.cells.customer_name', 'Beta Batch');

        // 6. Null related model aborts with 422 errors.value
        $this->postJson('/ux-editable-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowOrphan['_key'],
            'column' => 'customer_name',
            'interaction' => 'update',
            'payload' => ['value' => 'Should Fail'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['value']);

        // 7. Multi-hop dot relation (order.customer.name) works end-to-end
        $item = OrderItem::create(['order_id' => $o2->id, 'sku' => 'SKU-2', 'qty' => 3]);
        $itemRow = $this->getJson('/ux-multi-hop-rel')->assertOk()->json('data.0');
        $this->postJson('/ux-multi-hop-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $itemRow['_key'],
            'column' => 'order_customer_name',
            'interaction' => 'update',
            'payload' => ['value' => 'Beta MultiHop'],
        ])->assertOk()->assertJsonPath('row.cells.order_customer_name', 'Beta MultiHop');
        $this->assertSame('Beta MultiHop', $beta->fresh()->name);

        // 8. Constrained eager load ('customer:id,name') is preserved (email stays omitted on column closure)
        $constRow = $this->getJson('/ux-constrained-rel')->assertOk()->json('data.0');
        $this->assertNull($constRow['cells']['customer_email_unloaded']);
        $this->postJson('/ux-constrained-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $constRow['_key'],
            'column' => 'customer_name',
            'interaction' => 'update',
            'payload' => ['value' => 'Constrained Save'],
        ])->assertOk()
            ->assertJsonPath('row.cells.customer_name', 'Constrained Save')
            ->assertJsonPath('row.cells.customer_email_unloaded', null);
    }

    public function test_editable_related_data_enforces_related_model_policy_before_version_and_respects_overrides(): void
    {
        Gate::policy(Order::class, UxHttpOrderPolicy::class);
        Gate::policy(Customer::class, UxHttpCustomerPolicy::class);

        $openCustomer = Customer::create(['name' => 'Open Cust', 'email' => 'open@test.dev', 'country' => 'US']);
        $lockedCustomer = Customer::create(['name' => 'Locked Cust', 'email' => 'locked@test.dev', 'country' => 'US']);

        $openOrder = Order::create([
            'customer_id' => $openCustomer->id,
            'order_number' => 'ORD-POL-OPEN',
            'status' => 'pending',
        ]);
        $lockedCustOrder = Order::create([
            'customer_id' => $lockedCustomer->id,
            'order_number' => 'ORD-POL-LC',
            'status' => 'pending',
        ]);
        $lockedOrder = Order::create([
            'customer_id' => $openCustomer->id,
            'order_number' => 'ORD-POL-LO',
            'status' => 'locked_order',
        ]);
        $orphanOrder = Order::create([
            'customer_id' => null,
            'order_number' => 'ORD-POL-ORPHAN',
            'status' => 'pending',
        ]);

        Route::table('/ux-policy-rel', UxPolicyRelationTable::class)->name('ux.policy.rel');
        Route::table('/ux-gate-null-policy-rel', UxGateOnlyPolicyRelationTable::class)->name('ux.gate_policy.rel');

        $editor = new GenericUser(['id' => 10, 'role' => 'editor']);
        $viewer = new GenericUser(['id' => 11, 'role' => 'viewer']);
        $this->actingAs($editor);

        $rows = $this->getJson('/ux-policy-rel')->assertOk()->json('data');
        $rowOpen = collect($rows)->firstWhere('cells.order_number', 'ORD-POL-OPEN');
        $rowLockedCust = collect($rows)->firstWhere('cells.order_number', 'ORD-POL-LC');
        $rowLockedOrder = collect($rows)->firstWhere('cells.order_number', 'ORD-POL-LO');
        $rowOrphan = collect($rows)->firstWhere('cells.order_number', 'ORD-POL-ORPHAN');

        // 1. CustomerPolicy denial returns 403 BEFORE 409 stale version check (even with stale _version)
        $this->postJson('/ux-policy-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowLockedCust['_key'],
            'column' => 'customer_name',
            'interaction' => 'update',
            'version' => 'stale-version',
            'payload' => ['value' => 'Tamper'],
        ])->assertStatus(403);
        $this->assertSame('Locked Cust', $lockedCustomer->fresh()->name);

        // 2. OrderPolicy denial returns 403 even when CustomerPolicy allows update
        $this->postJson('/ux-policy-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowLockedOrder['_key'],
            'column' => 'customer_name',
            'interaction' => 'update',
            'version' => 'stale-version',
            'payload' => ['value' => 'Tamper'],
        ])->assertStatus(403);

        // 3. Allowed editor succeeds on both Order & Customer policies (no TypeError on strictly typed policies!)
        $this->postJson('/ux-policy-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowOpen['_key'],
            'column' => 'customer_name',
            'interaction' => 'update',
            'version' => $rowOpen['_version'],
            'payload' => ['value' => 'Policy Updated'],
        ])->assertOk()->assertJsonPath('row.cells.customer_name', 'Policy Updated');

        // 4. Null related model when root OrderPolicy passes hits Step 6 (409 on stale version), then Step 8 (422 on current version)
        $this->postJson('/ux-policy-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowOrphan['_key'],
            'column' => 'customer_name',
            'interaction' => 'update',
            'version' => 'stale-version',
            'payload' => ['value' => 'No Relation'],
        ])->assertStatus(409);

        $this->postJson('/ux-policy-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowOrphan['_key'],
            'column' => 'customer_name',
            'interaction' => 'update',
            'version' => $rowOrphan['_version'],
            'payload' => ['value' => 'No Relation'],
        ])->assertStatus(422)->assertJsonValidationErrors(['value']);

        // 5. Explicit ->authorize() closure on cell overrides policy denial (and policy allowance)
        $this->postJson('/ux-policy-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowLockedCust['_key'],
            'column' => 'override_allow_country',
            'interaction' => 'update',
            'payload' => ['value' => 'DE'],
        ])->assertOk()->assertJsonPath('row.cells.override_allow_country', 'DE');

        $this->postJson('/ux-policy-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowOpen['_key'],
            'column' => 'override_deny_country',
            'interaction' => 'update',
            'payload' => ['value' => 'FR'],
        ])->assertStatus(403);

        // 6. usePolicy(null) Gate-resolved model policy works on related Customer too (viewer denied)
        $gateRows = $this->actingAs($editor)->getJson('/ux-gate-null-policy-rel')->assertOk()->json('data');
        $gateOpen = collect($gateRows)->firstWhere('cells.order_number', 'ORD-POL-OPEN');

        $this->actingAs($viewer)->postJson('/ux-gate-null-policy-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $gateOpen['_key'],
            'column' => 'customer_name',
            'interaction' => 'update',
            'payload' => ['value' => 'Viewer Blocked'],
        ])->assertStatus(403);
    }

    public function test_untyped_order_policy_cannot_bypass_customer_policy_or_missing_customer_policy_and_missing_root_update_fails_closed(): void
    {
        Schema::table('customers', static function (Blueprint $table): void {
            $table->string('company')->nullable();
        });

        $customer = Customer::create([
            'name' => 'Acme Contact',
            'email' => 'ops@acme.test',
            'country' => 'US',
            'company' => 'Original Co',
        ]);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'ORD-UNTYPED-1',
            'status' => 'pending',
        ]);
        Order::create([
            'customer_id' => null,
            'order_number' => 'ORD-NOUPDATE-ORPHAN',
            'status' => 'pending',
        ]);

        Route::table('/ux-untyped-policy-rel', UxUntypedOrderPolicyRelationTable::class)->name('ux.untyped_policy.rel');
        Route::table('/ux-no-update-policy-rel', UxNoUpdateOrderPolicyRelationTable::class)->name('ux.no_update_policy.rel');

        $editor = new GenericUser(['id' => 20, 'role' => 'editor']);
        $this->actingAs($editor);

        // 1. Without CustomerPolicy registered, untyped OrderPolicy::update($user, $order) MUST fail closed (403) on customer.company
        $rows = $this->getJson('/ux-untyped-policy-rel')->assertOk()->json('data');
        $rowOrder = collect($rows)->firstWhere('cells.order_number', 'ORD-UNTYPED-1');
        $this->assertNotContains('update', $rowOrder['_interactions']['customer_company'] ?? []);

        $this->postJson('/ux-untyped-policy-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowOrder['_key'],
            'column' => 'customer_company',
            'interaction' => 'update',
            'payload' => ['value' => 'Hijacked Co'],
        ])->assertStatus(403);
        $this->assertSame('Original Co', $customer->fresh()->company);

        // 2. With CustomerPolicy::update($user, Customer $customer) => false, untyped OrderPolicy MUST NOT bypass it (403)
        Gate::policy(Customer::class, UxDenyingCustomerCompanyPolicy::class);

        $rowsWithCustPolicy = $this->getJson('/ux-untyped-policy-rel')->assertOk()->json('data');
        $rowWithCustPolicy = collect($rowsWithCustPolicy)->firstWhere('cells.order_number', 'ORD-UNTYPED-1');
        $this->assertNotContains('update', $rowWithCustPolicy['_interactions']['customer_company'] ?? []);

        $this->postJson('/ux-untyped-policy-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowWithCustPolicy['_key'],
            'column' => 'customer_company',
            'interaction' => 'update',
            'payload' => ['value' => 'Bypassed Co'],
        ])->assertStatus(403);
        $this->assertSame('Original Co', $customer->fresh()->company);

        // 3. When OrderPolicy omits update(), an orphan order (customer_id = null) MUST fail closed (403, not 409/422)
        $noUpdateRows = $this->getJson('/ux-no-update-policy-rel')->assertOk()->json('data');
        $orphanRow = collect($noUpdateRows)->firstWhere('cells.order_number', 'ORD-NOUPDATE-ORPHAN');
        $this->assertNotContains('update', $orphanRow['_interactions']['customer_company'] ?? []);

        $this->postJson('/ux-no-update-policy-rel/set', [
            'operation' => 'component_interaction',
            'row_key' => $orphanRow['_key'],
            'column' => 'customer_company',
            'interaction' => 'update',
            'version' => 'stale-version',
            'payload' => ['value' => 'Ghost Co'],
        ])->assertStatus(403);
    }

    public function test_calendar_and_timeline_date_window_pagination_chronological_sort_timezone_and_validation_over_http(): void
    {
        // Seed 15 December orders (> defaultPerPage = 2), plus Q4 Nov/Oct orders and Q3 Sep order
        for ($i = 15; $i >= 1; $i--) {
            $day = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            Order::create([
                'order_number' => "DEC-{$day}",
                'amount_cents' => $i * 100,
                'ordered_at' => "2026-12-{$day} 10:00:00",
            ]);
        }
        Order::create([
            'order_number' => 'NOV-BOUNDARY-EST',
            'amount_cents' => 9900,
            'ordered_at' => '2026-12-01 02:00:00', // 2026-11-30 21:00:00 in America/New_York
        ]);
        Order::create([
            'order_number' => 'OCT-Q4',
            'amount_cents' => 50,
            'ordered_at' => '2026-10-15 12:00:00',
        ]);
        Order::create([
            'order_number' => 'SEP-Q3',
            'amount_cents' => 25,
            'ordered_at' => '2026-09-20 12:00:00',
        ]);

        Route::table('/ux-date-orders', UxDatePaginatedOrdersTable::class)->name('ux.date.orders');
        Route::table('/ux-ny-orders', UxNewYorkTimezoneTable::class)->name('ux.ny.orders');
        Route::table('/ux-date-page', UxDatePaginatedOrdersTable::class)
            ->name('ux.date.page')
            ->withPage('Orders/DateBoard');

        CarbonImmutable::setTestNow('2026-12-06 12:00:00');

        try {
            // 1. schema.view_modes props advertise date_paginated and date_column
            $schemaRes = $this->getJson('/ux-date-orders')->assertOk();
            $viewModes = collect($schemaRes->json('schema.view_modes'))->keyBy('key');
            $this->assertTrue($viewModes['calendar']['props']['date_paginated']);
            $this->assertSame('ordered_at', $viewModes['calendar']['props']['date_column']);
            $this->assertTrue($viewModes['timeline']['props']['date_paginated']);
            $this->assertSame('ordered_at', $viewModes['timeline']['props']['date_column']);
            $this->assertSame('quarter', $viewModes['timeline']['props']['default_period']);
            $this->assertArrayNotHasKey('date_window', $schemaRes->json('meta'));

            // Default Table mode stays per_page = 2 and uses column defaultSort (amount_cents DESC)
            $this->assertCount(2, $schemaRes->json('data'));
            $this->assertSame('NOV-BOUNDARY-EST', $schemaRes->json('data.0.cells.order_number'));

            // 2. Calendar mode defaults to December 2026 window, returns ALL 16 Dec UTC rows (> per_page=2), sorted ordered_at ASC
            $calRes = $this->getJson('/ux-date-orders?mode=calendar')->assertOk();
            $calRes->assertJsonCount(16, 'data')
                ->assertJsonPath('meta.date_window', [
                    'period' => 'month',
                    'date_column' => 'ordered_at',
                    'start' => '2026-12-01',
                    'end' => '2026-12-31',
                    'prev_start' => '2026-11-01',
                    'prev_end' => '2026-11-30',
                    'next_start' => '2027-01-01',
                    'next_end' => '2027-01-31',
                    'label' => 'December 2026',
                ])
                ->assertJsonPath('data.0.cells.order_number', 'NOV-BOUNDARY-EST')
                ->assertJsonPath('data.1.cells.order_number', 'DEC-01')
                ->assertJsonPath('data.15.cells.order_number', 'DEC-15');

            // 3. Legacy calendar_start / calendar_end params populate meta.date_window and state
            $legacyRes = $this->getJson('/ux-date-orders?mode=calendar&calendar_start=2026-10-01&calendar_end=2026-10-31')->assertOk();
            $legacyRes->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.cells.order_number', 'OCT-Q4')
                ->assertJsonPath('meta.date_window.start', '2026-10-01')
                ->assertJsonPath('meta.date_window.end', '2026-10-31');

            // 4. Week and Day periods
            $this->getJson('/ux-date-orders?mode=calendar&date_period=week')
                ->assertOk()
                ->assertJsonPath('meta.date_window.start', '2026-11-30')
                ->assertJsonPath('meta.date_window.end', '2026-12-06')
                ->assertJsonCount(7, 'data');

            $this->getJson('/ux-date-orders?mode=calendar&date_period=day')
                ->assertOk()
                ->assertJsonPath('meta.date_window.start', '2026-12-06')
                ->assertJsonPath('meta.date_window.end', '2026-12-06')
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.cells.order_number', 'DEC-06');

            // 5. Timeline mode (DateBucket::Quarter) defaults to Q4 2026 (Oct-Dec), excluding SEP-Q3, sorted chronologically
            $tlRes = $this->getJson('/ux-date-orders?mode=timeline')->assertOk();
            $tlRes->assertJsonCount(17, 'data')
                ->assertJsonPath('meta.date_window', [
                    'period' => 'quarter',
                    'date_column' => 'ordered_at',
                    'start' => '2026-10-01',
                    'end' => '2026-12-31',
                    'prev_start' => '2026-07-01',
                    'prev_end' => '2026-09-30',
                    'next_start' => '2027-01-01',
                    'next_end' => '2027-03-31',
                    'label' => 'Q4 2026',
                ])
                ->assertJsonPath('data.0.cells.order_number', 'OCT-Q4');

            // 6. Explicit user sort overrides chronological default while retaining date_window
            $customSortRes = $this->getJson('/ux-date-orders?mode=calendar&sort=amount_cents&direction=desc')->assertOk();
            $customSortRes->assertJsonPath('data.0.cells.order_number', 'NOV-BOUNDARY-EST')
                ->assertJsonPath('data.1.cells.order_number', 'DEC-15')
                ->assertJsonPath('meta.date_window.period', 'month');

            // 7. Timezone-aware bounds: NOV-BOUNDARY-EST falls into November 2026 in America/New_York
            $nyNov = $this->getJson('/ux-ny-orders?mode=calendar&date_start=2026-11-01&date_end=2026-11-30')->assertOk();
            $nyNov->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.cells.order_number', 'NOV-BOUNDARY-EST');

            $nyDec = $this->getJson('/ux-ny-orders?mode=calendar&date_start=2026-12-01&date_end=2026-12-31')->assertOk();
            $nyDec->assertJsonCount(15, 'data');

            // 8. Safety cap sets meta.total_capped = true when matching window rows exceed date_window_max_rows
            config()->set('tabula.defaults.date_window_max_rows', 5);
            $cappedRes = $this->getJson('/ux-date-orders?mode=calendar')->assertOk();
            $cappedRes->assertJsonCount(5, 'data')
                ->assertJsonPath('meta.total', 5)
                ->assertJsonPath('meta.total_capped', true);
            config()->set('tabula.defaults.date_window_max_rows', 500);

            // 9. Validation errors in API mode (422) vs fallback in Inertia page web mode (200)
            $this->getJson('/ux-date-orders?mode=calendar&date_start=2026-12-10&date_end=2026-12-01')
                ->assertStatus(422)
                ->assertJsonValidationErrors(['date_end']);

            $this->getJson('/ux-date-orders?mode=calendar&date_period=year')
                ->assertStatus(422)
                ->assertJsonValidationErrors(['date_period']);

            $this->get('/ux-date-page?mode=calendar&date_period=year', ['X-Inertia' => 'true'])
                ->assertOk()
                ->assertJsonPath('component', 'Orders/DateBoard');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_calendar_and_timeline_json_path_date_column_and_web_fallback_ignore_rejected_query_params(): void
    {
        Order::create([
            'order_number' => 'DEC-JSON-20',
            'metadata' => ['due_at' => '2026-12-20 10:00:00'],
        ]);
        Order::create([
            'order_number' => 'DEC-JSON-05',
            'metadata' => ['due_at' => '2026-12-05 10:00:00'],
        ]);
        Order::create([
            'order_number' => 'OCT-JSON-15',
            'metadata' => ['due_at' => '2026-10-15 12:00:00'],
        ]);
        Order::create([
            'order_number' => 'SEP-JSON-20',
            'metadata' => ['due_at' => '2026-09-20 12:00:00'],
        ]);
        Order::create([
            'order_number' => 'NULL-JSON',
            'metadata' => null,
        ]);

        Route::table('/ux-json-date-orders', UxJsonPathDateTable::class)->name('ux.json_date.orders');
        Route::table('/ux-date-page-fallback', UxDatePaginatedOrdersTable::class)
            ->name('ux.date.page_fallback')
            ->withPage('Orders/DateBoard');

        CarbonImmutable::setTestNow('2026-12-06 12:00:00');

        try {
            // 1. CalendarView with metadata->due_at filters & sorts chronologically
            $calRes = $this->getJson('/ux-json-date-orders?mode=calendar')->assertOk();
            $calRes->assertJsonCount(2, 'data')
                ->assertJsonPath('meta.date_window.date_column', 'metadata->due_at')
                ->assertJsonPath('meta.date_window.period', 'month')
                ->assertJsonPath('data.0.cells.order_number', 'DEC-JSON-05')
                ->assertJsonPath('data.1.cells.order_number', 'DEC-JSON-20');

            // 2. TimelineView with metadata->due_at filters Q4 & sorts chronologically
            $tlRes = $this->getJson('/ux-json-date-orders?mode=timeline')->assertOk();
            $tlRes->assertJsonCount(3, 'data')
                ->assertJsonPath('meta.date_window.date_column', 'metadata->due_at')
                ->assertJsonPath('meta.date_window.period', 'quarter')
                ->assertJsonPath('data.0.cells.order_number', 'OCT-JSON-15')
                ->assertJsonPath('data.1.cells.order_number', 'DEC-JSON-05')
                ->assertJsonPath('data.2.cells.order_number', 'DEC-JSON-20');

            // 3. Inertia web fallback mode strips invalid date_end < date_start and DateWindowResolver does NOT re-read it
            $webFallbackRes = $this->get(
                '/ux-date-page-fallback?mode=calendar&date_start=2026-12-10&date_end=2026-12-01',
                ['X-Inertia' => 'true'],
            )->assertOk();
            $webFallbackRes->assertJsonPath('component', 'Orders/DateBoard')
                ->assertJsonPath('props.ux_date_paginated_ordersTable.state.date_start', '2026-12-10')
                ->assertJsonPath('props.ux_date_paginated_ordersTable.state.date_end', null)
                ->assertJsonPath('props.ux_date_paginated_ordersTable.meta.date_window.start', '2026-12-10')
                ->assertJsonPath('props.ux_date_paginated_ordersTable.meta.date_window.end', '2027-01-09');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}

final class UxOrderProfile extends Model
{
    protected $table = 'ux_order_profiles';

    protected $guarded = [];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}

final class UxHttpOrder extends Model
{
    protected $table = 'orders';

    protected $guarded = [];

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * @return HasOne<UxOrderProfile, $this>
     */
    public function profile(): HasOne
    {
        return $this->hasOne(UxOrderProfile::class, 'order_id');
    }
}

final class UxMenuAndConfigTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('notes')->component(
                TruncatedTextCell::make()
                    ->maxLength(30)
                    ->infoButton(true)
                    ->showFullTextIn(FullTextDisplay::Modal)
                    ->modalTitle('Order Notes'),
            ),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('inspect', 'Inspect')->handle(static fn (Order $o): ActionResult => ActionResult::toast('ok')),
            ActionGroup::make('group', 'Group')->actions([
                RowAction::make('nested_a', 'Nested A')->handle(static fn (Order $o): ActionResult => ActionResult::toast('ok')),
                RowAction::make('hidden_a', 'Hidden A')->authorize(false),
            ]),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->rowActionsMenu(true, 'More Actions', 'ellipsis')
            ->paginateAsPages(true)
            ->selection(static fn (SelectionConfig $s) => $s->pinSelectedRows(false))
            ->publicEmbed();
    }
}

final class UxDefaultConfigTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }
}

final class UxButtonMenuConfigTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('inspect', 'Inspect')->handle(static fn (): ActionResult => ActionResult::toast('ok')),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->rowActionsMenu(true, 'Row Actions', 'button');
    }
}

final class UxAllUnauthorizedMenuTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('secret_action', 'Secret')
                ->authorize(static fn (): bool => false)
                ->handle(static fn (): ActionResult => ActionResult::toast('never')),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->rowActionsMenu(true, 'Menu');
    }
}

final class UxSevenEditableCellsRelationTable extends AbstractTable
{
    public function query(): Builder
    {
        return UxHttpOrder::query()->with(['profile']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            // Deliberately omits ->with(['customer']) to verify auto-eager-load for allowRelationSave
            Column::make('customer_name')
                ->attribute('customer.name')
                ->component(EditableTextCell::make()->allowRelationSave()),
            Column::make('customer_country')
                ->attribute('customer.country')
                ->with(['customer'])
                ->component(
                    SelectCell::make()
                        ->options(['US' => 'US', 'UK' => 'UK', 'CA' => 'CA'])
                        ->allowRelationSave(),
                ),
            Column::make('customer_email')
                ->value(static fn (UxHttpOrder $o): ?string => $o->customer?->email)
                ->with(['customer'])
                ->component(
                    EditableTextCell::make()->saveUsing(static function (UxHttpOrder $o, mixed $val): void {
                        Customer::query()->whereKey($o->customer_id)->update(['email' => (string) $val]);
                    }),
                ),
            Column::make('profile_score')
                ->attribute('profile.score')
                ->component(EditableNumberCell::make()->allowRelationSave()),
            Column::make('profile_budget')
                ->attribute('profile.budget_cents')
                ->component(EditableMoneyCell::make()->allowRelationSave()),
            Column::make('profile_follow_up')
                ->attribute('profile.follow_up_at')
                ->component(EditableDateCell::make()->allowRelationSave()),
            Column::make('profile_verified')
                ->attribute('profile.is_verified')
                ->component(ToggleCell::make()->allowRelationSave()),
            Column::make('profile_flagged')
                ->attribute('profile.is_flagged')
                ->component(CheckboxCell::make()->allowRelationSave()),
        ];
    }
}

final class UxConstrainedRelationTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->with(['customer:id,name']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('customer_name')
                ->attribute('customer.name')
                ->component(EditableTextCell::make()->allowRelationSave()),
            Column::make('customer_email_unloaded')
                ->value(static function (Order $o): mixed {
                    if (! $o->relationLoaded('customer') || $o->customer === null) {
                        return null;
                    }

                    return $o->customer->getAttributes()['email'] ?? null;
                }),
        ];
    }
}

final class UxMultiHopItemsTable extends AbstractTable
{
    public function query(): Builder
    {
        return OrderItem::query()->with(['order.customer']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            Column::make('order_customer_name')
                ->attribute('order.customer.name')
                ->with(['order.customer'])
                ->component(EditableTextCell::make()->allowRelationSave()),
        ];
    }
}

final class UxHttpOrderPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return $user !== null;
    }

    public function view(?GenericUser $user, Order $order): bool
    {
        return $user !== null;
    }

    public function update(GenericUser $user, Order $order): bool
    {
        return $user->role === 'editor' && $order->status !== 'locked_order';
    }
}

final class UxHttpCustomerPolicy
{
    public function update(GenericUser $user, Customer $customer): bool
    {
        return $user->role === 'editor' && $customer->name !== 'Locked Cust';
    }
}

final class UxPolicyRelationTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->with(['customer']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('customer_name')
                ->attribute('customer.name')
                ->with(['customer'])
                ->component(EditableTextCell::make()->allowRelationSave()),
            Column::make('override_allow_country')
                ->attribute('customer.country')
                ->with(['customer'])
                ->component(
                    EditableTextCell::make()
                        ->allowRelationSave()
                        ->authorize(static fn (): bool => true),
                ),
            Column::make('override_deny_country')
                ->value(static fn (Order $o): ?string => $o->customer?->country)
                ->with(['customer'])
                ->component(
                    EditableTextCell::make()
                        ->saveRelation('customer', 'country')
                        ->authorize(static fn (): bool => false),
                ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(UxHttpOrderPolicy::class);
    }
}

final class UxGateOnlyPolicyRelationTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->with(['customer']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('customer_name')
                ->attribute('customer.name')
                ->with(['customer'])
                ->component(EditableTextCell::make()->allowRelationSave()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy();
    }
}

final class UxDatePaginatedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('amount_cents')->sortable()->defaultSort('desc'),
            TextColumn::make('ordered_at')->sortable(),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            CalendarView::make()->dateColumn('ordered_at'),
            TimelineView::make()->startDateColumn('ordered_at')->groupBucket(DateBucket::Quarter),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->perPageOptions([2, 10, 25])->defaultPerPage(2);
    }
}

final class UxNewYorkTimezoneTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('ordered_at')->sortable(),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            CalendarView::make()->dateColumn('ordered_at'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->timezone('America/New_York');
    }
}

final class UxJsonPathDateTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('due_at')->jsonPath('metadata->due_at')->sortable(),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            CalendarView::make()->dateColumn('metadata->due_at'),
            TimelineView::make()->startDateColumn('metadata->due_at')->groupBucket(DateBucket::Quarter),
        ];
    }
}

final class UxUntypedOrderPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return $user !== null;
    }

    public function view(?GenericUser $user, $order): bool
    {
        return $user !== null;
    }

    public function update($user, $order): bool
    {
        return true;
    }
}

final class UxDenyingCustomerCompanyPolicy
{
    public function update(GenericUser $user, Customer $customer): bool
    {
        return false;
    }
}

final class UxOrderPolicyOmittingUpdate
{
    public function viewAny(?GenericUser $user): bool
    {
        return $user !== null;
    }

    public function view(?GenericUser $user, Order $order): bool
    {
        return $user !== null;
    }
}

final class UxUntypedOrderPolicyRelationTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->with(['customer']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('customer_company')
                ->attribute('customer.company')
                ->with(['customer'])
                ->component(EditableTextCell::make()->allowRelationSave()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(UxUntypedOrderPolicy::class);
    }
}

final class UxNoUpdateOrderPolicyRelationTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->with(['customer']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('customer_company')
                ->attribute('customer.company')
                ->with(['customer'])
                ->component(EditableTextCell::make()->allowRelationSave()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(UxOrderPolicyOmittingUpdate::class);
    }
}
