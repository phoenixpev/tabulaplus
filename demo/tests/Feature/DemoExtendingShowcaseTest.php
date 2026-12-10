<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Team;
use App\Models\User;
use App\Tables\Components\SlaCountdownCell;
use App\Tables\ExtendingShowcaseTable;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

class DemoExtendingShowcaseTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_extending_page_renders_schema_custom_components_view_modes_and_active_nav(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Extending.vue'));
        $schema = null;

        $this->get('/demo/extending')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($shouldExist, &$schema): void {
                $page->component('Demo/Extending', shouldExist: $shouldExist)
                    ->has('demoNav', 21)
                    ->where('demoNav.9.href', '/demo/paginated-pages')
                    ->where('demoNav.9.active', false)
                    ->where('demoNav.10', [
                        'key' => 'extending',
                        'label' => 'Extending Classes',
                        'href' => '/demo/extending',
                        'milestone' => 'M8',
                        'description' => 'Custom Tables, Columns, Cells, Filters, Actions & Views',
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
                    ->where('extendingTable.schema.name', 'extending_showcase')
                    ->where('extendingTable.schema.inertia_prop', 'extendingTable')
                    ->where('extendingTable.schema.capabilities.row_selection', true)
                    ->where('extendingTable.schema.capabilities.select_all_matching', true)
                    ->where('extendingTable.schema.capabilities.clipboard_copy', true)
                    ->where('extendingTable.schema.capabilities.multi_sort', true)
                    ->has('extendingTable.schema.columns', 9)
                    ->has('extendingTable.schema.filters', 3)
                    ->has('extendingTable.schema.view_modes', 2);

                $schema = $page->toArray()['props']['extendingTable']['schema'];
            });

        $this->assertIsArray($schema);

        $columnsByKey = collect($schema['columns'])->keyBy('key');
        $this->assertSame('tabula:code', $columnsByKey['order_number']['component']['name']);
        $this->assertSame('tabula:text', $columnsByKey['customer_name']['component']['name']);
        $this->assertSame('tabula:text', $columnsByKey['team_name']['component']['name']);
        $this->assertSame('tabula:badge', $columnsByKey['status']['component']['name']);
        $this->assertSame('demo:sla-countdown', $columnsByKey['sla_deadline']['component']['name']);
        $this->assertSame(['target_days' => 3, 'warn_within_hours' => 24], $columnsByKey['sla_deadline']['component']['props']);
        $this->assertSame('demo:order-margin', $columnsByKey['amount_cents']['component']['name']);
        $this->assertEquals(28.0, $columnsByKey['amount_cents']['component']['props']['margin_percent']);
        $this->assertSame(50000, $columnsByKey['amount_cents']['component']['props']['highlight_above_cents']);
        $this->assertSame('demo:quantity-stepper', $columnsByKey['items_count']['component']['name']);
        $this->assertSame('demo:priority-rating', $columnsByKey['priority_rating']['component']['name']);
        $this->assertSame(['max_stars' => 5], $columnsByKey['priority_rating']['component']['props']);
        $this->assertSame('tabula:date', $columnsByKey['ordered_at']['component']['name']);

        $filtersByKey = collect($schema['filters'])->keyBy('key');
        $this->assertSame('sla_health', $filtersByKey['sla_health']['key']);
        $this->assertSame(
            ['breached', 'due_soon', 'on_track', 'shipped'],
            array_column($filtersByKey['sla_health']['options'], 'value'),
        );

        $viewModesByKey = collect($schema['view_modes'])->keyBy('key');
        $this->assertTrue($viewModesByKey['table']['default']);
        $this->assertSame('demo:compact-ledger', $viewModesByKey['compact-ledger']['component']);
        $this->assertSame([
            'highlight_breached' => true,
            'show_margin' => true,
        ], $viewModesByKey['compact-ledger']['props']);

        $rowActionsByKey = collect($schema['row_actions'])->keyBy('key');
        $this->assertArrayNotHasKey('escalate_order', $rowActionsByKey->all());

        $bulkActionsByKey = collect($schema['bulk_actions'])->keyBy('key');
        $this->assertArrayNotHasKey('bulk_reassign_team', $bulkActionsByKey->all());

        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $managerSchema = null;
        $this->get('/demo/extending')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$managerSchema): void {
                $managerSchema = $page->toArray()['props']['extendingTable']['schema'];
            });

        $this->assertIsArray($managerSchema);
        $managerRowActions = collect($managerSchema['row_actions'])->keyBy('key');
        $this->assertArrayHasKey('escalate_order', $managerRowActions->all());
        $this->assertSame('reason', $managerRowActions['escalate_order']['fields'][0]['name']);

        $managerBulkActions = collect($managerSchema['bulk_actions'])->keyBy('key');
        $this->assertArrayHasKey('bulk_reassign_team', $managerBulkActions->all());
        $this->assertSame('team_id', $managerBulkActions['bulk_reassign_team']['fields'][0]['name']);
        $this->assertNotEmpty($managerBulkActions['bulk_reassign_team']['fields'][0]['options']);
    }

    public function test_order_margin_column_and_cell_serialize_margin_props_and_highlight_threshold(): void
    {
        $team = Team::factory()->create();

        $lowMarginOrder = Order::factory()->forTeam($team)->create([
            'order_number' => 'ORD-MARGIN-LOW',
            'amount_cents' => 100000, // 28% = 28000 < 50000
            'currency' => 'EUR',
        ]);

        $highMarginOrder = Order::factory()->forTeam($team)->create([
            'order_number' => 'ORD-MARGIN-HIGH',
            'amount_cents' => 250000, // 28% = 70000 >= 50000
            'currency' => 'USD',
        ]);

        $lowRow = $this->table(ExtendingShowcaseTable::class)
            ->search($lowMarginOrder->order_number)
            ->get()
            ->assertOk()
            ->assertRowCount(1)
            ->rows()[0];

        $this->assertSame(100000, $lowRow['cells']['amount_cents']);
        $this->assertSame('EUR', $lowRow['_component_props']['amount_cents']['currency']);
        $this->assertSame(28000, $lowRow['_component_props']['amount_cents']['margin_cents']);
        $this->assertFalse($lowRow['_component_props']['amount_cents']['is_high_margin']);

        $highRow = $this->table(ExtendingShowcaseTable::class)
            ->search($highMarginOrder->order_number)
            ->get()
            ->assertOk()
            ->assertRowCount(1)
            ->rows()[0];

        $this->assertSame(250000, $highRow['cells']['amount_cents']);
        $this->assertSame('USD', $highRow['_component_props']['amount_cents']['currency']);
        $this->assertSame(70000, $highRow['_component_props']['amount_cents']['margin_cents']);
        $this->assertTrue($highRow['_component_props']['amount_cents']['is_high_margin']);
    }

    public function test_sla_health_filter_accurately_filters_all_four_states_matching_sla_countdown_cell(): void
    {
        $now = CarbonImmutable::create(2026, 12, 6, 16, 0, 0, 'UTC');
        CarbonImmutable::setTestNow($now);

        try {
            $team = Team::factory()->create();

            $shippedByTimestamp = Order::factory()->forTeam($team)->create([
                'order_number' => 'ORD-SLA-SHIPPED-TS',
                'status' => OrderStatus::Processing,
                'ordered_at' => $now->subDays(10),
                'shipped_at' => $now->subHours(2),
            ]);

            $shippedByCompleted = Order::factory()->forTeam($team)->create([
                'order_number' => 'ORD-SLA-SHIPPED-DONE',
                'status' => OrderStatus::Completed,
                'ordered_at' => $now->subDays(8),
                'shipped_at' => null,
            ]);

            $breached = Order::factory()->forTeam($team)->create([
                'order_number' => 'ORD-SLA-BREACHED',
                'status' => OrderStatus::Pending,
                'ordered_at' => $now->subDays(3)->subMinute(),
                'shipped_at' => null,
            ]);

            $dueSoonLower = Order::factory()->forTeam($team)->create([
                'order_number' => 'ORD-SLA-DUE-LOWER',
                'status' => OrderStatus::Pending,
                'ordered_at' => $now->subDays(3),
                'shipped_at' => null,
            ]);

            $dueSoonMid = Order::factory()->forTeam($team)->create([
                'order_number' => 'ORD-SLA-DUE-MID',
                'status' => OrderStatus::Processing,
                'ordered_at' => $now->subDays(2)->subHours(12),
                'shipped_at' => null,
            ]);

            $dueSoonUpper = Order::factory()->forTeam($team)->create([
                'order_number' => 'ORD-SLA-DUE-UPPER',
                'status' => OrderStatus::Pending,
                'ordered_at' => $now->subDays(2),
                'shipped_at' => null,
            ]);

            $onTrack = Order::factory()->forTeam($team)->create([
                'order_number' => 'ORD-SLA-ON-TRACK',
                'status' => OrderStatus::Pending,
                'ordered_at' => $now->subDay(),
                'shipped_at' => null,
            ]);

            $cell = SlaCountdownCell::make()->targetDays(3)->warnWithinHours(24);
            $this->assertSame('shipped', $cell->resolveForRow($shippedByTimestamp)['state']);
            $this->assertSame('shipped', $cell->resolveForRow($shippedByCompleted)['state']);
            $this->assertSame('breached', $cell->resolveForRow($breached)['state']);
            $this->assertSame('due_soon', $cell->resolveForRow($dueSoonLower)['state']);
            $this->assertSame('due_soon', $cell->resolveForRow($dueSoonMid)['state']);
            $this->assertSame('due_soon', $cell->resolveForRow($dueSoonUpper)['state']);
            $this->assertSame('on_track', $cell->resolveForRow($onTrack)['state']);

            $expectedByState = [
                'breached' => [$breached->order_number],
                'due_soon' => [
                    $dueSoonUpper->order_number,
                    $dueSoonMid->order_number,
                    $dueSoonLower->order_number,
                ],
                'on_track' => [$onTrack->order_number],
                'shipped' => [
                    $shippedByCompleted->order_number,
                    $shippedByTimestamp->order_number,
                ],
            ];

            foreach ($expectedByState as $state => $expectedOrderNumbers) {
                $response = $this->table(ExtendingShowcaseTable::class)
                    ->filter('sla_health', $state)
                    ->perPage(50)
                    ->get()
                    ->assertOk();

                $rows = $response->rows();
                $actualNumbers = array_map(
                    static fn (array $row): string => (string) $row['cells']['order_number'],
                    $rows,
                );

                $this->assertEqualsCanonicalizing($expectedOrderNumbers, $actualNumbers);

                foreach ($rows as $row) {
                    $this->assertSame($state, $row['_component_props']['sla_deadline']['state'] ?? null);
                }
            }

            $this->table(ExtendingShowcaseTable::class)
                ->filter('sla_health', 'invalid_state')
                ->get()
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['filters.sla_health']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_priority_rating_cell_persists_rating_validates_bounds_and_enforces_authorization(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $order = Order::query()->firstOrFail();
        $originalChannel = $order->metadata['channel'] ?? 'web';

        // Guest is forbidden and sees no allowed rating interaction
        $guestRow = $this->table(ExtendingShowcaseTable::class)
            ->search($order->order_number)
            ->get()
            ->assertOk()
            ->rows()[0];
        $this->assertArrayNotHasKey('priority_rating', $guestRow['_interactions'] ?? []);

        $this->table(ExtendingShowcaseTable::class)
            ->interact($order, 'priority_rating', 'rate', ['rating' => 4])
            ->assertForbidden();

        // Viewer is forbidden
        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $this->actingAs($viewer);

        $viewerRow = $this->table(ExtendingShowcaseTable::class)
            ->search($order->order_number)
            ->get()
            ->assertOk()
            ->rows()[0];
        $this->assertArrayNotHasKey('priority_rating', $viewerRow['_interactions'] ?? []);

        $this->table(ExtendingShowcaseTable::class)
            ->interact($order, 'priority_rating', 'rate', ['rating' => 4])
            ->assertForbidden();

        // Manager succeeds and preserves existing metadata keys
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $managerRow = $this->table(ExtendingShowcaseTable::class)
            ->search($order->order_number)
            ->get()
            ->assertOk()
            ->rows()[0];
        $this->assertSame(['rate'], $managerRow['_interactions']['priority_rating'] ?? null);

        $rateRes = $this->table(ExtendingShowcaseTable::class)
            ->interact($order, 'priority_rating', 'rate', ['rating' => 4])
            ->assertOk();

        $this->assertSame(4, $rateRes->json('meta.rating'));
        $this->assertSame(4, $rateRes->json('row.cells.priority_rating'));
        $this->assertSame(4, $order->fresh()?->metadata['priority_rating'] ?? null);
        $this->assertSame($originalChannel, $order->fresh()?->metadata['channel'] ?? null);

        // Out-of-range and non-integer ratings return 422
        foreach ([0, 6, 'high', 3.5, null] as $invalidRating) {
            $payload = $invalidRating === null ? [] : ['rating' => $invalidRating];

            $this->table(ExtendingShowcaseTable::class)
                ->interact($order->fresh(), 'priority_rating', 'rate', $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['rating']);
        }

        // Admin succeeds
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $this->actingAs($admin);

        $this->table(ExtendingShowcaseTable::class)
            ->interact($order->fresh(), 'priority_rating', 'rate', ['rating' => 5])
            ->assertOk();

        $this->assertSame(5, $order->fresh()?->metadata['priority_rating'] ?? null);

        // QuantityStepperCell also works on ExtendingShowcaseTable
        $initialQty = $order->fresh()->items_count;
        $this->table(ExtendingShowcaseTable::class)
            ->interact($order->fresh(), 'items_count', 'increment')
            ->assertOk();
        $this->assertSame($initialQty + 1, $order->fresh()?->items_count);
    }

    public function test_escalate_order_action_updates_metadata_logs_audit_and_enforces_auth_and_validation(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $order = Order::query()->firstOrFail();

        // Guest and Viewer cannot escalate
        $this->table(ExtendingShowcaseTable::class)
            ->rowAction('escalate_order', $order, ['reason' => 'Executive SLA breach'])
            ->assertForbidden();

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $this->actingAs($viewer);

        $this->table(ExtendingShowcaseTable::class)
            ->rowAction('escalate_order', $order, ['reason' => 'Executive SLA breach'])
            ->assertForbidden();

        // Manager validation errors on missing or too-short reason
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $this->table(ExtendingShowcaseTable::class)
            ->rowAction('escalate_order', $order, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['input.reason']);

        $this->table(ExtendingShowcaseTable::class)
            ->rowAction('escalate_order', $order, ['reason' => 'ab'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['input.reason']);

        $beforeLogs = AuditLog::query()->where('event', 'order.escalated')->count();

        $actionRes = $this->table(ExtendingShowcaseTable::class)
            ->rowAction('escalate_order', $order, ['reason' => 'Customer threatening SLA churn'])
            ->assertActionSucceeded("Escalated {$order->order_number} to 5-star priority.");

        $this->assertSame('row', $actionRes->json('refresh'));
        $this->assertSame(5, $actionRes->json('row.cells.priority_rating'));

        $freshOrder = $order->fresh();
        $this->assertNotNull($freshOrder);
        $this->assertSame(5, $freshOrder->metadata['priority_rating'] ?? null);
        $this->assertSame('enterprise', $freshOrder->metadata['priority_tier'] ?? null);
        $this->assertSame('Customer threatening SLA churn', $freshOrder->metadata['escalation_reason'] ?? null);

        $this->assertSame($beforeLogs + 1, AuditLog::query()->where('event', 'order.escalated')->count());
        $audit = AuditLog::query()
            ->where('event', 'order.escalated')
            ->where('order_id', $order->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame($manager->id, $audit->user_id);
        $this->assertSame($manager->name, $audit->actor_name);
        $this->assertSame('Customer threatening SLA churn', $audit->context['reason'] ?? null);

        // Verify viewer role helper coverage as well
        $this->assertFalse(UserRole::Viewer->canMutate());
    }

    public function test_bulk_reassign_team_action_reassigns_selected_orders_and_validates_auth_and_team(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $teams = Team::query()->orderBy('id')->get();
        $sourceTeam = $teams[0];
        $targetTeam = $teams[1];

        $selectedOne = Order::factory()->forTeam($sourceTeam)->create(['order_number' => 'ORD-REASSIGN-1']);
        $selectedTwo = Order::factory()->forTeam($sourceTeam)->create(['order_number' => 'ORD-REASSIGN-2']);
        $untouched = Order::factory()->forTeam($sourceTeam)->create(['order_number' => 'ORD-REASSIGN-STAY']);

        // Guest and Viewer forbidden
        $this->table(ExtendingShowcaseTable::class)
            ->bulkAction('bulk_reassign_team', [$selectedOne, $selectedTwo], ['team_id' => (string) $targetTeam->id])
            ->assertForbidden();

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $this->actingAs($viewer);

        $this->table(ExtendingShowcaseTable::class)
            ->bulkAction('bulk_reassign_team', [$selectedOne, $selectedTwo], ['team_id' => (string) $targetTeam->id])
            ->assertForbidden();

        // Manager gets 422 on invalid team_id
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $this->table(ExtendingShowcaseTable::class)
            ->bulkAction('bulk_reassign_team', [$selectedOne, $selectedTwo], ['team_id' => '999999'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['input.team_id']);

        $this->table(ExtendingShowcaseTable::class)
            ->bulkAction('bulk_reassign_team', [$selectedOne, $selectedTwo], [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['input.team_id']);

        // Valid reassignment updates selected rows and leaves others untouched
        $bulkRes = $this->table(ExtendingShowcaseTable::class)
            ->bulkAction('bulk_reassign_team', [$selectedOne, $selectedTwo], ['team_id' => (string) $targetTeam->id])
            ->assertActionSucceeded("Reassigned 2 order(s) to {$targetTeam->name}.");

        $this->assertTrue((bool) $bulkRes->json('clear_selection'));
        $this->assertSame('table', $bulkRes->json('refresh'));
        $this->assertSame($targetTeam->id, $selectedOne->fresh()?->team_id);
        $this->assertSame($targetTeam->id, $selectedTwo->fresh()?->team_id);
        $this->assertSame($sourceTeam->id, $untouched->fresh()?->team_id);
    }
}
