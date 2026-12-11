<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\ActionContext;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\CreateAction;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\EditAction;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\RowDetail;
use Tabula\Exports\ExportConfig;
use Tabula\Http\Controllers\TableGetController;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableConfig;
use Tests\TestCase;

final class UnauthorizedPermissionMessagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_guest_and_authenticated_users_receive_clear_contextual_permission_messages_across_endpoints(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        $guestEnterpriseRowKey = (string) $this->getJson('/demo/enterprise/data')
            ->assertOk()
            ->json('data.0._key');

        // Guest denials include explicit sign-in guidance + action context
        $this->postJson('/demo/enterprise/export', ['format' => 'csv', 'scope' => 'filtered'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to export data.');

        $this->getJson('/demo/enterprise/import/template')
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to download import templates.');

        $this->postJson('/demo/enterprise/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('orders.csv', "order_number\nORD-1"),
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to import data.');

        $this->postJson('/demo/enterprise/action', [
            'scope' => 'row',
            'action' => 'edit',
            'row_key' => $guestEnterpriseRowKey,
            'input' => [],
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to execute this action.');

        $this->postJson('/demo/enterprise/set', [
            'operation' => 'component_interaction',
            'row_key' => $guestEnterpriseRowKey,
            'column' => 'is_priority',
            'interaction' => 'toggle',
            'payload' => ['value' => true],
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to edit this field.');

        $this->postJson('/demo/automation-and-schema/set', [
            'operation' => 'save_view',
            'name' => 'Guest View',
            'state' => ['filters' => ['status' => 'pending']],
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to save or manage views.');

        // Viewer (authenticated) receives clear permission denial without guest sign-in prompt
        $this->actingAs($viewer);
        $viewerEnterpriseRowKey = (string) $this->getJson('/demo/enterprise/data')
            ->assertOk()
            ->json('data.0._key');

        $this->postJson('/demo/enterprise/action', [
            'scope' => 'row',
            'action' => 'edit',
            'row_key' => $viewerEnterpriseRowKey,
            'input' => [],
        ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to execute this action.');

        $this->getJson('/demo/enterprise/import/template')
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to download import templates.');

        $this->postJson('/demo/enterprise/set', [
            'operation' => 'component_interaction',
            'row_key' => $viewerEnterpriseRowKey,
            'column' => 'is_priority',
            'interaction' => 'toggle',
            'payload' => ['value' => true],
        ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to edit this field.');

        // Manager still denied on admin-only force_delete & frozen snapshot deletion
        $this->actingAs($manager);
        $managerEnterpriseRowKey = (string) $this->getJson('/demo/enterprise/data')
            ->assertOk()
            ->json('data.0._key');

        $this->postJson('/demo/enterprise/action', [
            'scope' => 'row',
            'action' => 'force_delete',
            'row_key' => $managerEnterpriseRowKey,
            'input' => [],
        ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to execute this action.');

        $this->deleteJson('/demo/audit-and-collaboration/frozen-snapshots/01J0000000FRZSNP0000000002')
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to delete frozen snapshots.');
    }

    public function test_custom_policy_response_deny_messages_are_preserved_on_http_403_responses(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $customPolicyTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(CustomDenyOrderPolicy::class);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                ];
            }

            public function export(): ?ExportConfig
            {
                return ExportConfig::make()->formats(['csv'])->filename('custom-policy');
            }

            public function import(): ?ImportConfig
            {
                return ImportConfig::make()
                    ->formats(['csv'])
                    ->columns([ImportColumn::make('order_number', 'Order #')]);
            }

            public function headerActions(): array
            {
                return [
                    CreateAction::make('create', 'Create Order')
                        ->fields([ActionField::text('order_number', 'Order #')])
                        ->handle(static fn (): ActionResult => ActionResult::success('ok')),
                ];
            }

            public function rowActions(): array
            {
                return [
                    EditAction::make('edit', 'Edit Order')
                        ->fields([ActionField::text('order_number', 'Order #')])
                        ->handle(static fn (): ActionResult => ActionResult::success('ok')),
                ];
            }
        };

        Route::table('/test-custom-policy-deny', $customPolicyTable::class)->name('test.custom_policy_deny');
        app()->instance($customPolicyTable::class, $customPolicyTable);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();

        // Guest hitting export receives exact Response::deny(...) message from policy
        auth()->logout();
        $this->postJson('/test-custom-policy-deny/export', ['format' => 'csv', 'scope' => 'filtered'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Month-end audit lock: exports are temporarily suspended.');

        // Authenticated viewer hitting import template receives exact Response::deny(...) message
        $this->actingAs($viewer)
            ->getJson('/test-custom-policy-deny/import/template')
            ->assertForbidden()
            ->assertJsonPath('message', 'Only compliance officers can import during freeze.');

        // Generic Response::deny('This action is unauthorized.') is replaced by clear contextual message
        auth()->logout();
        $this->postJson('/test-custom-policy-deny/action', [
            'scope' => 'table',
            'action' => 'create',
            'input' => [],
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to execute this action.');

        $this->actingAs($viewer);
        $viewerRowKey = (string) $this->getJson('/test-custom-policy-deny')
            ->assertOk()
            ->json('data.0._key');

        $this->postJson('/test-custom-policy-deny/action', [
            'scope' => 'row',
            'action' => 'edit',
            'row_key' => $viewerRowKey,
            'input' => [],
        ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to execute this action.');
    }

    public function test_custom_authorization_exception_message_is_preserved_across_table_routes(): void
    {
        $customDenyTable = new class extends AbstractTable
        {
            public function authorize(Request $request): bool
            {
                throw new AuthorizationException('Custom workspace suspension: contact billing support.');
            }

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('id')];
            }
        };

        Route::table('/test-custom-deny', $customDenyTable::class)->name('test.custom_deny');
        app()->instance($customDenyTable::class, $customDenyTable);

        $this->getJson('/test-custom-deny')
            ->assertForbidden()
            ->assertJsonPath('message', 'Custom workspace suspension: contact billing support.');

        // Generic Laravel AuthorizationException('This action is unauthorized.') inside authorize()
        // still resolves cleanly to the contextual guest view message instead of generic boilerplate.
        $genericDenyTable = new class extends AbstractTable
        {
            public function authorize(Request $request): bool
            {
                throw new AuthorizationException('This action is unauthorized.');
            }

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('id')];
            }
        };

        Route::table('/test-generic-deny', $genericDenyTable::class)->name('test.generic_deny');
        app()->instance($genericDenyTable::class, $genericDenyTable);

        $this->getJson('/test-generic-deny')
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to view this table.');

        // Direct controller unauthorized response also delegates to UnauthorizedMessageResolver
        $viewer = new User;
        $viewer->role = UserRole::Viewer;
        $userRequest = Request::create('/orders', 'GET');
        $userRequest->setUserResolver(static fn (): User => $viewer);

        $resolved = UnauthorizedMessageResolver::resolve(
            $userRequest,
            'view this table',
            new AuthorizationException('This action is unauthorized.'),
        );
        $this->assertSame('You do not have permission to view this table.', $resolved);
        $this->assertTrue(class_exists(TableGetController::class));
    }

    public function test_falls_back_safely_on_http_requests_when_vendor_translations_are_incomplete(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();

        Lang::addLines([
            'tabula.errors.unauthorized' => 'This action is unauthorized.',
            'tabula.errors.action_unauthorized' => 'tabula::tabula.errors.action_unauthorized',
            'tabula.errors.guest_unauthorized' => 'tabula::tabula.errors.guest_unauthorized',
            'tabula.errors.guest_action_unauthorized' => 'tabula::tabula.errors.guest_action_unauthorized',
        ], 'en', 'tabula');

        $this->postJson('/demo/enterprise/export', ['format' => 'csv', 'scope' => 'filtered'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to export data.');

        $this->actingAs($viewer)
            ->postJson('/demo/enterprise/action', ['scope' => 'table', 'action' => 'create', 'input' => []])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to execute this action.');
    }

    public function test_row_detail_and_partial_bulk_actions_preserve_custom_policy_response_deny_messages(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $rowDenyTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->usePolicy(RowActionCustomDenyPolicy::class)
                    ->allowRowSelection(true);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                ];
            }

            public function rowComponent(): ?RowComponent
            {
                return ExpandableRow::make()
                    ->detail(static function (RowDetail $detail): void {
                        $detail->actions([
                            EditAction::make('detail_edit', 'Detail Edit')
                                ->fields([ActionField::text('order_number', 'Order #')])
                                ->handle(static fn (): ActionResult => ActionResult::success('ok')),
                        ]);
                    });
            }

            public function rowActions(): array
            {
                return [
                    EditAction::make('edit', 'Edit Order')
                        ->fields([ActionField::text('order_number', 'Order #')])
                        ->handle(static fn (): ActionResult => ActionResult::success('ok')),
                    DeleteAction::make('delete', 'Delete Order')
                        ->handle(static fn (): ActionResult => ActionResult::success('ok')),
                ];
            }

            public function bulkActions(): array
            {
                return [
                    BulkAction::make('partial_update', 'Partial Update')
                        ->policyAbility('update')
                        ->allowPartialFailures()
                        ->handle(static fn (): ActionResult => ActionResult::success('ok')),
                    BulkAction::make('partial_archive_exec', 'Partial Archive')
                        ->allowPartialFailures()
                        ->handle(static function (Order $order, array $input, Request $request, ActionContext $context): ActionResult {
                            if (! PolicyResolver::allows($request, $context->config, $context->table, 'archive', $order)) {
                                throw new AuthorizationException('This action is unauthorized.');
                            }

                            return ActionResult::success('ok');
                        }),
                ];
            }
        };

        Route::table('/test-row-policy-deny', $rowDenyTable::class)->name('test.row_policy_deny');
        app()->instance($rowDenyTable::class, $rowDenyTable);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();

        $this->actingAs($viewer);
        $rowKey = (string) $this->getJson('/test-row-policy-deny')
            ->assertOk()
            ->json('data.0._key');
        $this->assertNotSame('', $rowKey);

        // Single-row EditAction preserves custom Response::deny(...) from update() policy
        $this->postJson('/test-row-policy-deny/action', [
            'scope' => 'row',
            'action' => 'edit',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertForbidden()
            ->assertJsonPath('message', 'Quarter-end ledger lock: row edits are blocked by policy.');

        // Single-row DeleteAction preserves unconditional Response::deny(...) from delete() policy
        $this->postJson('/test-row-policy-deny/action', [
            'scope' => 'row',
            'action' => 'delete',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertForbidden()
            ->assertJsonPath('message', 'Retention hold: row deletions are prohibited.');

        // Detail-panel action preserves custom Response::deny(...) from update() policy
        $this->postJson('/test-row-policy-deny/action', [
            'scope' => 'detail',
            'action' => 'detail_edit',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertForbidden()
            ->assertJsonPath('message', 'Quarter-end ledger lock: row edits are blocked by policy.');

        // Partial-failure bulk pre-check preserves per-row policy Response::deny(...)
        $this->postJson('/test-row-policy-deny/action', [
            'scope' => 'bulk',
            'action' => 'partial_update',
            'keys' => [$rowKey],
            'input' => [],
        ])->assertOk()
            ->assertJsonPath('meta.failed_count', 1)
            ->assertJsonPath('meta.partial_failures.0.code', 'unauthorized')
            ->assertJsonPath('meta.partial_failures.0.message', 'Quarter-end ledger lock: row edits are blocked by policy.');

        // Partial-failure bulk AuthorizationException catch preserves PolicyResolver denial instead of double-consuming it
        $this->postJson('/test-row-policy-deny/action', [
            'scope' => 'bulk',
            'action' => 'partial_archive_exec',
            'keys' => [$rowKey],
            'input' => [],
        ])->assertOk()
            ->assertJsonPath('meta.failed_count', 1)
            ->assertJsonPath('meta.partial_failures.0.code', 'unauthorized')
            ->assertJsonPath('meta.partial_failures.0.message', 'Archive quota frozen: policy denied during execution.');
    }
}

final class CustomDenyOrderPolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, ?Order $order = null): bool
    {
        return true;
    }

    public function create(?User $user): AccessResponse
    {
        return AccessResponse::deny('This action is unauthorized.');
    }

    public function update(?User $user, ?Order $order = null): bool
    {
        return false;
    }

    public function export(?User $user): AccessResponse
    {
        return AccessResponse::deny('Month-end audit lock: exports are temporarily suspended.');
    }

    public function import(?User $user): AccessResponse
    {
        return AccessResponse::deny('Only compliance officers can import during freeze.');
    }
}

final class RowActionCustomDenyPolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, ?Order $order = null): bool
    {
        return true;
    }

    public function update(?User $user, ?Order $order = null): AccessResponse|bool
    {
        if ($order === null) {
            return true;
        }

        return AccessResponse::deny('Quarter-end ledger lock: row edits are blocked by policy.');
    }

    public function delete(?User $user, ?Order $order = null): AccessResponse
    {
        return AccessResponse::deny('Retention hold: row deletions are prohibited.');
    }

    public function archive(?User $user, ?Order $order = null): AccessResponse|bool
    {
        if ($order === null) {
            return true;
        }

        return AccessResponse::deny('Archive quota frozen: policy denied during execution.');
    }
}
