<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Security;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\PiiRevealAuditStore;
use Tabula\Contracts\PiiRevealRateLimiter;
use Tabula\Events\TableSensitiveValueCopied;
use Tabula\Events\TableSensitiveValueRevealed;
use Tabula\Query\TableQueryContext;
use Tabula\Security\BreakGlass\ArrayPiiRevealAuditStore;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;
use Tabula\Security\BreakGlass\PiiRevealAuditManager;
use Tabula\Security\BreakGlass\PiiRevealAuditRecord;
use Tabula\Security\BreakGlass\PiiRevealQuotaContext;
use Tabula\Security\BreakGlass\PiiRevealQuotaStatus;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class BreakGlassRevealHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        config()->set('tabula.security.break_glass.audit_store', 'array');
        config()->set('tabula.security.break_glass.rate_limit.driver', 'array');
    }

    public function test_plain_and_legacy_revealable_masked_cells_remain_100_percent_backward_compatible(): void
    {
        $order = Order::create([
            'order_number' => 'ORD-LEGACY',
            'internal_secret' => 'SSN-999-11-2222',
        ]);

        Route::table('/legacy-orders', LegacyMaskedOrdersTable::class)->name('legacy.orders');

        $res = $this->getJson('/legacy-orders?allow_legacy=1');
        $res->assertOk()
            ->assertJsonPath('schema.capabilities.break_glass_reveal', false)
            ->assertJsonPath('endpoints.reveal', null)
            ->assertJsonPath('endpoints.reveal_copy', null)
            ->assertJsonPath('data.0.cells.plain_secret', '••••••••2222')
            ->assertJsonPath('data.0.cells.legacy_secret', '••••••••2222');

        $columns = $res->json('schema.columns');
        $this->assertArrayNotHasKey('break_glass', $columns[1]['component']['props']);
        $this->assertArrayNotHasKey('break_glass', $columns[2]['component']['props']);
        $this->assertTrue($columns[2]['component']['props']['revealable']);

        $rowKey = $res->json('data.0._key');

        // POST /reveal fails with 404 for non-break-glass columns.
        $this->postJson('/legacy-orders/reveal', [
            'row_key' => $rowKey,
            'column' => 'legacy_secret',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Attempting break-glass on legacy column',
        ])->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // Legacy POST /set reveal still works identically.
        Event::fake([TableSensitiveValueRevealed::class]);

        $this->postJson('/legacy-orders/set?allow_legacy=1', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'legacy_secret',
            'interaction' => 'reveal',
            'payload' => [],
        ])->assertOk()
            ->assertJsonPath('meta.revealed_value', 'SSN-999-11-2222');

        Event::assertDispatched(TableSensitiveValueRevealed::class, static function (TableSensitiveValueRevealed $event) use ($order): bool {
            return $event->columnKey === 'legacy_secret'
                && $event->breakGlass === false
                && $event->auditId === null
                && $order->exists;
        });
    }

    public function test_break_glass_suppresses_legacy_set_reveal_and_never_leaks_plaintext_in_initial_payload(): void
    {
        $secret = 'TOP-SECRET-7788-9900';
        Order::create([
            'order_number' => 'ORD-BG-1',
            'internal_secret' => $secret,
        ]);

        Route::table('/bg-orders', BreakGlassOrdersTable::class)->name('bg.orders');

        $user = new GenericUser(['id' => 5, 'role' => 'support']);
        $res = $this->actingAs($user)->getJson('/bg-orders');
        $res->assertOk()
            ->assertJsonPath('schema.capabilities.break_glass_reveal', true)
            ->assertJsonPath('endpoints.reveal', '/bg-orders/reveal')
            ->assertJsonPath('endpoints.reveal_copy', '/bg-orders/reveal/copy')
            ->assertJsonPath('data.0.cells.ssn', '•••-••-9900');

        $json = json_encode($res->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($secret, $json);

        $interactions = $res->json('data.0._interactions.ssn');
        $this->assertContains('break_glass_reveal', $interactions);
        $this->assertNotContains('reveal', $interactions);

        // Legacy POST /set reveal MUST be blocked (404) to prevent justification bypass.
        $rowKey = $res->json('data.0._key');
        $this->actingAs($user)->postJson('/bg-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'ssn',
            'interaction' => 'reveal',
            'payload' => [],
        ])->assertStatus(404);
    }

    public function test_double_opt_in_fails_closed_without_auth_and_batch_authorize_many_avoids_n_plus_one(): void
    {
        Order::create(['order_number' => 'ORD-FAIL-1', 'internal_secret' => 'SECRET-FAIL-1']);
        Order::create(['order_number' => 'ORD-FAIL-2', 'internal_secret' => 'SECRET-FAIL-2']);
        Order::create(['order_number' => 'ORD-FAIL-3', 'internal_secret' => 'SECRET-FAIL-3']);

        Route::table('/unauth-bg', UnconfiguredAuthBreakGlassTable::class)->name('unauth.bg');

        $user = new GenericUser(['id' => 11]);
        $unauthRes = $this->actingAs($user)->getJson('/unauth-bg');
        $unauthRes->assertOk()
            ->assertJsonPath('schema.capabilities.break_glass_reveal', false)
            ->assertJsonPath('endpoints.reveal', null)
            ->assertJsonPath('endpoints.reveal_copy', null);

        $rowKey = $unauthRes->json('data.0._key');
        $this->assertArrayNotHasKey('ssn', $unauthRes->json('data.0._interactions') ?? []);
        $this->assertArrayNotHasKey('break_glass', $unauthRes->json('schema.columns.1.component.props'));

        $this->actingAs($user)->postJson('/unauth-bg/reveal', [
            'row_key' => $rowKey,
            'column' => 'ssn',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Attempting reveal without any auth callback or policy.',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Batch authorizeMany executes once per page regardless of row count.
        BatchAuthManyBreakGlassTable::$calls = 0;
        Route::table('/batch-bg', BatchAuthManyBreakGlassTable::class)->name('batch.bg');

        DB::enableQueryLog();
        $batchRes = $this->actingAs($user)->getJson('/batch-bg');
        DB::disableQueryLog();

        $batchRes->assertOk()->assertJsonCount(3, 'data');
        $this->assertSame(1, BatchAuthManyBreakGlassTable::$calls);
    }

    public function test_anti_oracle_pipeline_ordering_step_up_precognition_rate_limit_and_no_store_headers(): void
    {
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $beta = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $openOrder = Order::create([
            'team_id' => $acme->id,
            'order_number' => 'ORD-OPEN',
            'status' => 'open',
            'internal_secret' => 'PLAIN-OPEN-4455',
        ]);
        $deniedOrder = Order::create([
            'team_id' => $acme->id,
            'order_number' => 'ORD-DENIED',
            'status' => 'denied_row',
            'internal_secret' => 'PLAIN-DENIED-6677',
        ]);
        $otherTenantOrder = Order::create([
            'team_id' => $beta->id,
            'order_number' => 'ORD-BETA',
            'status' => 'open',
            'internal_secret' => 'PLAIN-BETA-8899',
        ]);

        Route::table('/pipeline-bg', PipelineTestBreakGlassTable::class)->name('pipeline.bg');

        $user = new GenericUser(['id' => 21, 'role' => 'support']);
        $indexRes = $this->actingAs($user)->getJson('/pipeline-bg?team_id='.$acme->id);
        $indexRes->assertOk();

        $openRowKey = null;
        $deniedRowKey = null;

        foreach ($indexRes->json('data') as $row) {
            if ($row['cells']['order_number'] === 'ORD-OPEN') {
                $openRowKey = $row['_key'];
            } elseif ($row['cells']['order_number'] === 'ORD-DENIED') {
                $deniedRowKey = $row['_key'];
            }
        }

        $this->assertNotNull($openRowKey);
        $this->assertNotNull($deniedRowKey);

        // 1. X-Tabula-Contract mismatch -> 409 + no-store headers
        $mismatch = $this->actingAs($user)->postJson('/pipeline-bg/reveal', [
            'row_key' => $openRowKey,
            'column' => 'ssn',
        ], ['X-Tabula-Contract' => '99']);
        $mismatch->assertStatus(409)->assertJsonPath('code', 'contract_mismatch');
        $this->assertNoStoreHeaders($mismatch);

        // 2. Invalid HMAC row_key -> 403 unauthorized BEFORE validation or column lookup
        $badHmac = $this->actingAs($user)->postJson('/pipeline-bg/reveal', [
            'row_key' => 'tb1_tampered_key',
            'column' => 'ssn',
        ]);
        $badHmac->assertStatus(403)->assertJsonPath('code', 'unauthorized');
        $this->assertNoStoreHeaders($badHmac);

        // 3. Missing / hidden / non-break-glass column -> 404 not_found
        $hiddenCol = $this->actingAs($user)->postJson('/pipeline-bg/reveal', [
            'row_key' => $openRowKey,
            'column' => 'hidden_ssn',
        ]);
        $hiddenCol->assertStatus(404)->assertJsonPath('code', 'not_found');
        $this->assertNoStoreHeaders($hiddenCol);

        // 4. Out-of-scope row (belongs to Beta team, outside $table->query()) -> 404 not_found
        $betaIndex = $this->actingAs($user)->getJson('/pipeline-bg?team_id='.$beta->id);
        $betaRowKey = $betaIndex->json('data.0._key');
        $outOfScope = $this->actingAs($user)->postJson('/pipeline-bg/reveal?team_id='.$acme->id, [
            'row_key' => $betaRowKey,
            'column' => 'ssn',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Should be 404 because Beta row is out of Acme scope.',
        ]);
        $outOfScope->assertStatus(404)->assertJsonPath('code', 'not_found');
        $this->assertNoStoreHeaders($outOfScope);

        // 5. Row-level denial evaluates BEFORE reason validation & BEFORE step-up auth (403 unauthorized, NOT 422 or step_up)
        $rowDenied = $this->actingAs($user)->postJson('/pipeline-bg/reveal?team_id='.$acme->id, [
            'row_key' => $deniedRowKey,
            'column' => 'ssn',
            // deliberately omit reason_code and reason_note and step-up!
        ]);
        $rowDenied->assertStatus(403)->assertJsonPath('code', 'unauthorized');
        $this->assertNoStoreHeaders($rowDenied);

        // 6. Step-up auth required when session lacks fresh confirmation -> 403 step_up_auth_required
        $stepUp = $this->actingAs($user)->postJson('/pipeline-bg/reveal?team_id='.$acme->id, [
            'row_key' => $openRowKey,
            'column' => 'ssn',
        ]);
        $stepUp->assertStatus(403)
            ->assertJsonPath('code', 'step_up_auth_required')
            ->assertJsonPath('reauth_url', '/confirm-password');
        $this->assertNoStoreHeaders($stepUp);

        // 7. Provide fresh password confirmation; test Precognition validation (422 -> 204) with ZERO audit/quota usage
        $session = ['auth.password_confirmed_at' => time()];

        $precogFail = $this->actingAs($user)
            ->withSession($session)
            ->postJson('/pipeline-bg/reveal?team_id='.$acme->id, [
                'row_key' => $openRowKey,
                'column' => 'ssn',
                'reason_code' => 'support_ticket',
                'reason_note' => 'short',
            ], [
                'Precognition' => 'true',
                'Precognition-Validate-Only' => 'reason_note',
            ]);
        $precogFail->assertStatus(422)
            ->assertJsonValidationErrors(['reason_note']);
        $this->assertNoStoreHeaders($precogFail);

        $precogOk = $this->actingAs($user)
            ->withSession($session)
            ->postJson('/pipeline-bg/reveal?team_id='.$acme->id, [
                'row_key' => $openRowKey,
                'column' => 'ssn',
                'reason_code' => 'support_ticket',
                'reason_note' => 'Valid justification over ten chars.',
            ], [
                'Precognition' => 'true',
            ]);
        $precogOk->assertStatus(204)->assertHeader('Precognition-Success', 'true');
        $this->assertNoStoreHeaders($precogOk);

        /** @var ArrayPiiRevealAuditStore $auditStore */
        $auditStore = $this->app->make(PiiRevealAuditManager::class)->store('array');
        $this->assertCount(0, $auditStore->granted());

        // 8. Normal 422 validation errors do NOT consume rate-limit quota
        $valFail = $this->actingAs($user)
            ->withSession($session)
            ->postJson('/pipeline-bg/reveal?team_id='.$acme->id, [
                'row_key' => $openRowKey,
                'column' => 'ssn',
                'reason_code' => 'unknown_code',
                'reason_note' => 'Valid justification over ten chars.',
            ]);
        $valFail->assertStatus(422)->assertJsonValidationErrors(['reason_code']);
        $this->assertNoStoreHeaders($valFail);

        // 9. Successful reveal #1 (limit 2 -> remaining 1)
        Event::fake([TableSensitiveValueRevealed::class, TableSensitiveValueCopied::class]);

        $ok1 = $this->actingAs($user)
            ->withSession($session)
            ->postJson('/pipeline-bg/reveal?team_id='.$acme->id, [
                'row_key' => $openRowKey,
                'column' => 'ssn',
                'reason_code' => 'support_ticket',
                'reason_note' => 'Customer verified identity over support line.',
            ]);
        $ok1->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('column', 'ssn')
            ->assertJsonPath('row_key', $openRowKey)
            ->assertJsonPath('value', 'PLAIN-OPEN-4455')
            ->assertJsonPath('ttl_seconds', 45)
            ->assertJsonPath('allow_copy', true)
            ->assertJsonPath('quota.limit', 2)
            ->assertJsonPath('quota.remaining', 1)
            ->assertJsonPath('quota.scope', 'user_table');
        $this->assertNoStoreHeaders($ok1);

        $auditId = $ok1->json('audit_id');
        $this->assertTrue(Str::isUlid($auditId));

        Event::assertDispatched(TableSensitiveValueRevealed::class, static function (TableSensitiveValueRevealed $event) use ($auditId): bool {
            return $event->breakGlass === true
                && $event->auditId === $auditId
                && $event->reasonCode === 'support_ticket'
                && $event->ttlSeconds === 45;
        });

        // 10. Audited copy succeeds (204) and cross-user replay returns 403!
        $copyOk = $this->actingAs($user)
            ->postJson('/pipeline-bg/reveal/copy?team_id='.$acme->id, [
                'row_key' => $openRowKey,
                'column' => 'ssn',
                'audit_id' => $auditId,
            ]);
        $copyOk->assertStatus(204);
        $this->assertNoStoreHeaders($copyOk);
        Event::assertDispatched(TableSensitiveValueCopied::class, static fn (TableSensitiveValueCopied $e): bool => $e->auditId === $auditId);

        $otherUser = new GenericUser(['id' => 999, 'role' => 'support']);
        $copyReplay = $this->actingAs($otherUser)
            ->postJson('/pipeline-bg/reveal/copy?team_id='.$acme->id, [
                'row_key' => $openRowKey,
                'column' => 'ssn',
                'audit_id' => $auditId,
            ]);
        $copyReplay->assertStatus(403)->assertJsonPath('code', 'unauthorized');
        $this->assertNoStoreHeaders($copyReplay);

        // 11. Successful reveal #2 (limit 2 -> remaining 0), then #3 returns 429 + Retry-After
        $ok2 = $this->actingAs($user)
            ->withSession($session)
            ->postJson('/pipeline-bg/reveal?team_id='.$acme->id, [
                'row_key' => $openRowKey,
                'column' => 'ssn',
                'reason_code' => 'support_ticket',
                'reason_note' => 'Second verification within limit.',
            ]);
        $ok2->assertOk()->assertJsonPath('quota.remaining', 0);

        $limited = $this->actingAs($user)
            ->withSession($session)
            ->postJson('/pipeline-bg/reveal?team_id='.$acme->id, [
                'row_key' => $openRowKey,
                'column' => 'ssn',
                'reason_code' => 'support_ticket',
                'reason_note' => 'Third attempt should be rate limited.',
            ]);
        $limited->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 'pii_reveal_rate_limited')
            ->assertJsonPath('limit', 2)
            ->assertJsonPath('remaining', 0)
            ->assertJsonPath('scope', 'user_table');
        $this->assertNoStoreHeaders($limited);

        // 12. Rate limiter backend failure with fail_closed=true -> 503 pii_reveal_quota_unavailable
        Tabula::extendPiiRevealRateLimiter('down', static fn (): PiiRevealRateLimiter => new class implements PiiRevealRateLimiter
        {
            public function attempt(PiiRevealQuotaContext $context): PiiRevealQuotaStatus
            {
                throw new RuntimeException('Cache unavailable');
            }

            public function status(PiiRevealQuotaContext $context): PiiRevealQuotaStatus
            {
                throw new RuntimeException('Cache unavailable');
            }
        });
        config()->set('tabula.security.break_glass.rate_limit.driver', 'down');
        config()->set('tabula.security.break_glass.rate_limit.fail_closed', true);

        $quotaDown = $this->actingAs($user)
            ->withSession($session)
            ->postJson('/pipeline-bg/reveal?team_id='.$acme->id, [
                'row_key' => $openRowKey,
                'column' => 'ssn',
                'reason_code' => 'support_ticket',
                'reason_note' => 'Checking fail-closed quota store error.',
            ]);
        $quotaDown->assertStatus(503)->assertJsonPath('code', 'pii_reveal_quota_unavailable');
        $this->assertNoStoreHeaders($quotaDown);
    }

    public function test_note_only_and_disallowed_custom_note_validation_rules(): void
    {
        Order::create(['order_number' => 'ORD-VAL', 'internal_secret' => 'VAL-SECRET-1']);
        Route::table('/validation-bg', ValidationModesBreakGlassTable::class)->name('val.bg');

        $user = new GenericUser(['id' => 31]);
        $rowKey = $this->actingAs($user)->getJson('/validation-bg')->json('data.0._key');

        // 1. Preset-only column with allowCustomNote(false) rejects non-empty reason_note.
        $this->actingAs($user)->postJson('/validation-bg/reveal', [
            'row_key' => $rowKey,
            'column' => 'preset_only_ssn',
            'reason_code' => 'quick_check',
            'reason_note' => 'Unexpected custom note',
        ])->assertStatus(422)->assertJsonValidationErrors(['reason_note']);

        $this->actingAs($user)->postJson('/validation-bg/reveal', [
            'row_key' => $rowKey,
            'column' => 'preset_only_ssn',
            'reason_code' => 'quick_check',
        ])->assertOk()->assertJsonPath('value', 'VAL-SECRET-1');

        // 2. Empty reason_codes with reasonRequired(true) requires reason_note of min length.
        $this->actingAs($user)->postJson('/validation-bg/reveal', [
            'row_key' => $rowKey,
            'column' => 'note_only_ssn',
            'reason_note' => 'short',
        ])->assertStatus(422)->assertJsonValidationErrors(['reason_note']);

        $this->actingAs($user)->postJson('/validation-bg/reveal', [
            'row_key' => $rowKey,
            'column' => 'note_only_ssn',
            'reason_note' => 'Long enough free-text justification.',
        ])->assertOk()->assertJsonPath('value', 'VAL-SECRET-1');

        // 3. Audit failure fails closed with 503 BEFORE plaintext extraction.
        Tabula::extendPiiRevealAuditStore('failing_audit', static fn (): PiiRevealAuditStore => new class implements PiiRevealAuditStore
        {
            public function record(PiiRevealAuditRecord $record): void
            {
                throw new RuntimeException('Disk full');
            }

            public function pruneOlderThan(int $retentionDays): int
            {
                return 0;
            }
        });
        config()->set('tabula.security.break_glass.audit_store', 'failing_audit');

        $auditDown = $this->actingAs($user)->postJson('/validation-bg/reveal', [
            'row_key' => $rowKey,
            'column' => 'note_only_ssn',
            'reason_note' => 'Must fail closed on audit failure.',
        ]);
        $auditDown->assertStatus(503)->assertJsonPath('code', 'audit_store_unavailable');
        $this->assertStringNotContainsString('VAL-SECRET-1', $auditDown->getContent() ?: '');
        $this->assertNoStoreHeaders($auditDown);
    }

    public function test_policy_and_gate_break_glass_authorization_work_end_to_end_over_http(): void
    {
        $allowedOrder = Order::create([
            'order_number' => 'ORD-POL-OK',
            'status' => 'open',
            'internal_secret' => 'POL-OPEN-1111',
        ]);
        $deniedOrder = Order::create([
            'order_number' => 'ORD-POL-DENIED',
            'status' => 'locked',
            'internal_secret' => 'POL-LOCKED-2222',
        ]);

        Gate::policy(Order::class, HttpBreakGlassOrderPolicy::class);
        Route::table('/policy-bg', PolicyProtectedBreakGlassTable::class)->name('policy.bg');

        $auditor = new GenericUser(['id' => 41, 'role' => 'auditor']);
        $res = $this->actingAs($auditor)->getJson('/policy-bg');
        $res->assertOk()
            ->assertJsonPath('schema.capabilities.break_glass_reveal', true)
            ->assertJsonPath('endpoints.reveal', '/policy-bg/reveal');

        $rows = $res->json('data');
        $openRowKey = $rows[0]['cells']['order_number'] === 'ORD-POL-OK' ? $rows[0]['_key'] : $rows[1]['_key'];
        $lockedRowKey = $rows[0]['cells']['order_number'] === 'ORD-POL-DENIED' ? $rows[0]['_key'] : $rows[1]['_key'];

        $openRow = $rows[0]['cells']['order_number'] === 'ORD-POL-OK' ? $rows[0] : $rows[1];
        $lockedRow = $rows[0]['cells']['order_number'] === 'ORD-POL-DENIED' ? $rows[0] : $rows[1];

        $this->assertContains('break_glass_reveal', $openRow['_interactions']['ssn'] ?? []);
        $this->assertNotContains('break_glass_reveal', $lockedRow['_interactions']['ssn'] ?? []);
        $this->assertTrue($allowedOrder->exists && $deniedOrder->exists);

        // Policy grants open row, denies locked row, and denies secondary masked column.
        $this->actingAs($auditor)->postJson('/policy-bg/reveal', [
            'row_key' => $openRowKey,
            'column' => 'ssn',
            'reason_code' => 'fraud_review',
            'reason_note' => 'Policy-authorized review of open order.',
        ])->assertOk()->assertJsonPath('value', 'POL-OPEN-1111');

        $this->actingAs($auditor)->postJson('/policy-bg/reveal', [
            'row_key' => $lockedRowKey,
            'column' => 'ssn',
            'reason_code' => 'fraud_review',
            'reason_note' => 'Policy denies locked order status.',
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        $this->actingAs($auditor)->postJson('/policy-bg/reveal', [
            'row_key' => $openRowKey,
            'column' => 'secondary_ssn',
            'reason_code' => 'fraud_review',
            'reason_note' => 'Policy denies non-ssn column.',
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        // Unauthenticated viewer gets false schema capability and 403 on reveal.
        $viewer = new GenericUser(['id' => 42, 'role' => 'viewer']);
        $this->actingAs($viewer)->getJson('/policy-bg')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.break_glass_reveal', false)
            ->assertJsonPath('endpoints.reveal', null);

        $this->actingAs($viewer)->postJson('/policy-bg/reveal', [
            'row_key' => $openRowKey,
            'column' => 'ssn',
            'reason_code' => 'fraud_review',
            'reason_note' => 'Viewer cannot reveal masked PII.',
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');
    }

    public function test_copy_endpoint_fails_closed_on_forged_expired_cross_tenant_and_unavailable_audit_tokens(): void
    {
        $order = Order::create([
            'order_number' => 'ORD-COPY-SEC',
            'internal_secret' => 'COPY-SECRET-9988',
        ]);

        Route::table('/copy-sec-bg', BreakGlassOrdersTable::class)->name('copy_sec.bg');

        $tenant = 'tenant-alpha';
        Tabula::resolveTenantUsing(static function () use (&$tenant): ?string {
            return $tenant;
        });

        try {
            $user = new GenericUser(['id' => 51]);
            $rowKey = $this->actingAs($user)->getJson('/copy-sec-bg')->json('data.0._key');
            $this->assertTrue($order->exists);

            Event::fake([TableSensitiveValueRevealed::class, TableSensitiveValueCopied::class]);

            /** @var ArrayPiiRevealAuditStore $auditStore */
            $auditStore = $this->app->make(PiiRevealAuditManager::class)->store('array');
            $auditStore->clear();

            // 1. Forged syntactically valid ULID audit_id (never issued by POST /reveal) -> 403 unauthorized.
            $forgedRes = $this->actingAs($user)->postJson('/copy-sec-bg/reveal/copy', [
                'row_key' => $rowKey,
                'column' => 'ssn',
                'audit_id' => (string) Str::ulid(),
            ]);
            $forgedRes->assertStatus(403)->assertJsonPath('code', 'unauthorized');
            $this->assertNoStoreHeaders($forgedRes);
            Event::assertNotDispatched(TableSensitiveValueCopied::class);
            $this->assertCount(0, $auditStore->copied());

            // 2. Legitimate reveal under tenant-alpha issues valid audit_id.
            $revealRes = $this->actingAs($user)->postJson('/copy-sec-bg/reveal', [
                'row_key' => $rowKey,
                'column' => 'ssn',
                'reason_code' => 'support_ticket',
                'reason_note' => 'Verifying copy token tenant & TTL binding.',
            ]);
            $revealRes->assertOk();
            $auditId = $revealRes->json('audit_id');

            // 3. Cross-tenant copy replay (tenant-beta or null) -> 403 unauthorized.
            $tenant = 'tenant-beta';
            $crossTenantRes = $this->actingAs($user)->postJson('/copy-sec-bg/reveal/copy', [
                'row_key' => $rowKey,
                'column' => 'ssn',
                'audit_id' => $auditId,
            ]);
            $crossTenantRes->assertStatus(403)->assertJsonPath('code', 'unauthorized');
            $this->assertNoStoreHeaders($crossTenantRes);

            $tenant = null;
            $nullTenantRes = $this->actingAs($user)->postJson('/copy-sec-bg/reveal/copy', [
                'row_key' => $rowKey,
                'column' => 'ssn',
                'audit_id' => $auditId,
            ]);
            $nullTenantRes->assertStatus(403)->assertJsonPath('code', 'unauthorized');

            // Restore tenant-alpha -> copy succeeds while within ttlSeconds + 30.
            $tenant = 'tenant-alpha';
            $this->actingAs($user)->postJson('/copy-sec-bg/reveal/copy', [
                'row_key' => $rowKey,
                'column' => 'ssn',
                'audit_id' => $auditId,
            ])->assertStatus(204);
            $this->assertCount(1, $auditStore->copied());

            // 4. Cache failure during verifyCopyAuditTokenMatches() -> fails closed with 403 unauthorized.
            config()->set('tabula.security.break_glass.rate_limit.cache_store', 'broken_copy_store');
            Cache::shouldReceive('store')
                ->with('broken_copy_store')
                ->once()
                ->andThrow(new RuntimeException('Redis connection refused'));

            $cacheErrorRes = $this->actingAs($user)->postJson('/copy-sec-bg/reveal/copy', [
                'row_key' => $rowKey,
                'column' => 'ssn',
                'audit_id' => $auditId,
            ]);
            $cacheErrorRes->assertStatus(403)->assertJsonPath('code', 'unauthorized');
            $this->assertNoStoreHeaders($cacheErrorRes);

            config()->set('tabula.security.break_glass.rate_limit.cache_store', null);

            // 5. Expired audit_id past ttlSeconds + 30 -> 403 unauthorized.
            $this->travel(120)->seconds();

            $expiredRes = $this->actingAs($user)->postJson('/copy-sec-bg/reveal/copy', [
                'row_key' => $rowKey,
                'column' => 'ssn',
                'audit_id' => $auditId,
            ]);
            $expiredRes->assertStatus(403)->assertJsonPath('code', 'unauthorized');
            $this->assertNoStoreHeaders($expiredRes);
            $this->assertCount(1, $auditStore->copied());
        } finally {
            $this->travelBack();
            Tabula::clearTenantResolver();
        }
    }

    public function test_untyped_one_param_row_closure_authorizes_schema_rows_and_reveal_correctly(): void
    {
        Order::create([
            'order_number' => 'ORD-UNTYPED-OK',
            'status' => 'open',
            'internal_secret' => 'UNTYPED-OPEN-1234',
        ]);
        Order::create([
            'order_number' => 'ORD-UNTYPED-NO',
            'status' => 'closed',
            'internal_secret' => 'UNTYPED-CLOSED-5678',
        ]);

        Route::table('/untyped-bg', UntypedRowClosureBreakGlassTable::class)->name('untyped.bg');

        $user = new GenericUser(['id' => 61]);
        $index = $this->actingAs($user)->getJson('/untyped-bg');
        $index->assertOk()
            ->assertJsonPath('schema.capabilities.break_glass_reveal', true)
            ->assertJsonPath('endpoints.reveal', '/untyped-bg/reveal');

        $rows = $index->json('data');
        $openRow = $rows[0]['cells']['order_number'] === 'ORD-UNTYPED-OK' ? $rows[0] : $rows[1];
        $closedRow = $rows[0]['cells']['order_number'] === 'ORD-UNTYPED-NO' ? $rows[0] : $rows[1];

        $this->assertContains('break_glass_reveal', $openRow['_interactions']['ssn'] ?? []);
        $this->assertNotContains('break_glass_reveal', $closedRow['_interactions']['ssn'] ?? []);

        $this->actingAs($user)->postJson('/untyped-bg/reveal', [
            'row_key' => $openRow['_key'],
            'column' => 'ssn',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Verifying untyped row closure reveal.',
        ])->assertOk()->assertJsonPath('value', 'UNTYPED-OPEN-1234');

        $this->actingAs($user)->postJson('/untyped-bg/reveal', [
            'row_key' => $closedRow['_key'],
            'column' => 'ssn',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Closed row must be denied by untyped row closure.',
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');
    }

    public function test_allow_custom_note_false_with_default_config_reason_codes_normalizes_schema_and_succeeds_without_note(): void
    {
        Order::create([
            'order_number' => 'ORD-NO-NOTE',
            'internal_secret' => 'DEFAULT-CODES-4321',
        ]);

        Route::table('/default-no-note-bg', DefaultReasonCodesNoCustomNoteBreakGlassTable::class)->name('default_no_note.bg');

        $user = new GenericUser(['id' => 71]);
        $index = $this->actingAs($user)->getJson('/default-no-note-bg');
        $index->assertOk()
            ->assertJsonPath('schema.capabilities.break_glass_reveal', true)
            ->assertJsonPath('schema.columns.1.component.props.break_glass.allow_custom_note', false);

        $reasonCodes = $index->json('schema.columns.1.component.props.break_glass.reason_codes');
        $this->assertCount(4, $reasonCodes);
        $this->assertSame(['support_ticket', 'fraud_review', 'billing_dispute', 'other'], array_column($reasonCodes, 'code'));

        foreach ($reasonCodes as $preset) {
            $this->assertFalse($preset['requires_note']);
        }

        $rowKey = $index->json('data.0._key');

        // Omitted reason_note succeeds (200) with default config/tabula.php reason_codes.
        $this->actingAs($user)->postJson('/default-no-note-bg/reveal', [
            'row_key' => $rowKey,
            'column' => 'ssn',
            'reason_code' => 'support_ticket',
        ])->assertOk()->assertJsonPath('value', 'DEFAULT-CODES-4321');

        // Whitespace-only reason_note normalizes to null and also succeeds (200).
        $this->actingAs($user)->postJson('/default-no-note-bg/reveal', [
            'row_key' => $rowKey,
            'column' => 'ssn',
            'reason_code' => 'fraud_review',
            'reason_note' => '   ',
        ])->assertOk()->assertJsonPath('value', 'DEFAULT-CODES-4321');

        // Non-empty reason_note is rejected with 422 prohibited.
        $this->actingAs($user)->postJson('/default-no-note-bg/reveal', [
            'row_key' => $rowKey,
            'column' => 'ssn',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Disallowed custom note',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['reason_note']);
    }

    private function assertNoStoreHeaders(TestResponse $response): void
    {
        $cacheControl = strtolower((string) $response->headers->get('Cache-Control', ''));
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringContainsString('must-revalidate', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);
        $response->assertHeader('Pragma', 'no-cache');
        $response->assertHeader('Expires', '0');
        $response->assertHeader('Vary', 'Cookie, Authorization, X-Requested-With');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }
}

final class LegacyMaskedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('plain_secret')
                ->attribute('internal_secret')
                ->component(MaskedTextCell::make()),
            TextColumn::make('legacy_secret')
                ->attribute('internal_secret')
                ->component(
                    MaskedTextCell::make()->revealable(
                        authorize: static fn (Request $request): bool => $request->query('allow_legacy') === '1',
                        autoHideSeconds: 15,
                        auditEvent: true,
                    ),
                ),
        ];
    }
}

final class BreakGlassOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('ssn')
                ->attribute('internal_secret')
                ->component(
                    MaskedTextCell::make()
                        ->maskUsing(static fn (string $raw): string => '•••-••-'.substr($raw, -4))
                        ->revealable(true)
                        ->breakGlassReveal(static fn (BreakGlassRevealConfig $config): BreakGlassRevealConfig => $config
                            ->authorize(static fn (Request $request): bool => $request->user() !== null)
                            ->allowCopy(true, true)),
                ),
        ];
    }
}

final class UnconfiguredAuthBreakGlassTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('ssn')
                ->attribute('internal_secret')
                ->component(MaskedTextCell::make()->breakGlassReveal()),
        ];
    }
}

final class BatchAuthManyBreakGlassTable extends AbstractTable
{
    public static int $calls = 0;

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('ssn')
                ->attribute('internal_secret')
                ->component(
                    MaskedTextCell::make()->breakGlassReveal(
                        static fn (BreakGlassRevealConfig $config): BreakGlassRevealConfig => $config
                            ->authorizeMany(static function (Request $request, Collection $rows): array {
                                self::$calls++;

                                return $rows->mapWithKeys(static fn (Order $row): array => [$row->getKey() => true])->all();
                            }),
                    ),
                ),
        ];
    }
}

final class PipelineTestBreakGlassTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        $teamId = $context->request->query('team_id');

        if (is_string($teamId) && $teamId !== '') {
            $query->where('team_id', (int) $teamId);
        }
    }

    public function authorizeMany(Collection $rows, Request $request): void
    {
        if ($request->query('force_table_deny') === '1') {
            throw new AuthorizationException('Denied at table authorizeMany');
        }
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('ssn')
                ->attribute('internal_secret')
                ->component(
                    MaskedTextCell::make()->breakGlassReveal(
                        static fn (BreakGlassRevealConfig $config): BreakGlassRevealConfig => $config
                            ->authorize(static fn (Request $request, Order $row, Column $col): bool => $row->status === 'open' && $col->getKey() === 'ssn')
                            ->ttlSeconds(45)
                            ->allowCopy(true, true)
                            ->requireRecentAuth(true, 900, '/confirm-password')
                            ->rateLimit(2, 3600, 'user_table'),
                    ),
                ),
            TextColumn::make('hidden_ssn')
                ->attribute('internal_secret')
                ->visible(false)
                ->component(
                    MaskedTextCell::make()->breakGlassReveal(
                        static fn (BreakGlassRevealConfig $c): BreakGlassRevealConfig => $c->authorize(true),
                    ),
                ),
        ];
    }
}

final class ValidationModesBreakGlassTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('preset_only_ssn')
                ->attribute('internal_secret')
                ->component(
                    MaskedTextCell::make()->breakGlassReveal(
                        static fn (BreakGlassRevealConfig $config): BreakGlassRevealConfig => $config
                            ->authorize(true)
                            ->reasonCodes(['quick_check' => ['label' => 'Quick check', 'requires_note' => false]])
                            ->allowCustomNote(false)
                            ->withoutRateLimit(),
                    ),
                ),
            TextColumn::make('note_only_ssn')
                ->attribute('internal_secret')
                ->component(
                    MaskedTextCell::make()->breakGlassReveal(
                        static fn (BreakGlassRevealConfig $config): BreakGlassRevealConfig => $config
                            ->authorize(true)
                            ->reasonCodes([])
                            ->reasonRequired(true)
                            ->reasonMinLength(10)
                            ->withoutRateLimit(),
                    ),
                ),
        ];
    }
}

final class PolicyProtectedBreakGlassTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(HttpBreakGlassOrderPolicy::class);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('ssn')
                ->attribute('internal_secret')
                ->component(MaskedTextCell::make()->breakGlassReveal()),
            TextColumn::make('secondary_ssn')
                ->attribute('internal_secret')
                ->component(MaskedTextCell::make()->breakGlassReveal()),
        ];
    }
}

