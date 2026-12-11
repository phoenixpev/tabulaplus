<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class DemoAuditAndCollaborationShowcaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_audit_and_collaboration_page_renders_schema_nav_and_redacted_telemetry(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Audit.vue'));
        $collabShouldExist = is_file(resource_path('js/Pages/Demo/Collaboration.vue'));

        $response = $this->get('/demo/audit')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Audit', shouldExist: $shouldExist)
                ->has('demoNav', 43)
                ->where('demoNav.32', [
                    'key' => 'audit',
                    'group' => 'enterprise-gov',
                    'label' => 'Audit, Snapshots & Break-Glass',
                    'href' => '/demo/audit',
                    'description' => 'Change history, frozen period snapshots & break-glass PII',
                    'active' => true,
                ])
                ->where('auditTable.schema.name', 'audit_orders')
                ->where('auditTable.schema.inertia_prop', 'auditTable')
                ->where('auditTable.schema.url_param_prefix', 'audit_orders')
                ->where('auditTelemetry.change_history_count', 6)
                ->has('auditTelemetry.recent_change_history', 6)
                ->has('auditTelemetry.frozen_snapshots', 2)
                ->has('auditTelemetry.pii_reveal_audits', 3),
            );

        $this->get('/demo/collaboration')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Collaboration', shouldExist: $collabShouldExist)
                ->has('demoNav', 43)
                ->where('demoNav.33', [
                    'key' => 'collaboration',
                    'group' => 'enterprise-gov',
                    'label' => 'Comments, Mentions & Merge',
                    'href' => '/demo/collaboration',
                    'description' => 'Threaded cell comments, @mentions & two-phase record merge',
                    'active' => true,
                ])
                ->where('collaborationTable.schema.name', 'collaboration_orders')
                ->where('collaborationTable.schema.inertia_prop', 'collaborationTable')
                ->where('collaborationTable.schema.url_param_prefix', 'collab')
                ->where('collaborationTelemetry.comments_total', 5)
                ->where('collaborationTelemetry.comments_unresolved', 3)
                ->where('collaborationTelemetry.comment_mentions_count', 2),
            );

        // Zero plaintext PII tax_id leak in page HTML/props
        $content = (string) $response->getContent();
        $seededTaxIds = Order::query()
            ->with('customer')
            ->orderBy('order_number')
            ->limit(10)
            ->get()
            ->map(static fn (Order $o): ?string => $o->customer?->tax_id)
            ->filter()
            ->all();

        foreach ($seededTaxIds as $taxId) {
            $this->assertStringNotContainsString($taxId, $content);
        }
    }

    public function test_feat36_change_history_timeline_snapshot_and_field_revert_boundaries(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        $firstOrder = Order::query()->orderBy('order_number')->firstOrFail();
        $guestKey = $this->encodeKeyFor($firstOrder, null);
        $viewerKey = $this->encodeKeyFor($firstOrder, $viewer);
        $managerKey = $this->encodeKeyFor($firstOrder, $manager);

        // Guest & Viewer can view change history timeline & point-in-time snapshot
        auth()->logout();
        $historyRes = $this->getJson('/demo/audit/row/'.urlencode($guestKey).'/history')
            ->assertOk()
            ->assertJsonStructure(['entries', 'has_more', 'version']);
        $this->assertNotEmpty($historyRes->json('entries'));

        $version = (string) $historyRes->json('version');
        $entryId = (string) $historyRes->json('entries.0.id');
        $this->getJson('/demo/audit/row/'.urlencode($guestKey).'/history/snapshot?entry_id='.urlencode($entryId))
            ->assertOk();

        // Guest and Viewer are forbidden from reverting fields
        $this->postJson('/demo/audit/row/'.urlencode($guestKey).'/history/revert', [
            'entry_id' => '01J0000000CHGHST0000000002',
            'mode' => 'field',
            'field' => 'notes',
            'version' => $version,
            'reason' => 'Unauthorized revert attempt',
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to revert changes.');

        $this->actingAs($viewer)
            ->postJson('/demo/audit/row/'.urlencode($viewerKey).'/history/revert', [
                'entry_id' => '01J0000000CHGHST0000000002',
                'mode' => 'field',
                'field' => 'notes',
                'version' => $version,
                'reason' => 'Viewer revert attempt',
            ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to revert changes.');

        // Manager can revert notes field with required reason
        $this->actingAs($manager)
            ->postJson('/demo/audit/row/'.urlencode($managerKey).'/history/revert', [
                'entry_id' => '01J0000000CHGHST0000000002',
                'mode' => 'field',
                'field' => 'notes',
                'version' => $version,
                'reason' => 'Restoring original intake notes per audit',
            ])
            ->assertOk();

        $this->assertSame('Initial intake', $firstOrder->fresh()?->notes);
    }

    public function test_feat37_frozen_snapshots_verify_capture_sign_off_and_delete_permissions(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();

        // Seeded Q3-2026 Close snapshot passes cryptographic integrity verification on read
        $this->getJson('/demo/audit/frozen-snapshots')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/demo/audit/frozen-snapshots/01J0000000FRZSNP0000000001')
            ->assertOk()
            ->assertJsonPath('integrity.status', 'verified')
            ->assertJsonPath('read_only', true);

        // Guest & Viewer forbidden from capturing or signing off snapshots
        $this->postJson('/demo/audit/frozen-snapshots', [
            'period_label' => 'Guest Capture',
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to create frozen snapshots.');

        $this->actingAs($viewer)
            ->postJson('/demo/audit/frozen-snapshots', [
                'period_label' => 'Viewer Capture',
            ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to create frozen snapshots.');

        $this->actingAs($viewer)
            ->postJson('/demo/audit/frozen-snapshots/01J0000000FRZSNP0000000002/sign-off', [
                'attestation_note' => 'Viewer sign-off attempt',
            ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to sign off frozen snapshots.');

        // Manager signs off Q4-2026 Ops Preview and captures a new snapshot
        $this->actingAs($manager)
            ->postJson('/demo/audit/frozen-snapshots/01J0000000FRZSNP0000000002/sign-off', [
                'attestation_note' => 'Operations preview verified for close.',
                'sign_off_role' => 'manager',
            ])
            ->assertOk()
            ->assertJsonPath('snapshot.status', 'signed_off');

        $captured = $this->actingAs($manager)
            ->postJson('/demo/audit/frozen-snapshots', [
                'period_label' => 'Dec-2026 Ad-Hoc Audit',
                'description' => 'Ad-hoc close verification snapshot',
            ])
            ->assertStatus(201);

        $newSnapshotId = (string) $captured->json('snapshot.id');
        $this->assertNotSame('', $newSnapshotId);

        // Manager cannot delete snapshot; Admin can delete unlocked snapshot (and cannot delete retention-locked Q3 snapshot)
        $this->actingAs($manager)
            ->deleteJson('/demo/audit/frozen-snapshots/'.urlencode($newSnapshotId))
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to delete frozen snapshots.');

        $this->actingAs($admin)
            ->deleteJson('/demo/audit/frozen-snapshots/01J0000000FRZSNP0000000001')
            ->assertStatus(423);

        $this->actingAs($admin)
            ->deleteJson('/demo/audit/frozen-snapshots/'.urlencode($newSnapshotId))
            ->assertOk();
    }

    public function test_feat38_break_glass_pii_reveal_enforces_roles_justification_audit_and_copy(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        $firstOrder = Order::query()->with('customer')->orderBy('order_number')->firstOrFail();
        $guestKey = $this->encodeKeyFor($firstOrder, null);
        $viewerKey = $this->encodeKeyFor($firstOrder, $viewer);
        $managerKey = $this->encodeKeyFor($firstOrder, $manager);

        // Guest & Viewer are forbidden from break-glass reveal
        auth()->logout();
        $this->postJson('/demo/audit/reveal', [
            'row_key' => $guestKey,
            'column' => 'tax_id',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Guest reveal attempt with valid note',
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to reveal sensitive values.');

        $this->actingAs($viewer)
            ->postJson('/demo/audit/reveal', [
                'row_key' => $viewerKey,
                'column' => 'tax_id',
                'reason_code' => 'support_ticket',
                'reason_note' => 'Viewer reveal attempt with valid note',
            ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to reveal sensitive values.');

        // Missing or short justification note fails 422
        $this->actingAs($manager)
            ->postJson('/demo/audit/reveal', [
                'row_key' => $managerKey,
                'column' => 'tax_id',
                'reason_code' => 'support_ticket',
                'reason_note' => 'short',
            ])->assertStatus(422);

        // Authorized Manager break-glass reveal returns plaintext, persists DB audit, and allows audited copy
        $revealRes = $this->actingAs($manager)
            ->postJson('/demo/audit/reveal', [
                'row_key' => $managerKey,
                'column' => 'tax_id',
                'reason_code' => 'fraud_review',
                'reason_note' => 'Investigating invoice tax mismatch ticket #4412',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('value', $firstOrder->customer?->tax_id)
            ->assertJsonPath('allow_copy', true);

        $auditId = (string) $revealRes->json('audit_id');
        $this->assertNotSame('', $auditId);
        $this->assertDatabaseHas('tabula_pii_reveal_audits', [
            'id' => $auditId,
            'outcome' => 'granted',
            'reason_code' => 'fraud_review',
        ]);

        $this->actingAs($manager)
            ->postJson('/demo/audit/reveal/copy', [
                'row_key' => $managerKey,
                'column' => 'tax_id',
                'audit_id' => $auditId,
            ])
            ->assertNoContent();

        $this->assertDatabaseHas('tabula_pii_reveal_audits', [
            'parent_audit_id' => $auditId,
            'event_type' => 'reveal_copy',
            'outcome' => 'copied',
        ]);
    }

    public function test_feat39_and_feat43_comments_mentions_filter_and_two_phase_record_merge(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        $orders = Order::query()->orderBy('order_number')->limit(2)->get();
        [$firstOrder, $secondOrder] = [$orders[0], $orders[1]];

        $viewerKey = $this->encodeKeyFor($firstOrder, $viewer, '/demo/collaboration/data', 'collab');

        // Guest can read comments, forbidden from creating
        $this->getJson('/demo/collaboration/row/'.urlencode($this->encodeKeyFor($firstOrder, null, '/demo/collaboration/data', 'collab')).'/comments')
            ->assertOk()
            ->assertJsonCount(2, 'threads');

        $this->postJson('/demo/collaboration/set', [
            'operation' => 'create_comment',
            'row_key' => $this->encodeKeyFor($firstOrder, null, '/demo/collaboration/data', 'collab'),
            'body' => 'Guest comment attempt',
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to post comments.');

        // Viewer searches mention candidates and creates comment with @mention
        $this->actingAs($viewer)
            ->getJson('/demo/collaboration/comments/mentions?'.http_build_query([
                'row_key' => $viewerKey,
                'q' => 'manager',
            ]))
            ->assertOk()
            ->assertJsonFragment(['id' => (string) $manager->id]);

        $createdComment = $this->actingAs($viewer)
            ->postJson('/demo/collaboration/set', [
                'operation' => 'create_comment',
                'row_key' => $viewerKey,
                'body' => '@jordan.taylor please confirm customs clearance',
                'mention_ids' => [(string) $manager->id],
            ])
            ->assertStatus(201);

        $commentId = (string) $createdComment->json('comment.id');
        $this->assertNotSame('', $commentId);

        // CommentsFilter: unresolved & mentioned_me
        $this->actingAs($manager)
            ->getJson('/demo/collaboration/data?'.http_build_query([
                'collab' => [
                    'filters' => ['mentioned_me' => '1'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        // Resolve the comment
        $this->actingAs($viewer)
            ->postJson('/demo/collaboration/set', [
                'operation' => 'resolve_comment',
                'row_key' => $viewerKey,
                'comment_id' => $commentId,
            ])
            ->assertOk()
            ->assertJsonPath('comment.is_resolved', true);

        // FEAT-43: Viewer forbidden from MergeRecordsAction; Manager runs preview & commit with MERGE confirm
        $key1 = $this->encodeKeyFor($firstOrder, $manager, '/demo/collaboration/data', 'collab');
        $key2 = $this->encodeKeyFor($secondOrder, $manager, '/demo/collaboration/data', 'collab');

        $this->actingAs($viewer)
            ->postJson('/demo/collaboration/action/preview', [
                'scope' => 'bulk',
                'action' => 'merge_orders',
                'keys' => [
                    $this->encodeKeyFor($firstOrder, $viewer, '/demo/collaboration/data', 'collab'),
                    $this->encodeKeyFor($secondOrder, $viewer, '/demo/collaboration/data', 'collab'),
                ],
            ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to merge records.');

        $preview = $this->actingAs($manager)
            ->postJson('/demo/collaboration/action/preview', [
                'scope' => 'bulk',
                'action' => 'merge_orders',
                'keys' => [$key1, $key2],
            ])
            ->assertOk();

        $mergeToken = (string) ($preview->json('merge_token') ?? '');
        $masterKey = (string) ($preview->json('recommended_master_key') ?? $key1);
        $this->assertNotSame('', $mergeToken);

        // Missing danger confirmation phrase MERGE fails 422
        $this->actingAs($manager)
            ->postJson('/demo/collaboration/action', [
                'scope' => 'bulk',
                'action' => 'merge_orders',
                'keys' => [$key1, $key2],
                'input' => [
                    'merge_token' => $mergeToken,
                    'master_key' => $masterKey,
                    'field_choices' => [],
                    'confirm_phrase' => 'WRONG',
                ],
            ])->assertStatus(422)
            ->assertJsonPath('code', 'confirmation_phrase_mismatch');

        $duplicateOrder = $masterKey === $key1 ? $secondOrder : $firstOrder;
        $masterOrder = $masterKey === $key1 ? $firstOrder : $secondOrder;
        $beforeItemsTotal = $masterOrder->items()->count() + $duplicateOrder->items()->count();

        $this->actingAs($manager)
            ->postJson('/demo/collaboration/action', [
                'scope' => 'bulk',
                'action' => 'merge_orders',
                'keys' => [$key1, $key2],
                'input' => [
                    'merge_token' => $mergeToken,
                    'master_key' => $masterKey,
                    'field_choices' => [],
                    'confirm_phrase' => 'MERGE',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertTrue($duplicateOrder->fresh()?->trashed() ?? false);
        $this->assertSame($beforeItemsTotal, $masterOrder->fresh()?->items()->count());
        $this->assertSame(OrderStatus::class, $masterOrder->fresh()?->status::class);
        $this->assertSame(237, DB::table('orders')->whereNull('deleted_at')->count());
    }

    private function encodeKeyFor(
        Order $order,
        ?User $actingUser,
        string $endpoint = '/demo/audit/data',
        string $prefix = 'audit_orders',
    ): string {
        if ($actingUser === null) {
            auth()->logout();
        }

        $request = $actingUser !== null ? $this->actingAs($actingUser) : $this;

        $res = $request->getJson($endpoint.'?'.http_build_query([
            $prefix => ['search' => $order->order_number],
        ]))->assertOk();

        foreach ($res->json('data') ?? [] as $row) {
            if (($row['cells']['order_number'] ?? null) === $order->order_number) {
                return (string) $row['_key'];
            }
        }

        $this->fail("Could not resolve encoded row key for {$order->order_number}.");
    }
}
