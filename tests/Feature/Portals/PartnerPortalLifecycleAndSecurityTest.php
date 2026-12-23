<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Portals;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\RowAction;
use Tabula\Columns\AttachmentColumn;
use Tabula\Columns\Column;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Comments\CommentsConfig;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Events\TablePortalAccessed;
use Tabula\Events\TablePortalCreated;
use Tabula\Events\TablePortalMutated;
use Tabula\Events\TablePortalOtpRequested;
use Tabula\Events\TablePortalOtpVerified;
use Tabula\Events\TablePortalRevoked;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\PartnerPortalConfig;
use Tabula\Search\SearchConfig;
use Tabula\Security\ActorResolver;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class PartnerPortalLifecycleAndSecurityTest extends TestCase
{
    /** @var list<array{grant_id: string, code: string, ttl: int}> */
    private array $sentOtps = [];

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Schema::dropIfExists('tabula_partner_portal_sessions');
        Schema::dropIfExists('tabula_partner_portals');
        $migration = require dirname(__DIR__, 3).'/database/migrations/create_tabula_partner_portals_table.php.stub';
        $migration->up();

        config()->set('cache.default', 'array');
        Cache::store('array')->flush();
        config()->set('tabula.security.bind_row_keys_to_user', false);
        config()->set('tabula.partner_portals.driver', 'database');
        config()->set('tabula.partner_portals.cookie_name', 'tabula_portal_session');
        config()->set('tabula.partner_portals.otp_resend_cooldown_seconds', 60);
        config()->set('tabula.partner_portals.otp_max_attempts', 5);
        config()->set('tabula.routing.portal_read_throttle', null);
        config()->set('tabula.routing.portal_write_throttle', null);
        config()->set('tabula.routing.portal_otp_throttle', null);
        config()->set('tabula.routing.get_throttle', null);
        config()->set('tabula.routing.set_throttle', null);
        config()->set('tabula.routing.action_throttle', null);

        $this->withCredentials();
        $this->sentOtps = [];
        Tabula::clearFakePartnerPortals();
        Tabula::fakeComments();
        Tabula::fakeAttachments();
        Tabula::sendPortalOtpUsing(function (PartnerPortalGrantRecord $grant, string $code, int $ttl): void {
            $this->sentOtps[] = ['grant_id' => $grant->id, 'code' => $code, 'ttl' => $ttl];
        });

        PortalSecurityOrdersTable::$canManage = true;
        PortalSecurityOrdersTable::$forceOtp = false;
        PortalSecurityOrdersTable::$lastActorIds = [];
        PortalManageOrderPolicy::$allowViewAny = true;
        PortalManageOrderPolicy::$allowManagePortals = false;
    }

    protected function tearDown(): void
    {
        Tabula::sendPortalOtpUsing(null);
        Tabula::clearFakePartnerPortals();
        Tabula::clearFakeComments();
        $this->travelBack();

        parent::tearDown();
    }

    public function test_grant_crud_hashes_token_never_leaks_token_hash_and_enforces_manage_authorization_and_ceilings(): void
    {
        Event::fake([TablePortalCreated::class, TablePortalRevoked::class]);

        $customer = Customer::create(['name' => 'Acme Corp', 'email' => 'acme@example.test']);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'PO-1',
            'status' => 'open',
            'amount_cents' => 1000,
        ]);

        Route::table('/portal-orders', PortalSecurityOrdersTable::class)->name('portal.orders');
        Route::table('/portal-other', PortalOtherTable::class)->name('portal.other');

        $admin = new GenericUser(['id' => 1, 'name' => 'Admin']);

        // Unauthorized manager rejected 403 on index/store/destroy.
        PortalSecurityOrdersTable::$canManage = false;
        $this->actingAs($admin)->getJson('/portal-orders/portals')->assertForbidden();
        $this->actingAs($admin)->postJson('/portal-orders/portals', [
            'label' => 'Blocked',
            'scope_values' => ['customer_id' => $customer->id],
        ])->assertForbidden();
        $this->actingAs($admin)->deleteJson('/portal-orders/portals/01JFAKE')->assertForbidden();

        // Authorized admin creates grant.
        PortalSecurityOrdersTable::$canManage = true;
        $created = $this->actingAs($admin)->postJson('/portal-orders/portals', [
            'label' => 'Acme Vendor Portal',
            'recipient_email' => 'buyer@acme.example',
            'scope_values' => ['customer_id' => $customer->id],
            'allowed_columns' => ['order_number', 'status', 'notes'],
            'allowed_editable_columns' => ['notes'],
            'allowed_actions' => ['confirm_po'],
            'allow_exports' => true,
            'allowed_export_formats' => ['csv'],
            'ttl_days' => 14,
        ])->assertStatus(201);

        $grantId = (string) $created->json('portal.id');
        $portalUrl = (string) $created->json('portal_url');
        $rawToken = $this->extractToken($portalUrl);

        $this->assertMatchesRegularExpression('/^tb_pt_[a-f0-9]{48}$/', $rawToken);
        $this->assertArrayNotHasKey('token_hash', (array) $created->json('portal'));
        $this->assertStringNotContainsString('token_hash', json_encode($created->json(), JSON_THROW_ON_ERROR));

        // DB stores SHA-256 hash only — never the raw token.
        $row = DB::table('tabula_partner_portals')->where('id', $grantId)->first();
        $this->assertNotNull($row);
        $this->assertSame(hash('sha256', $rawToken), $row->token_hash);
        $this->assertNotSame($rawToken, $row->token_hash);

        // List endpoint never leaks raw token or token_hash.
        $listed = $this->actingAs($admin)->getJson('/portal-orders/portals')->assertOk();
        $listedJson = json_encode($listed->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('token_hash', $listedJson);
        $this->assertStringNotContainsString($rawToken, $listedJson);
        $this->assertCount(1, $listed->json('portals'));

        // Ceiling enforcement: disallowed column, action, and forceOtp=true reject with 422.
        $this->actingAs($admin)->postJson('/portal-orders/portals', [
            'label' => 'Bad Col',
            'scope_values' => ['customer_id' => $customer->id],
            'allowed_columns' => ['internal_secret'],
        ])->assertStatus(422);

        $this->actingAs($admin)->postJson('/portal-orders/portals', [
            'label' => 'Bad Action',
            'scope_values' => ['customer_id' => $customer->id],
            'allowed_actions' => ['delete_order'],
        ])->assertStatus(422);

        PortalSecurityOrdersTable::$forceOtp = true;
        $this->actingAs($admin)->postJson('/portal-orders/portals', [
            'label' => 'Skip OTP Attempt',
            'scope_values' => ['customer_id' => $customer->id],
            'recipient_email' => 'buyer@acme.example',
            'require_otp' => false,
        ])->assertStatus(422);
        PortalSecurityOrdersTable::$forceOtp = false;

        // Cross-table revoke returns 404.
        $this->actingAs($admin)->deleteJson("/portal-other/portals/{$grantId}")->assertNotFound();

        // Owner-table revoke succeeds.
        $this->actingAs($admin)->deleteJson("/portal-orders/portals/{$grantId}")
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('id', $grantId);

        Event::assertDispatched(TablePortalCreated::class);
        Event::assertDispatched(TablePortalRevoked::class);
    }

    public function test_otp_request_cooldown_five_attempt_lockout_verify_cookie_csrf_and_logout(): void
    {
        Event::fake([TablePortalOtpRequested::class, TablePortalOtpVerified::class]);

        $customer = Customer::create(['name' => 'Acme Corp', 'email' => 'acme@example.test']);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'OTP-ORDER-1',
            'status' => 'open',
            'amount_cents' => 1000,
            'internal_secret' => 'OTP-SECRET-999',
        ]);

        Route::table('/portal-otp', PortalSecurityOrdersTable::class)->name('portal.otp');

        $created = PortalSecurityOrdersTable::createPartnerPortal(
            scopeValues: ['customer_id' => $customer->id],
            label: 'OTP Acme Portal',
            recipientEmail: 'jane.partner@acme.example',
            allowedColumns: ['order_number', 'status', 'notes'],
            allowedEditableColumns: ['notes'],
            requireOtp: true,
        );
        $portalUrl = $created['url'];
        $rawToken = $this->extractToken($portalUrl);

        // Pre-OTP bootstrap returns zero schema, columns, or row data.
        $bootstrap = $this->getJson($portalUrl)->assertOk();
        $bootstrap->assertJsonPath('mode', 'otp_required')
            ->assertJsonMissingPath('table');
        $this->assertStringNotContainsString('OTP-ORDER-1', json_encode($bootstrap->json(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('OTP-SECRET-999', json_encode($bootstrap->json(), JSON_THROW_ON_ERROR));

        // Data endpoint requires verified session -> 401.
        $this->getJson("{$portalUrl}/data")
            ->assertStatus(401)
            ->assertJsonPath('code', 'portal_session_required');

        // Request OTP succeeds and sends 6-digit code.
        $this->postJson("{$portalUrl}/otp/request")
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertCount(1, $this->sentOtps);
        $firstCode = $this->sentOtps[0]['code'];
        $this->assertMatchesRegularExpression('/^\d{6}$/', $firstCode);

        // Second request within 60s hits cooldown -> 429 with Retry-After.
        $cooldown = $this->postJson("{$portalUrl}/otp/request")
            ->assertStatus(429)
            ->assertJsonPath('code', 'portal_otp_cooldown');
        $this->assertNotNull($cooldown->headers->get('Retry-After'));

        // 4 wrong attempts -> 422 portal_otp_invalid; 5th wrong attempt -> 429 portal_otp_locked.
        $wrongCode = $firstCode === '000000' ? '111111' : '000000';
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->postJson("{$portalUrl}/otp/verify", ['code' => $wrongCode])
                ->assertStatus(422)
                ->assertJsonPath('code', 'portal_otp_invalid');
        }

        $this->postJson("{$portalUrl}/otp/verify", ['code' => $wrongCode])
            ->assertStatus(429)
            ->assertJsonPath('code', 'portal_otp_locked');

        // Original code is invalidated after lockout.
        $this->postJson("{$portalUrl}/otp/verify", ['code' => $firstCode])
            ->assertStatus(422)
            ->assertJsonPath('code', 'portal_otp_invalid');

        // Advance past 60s cooldown, request fresh code, and verify successfully.
        $this->travel(61)->seconds();
        $this->postJson("{$portalUrl}/otp/request")->assertOk();
        $this->assertCount(2, $this->sentOtps);
        $freshCode = $this->sentOtps[1]['code'];

        $verifyRes = $this->postJson("{$portalUrl}/otp/verify", ['code' => $freshCode])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $csrfToken = (string) $verifyRes->json('csrf_token');
        $this->assertNotEmpty($csrfToken);

        $sessionCookie = $this->findCookie($verifyRes->headers->getCookies(), 'tabula_portal_session');
        $this->assertNotNull($sessionCookie);
        $this->assertTrue($sessionCookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $sessionCookie->getSameSite()));
        $this->assertStringContainsString("/portal/{$rawToken}", $sessionCookie->getPath());
        $sessionValue = (string) $sessionCookie->getValue();

        // Single-use OTP replay fails.
        $this->postJson("{$portalUrl}/otp/verify", ['code' => $freshCode])
            ->assertStatus(422)
            ->assertJsonPath('code', 'portal_otp_invalid');

        // Valid cookie accesses scoped data.
        $dataRes = $this->withUnencryptedCookie('tabula_portal_session', $sessionValue)
            ->getJson("{$portalUrl}/data")
            ->assertOk();
        $rowKey = (string) $dataRes->json('data.0._key');

        // Missing or invalid X-Tabula-Portal-Csrf fails 403 portal_csrf_mismatch.
        $this->withUnencryptedCookie('tabula_portal_session', $sessionValue)
            ->postJson("{$portalUrl}/set", [
                'operation' => 'component_interaction',
                'row_key' => $rowKey,
                'column' => 'notes',
                'interaction' => 'update',
                'payload' => ['value' => 'No CSRF'],
            ])->assertStatus(403)->assertJsonPath('code', 'portal_csrf_mismatch');

        $this->withUnencryptedCookie('tabula_portal_session', $sessionValue)
            ->withHeader('X-Tabula-Portal-Csrf', 'bad-csrf')
            ->postJson("{$portalUrl}/set", [
                'operation' => 'component_interaction',
                'row_key' => $rowKey,
                'column' => 'notes',
                'interaction' => 'update',
                'payload' => ['value' => 'Wrong CSRF'],
            ])->assertStatus(403)->assertJsonPath('code', 'portal_csrf_mismatch');

        // Logout revokes session and expires cookie.
        $logoutRes = $this->withUnencryptedCookie('tabula_portal_session', $sessionValue)
            ->withHeader('X-Tabula-Portal-Csrf', $csrfToken)
            ->postJson("{$portalUrl}/logout")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $expiredCookie = $this->findCookie($logoutRes->headers->getCookies(), 'tabula_portal_session');
        $this->assertNotNull($expiredCookie);
        $this->assertLessThan(time(), $expiredCookie->getExpiresTime());

        $this->withUnencryptedCookie('tabula_portal_session', $sessionValue)
            ->getJson("{$portalUrl}/data")
            ->assertStatus(401)
            ->assertJsonPath('code', 'portal_session_expired');

        Event::assertDispatched(TablePortalOtpRequested::class);
        Event::assertDispatched(TablePortalOtpVerified::class);
    }

    public function test_host_admin_identity_is_cleared_cross_portal_and_host_row_keys_fail_and_scope_is_immutable(): void
    {
        $acme = Customer::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        $globex = Customer::create(['name' => 'Globex', 'email' => 'globex@example.test']);

        $acmeOrder = Order::create([
            'customer_id' => $acme->id,
            'order_number' => 'ACME-PO-1',
            'status' => 'open',
            'amount_cents' => 1000,
            'notes' => 'Initial',
            'internal_secret' => 'ACME-SECRET',
        ]);
        Order::create([
            'customer_id' => $globex->id,
            'order_number' => 'GLOBEX-PO-2',
            'status' => 'open',
            'amount_cents' => 9000,
            'notes' => 'Other Vendor',
            'internal_secret' => 'GLOBEX-SECRET',
        ]);

        Route::table('/portal-iso', PortalSecurityOrdersTable::class)->name('portal.iso');

        $admin = new GenericUser(['id' => 999, 'name' => 'Super Admin']);
        $hostList = $this->actingAs($admin)->getJson('/portal-iso')->assertOk();
        $hostAcmeKey = (string) collect($hostList->json('data'))->firstWhere('cells.order_number', 'ACME-PO-1')['_key'];

        $grantA = PortalSecurityOrdersTable::createPartnerPortal(
            scopeValues: ['customer_id' => $acme->id],
            label: 'Acme Portal',
            allowedColumns: ['order_number', 'status', 'notes'],
            allowedEditableColumns: ['notes'],
            allowedActions: ['confirm_po'],
        );
        $grantB = PortalSecurityOrdersTable::createPartnerPortal(
            scopeValues: ['customer_id' => $globex->id],
            label: 'Globex Portal',
            allowedColumns: ['order_number', 'status', 'notes'],
            allowedEditableColumns: ['notes'],
            allowedActions: ['confirm_po'],
        );

        // Open Grant A WHILE logged in as host admin!
        $bootA = $this->actingAs($admin)->getJson($grantA['url'])->assertOk();
        $bootA->assertJsonPath('mode', 'ready')
            ->assertJsonCount(1, 'table.data')
            ->assertJsonPath('table.data.0.cells.order_number', 'ACME-PO-1');

        $serializedBootA = json_encode($bootA->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('GLOBEX-PO-2', $serializedBootA);
        $this->assertStringNotContainsString('ACME-SECRET', $serializedBootA);
        $this->assertStringNotContainsString('GLOBEX-SECRET', $serializedBootA);

        $cookieA = (string) $this->findCookie($bootA->headers->getCookies(), 'tabula_portal_session')?->getValue();
        $csrfA = (string) $bootA->json('portal.csrf_token');
        $portalAKey = (string) $bootA->json('table.data.0._key');

        $bootB = $this->getJson($grantB['url'])->assertOk();
        $portalBKey = (string) $bootB->json('table.data.0._key');

        // Row keys are cryptographically bound per portal grant even with bind_row_keys_to_user = false.
        $this->assertNotSame($hostAcmeKey, $portalAKey);
        $this->assertNotSame($portalAKey, $portalBKey);

        // Executing allowlisted action inside Portal A while actingAs(admin) resolves portal actor, NOT user:999!
        $this->actingAs($admin)
            ->withUnencryptedCookie('tabula_portal_session', $cookieA)
            ->withHeader('X-Tabula-Portal-Csrf', $csrfA)
            ->postJson("{$grantA['url']}/action", [
                'scope' => 'row',
                'action' => 'confirm_po',
                'row_key' => $portalAKey,
                'input' => [],
            ])->assertOk()->assertJsonPath('ok', true);

        $this->assertCount(1, PortalSecurityOrdersTable::$lastActorIds);
        $this->assertStringStartsWith('portal:'.$grantA['grant']->id.':', PortalSecurityOrdersTable::$lastActorIds[0]);
        $this->assertStringNotContainsString('999', PortalSecurityOrdersTable::$lastActorIds[0]);

        // Cross-scope row key replays rejected 403/404.
        foreach ([$hostAcmeKey, $portalBKey] as $foreignKey) {
            $editReplay = $this->withUnencryptedCookie('tabula_portal_session', $cookieA)
                ->withHeader('X-Tabula-Portal-Csrf', $csrfA)
                ->postJson("{$grantA['url']}/set", [
                    'operation' => 'component_interaction',
                    'row_key' => $foreignKey,
                    'column' => 'notes',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Hacked'],
                ]);
            $this->assertContains($editReplay->getStatusCode(), [403, 404]);

            $actionReplay = $this->withUnencryptedCookie('tabula_portal_session', $cookieA)
                ->withHeader('X-Tabula-Portal-Csrf', $csrfA)
                ->postJson("{$grantA['url']}/action", [
                    'scope' => 'row',
                    'action' => 'confirm_po',
                    'row_key' => $foreignKey,
                    'input' => [],
                ]);
            $this->assertContains($actionReplay->getStatusCode(), [403, 404]);
        }

        // Replaying portal key back into host admin table fails 403.
        $this->actingAs($admin)->postJson('/portal-iso/set', [
            'operation' => 'component_interaction',
            'row_key' => $portalAKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Host Replay'],
        ])->assertForbidden();

        // Verify DB was never mutated before checking immutable scope_values filter tamper (422 portal_scope_immutable).
        $this->assertSame('Initial', $acmeOrder->fresh()->notes);

        $this->withUnencryptedCookie('tabula_portal_session', $cookieA)
            ->getJson("{$grantA['url']}/data?filters[customer_id]={$globex->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'portal_scope_immutable');
    }

    public function test_strict_allowlists_block_disallowed_columns_edits_actions_comments_mentions_and_set_operations(): void
    {
        Event::fake([TablePortalMutated::class]);

        $customer = Customer::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        $order = Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'ALLOW-1',
            'status' => 'open',
            'amount_cents' => 2500,
            'notes' => 'Original',
            'internal_secret' => 'STRICT-SECRET',
        ]);

        Route::table('/portal-allow', PortalSecurityOrdersTable::class)->name('portal.allow');

        $created = PortalSecurityOrdersTable::createPartnerPortal(
            scopeValues: ['customer_id' => $customer->id],
            label: 'Allowlist Portal',
            allowedColumns: ['order_number', 'status', 'notes', 'docs'],
            allowedEditableColumns: ['notes'],
            allowedActions: ['confirm_po'],
            allowAttachmentsView: true,
            allowAttachmentsUpload: false,
            allowAttachmentsDelete: false,
            allowCommentsView: true,
            allowCommentsCreate: true,
            allowExports: true,
            allowedExportFormats: ['csv'],
        );
        $url = $created['url'];

        $boot = $this->getJson($url)->assertOk();
        $cookie = (string) $this->findCookie($boot->headers->getCookies(), 'tabula_portal_session')?->getValue();
        $csrf = (string) $boot->json('portal.csrf_token');
        $rowKey = (string) $boot->json('table.data.0._key');

        // Endpoints for mentions, row details, filter options, imports, and scoped subtables are null.
        $this->assertNull($boot->json('table.endpoints.comment_mentions'));
        $this->assertNull($boot->json('table.endpoints.row_details'));
        $this->assertNull($boot->json('table.endpoints.filter_options'));
        $this->assertNull($boot->json('table.endpoints.import'));
        $this->assertNull($boot->json('table.endpoints.scoped'));

        $headers = ['X-Tabula-Portal-Csrf' => $csrf];

        // Allowlisted inline edit succeeds.
        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/set", [
                'operation' => 'component_interaction',
                'row_key' => $rowKey,
                'column' => 'notes',
                'interaction' => 'update',
                'payload' => ['value' => 'Updated by partner'],
            ])->assertOk();
        $this->assertSame('Updated by partner', $order->fresh()->notes);

        // Non-allowlisted editable column & sensitive column blocked 403 portal_column_forbidden.
        foreach (['status', 'internal_secret'] as $forbiddenCol) {
            $this->withUnencryptedCookie('tabula_portal_session', $cookie)
                ->withHeaders($headers)
                ->postJson("{$url}/set", [
                    'operation' => 'component_interaction',
                    'row_key' => $rowKey,
                    'column' => $forbiddenCol,
                    'interaction' => 'update',
                    'payload' => ['value' => 'Forbidden'],
                ])->assertStatus(403)->assertJsonPath('code', 'portal_column_forbidden');
        }

        // Batch edit mixing allowed + forbidden column rejects atomically with 403.
        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/set", [
                'operation' => 'batch_component_interaction',
                'changes' => [
                    ['row_key' => $rowKey, 'column' => 'notes', 'interaction' => 'update', 'payload' => ['value' => 'Should rollback']],
                    ['row_key' => $rowKey, 'column' => 'status', 'interaction' => 'update', 'payload' => ['value' => 'closed']],
                ],
            ])->assertStatus(403)->assertJsonPath('code', 'portal_column_forbidden');
        $this->assertSame('Updated by partner', $order->fresh()->notes);

        // Forbidden row action & bulk action blocked 403 portal_action_forbidden.
        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/action", [
                'scope' => 'row',
                'action' => 'delete_order',
                'row_key' => $rowKey,
                'input' => [],
            ])->assertStatus(403)->assertJsonPath('code', 'portal_action_forbidden');

        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/action", [
                'scope' => 'bulk',
                'action' => 'bulk_archive',
                'keys' => [$rowKey],
                'input' => [],
            ])->assertStatus(403)->assertJsonPath('code', 'portal_action_forbidden');

        // Mentions & mention_ids blocked 403 portal_comment_forbidden.
        foreach ([
            ['mentions' => ['user:1']],
            ['mention_ids' => ['1']],
        ] as $mentionPayload) {
            $this->withUnencryptedCookie('tabula_portal_session', $cookie)
                ->withHeaders($headers)
                ->postJson("{$url}/set", array_merge([
                    'operation' => 'create_comment',
                    'row_key' => $rowKey,
                    'body' => 'Ping @admin',
                ], $mentionPayload))
                ->assertStatus(403)
                ->assertJsonPath('code', 'portal_comment_forbidden');
        }

        // Comment edit/delete/resolve/reopen and non-portal set ops blocked 403 portal_operation_forbidden.
        foreach (['edit_comment', 'delete_comment', 'resolve_comment', 'reopen_comment', 'save_view', 'create_row', 'reveal'] as $blockedOp) {
            $this->withUnencryptedCookie('tabula_portal_session', $cookie)
                ->withHeaders($headers)
                ->postJson("{$url}/set", [
                    'operation' => $blockedOp,
                    'row_key' => $rowKey,
                    'comment_id' => '01JFAKECOMMENT',
                    'body' => 'Blocked',
                ])->assertStatus(403)->assertJsonPath('code', 'portal_operation_forbidden');
        }

        // Export allowlist: CSV allowed, PDF blocked, sensitive column blocked.
        $csvExport = $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/export", [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number', 'notes'],
            ])->assertOk();
        $this->assertStringContainsString('ALLOW-1', $csvExport->streamedContent());
        $this->assertStringNotContainsString('STRICT-SECRET', $csvExport->streamedContent());

        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/export", [
                'format' => 'pdf',
                'scope' => 'filtered',
                'columns' => ['order_number'],
            ])->assertStatus(403)->assertJsonPath('code', 'portal_export_forbidden');

        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/export", [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['internal_secret'],
            ])->assertStatus(403)->assertJsonPath('code', 'portal_column_forbidden');

        // Attachment view allowed, upload & delete blocked 403 portal_attachment_forbidden.
        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->getJson("{$url}/attachments/{$rowKey}/docs")
            ->assertOk()
            ->assertJsonPath('items', []);

        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/attachments/{$rowKey}/docs", [])
            ->assertStatus(403)
            ->assertJsonPath('code', 'portal_attachment_forbidden');

        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->deleteJson("{$url}/attachments/{$rowKey}/docs/att-1")
            ->assertStatus(403)
            ->assertJsonPath('code', 'portal_attachment_forbidden');

        Event::assertDispatched(TablePortalMutated::class);
    }

    public function test_partner_portal_allows_creating_comment_without_mentions(): void
    {
        $customer = Customer::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'CMT-1',
            'status' => 'open',
            'amount_cents' => 1000,
        ]);

        Route::table('/portal-comments', PortalSecurityOrdersTable::class)->name('portal.comments');

        $created = PortalSecurityOrdersTable::createPartnerPortal(
            scopeValues: ['customer_id' => $customer->id],
            label: 'Comment Portal',
            allowedColumns: ['order_number', 'notes'],
            allowCommentsView: true,
            allowCommentsCreate: true,
        );
        $url = $created['url'];

        $boot = $this->getJson($url)->assertOk();
        $cookie = (string) $this->findCookie($boot->headers->getCookies(), 'tabula_portal_session')?->getValue();
        $csrf = (string) $boot->json('portal.csrf_token');
        $rowKey = (string) $boot->json('table.data.0._key');

        $commentRes = $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeader('X-Tabula-Portal-Csrf', $csrf)
            ->postJson("{$url}/set", [
                'operation' => 'create_comment',
                'row_key' => $rowKey,
                'body' => 'Partner question about delivery date.',
            ])->assertStatus(201);

        $this->assertNotEmpty((string) $commentRes->json('comment.id'));
    }

    public function test_immediate_revocation_kills_active_sessions_with_410_and_tabula_prune_cleans_aged_records(): void
    {
        $customer = Customer::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'REV-1',
            'status' => 'open',
            'amount_cents' => 1000,
        ]);

        Route::table('/portal-rev', PortalSecurityOrdersTable::class)->name('portal.rev');
        $admin = new GenericUser(['id' => 1, 'name' => 'Admin']);

        $created = PortalSecurityOrdersTable::createPartnerPortal(
            scopeValues: ['customer_id' => $customer->id],
            label: 'Revocable Portal',
            allowedColumns: ['order_number'],
        );
        $grantId = $created['grant']->id;
        $url = $created['url'];

        $boot = $this->getJson($url)->assertOk();
        $cookie = (string) $this->findCookie($boot->headers->getCookies(), 'tabula_portal_session')?->getValue();
        $csrf = (string) $boot->json('portal.csrf_token');

        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->getJson("{$url}/data")
            ->assertOk();

        // Admin revokes grant -> kills active session immediately.
        $this->actingAs($admin)->deleteJson("/portal-rev/portals/{$grantId}")
            ->assertOk()
            ->assertJsonPath('revoked_sessions_count', 1);

        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->getJson("{$url}/data")
            ->assertStatus(410)
            ->assertJsonPath('code', 'portal_revoked');

        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeader('X-Tabula-Portal-Csrf', $csrf)
            ->postJson("{$url}/set", ['operation' => 'component_interaction', 'column' => 'notes'])
            ->assertStatus(410)
            ->assertJsonPath('code', 'portal_revoked');

        // Expired grant and max_uses=1 grant return 410.
        $singleUse = PortalSecurityOrdersTable::createPartnerPortal(
            scopeValues: ['customer_id' => $customer->id],
            label: 'One-Time',
            allowedColumns: ['order_number'],
            ttlDays: 2,
            maxUses: 1,
        );
        $this->getJson($singleUse['url'])->assertOk();
        $this->getJson($singleUse['url'])->assertStatus(410)->assertJsonPath('code', 'portal_max_uses_exceeded');

        $shortGrant = PortalSecurityOrdersTable::createPartnerPortal(
            scopeValues: ['customer_id' => $customer->id],
            label: 'Expiring',
            allowedColumns: ['order_number'],
            ttlDays: 1,
        );
        $this->travel(2)->days();
        $this->getJson($shortGrant['url'])->assertStatus(410)->assertJsonPath('code', 'portal_expired');
        $this->travelBack();

        // Seed aged expired grant + orphan session + active grant with expired session and verify tabula:prune.
        $now = CarbonImmutable::now('UTC');
        $agedGrantId = (string) Str::ulid();
        $rawAged = 'tb_pt_'.bin2hex(random_bytes(24));
        DB::table('tabula_partner_portals')->insert([
            'id' => $agedGrantId,
            'table_name' => 'portal_security_orders',
            'table_class' => PortalSecurityOrdersTable::class,
            'route_name_prefix' => 'portal.rev',
            'route_params' => json_encode([], JSON_THROW_ON_ERROR),
            'label' => 'Aged Expired',
            'token_hash' => hash('sha256', $rawAged),
            'token_prefix' => substr($rawAged, 0, 14),
            'scope_values' => json_encode(['customer_id' => $customer->id], JSON_THROW_ON_ERROR),
            'allowed_columns' => json_encode(['order_number'], JSON_THROW_ON_ERROR),
            'expires_at' => $now->subDays(45)->toDateTimeString(),
            'created_at' => $now->subDays(60)->toDateTimeString(),
            'updated_at' => $now->subDays(60)->toDateTimeString(),
        ]);

        $agedSessionId = (string) Str::ulid();
        DB::table('tabula_partner_portal_sessions')->insert([
            'id' => $agedSessionId,
            'grant_id' => $agedGrantId,
            'session_token_hash' => hash('sha256', 'tb_ps_'.bin2hex(random_bytes(24))),
            'expires_at' => $now->addHour()->toDateTimeString(),
            'created_at' => $now->toDateTimeString(),
            'updated_at' => $now->toDateTimeString(),
        ]);

        $grantsBefore = DB::table('tabula_partner_portals')->count();
        $sessionsBefore = DB::table('tabula_partner_portal_sessions')->count();

        Artisan::call('tabula:prune', ['--dry-run' => true]);
        $this->assertSame($grantsBefore, DB::table('tabula_partner_portals')->count());
        $this->assertSame($sessionsBefore, DB::table('tabula_partner_portal_sessions')->count());

        Artisan::call('tabula:prune');
        $this->assertNull(DB::table('tabula_partner_portals')->where('id', $agedGrantId)->first());
        $this->assertNull(DB::table('tabula_partner_portal_sessions')->where('id', $agedSessionId)->first());
        // Recently revoked grant stays so polls continue to receive 410 Gone until prune_after_days elapses.
        $this->assertNotNull(DB::table('tabula_partner_portals')->where('id', $grantId)->first());
    }

    public function test_public_embed_remains_strictly_read_only_when_partner_portal_is_enabled(): void
    {
        $customer = Customer::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'EMB-SAFE-1',
            'status' => 'open',
            'amount_cents' => 500,
            'notes' => 'Partner Safe',
            'internal_secret' => 'EMBED-MUST-NOT-LEAK',
        ]);

        Route::table('/portal-and-embed', PortalSecurityOrdersTable::class)->name('portal.and.embed');

        $signedEmbedUrl = PortalSecurityOrdersTable::signedEmbedUrl(ttlMinutes: 15);
        $embed = $this->getJson($signedEmbedUrl)->assertOk();
        $data = $embed->json();

        $this->assertNull($data['endpoints']['set']);
        $this->assertNull($data['endpoints']['action']);
        $this->assertNull($data['endpoints']['export']);
        $this->assertNull($data['endpoints']['comments']);
        $this->assertNull($data['endpoints']['attachments']);
        $this->assertNull($data['endpoints']['portal_logout'] ?? null);

        $this->assertTrue($data['schema']['capabilities']['embed_read_only']);
        $this->assertFalse($data['schema']['capabilities']['partner_portal']);
        $this->assertArrayNotHasKey('partner_portal', $data['schema']);
        $this->assertSame([], $data['schema']['row_actions']);
        $this->assertSame([], $data['schema']['bulk_actions']);
        $this->assertSame([], $data['data'][0]['_interactions']);
        $this->assertSame([], $data['data'][0]['_actions']);
        $this->assertStringNotContainsString('EMBED-MUST-NOT-LEAK', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function test_mutation_response_strips_disallowed_sensitive_columns_and_undo(): void
    {
        $customer = Customer::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'MUT-1',
            'status' => 'open',
            'amount_cents' => 4200,
            'notes' => 'Before',
            'internal_secret' => 'MUTATION-SECRET-999',
        ]);

        Route::table('/portal-mut-strip', PortalSecurityOrdersTable::class)->name('portal.mut.strip');

        $created = PortalSecurityOrdersTable::createPartnerPortal(
            scopeValues: ['customer_id' => $customer->id],
            label: 'Strip Check Portal',
            allowedColumns: ['order_number', 'status', 'notes'],
            allowedEditableColumns: ['notes'],
            allowedActions: ['confirm_po'],
        );
        $url = $created['url'];

        $boot = $this->getJson($url)->assertOk();
        $cookie = (string) $this->findCookie($boot->headers->getCookies(), 'tabula_portal_session')?->getValue();
        $csrf = (string) $boot->json('portal.csrf_token');
        $rowKey = (string) $boot->json('table.data.0._key');

        $editRes = $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeader('X-Tabula-Portal-Csrf', $csrf)
            ->postJson("{$url}/set", [
                'operation' => 'component_interaction',
                'row_key' => $rowKey,
                'column' => 'notes',
                'interaction' => 'update',
                'payload' => ['value' => 'After'],
            ])->assertOk();

        $editRes->assertJsonPath('undo', null);
        $this->assertArrayNotHasKey('affected_rows', (array) $editRes->json());
        $rowCells = $editRes->json('row.cells');
        $this->assertIsArray($rowCells);
        $this->assertArrayHasKey('notes', $rowCells);
        $this->assertArrayNotHasKey('amount_cents', $rowCells);
        $this->assertArrayNotHasKey('internal_secret', $rowCells);
        $this->assertStringNotContainsString('MUTATION-SECRET-999', json_encode($editRes->json(), JSON_THROW_ON_ERROR));

        $actionRes = $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeader('X-Tabula-Portal-Csrf', $csrf)
            ->postJson("{$url}/action", [
                'scope' => 'row',
                'action' => 'confirm_po',
                'row_key' => $rowKey,
                'input' => [],
            ])->assertOk();

        $actionRes->assertJsonPath('undo', null);
        $this->assertStringNotContainsString('MUTATION-SECRET-999', json_encode($actionRes->json(), JSON_THROW_ON_ERROR));
    }

    public function test_select_all_matching_bulk_action_is_forbidden(): void
    {
        $customer = Customer::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        $order = Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'BULK-1',
            'status' => 'open',
            'amount_cents' => 1500,
        ]);

        Route::table('/portal-bulk', PortalBulkAllowedTable::class)->name('portal.bulk');

        $created = PortalBulkAllowedTable::createPartnerPortal(
            scopeValues: ['customer_id' => $customer->id],
            label: 'Bulk Portal',
            allowedColumns: ['order_number', 'status'],
            allowedActions: ['bulk_archive'],
        );
        $url = $created['url'];

        $boot = $this->getJson($url)->assertOk();
        $cookie = (string) $this->findCookie($boot->headers->getCookies(), 'tabula_portal_session')?->getValue();
        $csrf = (string) $boot->json('portal.csrf_token');
        $rowKey = (string) $boot->json('table.data.0._key');

        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeader('X-Tabula-Portal-Csrf', $csrf)
            ->postJson("{$url}/action", [
                'scope' => 'bulk',
                'action' => 'bulk_archive',
                'select_all_matching' => true,
                'input' => [],
            ])->assertStatus(403)->assertJsonPath('code', 'portal_action_forbidden');

        $this->assertSame('open', $order->fresh()->status);

        $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeader('X-Tabula-Portal-Csrf', $csrf)
            ->postJson("{$url}/action", [
                'scope' => 'bulk',
                'action' => 'bulk_archive',
                'keys' => [$rowKey],
                'input' => [],
            ])->assertOk()->assertJsonPath('ok', true);
    }

    public function test_policy_protected_portal_admin_enforces_authorize_partner_portal_manage(): void
    {
        $customer = Customer::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'POL-1',
            'status' => 'open',
            'amount_cents' => 1000,
        ]);

        Route::table('/portal-policy', PortalPolicyProtectedTable::class)->name('portal.policy');
        $admin = new GenericUser(['id' => 1, 'name' => 'Admin']);

        PortalManageOrderPolicy::$allowManagePortals = false;
        $this->actingAs($admin)->getJson('/portal-policy/portals')->assertForbidden();
        $this->actingAs($admin)->postJson('/portal-policy/portals', [
            'label' => 'Denied By Policy',
            'scope_values' => ['customer_id' => $customer->id],
        ])->assertForbidden();
        $this->actingAs($admin)->deleteJson('/portal-policy/portals/01JFAKE')->assertForbidden();

        PortalManageOrderPolicy::$allowManagePortals = true;
        $created = $this->actingAs($admin)->postJson('/portal-policy/portals', [
            'label' => 'Allowed By Policy',
            'scope_values' => ['customer_id' => $customer->id],
        ])->assertStatus(201);
        $grantId = (string) $created->json('portal.id');

        $this->actingAs($admin)->getJson('/portal-policy/portals')->assertOk()->assertJsonCount(1, 'portals');
        $this->actingAs($admin)->deleteJson("/portal-policy/portals/{$grantId}")->assertOk()->assertJsonPath('ok', true);
    }

    public function test_non_otp_get_dispatches_portal_accessed_and_head_does_not_consume_max_uses(): void
    {
        Event::fake([TablePortalAccessed::class]);

        $customer = Customer::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'HEAD-1',
            'status' => 'open',
            'amount_cents' => 1000,
        ]);

        Route::table('/portal-head', PortalSecurityOrdersTable::class)->name('portal.head');

        $created = PortalSecurityOrdersTable::createPartnerPortal(
            scopeValues: ['customer_id' => $customer->id],
            label: 'Single Use HEAD Test',
            allowedColumns: ['order_number'],
            maxUses: 1,
        );
        $grantId = $created['grant']->id;

        $this->head($created['url'])->assertOk();
        $this->assertSame(0, (int) DB::table('tabula_partner_portals')->where('id', $grantId)->value('use_count'));
        Event::assertNotDispatched(TablePortalAccessed::class);

        $this->getJson($created['url'])->assertOk();
        $this->assertSame(1, (int) DB::table('tabula_partner_portals')->where('id', $grantId)->value('use_count'));
        Event::assertDispatched(TablePortalAccessed::class, static fn (TablePortalAccessed $event): bool => $event->grantId === $grantId
            && $event->endpoint === 'show');

        $this->getJson($created['url'])->assertStatus(410)->assertJsonPath('code', 'portal_max_uses_exceeded');
    }

    public function test_schema_exports_fallback_emits_key_label_objects_when_table_export_is_unset(): void
    {
        $customer = Customer::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'EXP-FB-1',
            'status' => 'open',
            'amount_cents' => 1000,
        ]);

        Route::table('/portal-no-export', PortalNoExportConfigTable::class)->name('portal.no.export');

        $created = PortalNoExportConfigTable::createPartnerPortal(
            scopeValues: ['customer_id' => $customer->id],
            label: 'Export Fallback Portal',
            allowedColumns: ['order_number'],
            allowExports: true,
            allowedExportFormats: ['csv', 'xlsx'],
        );

        $boot = $this->getJson($created['url'])->assertOk();
        $this->assertSame([
            ['key' => 'csv', 'label' => 'CSV (.csv)'],
            ['key' => 'xlsx', 'label' => 'Excel (.xlsx)'],
        ], $boot->json('table.schema.exports.formats'));
    }

    public function test_portal_export_blocks_structured_search_oracle_on_sensitive_or_disallowed_columns(): void
    {
        $customer = Customer::create(['name' => 'Acme', 'email' => 'acme@example.test']);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'EXP-1',
            'status' => 'open',
            'amount_cents' => 1000,
            'internal_secret' => 'TOP-SECRET-VAL',
        ]);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'EXP-2',
            'status' => 'open',
            'amount_cents' => 90000,
            'internal_secret' => 'OTHER-SECRET',
        ]);

        Route::table('/portal-search-oracle', PortalStructuredSearchExportTable::class)->name('portal.search.oracle');

        $created = PortalStructuredSearchExportTable::createPartnerPortal(
            scopeValues: ['customer_id' => $customer->id],
            label: 'Structured Search Oracle Portal',
            allowedColumns: ['order_number', 'status'],
            allowExports: true,
            allowedExportFormats: ['csv'],
        );
        $url = $created['url'];

        $boot = $this->getJson($url)->assertOk();
        $cookie = (string) $this->findCookie($boot->headers->getCookies(), 'tabula_portal_session')?->getValue();
        $csrf = (string) $boot->json('portal.csrf_token');
        $headers = ['X-Tabula-Portal-Csrf' => $csrf];

        // Control check: structured search works on allowlisted column.
        $allowedCsv = $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/export", [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number', 'status'],
                'query' => ['search' => 'order_number:EXP-1'],
            ])->assertOk()->streamedContent();
        $this->assertStringContainsString('EXP-1', $allowedCsv);
        $this->assertStringNotContainsString('EXP-2', $allowedCsv);

        // Sensitive masked column oracle attempts must not filter differentially or leak values.
        $secretHitCsv = $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/export", [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number', 'status'],
                'query' => ['search' => 'internal_secret:TOP-SECRET-VAL'],
            ])->assertOk()->streamedContent();

        $secretMissCsv = $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/export", [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number', 'status'],
                'query' => ['search' => 'internal_secret:NONEXISTENT'],
            ])->assertOk()->streamedContent();

        $this->assertSame($secretMissCsv, $secretHitCsv);
        $this->assertStringNotContainsString('TOP-SECRET-VAL', $secretHitCsv);
        $this->assertStringNotContainsString('OTHER-SECRET', $secretHitCsv);

        // Disallowed column numeric range oracle attempts must not filter differentially.
        $amountHitCsv = $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/export", [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number', 'status'],
                'query' => ['search' => 'amount_cents:>=50000'],
            ])->assertOk()->streamedContent();

        $amountMissCsv = $this->withUnencryptedCookie('tabula_portal_session', $cookie)
            ->withHeaders($headers)
            ->postJson("{$url}/export", [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number', 'status'],
                'query' => ['search' => 'amount_cents:>=999999'],
            ])->assertOk()->streamedContent();

        $this->assertSame($amountMissCsv, $amountHitCsv);
        $this->assertStringNotContainsString('90000', $amountHitCsv);
        $this->assertStringNotContainsString('1000', $amountHitCsv);
    }

    private function extractToken(string $portalUrl): string
    {
        $path = (string) parse_url($portalUrl, PHP_URL_PATH);

        return basename($path);
    }

    /**
     * @param  list<Cookie>  $cookies
     */
    private function findCookie(array $cookies, string $name): ?Cookie
    {
        foreach ($cookies as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        return null;
    }
}