final class HttpBreakGlassOrderPolicy
{
    public function viewAny(GenericUser $user): bool
    {
        return true;
    }

    public function revealMaskedValue(GenericUser $user, mixed $record = null, ?string $columnKey = null): bool
    {
        if (($user->role ?? null) !== 'auditor') {
            return false;
        }

        if ($record === null) {
            return true;
        }

        return $record instanceof Order
            && $record->status === 'open'
            && $columnKey === 'ssn';
    }
}

final class UntypedRowClosureBreakGlassTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('ssn')
                ->attribute('internal_secret')
                ->component(
                    MaskedTextCell::make()->breakGlassReveal(
                        static fn (BreakGlassRevealConfig $config): BreakGlassRevealConfig => $config
                            ->authorize(static fn ($row): bool => ($row->status ?? null) === 'open'),
                    ),
                ),
        ];
    }
}

final class DefaultReasonCodesNoCustomNoteBreakGlassTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('ssn')
                ->attribute('internal_secret')
                ->component(
                    MaskedTextCell::make()->breakGlassReveal(
                        static fn (BreakGlassRevealConfig $config): BreakGlassRevealConfig => $config
                            ->authorize(true)
                            ->allowCustomNote(false)
                            ->withoutRateLimit(),
                    ),
                ),
        ];
    }
}
