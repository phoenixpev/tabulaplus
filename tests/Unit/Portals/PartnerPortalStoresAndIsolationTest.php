<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Portals;

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tabula\Contracts\PartnerPortalStore;
use Tabula\Events\TablePortalAccessed;
use Tabula\Events\TablePortalCreated;
use Tabula\Events\TablePortalMutated;
use Tabula\Events\TablePortalOtpRequested;
use Tabula\Events\TablePortalOtpVerified;
use Tabula\Events\TablePortalRevoked;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\DTO\PartnerPortalSessionRecord;
use Tabula\Portals\Mail\PartnerPortalOtpMail;
use Tabula\Portals\PartnerPortalConfig;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Portals\PartnerPortalScopeEnforcer;
use Tabula\Portals\Senders\MailPartnerPortalOtpSender;
use Tabula\Portals\Stores\ArrayPartnerPortalStore;
use Tabula\Portals\Stores\CachePartnerPortalStore;
use Tabula\Portals\Stores\DatabasePartnerPortalStore;
use Tabula\Portals\Stores\NullPartnerPortalStore;
use Tabula\Security\ActorResolver;
use Tabula\Security\DeterministicEncryptedRowKeyEncoder;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Tests\TestCase;

final class PartnerPortalStoresAndIsolationTest extends TestCase
{
    public function test_partner_portal_config_defaults_and_ceilings(): void
    {
        $config = PartnerPortalConfig::make()
            ->scopeColumn('vendor_id', 'orders.vendor_id')
            ->allowedColumns(['order_number', 'status', 'notes'])
            ->allowedEditableColumns(['status', 'secret_cost'])
            ->allowedActions(['approve_po']);

        $this->assertFalse($config->requiresOtpByDefault());
        $this->assertFalse($config->forcesOtp());
        $this->assertFalse($config->allowsBulkActions());
        $this->assertFalse($config->allowsAttachmentsView());
        $this->assertFalse($config->allowsAttachmentsUpload());
        $this->assertFalse($config->allowsAttachmentsDelete());
        $this->assertFalse($config->allowsCommentsView());
        $this->assertFalse($config->allowsCommentsCreate());
        $this->assertFalse($config->allowsExports());
        $this->assertSame(['status'], $config->getAllowedEditableColumns());
        $this->assertSame('orders.vendor_id', $config->getScopeColumn('vendor_id'));
        $this->assertNull($config->formatScopeSummary(['vendor_id' => 42], $this->makeGrant()));

        $config->forceOtp(true)
            ->sessionTtlMinutes(5000)
            ->otpTtlSeconds(10)
            ->allowExports(true, ['CSV', 'xlsx', 'csv'])
            ->exposeScopeSummaryUsing(static fn (array $scope): string => 'Vendor #'.$scope['vendor_id']);

        $this->assertTrue($config->requiresOtpByDefault());
        $this->assertTrue($config->forcesOtp());
        $this->assertSame(1440, $config->getSessionTtlMinutes());
        $this->assertSame(60, $config->getOtpTtlSeconds());
        $this->assertSame(['csv', 'xlsx'], $config->getAllowedExportFormats());

        $grant = $this->makeGrant(allowExports: true, allowedExportFormats: ['csv']);
        $schema = $config->toSchema($grant);
        $this->assertTrue($schema['enabled']);
        $this->assertSame('Vendor #42', $schema['scope_summary']);
        $this->assertTrue($schema['allow_exports']);
        $this->assertFalse($schema['allow_comments']);
        $this->assertFalse($schema['allow_attachments']);
    }

    public function test_partner_portal_config_rejects_invalid_identifiers_and_ttls(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PartnerPortalConfig::make()->scopeColumn('vendor_id; DROP TABLE users');
    }

    public function test_partner_portal_config_rejects_invalid_scope_column(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PartnerPortalConfig::make()->scopeColumn('vendor', 'vendor_id OR 1=1');
    }