final class PortalSecurityOrdersTable extends AbstractTable
{
    public static bool $canManage = true;

    public static bool $forceOtp = false;

    /** @var list<string> */
    public static array $lastActorIds = [];

    public function name(): string
    {
        return 'portal_security_orders';
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(enabled: true)
            ->comments(CommentsConfig::make()->driver('array')->authorizeView(true)->authorizeCreate(true))
            ->partnerPortal(
                PartnerPortalConfig::make()
                    ->scopeColumn('customer_id', 'orders.customer_id')
                    ->allowedColumns(['order_number', 'status', 'notes', 'docs'])
                    ->allowedEditableColumns(['notes', 'status'])
                    ->allowedActions(['confirm_po'])
                    ->allowBulkActions(false)
                    ->allowAttachments(view: true, upload: false, delete: false)
                    ->allowComments(view: true, create: true)
                    ->allowExports(true, ['csv'])
                    ->forceOtp(self::$forceOtp)
                    ->authorizeManage(static fn (): bool => self::$canManage),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status')->component(
                EditableTextCell::make()->saveUsing(static function (Order $order, string $value): Order {
                    $order->update(['status' => $value]);

                    return $order;
                }),
            ),
            MoneyColumn::make('amount_cents', 'Amount'),
            TextColumn::make('notes', 'Notes')->component(
                EditableTextCell::make()->saveUsing(static function (Order $order, string $value): Order {
                    $order->update(['notes' => $value]);

                    return $order;
                }),
            ),
            AttachmentColumn::make('docs', 'Docs')->arrayProvider(),
            Column::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options([
                'open' => 'Open',
                'closed' => 'Closed',
            ]),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('confirm_po', 'Confirm PO')
                ->handle(static function (Order $order, array $input, Request $request): ActionResult {
                    self::$lastActorIds[] = (new ActorResolver)->resolve($request);
                    $order->update(['status' => 'closed']);

                    return ActionResult::success('Confirmed');
                }),
            RowAction::make('delete_order', 'Delete Order')
                ->handle(static fn (Order $order): ActionResult => ActionResult::success('Deleted')),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('bulk_archive', 'Bulk Archive')
                ->handle(static fn (): ActionResult => ActionResult::success('Archived')),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv', 'pdf']);
    }
}

