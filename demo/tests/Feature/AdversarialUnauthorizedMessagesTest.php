<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;
use App\Policies\OrderPolicy;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\RowAction;
use Tabula\Ai\AiConfig;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertMetric;
use Tabula\Attachments\AttachmentConfig;
use Tabula\Columns\AttachmentColumn;
use Tabula\Columns\TextColumn;
use Tabula\Comments\CommentsConfig;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\RowDetail;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\FrozenSnapshots\FrozenSnapshotConfig;
use Tabula\History\ChangeHistoryConfig;
use Tabula\TableConfig;
use Tests\TestCase;

final class AdversarialUnauthorizedMessagesTest extends TestCase
{
    use RefreshDatabase;

    private bool $seeded = false;

    public function test_enterprise_sub_endpoints_emit_contextual_guest_and_viewer_403_messages(): void
    {
        $this->ensureDemoSeeded();

        $this->getJson('/demo/extensions/embed')
            ->assertForbidden();

        $viewer = $this->userWithRole(UserRole::Viewer);
        $manager = $this->userWithRole(UserRole::Manager);

        $this->actingAs($manager);
        $rowKey = (string) $this->getJson('/demo/enterprise/data')
            ->assertOk()
            ->json('data.0._key');
        $this->assertNotSame('', $rowKey);

        // Switch back to guest persona cleanly via demo persona controller
        $this->switchToGuest();

        $this->postJson('/demo/enterprise/lock/release', ['row_key' => $rowKey])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to lock or unlock rows.');

        $collabRowKey = (string) $this->actingAs($manager)
            ->getJson('/demo/audit-and-collaboration/data')
            ->assertOk()
            ->json('data.0._key');
        $this->assertNotSame('', $collabRowKey);

        $this->switchToGuest();

        $this->postJson('/demo/audit-and-collaboration/reveal', ['row_key' => $collabRowKey, 'column' => 'tax_id'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to reveal sensitive values.');

        $this->postJson('/demo/audit-and-collaboration/reveal/copy', [
            'row_key' => $collabRowKey,
            'column' => 'tax_id',
            'audit_id' => '00000000-0000-0000-0000-000000000001',
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to copy sensitive values.');

        $this->actingAs($viewer)
            ->postJson('/demo/audit-and-collaboration/reveal', ['row_key' => $collabRowKey, 'column' => 'tax_id'])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to reveal sensitive values.');

        $this->actingAs($viewer)
            ->getJson('/demo/enterprise/row/tampered-key-does-not-exist/details')
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to access this row.');

        $this->switchToGuest();

        $this->getJson('/demo/analytics-and-ingestion/import/profiles')
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to view import mapping profiles.');
    }

    public function test_collaboration_frozen_snapshots_and_import_profiles_distinguish_guest_and_user_403_reasons(): void
    {
        $this->ensureDemoSeeded();

        $manager = $this->userWithRole(UserRole::Manager);
        $viewer = $this->userWithRole(UserRole::Viewer);
        $admin = $this->userWithRole(UserRole::Admin);

        $this->actingAs($manager);
        $collabRowKey = (string) $this->getJson('/demo/audit-and-collaboration/data')
            ->assertOk()
            ->json('data.0._key');
        $this->assertNotSame('', $collabRowKey);

        $commentId = (string) $this->actingAs($manager)
            ->postJson('/demo/audit-and-collaboration/set', [
                'operation' => 'create_comment',
                'row_key' => $collabRowKey,
                'body' => 'Manager comment for ownership test',
            ])
            ->assertCreated()
            ->json('comment.id');
        $this->assertNotSame('', $commentId);

        $snapshotId = (string) $this->actingAs($admin)
            ->postJson('/demo/audit-and-collaboration/frozen-snapshots', [
                'period_label' => '2026-Q4',
                'title' => 'Q4 Close Check',
                'sync' => true,
            ])
            ->assertCreated()
            ->json('snapshot.id');
        $this->assertNotSame('', $snapshotId);

        $this->switchToGuest();

        $this->postJson('/demo/audit-and-collaboration/set', [
            'operation' => 'create_comment',
            'row_key' => $collabRowKey,
            'body' => 'Guest attempted comment',
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to post comments.');

        $this->postJson('/demo/audit-and-collaboration/set', [
            'operation' => 'mark_comments_read',
            'row_key' => $collabRowKey,
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to view comments.');

        $this->actingAs($viewer)
            ->postJson('/demo/audit-and-collaboration/set', [
                'operation' => 'delete_comment',
                'row_key' => $collabRowKey,
                'comment_id' => $commentId,
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to manage comments.');

        $this->switchToGuest();

        $this->postJson('/demo/audit-and-collaboration/frozen-snapshots/'.$snapshotId.'/sign-off', [
            'note' => 'Guest sign-off attempt',
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to sign off frozen snapshots.');

        $this->actingAs($viewer)
            ->postJson('/demo/audit-and-collaboration/frozen-snapshots/'.$snapshotId.'/sign-off', [
                'note' => 'Viewer sign-off attempt',
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to sign off frozen snapshots.');

        $this->switchToGuest();

        $this->postJson('/demo/analytics-and-ingestion/import/profiles', [
            'name' => 'Guest Mapping',
            'mapping' => ['order_number' => 'order_number'],
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to manage import mapping profiles.');

        $this->actingAs($viewer)
            ->postJson('/demo/analytics-and-ingestion/import/profiles', [
                'name' => 'Viewer Mapping',
                'mapping' => ['order_number' => 'order_number'],
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to manage import mapping profiles.');
    }

    public function test_table_set_operations_emit_contextual_guest_and_user_403_messages(): void
    {
        $this->ensureDemoSeeded();

        Route::table('/_test/set-auth-table', AdversarialSetOperationsTable::class)
            ->name('test.set_auth');

        $manager = $this->userWithRole(UserRole::Manager);
        $viewer = $this->userWithRole(UserRole::Viewer);

        $this->actingAs($manager);
        $rowKey = (string) $this->getJson('/_test/set-auth-table')
            ->assertOk()
            ->json('data.0._key');
        $this->assertNotSame('', $rowKey);

        $this->switchToGuest();

        $this->postJson('/_test/set-auth-table/set', [
            'operation' => 'save_preferences',
            'preferences' => ['per_page' => 25],
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to save table preferences.');

        $this->postJson('/_test/set-auth-table/set', [
            'operation' => 'save_view',
            'name' => 'Guest View',
            'state' => ['perPage' => 15],
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to save or manage views.');

        $this->postJson('/_test/set-auth-table/set', [
            'operation' => 'create_snapshot',
            'state' => ['perPage' => 15],
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to create shareable snapshots.');

        $this->postJson('/_test/set-auth-table/set', [
            'operation' => 'create_schedule',
            'name' => 'Weekly Orders',
            'cadence' => ['frequency' => 'weekly', 'time' => '09:00', 'timezone' => 'UTC', 'weekday' => 1],
            'format' => 'csv',
            'scope' => 'filtered',
            'recipients' => ['ops@example.com'],
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to manage scheduled reports.');

        $this->postJson('/_test/set-auth-table/set', [
            'operation' => 'create_alert',
            'name' => 'Revenue Drop',
            'metric' => 'count',
            'operator' => 'lt',
            'threshold' => 10,
            'cadence' => ['frequency' => 'daily', 'time' => '08:00', 'timezone' => 'UTC'],
            'recipients' => ['ops@example.com'],
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to manage table alerts.');

        $this->postJson('/_test/set-auth-table/set', [
            'operation' => 'save_formula_column',
            'key' => 'double_amount',
            'label' => 'Double',
            'expression' => 'amount_cents * 2',
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to manage formula columns.');

        $this->postJson('/_test/set-auth-table/set', [
            'operation' => 'acquire_lock',
            'row_key' => $rowKey,
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to lock or unlock rows.');

        $this->postJson('/_test/set-auth-table/set', [
            'operation' => 'audit_ai_brief_copy',
            'format' => 'markdown',
            'included_snapshot' => false,
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to record AI brief copy audit events.');

        $this->actingAs($viewer)
            ->postJson('/_test/set-auth-table/set', [
                'operation' => 'create_schedule',
                'name' => 'Weekly Orders',
                'cadence' => ['frequency' => 'weekly', 'time' => '09:00', 'timezone' => 'UTC', 'weekday' => 1],
                'format' => 'csv',
                'scope' => 'filtered',
                'recipients' => ['ops@example.com'],
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to manage scheduled reports.');
    }

    public function test_custom_response_deny_messages_are_preserved_across_history_attachments_snapshots_details_and_ai(): void
    {
        $this->ensureDemoSeeded();

        Route::table('/_test/custom-deny-subresources', AdversarialSubResourceDenyTable::class)
            ->name('test.custom_deny_sub');

        $manager = $this->userWithRole(UserRole::Manager);
        $this->actingAs($manager);
        $rowKey = (string) $this->getJson('/_test/custom-deny-subresources')
            ->assertOk()
            ->json('data.0._key');
        $this->assertNotSame('', $rowKey);

        Gate::policy(Order::class, AdversarialSubResourceDenyPolicy::class);

        try {
            $this->actingAs($manager)
                ->getJson('/_test/custom-deny-subresources/row/'.$rowKey.'/details')
                ->assertForbidden()
                ->assertJsonPath('message', 'Row record is restricted to Compliance officers.');

            $this->actingAs($manager)
                ->getJson('/_test/custom-deny-subresources/row/'.$rowKey.'/history')
                ->assertForbidden()
                ->assertJsonPath('message', 'Audit ledger is sealed during quarter-end close.');

            $this->actingAs($manager)
                ->getJson('/_test/custom-deny-subresources/attachments/'.$rowKey.'/attachments')
                ->assertForbidden()
                ->assertJsonPath('message', 'Attachment vault requires clearance token.');

            $this->actingAs($manager)
                ->post('/_test/custom-deny-subresources/attachments/'.$rowKey.'/attachments', [
                    'file' => UploadedFile::fake()->create('invoice.pdf', 10, 'application/pdf'),
                ], ['Accept' => 'application/json'])
                ->assertForbidden()
                ->assertJsonPath('message', 'Attachment uploads disabled by DLP policy.');

            $this->actingAs($manager)
                ->getJson('/_test/custom-deny-subresources/frozen-snapshots')
                ->assertForbidden()
                ->assertJsonPath('message', 'Snapshot archive locked by legal hold.');

            $this->actingAs($manager)
                ->postJson('/_test/custom-deny-subresources/ai/chart-resolve', [
                    'prompt' => 'Revenue by status',
                ])
                ->assertForbidden()
                ->assertJsonPath('message', 'Chart generation quota suspended for this workspace.');
        } finally {
            Gate::policy(Order::class, OrderPolicy::class);
        }
    }

    public function test_ai_query_multi_capability_check_preserves_custom_response_deny_reason(): void
    {
        $this->ensureDemoSeeded();

        Route::table('/_test/ai-multi-deny-query', AdversarialAiMultiDenyTable::class)
            ->name('test.ai_multi_deny_query');

        $manager = $this->userWithRole(UserRole::Manager);
        Gate::policy(Order::class, AdversarialAiMultiDenyPolicy::class);

        try {
            $this->actingAs($manager)
                ->postJson('/_test/ai-multi-deny-query/ai/query', [
                    'prompt' => 'Show top orders',
                    'intent' => 'auto',
                ])
                ->assertForbidden()
                ->assertJsonPath('message', 'Custom AI freeze: natural-language queries are paused during close.');
        } finally {
            Gate::policy(Order::class, OrderPolicy::class);
        }
    }

    public function test_ai_propose_action_multi_capability_check_preserves_custom_response_deny_reason(): void
    {
        $this->ensureDemoSeeded();

        Route::table('/_test/ai-multi-deny-propose', AdversarialAiMultiDenyTable::class)
            ->name('test.ai_multi_deny_propose');

        $manager = $this->userWithRole(UserRole::Manager);
        Gate::policy(Order::class, AdversarialAiMultiDenyPolicy::class);

        try {
            $this->actingAs($manager)
                ->postJson('/_test/ai-multi-deny-propose/ai/action/propose', [
                    'prompt' => 'Mark selected orders as paid',
                ])
                ->assertForbidden()
                ->assertJsonPath('message', 'Custom AI action ban: row actions blocked.');
        } finally {
            Gate::policy(Order::class, OrderPolicy::class);
        }
    }

    private function ensureDemoSeeded(): void
    {
        if (! $this->seeded) {
            $this->seed(DemoShowcaseSeeder::class);
            $this->seeded = true;
        }
    }

    private function switchToGuest(): void
    {
        $this->post('/demo/persona', ['persona' => 'guest']);
    }

    private function userWithRole(UserRole $role): User
    {
        return User::query()->where('role', $role)->firstOrFail();
    }
}

final class AdversarialSetOperationsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->component(EditableTextCell::make()),
            TextColumn::make('amount_cents'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $isSignedIn = static fn (Request $request): bool => $request->user() !== null;
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        $config
            ->allowGuestMutations(false)
            ->lockOnEdit(enabled: true)
            ->preferenceDriver('database')
            ->stateDriver('database')
            ->allowSavedViews(true, allowShared: true)
            ->shareableSnapshots(true, authorize: $canMutate)
            ->formulaColumns(static function (FormulaColumnsConfig $formulas) use ($canMutate): void {
                $formulas->authorizeManage($canMutate);
            })
            ->ai(static fn (AiConfig $ai): AiConfig => $ai->authorize($isSignedIn)->summarize(true)->copyableBrief(true, auditCopies: true));
    }

    public function export(): ExportConfig
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return ExportConfig::make()
            ->formats(['csv'])
            ->authorize($canMutate)
            ->selfServiceSchedules(
                ScheduledReportConfig::make()->authorize($canMutate),
            );
    }

    public function alerts(): ?AlertConfig
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return AlertConfig::make()
            ->authorize($canMutate)
            ->metrics([AlertMetric::rowCount('Orders')]);
    }
}

final class AdversarialSubResourceDenyTable extends AbstractTable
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
            TextColumn::make('amount_cents'),
            AttachmentColumn::make('attachments'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy()
            ->changeHistory(static fn (ChangeHistoryConfig $history) => $history->driver('database'))
            ->attachments(static fn (AttachmentConfig $attachments) => $attachments->enabled(true)->allowUpload(true))
            ->frozenSnapshots(FrozenSnapshotConfig::make()->storeDriver('database')->blobDriver('filesystem'))
            ->comments(CommentsConfig::make())
            ->ai(static fn (AiConfig $ai): AiConfig => $ai->chartComposer(true));
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()
            ->detail(static function (RowDetail $detail): void {
                $detail->keyValue(['Amount' => 'amount_cents']);
            });
    }
}

final class AdversarialSubResourceDenyPolicy
{
    public function viewAny(?User $user = null): bool
    {
        return true;
    }

    public function view(?User $user, Order $order): AccessResponse
    {
        return AccessResponse::deny('Row record is restricted to Compliance officers.');
    }

    public function viewChangeHistory(?User $user, ?Order $order = null): AccessResponse
    {
        return AccessResponse::deny('Audit ledger is sealed during quarter-end close.');
    }

    public function viewAttachments(?User $user, ?Order $order = null): AccessResponse
    {
        return AccessResponse::deny('Attachment vault requires clearance token.');
    }

    public function uploadAttachment(?User $user, ?Order $order = null): AccessResponse
    {
        return AccessResponse::deny('Attachment uploads disabled by DLP policy.');
    }

    public function viewFrozenSnapshot(?User $user = null): AccessResponse
    {
        return AccessResponse::deny('Snapshot archive locked by legal hold.');
    }

    public function aiChartComposer(?User $user = null): AccessResponse
    {
        return AccessResponse::deny('Chart generation quota suspended for this workspace.');
    }
}

final class AdversarialAiMultiDenyTable extends AbstractTable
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
            TextColumn::make('amount_cents'),
        ];
    }

    public function actions(): array
    {
        return [
            RowAction::make('mark_paid')->label('Mark Paid')->action(static fn (): ActionResult => ActionResult::success('ok')),
            BulkAction::make('bulk_mark_paid')->label('Bulk Mark Paid')->action(static fn (): ActionResult => ActionResult::success('ok')),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy()
            ->allowRowSelection(true)
            ->ai(static fn (AiConfig $ai): AiConfig => $ai
                ->query(true)
                ->compareRows(true)
                ->actions(true)
                ->bulkActions(true));
    }
}

final class AdversarialAiMultiDenyPolicy
{
    public function viewAny(?User $user = null): bool
    {
        return true;
    }

    public function aiQuery(?User $user = null): AccessResponse
    {
        return AccessResponse::deny('Custom AI freeze: natural-language queries are paused during close.');
    }

    public function aiCompareRows(?User $user = null): bool
    {
        return false;
    }

    public function aiActions(?User $user = null): AccessResponse
    {
        return AccessResponse::deny('Custom AI action ban: row actions blocked.');
    }

    public function aiBulkActions(?User $user = null): bool
    {
        return false;
    }
}