    public function test_partner_portal_config_rejects_zero_ttl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PartnerPortalConfig::make()->defaultTtlDays(0);
    }

    public function test_dtos_reject_raw_tokens_and_redact_sensitive_fields(): void
    {
        try {
            $this->makeGrant(tokenHash: 'tb_pt_'.str_repeat('a', 48));
            $this->fail('Expected InvalidArgumentException for raw grant token.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->makeSession('grant-1', sessionTokenHash: 'tb_ps_'.str_repeat('b', 48));
            $this->fail('Expected InvalidArgumentException for raw session token.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $grant = $this->makeGrant(recipientEmail: 'jane.doe@acme.example');
        $debug = $grant->__debugInfo();
        $this->assertSame('[redacted]', $debug['tokenHash']);
        $this->assertSame('j***@acme.example', $debug['recipientEmail']);

        $summary = $grant->toSummaryArray();
        $this->assertArrayNotHasKey('token_hash', $summary);
        $this->assertSame('active', $summary['status']);
        $this->assertSame($grant->tokenPrefix, $summary['token_prefix']);

        $session = $this->makeSession($grant->id);
        $this->assertSame('[redacted]', $session->__debugInfo()['sessionTokenHash']);
    }

    public function test_null_partner_portal_store_is_safe_noop(): void
    {
        $store = new NullPartnerPortalStore;
        $now = CarbonImmutable::now('UTC');

        $this->assertFalse($store->isServerBacked());
        $this->assertNull($store->findGrantById('missing'));
        $this->assertNull($store->findGrantByTokenHash(hash('sha256', 'missing')));
        $this->assertSame([], $store->listGrantsForTable('orders'));
        $this->assertSame(0, $store->revokeGrant('missing', $now));
        $this->assertFalse($store->tryConsumeGrantUse('missing', $now));
        $this->assertNull($store->findSessionByTokenHash(hash('sha256', 'missing')));
        $this->assertSame(0, $store->revokeAllSessionsForGrant('missing', $now));
        $this->assertSame(['grants' => 0, 'sessions' => 0], $store->prune($now, $now));

        $this->expectException(LogicException::class);
        $store->createGrant($this->makeGrant());
    }

    public function test_array_partner_portal_store_lifecycle(): void
    {
        $this->assertStoreContract(new ArrayPartnerPortalStore, InvalidArgumentException::class);
    }

    public function test_cache_partner_portal_store_lifecycle_and_no_raw_tokens(): void
    {
        Cache::store('array')->flush();
        $store = new CachePartnerPortalStore(cacheStore: 'array', prefix: 'tabula:test-portals', pruneAfterDays: 30);

        $this->assertStoreContract($store, InvalidArgumentException::class);

        $rawToken = 'tb_pt_'.bin2hex(random_bytes(24));
        $hash = hash('sha256', $rawToken);
        $grant = $this->makeGrant(id: (string) Str::ulid(), tokenHash: $hash, tokenPrefix: substr($rawToken, 0, 14));
        $store->createGrant($grant);

        $cachedPayload = Cache::store('array')->get('tabula:test-portals:grant:'.$grant->id);
        $this->assertIsArray($cachedPayload);
        $this->assertStringNotContainsString($rawToken, json_encode($cachedPayload, JSON_THROW_ON_ERROR));
        $this->assertSame($hash, $cachedPayload['token_hash']);
    }

    public function test_database_partner_portal_store_reads_config_and_persists(): void
    {
        Config::set('database.connections.portal_alt', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        Config::set('tabula.partner_portals.drivers.database.connection', 'portal_alt');
        Config::set('tabula.partner_portals.drivers.database.grants_table', 'custom_portal_grants');
        Config::set('tabula.partner_portals.drivers.database.sessions_table', 'custom_portal_sessions');

        /** @var Migration $migration */
        $migration = require dirname(__DIR__, 3).'/database/migrations/create_tabula_partner_portals_table.php.stub';
        $migration->up();

        $store = new DatabasePartnerPortalStore;
        $this->assertSame('portal_alt', $store->getConnectionName());
        $this->assertSame('custom_portal_grants', $store->getGrantsTable());
        $this->assertSame('custom_portal_sessions', $store->getSessionsTable());

        $this->assertStoreContract($store, QueryException::class);

        $migration->down();
    }

    public function test_actor_resolver_prioritizes_portal_actor_over_host_user_and_keeps_non_portal_unchanged(): void
    {
        $resolver = new ActorResolver;
        $hostUser = new User;
        $hostUser->forceFill(['id' => 99]);

        // Non-portal with user (unchanged)
        $hostRequest = Request::create('/orders', 'GET');
        $hostRequest->setUserResolver(static fn (): User => $hostUser);
        $hostRequest->attributes->set('tabula.actor_id', 'custom:ignored');
        $this->assertSame('user:99', $resolver->resolve($hostRequest));

        // Non-portal without user, with attribute (unchanged)
        $attrRequest = Request::create('/orders', 'GET');
        $attrRequest->attributes->set('tabula.actor_id', 'worker:sync');
        $this->assertSame('worker:sync', $resolver->resolve($attrRequest));

        // Non-portal guest (unchanged)
        $guestRequest = Request::create('/orders', 'GET', server: ['REMOTE_ADDR' => '198.51.100.10', 'HTTP_USER_AGENT' => 'PHPUnit']);
        $this->assertSame('guest:'.sha1('198.51.100.10|PHPUnit'), $resolver->resolve($guestRequest));

        // Portal request with host user STILL attached -> MUST prioritize tabula.actor_id
        $grant = $this->makeGrant(id: '01JPORTALGRANT000000000001');
        $portalRequest = Request::create('/orders/portal/token/data', 'GET');
        $portalRequest->setUserResolver(static fn (): User => $hostUser);
        $portalRequest->attributes->set(PartnerPortalContext::ATTR_GRANT, $grant);
        $portalRequest->attributes->set(PartnerPortalContext::ATTR_ACTOR_ID, 'portal:'.$grant->id.':sess1');
        $this->assertSame('portal:'.$grant->id.':sess1', $resolver->resolve($portalRequest));

        // Portal request missing tabula.actor_id -> MUST NOT bleed host user
        $missingActorRequest = Request::create('/orders/portal/token/data', 'GET');
        $missingActorRequest->setUserResolver(static fn (): User => $hostUser);
        $missingActorRequest->attributes->set(PartnerPortalContext::ATTR_GRANT, $grant);
        $this->assertSame('portal:'.$grant->id.':anonymous', $resolver->resolve($missingActorRequest));
    }

    public function test_row_key_encoder_manager_and_cipher_prevent_cross_portal_and_host_replay(): void
    {
        Config::set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        Config::set('tabula.security.bind_row_keys_to_user', false);

        $manager = new RowKeyEncoderManager;
        $encoder = new DeterministicEncryptedRowKeyEncoder;

        $hostUser = new User;
        $hostUser->forceFill(['id' => 7]);

        $hostRequest = Request::create('/orders', 'GET');
        $hostRequest->setUserResolver(static fn (): User => $hostUser);
        $this->assertNull($manager->actorScope($hostRequest));

        $portalARequest = Request::create('/orders/portal/a/data', 'GET');
        $portalARequest->attributes->set(PartnerPortalContext::ATTR_SCOPE, 'portal:grantA');
        $this->assertSame('portal:grantA', $manager->actorScope($portalARequest));

        $portalBRequest = Request::create('/orders/portal/b/data', 'GET');
        $portalBRequest->attributes->set(PartnerPortalContext::ATTR_SCOPE, 'portal:grantB');
        $this->assertSame('portal:grantB', $manager->actorScope($portalBRequest));

        // Even when bind_row_keys_to_user is true and a host user is present, portal_scope wins.
        Config::set('tabula.security.bind_row_keys_to_user', true);
        $portalARequest->setUserResolver(static fn (): User => $hostUser);
        $this->assertSame('portal:grantA', $manager->actorScope($portalARequest));

        // Derived scope fallback when only PartnerPortalGrantRecord is attached.
        $grantOnlyRequest = Request::create('/orders/portal/c/data', 'GET');
        $grantOnlyRequest->attributes->set(PartnerPortalContext::ATTR_GRANT, $this->makeGrant(id: 'grantC'));
        $this->assertSame('portal:grantC', $manager->actorScope($grantOnlyRequest));

        Config::set('tabula.security.bind_row_keys_to_user', false);

        $hostToken = $encoder->encode(42, 'orders', '', $manager->actorScope($hostRequest));
        $portalAToken = $encoder->encode(42, 'orders', '', $manager->actorScope($portalARequest));
        $portalBToken = $encoder->encode(42, 'orders', '', $manager->actorScope($portalBRequest));

        $this->assertNotSame($hostToken, $portalAToken);
        $this->assertNotSame($portalAToken, $portalBToken);
        $this->assertSame(42, $encoder->decode($portalAToken, 'orders', '', 'portal:grantA'));

        foreach ([
            [$portalAToken, 'portal:grantB'],
            [$portalAToken, null],
            [$hostToken, 'portal:grantA'],
        ] as [$token, $scope]) {
            try {
                $encoder->decode($token, 'orders', '', $scope);
                $this->fail('Expected InvalidRowKeyException for cross-scope replay.');
            } catch (InvalidRowKeyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_partner_portal_context_intersects_grant_and_config(): void
    {
        $config = PartnerPortalConfig::make()
            ->scopeColumn('vendor_id')
            ->allowedColumns(['order_number', 'status'])
            ->allowedEditableColumns(['status'])
            ->allowedActions(['confirm'])
            ->allowAttachments(view: true, upload: false, delete: false)
            ->allowComments(view: true, create: false)
            ->allowExports(true, ['csv']);

        $grant = $this->makeGrant(
            allowedColumns: ['order_number', 'status', 'internal_margin'],
            allowedEditableColumns: ['status', 'order_number'],
            allowedActions: ['confirm', 'delete_all'],
            allowAttachmentsView: true,
            allowAttachmentsUpload: true,
            allowCommentsView: true,
            allowCommentsCreate: true,
            allowExports: true,
            allowedExportFormats: ['csv', 'xlsx'],
        );
        $session = $this->makeSession($grant->id);

        $request = Request::create('/orders/portal/token/data', 'GET');
        PartnerPortalContext::attach($request, $grant, $session, $config, 'csrf-token');

        $ctx = PartnerPortalContext::fromRequest($request);
        $this->assertNotNull($ctx);
        $this->assertTrue(PartnerPortalContext::isPortalRequest($request));
        $this->assertSame('portal:'.$grant->id, $ctx->scopeString());
        $this->assertSame('portal:'.$grant->id.':'.$session->id, $ctx->actorId());
        $this->assertTrue($ctx->allowsColumn('status'));
        $this->assertFalse($ctx->allowsColumn('internal_margin'));
        $this->assertTrue($ctx->allowsEditableColumn('status'));
        $this->assertFalse($ctx->allowsEditableColumn('order_number'));
        $this->assertTrue($ctx->allowsAction('confirm'));
        $this->assertFalse($ctx->allowsAction('delete_all'));
        $this->assertTrue($ctx->allowsAttachmentsView());
        $this->assertFalse($ctx->allowsAttachmentsUpload());
        $this->assertTrue($ctx->allowsCommentsView());
        $this->assertFalse($ctx->allowsCommentsCreate());
        $this->assertTrue($ctx->allowsExports('csv'));
        $this->assertFalse($ctx->allowsExports('xlsx'));
    }

    public function test_partner_portal_scope_enforcer_blocks_tampering_and_scopes_queries_and_rows(): void
    {
        $enforcer = new PartnerPortalScopeEnforcer;
        $config = PartnerPortalConfig::make()
            ->scopeColumn('vendor_id', 'orders.vendor_id')
            ->allowedColumns(['order_number', 'status']);
        $grant = $this->makeGrant(
            scopeValues: ['vendor_id' => 42],
            allowedColumns: ['order_number', 'status'],
        );

        // Allowed filter passes
        $enforcer->assertScopeFiltersUnmodified(['status' => 'open', 'vendor_id' => ''], $grant, $config);

        // Protected scope key, table.column, disallowed column, and nested query_builder rule are rejected with 422
        foreach ([
            ['vendor_id' => 99],
            ['orders.vendor_id' => 99],
            ['secret_field' => 'x'],
            ['query_builder' => ['combinator' => 'and', 'rules' => [['field' => 'vendor_id', 'operator' => '=', 'value' => 99]]]],
        ] as $tamperedFilters) {
            try {
                $enforcer->assertScopeFiltersUnmodified($tamperedFilters, $grant, $config);
                $this->fail('Expected HttpException(422) for tampered filter payload.');
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }

        // Row matching handles int/string equivalence, objects, rejects missing keys & type coercion
        $this->assertTrue($enforcer->rowMatchesScope(['vendor_id' => 42], $grant, $config));
        $this->assertTrue($enforcer->rowMatchesScope(['vendor_id' => '42'], $grant, $config));

        $obj = new stdClass;
        $obj->vendor_id = 42;
        $this->assertTrue($enforcer->rowMatchesScope($obj, $grant, $config));

        $this->assertFalse($enforcer->rowMatchesScope(['vendor_id' => 99], $grant, $config));
        $this->assertFalse($enforcer->rowMatchesScope(['other' => 42], $grant, $config));
        $this->assertFalse($enforcer->rowMatchesScope(['vendor_id' => false], $this->makeGrant(scopeValues: ['vendor_id' => 0]), $config));
        $this->assertFalse($enforcer->rowMatchesScope(['other' => null], $this->makeGrant(scopeValues: ['vendor_id' => null]), $config));

        try {
            $enforcer->assertRowMatchesScope(['vendor_id' => 99], $grant, $config);
            $this->fail('Expected HttpException(404) for out-of-scope row.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        // Query scoping on SQLite query builder
        $builder = DB::table('orders');
        $enforcer->applyToQuery($builder, $grant, $config, Request::create('/'));
        $this->assertStringContainsString('vendor_id', $builder->toSql());
        $this->assertSame([42], $builder->getBindings());

        // Empty array scope produces fail-closed 1 = 0
        $emptyScopeBuilder = DB::table('orders');
        $enforcer->applyToQuery($emptyScopeBuilder, $this->makeGrant(scopeValues: ['vendor_id' => []]), $config, Request::create('/'));
        $this->assertStringContainsString('1 = 0', $emptyScopeBuilder->toSql());

        // Empty scopeValues without applyScopeUsing fails closed
        try {
            $enforcer->applyToQuery(DB::table('orders'), $this->makeGrant(scopeValues: []), $config, Request::create('/'));
            $this->fail('Expected HttpException(422) for empty scopeValues.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        // Custom non-Eloquent query without applyScopeUsing fails closed
        try {
            $enforcer->applyToQuery(new stdClass, $grant, $config, Request::create('/'));
            $this->fail('Expected HttpException(422) for custom query without applyScopeUsing.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_otp_mailer_and_events_never_expose_secrets(): void
    {
        Mail::fake();

        $grant = $this->makeGrant(label: 'Acme <script>alert(1)</script>', recipientEmail: 'partner@acme.example');
        $sender = new MailPartnerPortalOtpSender;
        $sender->send($grant, '482910', 600);

        Mail::assertSent(PartnerPortalOtpMail::class, static function (PartnerPortalOtpMail $mail): bool {
            $rendered = $mail->render();
            $debug = $mail->__debugInfo();

            return $mail->hasTo('partner@acme.example')
                && $debug['code'] === '[redacted]'
                && ! str_contains($rendered, '<script>')
                && str_contains($rendered, '&lt;script&gt;')
                && str_contains($rendered, '482910');
        });

        // Smoke-check all 6 immutable portal event DTOs
        $created = new TablePortalCreated('App\\Tables\\OrdersTable', 'orders', $grant->id, $grant->label, 'user:1', 't1', true, $grant->expiresAt->toIso8601String());
        $requested = new TablePortalOtpRequested('App\\Tables\\OrdersTable', 'orders', $grant->id, 'p***@acme.example', '127.0.0.1');
        $verified = new TablePortalOtpVerified('App\\Tables\\OrdersTable', 'orders', $grant->id, 's1', '127.0.0.1', hash('sha256', 'ua'));
        $accessed = new TablePortalAccessed('App\\Tables\\OrdersTable', 'orders', $grant->id, 's1', 'data', '127.0.0.1', hash('sha256', 'ua'));
        $mutated = new TablePortalMutated('App\\Tables\\OrdersTable', 'orders', $grant->id, 's1', 'edit', 'tb1_abc', 'Updated status', '127.0.0.1');
        $revoked = new TablePortalRevoked('App\\Tables\\OrdersTable', 'orders', $grant->id, 'user:1', 't1', 2);

        $this->assertSame($grant->id, $created->grantId);
        $this->assertSame('p***@acme.example', $requested->maskedEmail);
        $this->assertSame('s1', $verified->sessionId);
        $this->assertSame('data', $accessed->endpoint);
        $this->assertSame('edit', $mutated->mutationType);
        $this->assertSame(2, $revoked->revokedSessionsCount);

        $this->expectException(InvalidArgumentException::class);
        $sender->send($this->makeGrant(recipientEmail: 'not-an-email'), '123456', 600);
    }

    /**
     * @param  class-string<\Throwable>  $duplicateException
     */
    private function assertStoreContract(PartnerPortalStore $store, string $duplicateException): void
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();

        $this->assertTrue($store->isServerBacked());

        $grantA = $this->makeGrant(
            id: (string) Str::ulid(),
            tableName: 'orders',
            tenantScope: 'tenant-a',
            tokenHash: hash('sha256', 'grant-a'),
            maxUses: 2,
            createdAt: $now->subMinutes(5),
            expiresAt: $now->addDays(14),
        );
        $grantANullTenant = $this->makeGrant(
            id: (string) Str::ulid(),
            tableName: 'orders',
            tenantScope: null,
            tokenHash: hash('sha256', 'grant-null'),
            createdAt: $now->subMinutes(4),
            expiresAt: $now->addDays(14),
        );
        $grantB = $this->makeGrant(
            id: (string) Str::ulid(),
            tableName: 'orders',
            tenantScope: 'tenant-b',
            tokenHash: hash('sha256', 'grant-b'),
            createdAt: $now->subMinutes(3),
            expiresAt: $now->addDays(14),
        );

        $store->createGrant($grantA);
        $store->createGrant($grantANullTenant);
        $store->createGrant($grantB);

        // Duplicate token hash must fail
        try {
            $store->createGrant($this->makeGrant(id: (string) Str::ulid(), tokenHash: $grantA->tokenHash));
            $this->fail('Expected duplicate token hash exception.');
        } catch (\Throwable $e) {
            $this->assertInstanceOf($duplicateException, $e);
        }

        $this->assertSame($grantA->id, $store->findGrantById($grantA->id)?->id);
        $this->assertSame($grantA->id, $store->findGrantByTokenHash($grantA->tokenHash)?->id);
        $this->assertNull($store->findGrantByTokenHash('tb_pt_'.str_repeat('a', 48)));

        // Tenant isolation on listGrantsForTable
        $tenantAGrants = $store->listGrantsForTable('orders', 'tenant-a');
        $this->assertCount(1, $tenantAGrants);
        $this->assertSame($grantA->id, $tenantAGrants[0]->id);

        $nullTenantGrants = $store->listGrantsForTable('orders', null);
        $this->assertCount(1, $nullTenantGrants);
        $this->assertSame($grantANullTenant->id, $nullTenantGrants[0]->id);

        // Access recording and atomic max_uses enforcement
        $store->recordGrantAccess($grantA->id, $now);
        $this->assertSame(0, $store->findGrantById($grantA->id)?->useCount);
        $this->assertNotNull($store->findGrantById($grantA->id)?->lastAccessedAt);

        $this->assertTrue($store->tryConsumeGrantUse($grantA->id, $now));
        $this->assertTrue($store->tryConsumeGrantUse($grantA->id, $now));
        $this->assertFalse($store->tryConsumeGrantUse($grantA->id, $now));
        $this->assertSame(2, $store->findGrantById($grantA->id)?->useCount);
        $this->assertSame('expired', $store->findGrantById($grantA->id)?->status($now));

        // Sessions lifecycle
        $sessionA1 = $this->makeSession($grantA->id, id: (string) Str::ulid(), sessionTokenHash: hash('sha256', 's-a1'), expiresAt: $now->addHour());
        $sessionA2 = $this->makeSession($grantA->id, id: (string) Str::ulid(), sessionTokenHash: hash('sha256', 's-a2'), expiresAt: $now->addHour());
        $sessionB1 = $this->makeSession($grantB->id, id: (string) Str::ulid(), sessionTokenHash: hash('sha256', 's-b1'), expiresAt: $now->addHour());

        $store->createSession($sessionA1);
        $store->createSession($sessionA2);
        $store->createSession($sessionB1);

        $this->assertSame($sessionA1->id, $store->findSessionByTokenHash($sessionA1->sessionTokenHash)?->id);
        $this->assertNull($store->findSessionByTokenHash('tb_ps_'.str_repeat('b', 48)));

        $store->touchSession($sessionA1->id, $now);
        $this->assertNotNull($store->findSessionByTokenHash($sessionA1->sessionTokenHash)?->lastSeenAt);

        $store->revokeSession($sessionA1->id, $now);
        $this->assertTrue($store->findSessionByTokenHash($sessionA1->sessionTokenHash)?->isRevoked());

        // Revoking grant immediately revokes remaining active sessions on that grant only
        $revokedCount = $store->revokeGrant($grantA->id, $now);
        $this->assertSame(1, $revokedCount);
        $this->assertTrue($store->findGrantById($grantA->id)?->isRevoked());
        $this->assertTrue($store->findSessionByTokenHash($sessionA2->sessionTokenHash)?->isRevoked());
        $this->assertFalse($store->findSessionByTokenHash($sessionB1->sessionTokenHash)?->isRevoked());
        $this->assertSame(0, $store->revokeGrant($grantA->id, $now->addMinute()));

        // Pruning: recent revoked grant stays (for 410 Gone); aged grant + expired sessions are pruned
        $agedGrant = $this->makeGrant(
            id: (string) Str::ulid(),
            tableName: 'orders',
            tenantScope: 'tenant-b',
            tokenHash: hash('sha256', 'grant-aged'),
            createdAt: $now->subDays(45),
            expiresAt: $now->subDays(31),
        );
        $agedOrphanSession = $this->makeSession(
            $agedGrant->id,
            id: (string) Str::ulid(),
            sessionTokenHash: hash('sha256', 's-aged'),
            expiresAt: $now->addHour(),
        );
        $expiredSessionOnActiveGrant = $this->makeSession(
            $grantB->id,
            id: (string) Str::ulid(),
            sessionTokenHash: hash('sha256', 's-expired'),
            expiresAt: $now->subMinute(),
        );

        $store->createGrant($agedGrant);
        $store->createSession($agedOrphanSession);
        $store->createSession($expiredSessionOnActiveGrant);

        $pruned = $store->prune(grantCutoff: $now->subDays(30), sessionCutoff: $now);
        $this->assertSame(1, $pruned['grants']);
        $this->assertSame(4, $pruned['sessions']);
        $this->assertNull($store->findGrantById($agedGrant->id));
        $this->assertNull($store->findSessionByTokenHash($agedOrphanSession->sessionTokenHash));
        $this->assertNull($store->findSessionByTokenHash($expiredSessionOnActiveGrant->sessionTokenHash));
        $this->assertNotNull($store->findGrantById($grantA->id));
        $this->assertNotNull($store->findGrantById($grantB->id));
        $this->assertNotNull($store->findSessionByTokenHash($sessionB1->sessionTokenHash));
    }

    /**
     * @param  array<string, mixed>  $scopeValues
     * @param  list<string>  $allowedColumns
     * @param  list<string>  $allowedEditableColumns
     * @param  list<string>  $allowedActions
     * @param  list<string>  $allowedExportFormats
     */
    private function makeGrant(
        ?string $id = null,
        string $tableName = 'orders',
        ?string $tenantScope = null,
        string $label = 'Acme Vendor Portal',
        ?string $recipientEmail = 'buyer@acme.example',
        ?string $tokenHash = null,
        string $tokenPrefix = 'tb_pt_01234567',
        array $scopeValues = ['vendor_id' => 42],
        array $allowedColumns = ['order_number', 'status'],
        array $allowedEditableColumns = ['status'],
        array $allowedActions = [],
        bool $allowAttachmentsView = false,
        bool $allowAttachmentsUpload = false,
        bool $allowAttachmentsDelete = false,
        bool $allowCommentsView = false,
        bool $allowCommentsCreate = false,
        bool $allowExports = false,
        array $allowedExportFormats = [],
        bool $requireOtp = false,
        ?int $maxUses = null,
        int $useCount = 0,
        ?CarbonImmutable $createdAt = null,
        ?CarbonImmutable $expiresAt = null,
    ): PartnerPortalGrantRecord {
        $now = ($createdAt ?? CarbonImmutable::now('UTC'))->startOfSecond();

        return new PartnerPortalGrantRecord(
            id: $id ?? (string) Str::ulid(),
            tableName: $tableName,
            tableClass: 'App\\Tables\\OrdersTable',
            routeNamePrefix: 'orders',
            routeParams: [],
            tenantScope: $tenantScope,
            label: $label,
            recipientEmail: $recipientEmail,
            tokenHash: $tokenHash ?? hash('sha256', Str::random(32)),
            tokenPrefix: $tokenPrefix,
            scopeValues: $scopeValues,
            allowedColumns: $allowedColumns,
            allowedEditableColumns: $allowedEditableColumns,
            allowedActions: $allowedActions,
            allowAttachmentsView: $allowAttachmentsView,
            allowAttachmentsUpload: $allowAttachmentsUpload,
            allowAttachmentsDelete: $allowAttachmentsDelete,
            allowCommentsView: $allowCommentsView,
            allowCommentsCreate: $allowCommentsCreate,
            allowExports: $allowExports,
            allowedExportFormats: $allowedExportFormats,
            requireOtp: $requireOtp,
            maxUses: $maxUses,
            useCount: $useCount,
            rateLimitPerMinute: null,
            createdByActorId: 'user:1',
            expiresAt: $expiresAt ?? $now->addDays(14),
            revokedAt: null,
            lastAccessedAt: null,
            metadata: [],
            createdAt: $now,
            updatedAt: $now,
        );
    }

    private function makeSession(
        string $grantId,
        ?string $id = null,
        ?string $sessionTokenHash = null,
        ?CarbonImmutable $expiresAt = null,
    ): PartnerPortalSessionRecord {
        $now = CarbonImmutable::now('UTC')->startOfSecond();

        return new PartnerPortalSessionRecord(
            id: $id ?? (string) Str::ulid(),
            grantId: $grantId,
            sessionTokenHash: $sessionTokenHash ?? hash('sha256', Str::random(32)),
            ipHash: hash('sha256', '127.0.0.1'),
            userAgentHash: hash('sha256', 'PHPUnit'),
            expiresAt: $expiresAt ?? $now->addHour(),
            revokedAt: null,
            lastSeenAt: null,
            createdAt: $now,
            updatedAt: $now,
        );
    }
}