final class PortalOtherTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->partnerPortal(
            PartnerPortalConfig::make()
                ->scopeColumn('customer_id')
                ->allowedColumns(['order_number']),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class PortalBulkAllowedTable extends AbstractTable
{
    public function name(): string
    {
        return 'portal_bulk_allowed';
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function configure(TableConfig $config): void
    {
        $config->partnerPortal(
            PartnerPortalConfig::make()
                ->scopeColumn('customer_id', 'orders.customer_id')
                ->allowedColumns(['order_number', 'status'])
                ->allowedActions(['bulk_archive'])
                ->allowBulkActions(true),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('bulk_archive', 'Bulk Archive')
                ->handle(static fn (): ActionResult => ActionResult::success('Archived')),
        ];
    }
}

final class PortalManageOrderPolicy
{
    public static bool $allowViewAny = true;

    public static bool $allowManagePortals = false;

    public function viewAny(mixed $user): bool
    {
        return self::$allowViewAny;
    }

    public function managePartnerPortals(mixed $user): bool
    {
        return self::$allowManagePortals;
    }

    public function update(mixed $user): bool
    {
        return false;
    }
}

final class PortalPolicyProtectedTable extends AbstractTable
{
    public function name(): string
    {
        return 'portal_policy_protected';
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(PortalManageOrderPolicy::class)
            ->partnerPortal(
                PartnerPortalConfig::make()
                    ->scopeColumn('customer_id', 'orders.customer_id')
                    ->allowedColumns(['order_number'])
                    ->authorizeManage(static fn (): bool => true),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class PortalNoExportConfigTable extends AbstractTable
{
    public function name(): string
    {
        return 'portal_no_export_config';
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function configure(TableConfig $config): void
    {
        $config->partnerPortal(
            PartnerPortalConfig::make()
                ->scopeColumn('customer_id', 'orders.customer_id')
                ->allowedColumns(['order_number'])
                ->allowExports(true, ['csv', 'xlsx']),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class PortalStructuredSearchExportTable extends AbstractTable
{
    public function name(): string
    {
        return 'portal_structured_search_export';
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function configure(TableConfig $config): void
    {
        $config->partnerPortal(
            PartnerPortalConfig::make()
                ->scopeColumn('customer_id', 'orders.customer_id')
                ->allowedColumns(['order_number', 'status', 'amount_cents'])
                ->allowExports(true, ['csv']),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->searchable(),
            TextColumn::make('status', 'Status')->searchable(),
            MoneyColumn::make('amount_cents', 'Amount'),
            Column::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options([
                'open' => 'Open',
                'closed' => 'Closed',
            ]),
            NumberRangeFilter::make('amount_cents', 'Amount'),
            SelectFilter::make('internal_secret', 'Secret')->options([
                'TOP-SECRET-VAL' => 'Top Secret',
                'OTHER-SECRET' => 'Other Secret',
            ]),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'status', 'amount_cents', 'internal_secret'])
            ->structured(true);
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv']);
    }
}
