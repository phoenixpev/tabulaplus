<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Events\TableComponentInteracted;
use Tabula\Security\RowLockManager;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\CustomViewMode;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\MapView;
use Tabula\Views\Modes\TableView;

enum KanbanOrderWorkflow: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Done = 'done';
}

final class ViewModesAndActionsHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_schema_emits_authorized_view_modes_and_applies_calendar_and_map_modify_query(): void
    {
        Order::create([
            'order_number' => 'ORD-NOV',
            'status' => 'pending',
            'ordered_at' => '2026-11-10 01:00:00',
            'metadata' => ['lat' => 37.77],
            'amount_cents' => 37,
        ]);
        Order::create([
            'order_number' => 'ORD-DEC',
            'status' => 'pending',
            'ordered_at' => '2026-12-05 12:00:00',
            'amount_cents' => 10,
        ]);

        Route::table('/board-orders', ViewModeOrdersTable::class)->name('board.orders');

        // Without allow_hidden, hidden mode is excluded from schema.view_modes.
        $res = $this->getJson('/board-orders');
        $res->assertOk()
            ->assertJsonPath('state.mode', 'table');

        $modeKeys = array_column($res->json('schema.view_modes'), 'key');
        $this->assertSame(['table', 'kanban', 'calendar', 'map', 'heatmap'], $modeKeys);

        // Requesting invalid or unauthorized mode returns 422 in strict API mode.
        $this->getJson('/board-orders?mode=ops_only')->assertStatus(422);

        // Authorized hidden mode succeeds.
        $this->getJson('/board-orders?mode=ops_only&allow_ops=1')
            ->assertOk()
            ->assertJsonPath('state.mode', 'ops_only');

        // CalendarView::modifyQuery() filters using timezone-aware calendar_start / calendar_end.
        $calRes = $this->getJson('/board-orders?mode=calendar&calendar_start=2026-11-01&calendar_end=2026-11-30');
        $calRes->assertOk()
            ->assertJsonPath('state.mode', 'calendar')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-NOV');
    }

    public function test_kanban_move_and_calendar_reschedule_enforce_security_pipeline_and_mutate_records(): void
    {
        Event::fake([TableComponentInteracted::class]);

        $order = Order::create([
            'order_number' => 'ORD-KB-1',
            'status' => 'pending',
            'ordered_at' => '2026-11-10 10:00:00',
            'due_at' => '2026-11-12 10:00:00',
        ]);

        Route::table('/board-orders', ViewModeOrdersTable::class)->name('board.orders');

        $list = $this->getJson('/board-orders?allow_move=1&allow_reschedule=1')->assertOk();
        $rowKey = $list->json('data.0._key');
        $version = $list->json('data.0._version');

        // 1. Authorization BEFORE _version check -> returns 403 even with stale version.
        $this->postJson('/board-orders/set', [
            'operation' => 'view_mode_action',
            'mode' => 'kanban',
            'action' => 'move',
            'row_key' => $rowKey,
            'version' => 'stale-version',
            'payload' => ['to' => 'in_progress'],
        ])->assertStatus(403);

        // 2. Stale _version after authorization passes -> 409 conflict with fresh row.
        $this->postJson('/board-orders/set?allow_move=1', [
            'operation' => 'view_mode_action',
            'mode' => 'kanban',
            'action' => 'move',
            'row_key' => $rowKey,
            'version' => 'stale-version',
            'payload' => ['to' => 'in_progress'],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict')
            ->assertJsonPath('row._key', $rowKey);

        // 3. Invalid enum target -> 422 validation error.
        $this->postJson('/board-orders/set?allow_move=1', [
            'operation' => 'view_mode_action',
            'mode' => 'kanban',
            'action' => 'move',
            'row_key' => $rowKey,
            'version' => $version,
            'payload' => ['to' => 'invalid_lane'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['value']);

        // 4. Precognition dry-run -> 204 without persisting.
        $this->postJson('/board-orders/set?allow_move=1', [
            'operation' => 'view_mode_action',
            'mode' => 'kanban',
            'action' => 'move',
            'row_key' => $rowKey,
            'version' => $version,
            'payload' => ['to' => 'in_progress'],
        ], ['Precognition' => 'true'])->assertNoContent(204);

        $this->assertSame('pending', $order->fresh()->status);

        // 5. Valid Kanban move via component_interaction (column: null, interaction: 'kanban:move').
        $moveRes = $this->postJson('/board-orders/set?allow_move=1', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => null,
            'interaction' => 'kanban:move',
            'version' => $version,
            'payload' => ['to' => 'in_progress'],
        ]);
        $moveRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('row.cells.status', 'in_progress');

        $this->assertSame('in_progress', $order->fresh()->status);

        // 6. Calendar reschedule rejects end_date earlier than date -> 422.
        $freshVersion = $moveRes->json('row._version');

        $this->postJson('/board-orders/set?allow_reschedule=1', [
            'operation' => 'view_mode_action',
            'mode' => 'calendar',
            'action' => 'reschedule',
            'row_key' => $rowKey,
            'version' => $freshVersion,
            'payload' => [
                'date' => '2026-11-20',
                'end_date' => '2026-11-18',
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['end_date']);

        // 7. Valid Calendar reschedule via view_mode_action.
        $calRes = $this->postJson('/board-orders/set?allow_reschedule=1', [
            'operation' => 'view_mode_action',
            'mode' => 'calendar',
            'action' => 'reschedule',
            'row_key' => $rowKey,
            'version' => $freshVersion,
            'payload' => [
                'date' => '2026-11-20',
                'end_date' => '2026-11-25',
            ],
        ]);
        $calRes->assertOk()
            ->assertJsonPath('ok', true);

        $order->refresh();
        $this->assertSame('2026-11-20', $order->ordered_at?->toDateString());
        $this->assertSame('2026-11-25', $order->due_at?->toDateString());

        // 8. Calendar reschedule omitting end_date works cleanly with 3-param (?string $endDate) handler.
        $calOmittedEnd = $this->postJson('/board-orders/set?allow_reschedule=1', [
            'operation' => 'view_mode_action',
            'mode' => 'calendar',
            'action' => 'reschedule',
            'row_key' => $rowKey,
            'version' => $calRes->json('row._version'),
            'payload' => [
                'date' => '2026-11-28',
            ],
        ]);
        $calOmittedEnd->assertOk()->assertJsonPath('ok', true);
        $this->assertSame('2026-11-28', $order->fresh()->ordered_at?->toDateString());
        $this->assertSame('2026-11-25', $order->fresh()->due_at?->toDateString());

        Event::assertDispatched(TableComponentInteracted::class, static fn (TableComponentInteracted $e): bool => $e->interaction === 'kanban:move');
        Event::assertDispatched(TableComponentInteracted::class, static fn (TableComponentInteracted $e): bool => $e->interaction === 'calendar:reschedule');
    }

    public function test_view_mode_mutations_enforce_policy_resolver_and_row_locks_before_version_checks(): void
    {
        $openOrder = Order::create([
            'order_number' => 'POL-VM-OPEN',
            'status' => 'pending',
            'ordered_at' => '2026-11-10 10:00:00',
            'due_at' => '2026-11-12 10:00:00',
        ]);
        $lockedOrder = Order::create([
            'order_number' => 'POL-VM-LOCKED',
            'status' => 'locked',
            'ordered_at' => '2026-11-10 10:00:00',
            'due_at' => '2026-11-12 10:00:00',
        ]);

        Route::table('/policy-board-orders', PolicyBoardOrdersTable::class)->name('policy.board');
        Route::table('/schema-denied-board-orders', SchemaDeniedBoardOrdersTable::class)->name('schema.denied.board');

        $viewer = new GenericUser(['id' => 1, 'name' => 'Viewer', 'role' => 'viewer']);
        $editor = new GenericUser(['id' => 2, 'name' => 'Editor', 'role' => 'editor']);
        $peerEditor = new GenericUser(['id' => 3, 'name' => 'Peer Editor', 'role' => 'editor']);

        // Schema-level policy (single-arg update) sets can_move / can_reschedule false for viewer, true for editor.
        $viewerSchema = $this->actingAs($viewer)->getJson('/schema-denied-board-orders')->assertOk();
        $viewerModes = array_column($viewerSchema->json('schema.view_modes'), null, 'key');
        $this->assertFalse($viewerModes['kanban']['props']['can_move']);
        $this->assertFalse($viewerModes['calendar']['props']['can_reschedule']);

        $editorSchema = $this->actingAs($editor)->getJson('/schema-denied-board-orders')->assertOk();
        $editorModes = array_column($editorSchema->json('schema.view_modes'), null, 'key');
        $this->assertTrue($editorModes['kanban']['props']['can_move']);
        $this->assertTrue($editorModes['calendar']['props']['can_reschedule']);

        // Viewer denied (403) on policy-protected Kanban move and Calendar reschedule.
        $viewerList = $this->actingAs($viewer)->getJson('/policy-board-orders')->assertOk();
        $viewerOpenKey = (string) $viewerList->json('data.0._key');

        $this->actingAs($viewer)->postJson('/policy-board-orders/set', [
            'operation' => 'view_mode_action',
            'mode' => 'kanban',
            'action' => 'move',
            'row_key' => $viewerOpenKey,
            'payload' => ['to' => 'in_progress'],
        ])->assertStatus(403);

        $this->actingAs($viewer)->postJson('/policy-board-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $viewerOpenKey,
            'column' => null,
            'interaction' => 'calendar:reschedule',
            'payload' => ['date' => '2026-11-22'],
        ])->assertStatus(403);

        // Editor denied (403) on policy-locked row, allowed (200) on open row when unlocked.
        $editorList = $this->actingAs($editor)->getJson('/policy-board-orders')->assertOk();
        $openKey = (string) $editorList->json('data.0._key');
        $openVersion = (string) $editorList->json('data.0._version');
        $lockedKey = (string) $editorList->json('data.1._key');

        $this->actingAs($editor)->postJson('/policy-board-orders/set', [
            'operation' => 'view_mode_action',
            'mode' => 'kanban',
            'action' => 'move',
            'row_key' => $lockedKey,
            'payload' => ['to' => 'in_progress'],
        ])->assertStatus(403);

        // Peer editor acquires soft lock on $openOrder -> Editor gets 409 row_locked BEFORE _version check!
        $peerReq = Request::create('/policy-board-orders/set', 'POST');
        $peerReq->setUserResolver(static fn (): GenericUser => $peerEditor);
        $this->app->make(RowLockManager::class)->acquire(
            (new PolicyBoardOrdersTable)->name(),
            $openOrder->id,
            $peerReq,
            ttlSeconds: 60,
            blockOtherEditors: true,
        );

        $this->actingAs($editor)->postJson('/policy-board-orders/set', [
            'operation' => 'view_mode_action',
            'mode' => 'kanban',
            'action' => 'move',
            'row_key' => $openKey,
            'version' => 'stale-version-ignored-by-lock-check',
            'payload' => ['to' => 'in_progress'],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'row_locked')
            ->assertJsonPath('locked_by.name', 'Peer Editor')
            ->assertJsonPath('row._key', $openKey);

        $this->actingAs($editor)->postJson('/policy-board-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $openKey,
            'column' => null,
            'interaction' => 'calendar:reschedule',
            'version' => 'stale-version-ignored-by-lock-check',
            'payload' => ['date' => '2026-11-22'],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'row_locked');

        // Release peer lock -> Editor can move & reschedule cleanly.
        $this->app->make(RowLockManager::class)->release((new PolicyBoardOrdersTable)->name(), $openOrder->id, $peerReq);

        $this->actingAs($editor)->postJson('/policy-board-orders/set', [
            'operation' => 'view_mode_action',
            'mode' => 'kanban',
            'action' => 'move',
            'row_key' => $openKey,
            'version' => $openVersion,
            'payload' => ['to' => 'in_progress'],
        ])->assertOk()->assertJsonPath('row.cells.status', 'in_progress');

        $this->assertSame('in_progress', $openOrder->fresh()->status);
        $this->assertSame('locked', $lockedOrder->fresh()->status);
    }

    public function test_make_table_view_artisan_command_scaffolds_php_and_vue_files(): void
    {
        $origBase = $this->app->basePath();
        $origApp = $this->app->path();
        $temp = sys_get_temp_dir().'/tabula-view-gen-'.bin2hex(random_bytes(5));
        (new Filesystem)->ensureDirectoryExists($temp.'/app');
        (new Filesystem)->ensureDirectoryExists($temp.'/resources');

        $this->app->setBasePath($temp);
        $this->app->useAppPath($temp.'/app');

        try {
            $this->artisan('make:table-view', [
                'name' => 'Heatmap',
                '--vue' => true,
            ])->assertExitCode(0);

            $phpFile = $temp.'/app/Tables/Views/HeatmapView.php';
            $vueFile = $temp.'/resources/js/components/tables/views/HeatmapView.vue';

            $this->assertFileExists($phpFile);
            $this->assertFileExists($vueFile);

            $phpContents = (string) file_get_contents($phpFile);
            $this->assertStringContainsString('class HeatmapView extends TableViewMode', $phpContents);
            $this->assertStringContainsString("return 'heatmap';", $phpContents);
            $this->assertStringContainsString("return 'app:view-heatmap';", $phpContents);

            $vueContents = (string) file_get_contents($vueFile);
            $this->assertStringContainsString('ViewModeComponentProps', $vueContents);

            // Second run without --force returns failure.
            $this->artisan('make:table-view', ['name' => 'Heatmap'])->assertExitCode(1);
            $this->artisan('make:table-view', ['name' => 'Heatmap', '--force' => true])->assertExitCode(0);
        } finally {
            $this->app->setBasePath($origBase);
            $this->app->useAppPath($origApp);
            (new Filesystem)->deleteDirectory($temp);
        }
    }
}

final class ViewModeOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowGuestMutations();
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            KanbanView::make()
                ->groupBy('status', KanbanOrderWorkflow::class)
                ->cardTitle('order_number')
                ->authorizeMove(static fn (Request $req, Order $order): bool => $req->boolean('allow_move'))
                ->onMove(static function (Order $order, KanbanOrderWorkflow $next): ComponentInteractionResult {
                    $order->update(['status' => $next->value]);

                    return ComponentInteractionResult::updated($order, 'Moved card');
                }),
            CalendarView::make()
                ->dateColumn('ordered_at')
                ->endDateColumn('due_at')
                ->titleColumn('order_number')
                ->authorizeReschedule(static fn (Request $req, Order $order): bool => $req->boolean('allow_reschedule'))
                ->onReschedule(static function (Order $order, string $date, ?string $endDate): ComponentInteractionResult {
                    $order->update([
                        'ordered_at' => $date,
                        'due_at' => $endDate ?? $order->due_at,
                    ]);

                    return ComponentInteractionResult::updated($order, 'Rescheduled');
                }),
            MapView::make()
                ->latColumn('amount_cents')
                ->lngColumn('amount_cents')
                ->titleColumn('order_number')
                ->filterByViewport(),
            CustomViewMode::make('heatmap', 'Heatmap')
                ->component('app:view-heatmap')
                ->props(['metric' => 'amount_cents']),
            CustomViewMode::make('ops_only', 'Ops Only')
                ->authorize(static fn (Request $req): bool => $req->boolean('allow_ops')),
        ];
    }
}

final class PolicyBoardOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(BoardOrderPolicy::class)
            ->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: true);
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            KanbanView::make()
                ->groupBy('status', KanbanOrderWorkflow::class)
                ->onMove(static function (Order $order, KanbanOrderWorkflow $next): ComponentInteractionResult {
                    $order->update(['status' => $next->value]);

                    return ComponentInteractionResult::updated($order);
                }),
            CalendarView::make()
                ->dateColumn('ordered_at')
                ->onReschedule(static function (Order $order, string $date): ComponentInteractionResult {
                    $order->update(['ordered_at' => $date]);

                    return ComponentInteractionResult::updated($order);
                }),
        ];
    }
}

final class BoardOrderPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return $user !== null;
    }

    public function update(?GenericUser $user, Order $order): bool
    {
        return $user !== null && ($user->role ?? null) === 'editor' && $order->status !== 'locked';
    }
}

final class SchemaDeniedBoardOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(SchemaEditorOnlyPolicy::class);
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            KanbanView::make()
                ->groupBy('status', KanbanOrderWorkflow::class)
                ->onMove(static fn (Order $order, string $next) => ComponentInteractionResult::updated($order)),
            CalendarView::make()
                ->dateColumn('ordered_at')
                ->onReschedule(static fn (Order $order, string $date) => ComponentInteractionResult::updated($order)),
        ];
    }
}

final class SchemaEditorOnlyPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return $user !== null;
    }

    public function update(?GenericUser $user = null): bool
    {
        return $user !== null && ($user->role ?? null) === 'editor';
    }
}
