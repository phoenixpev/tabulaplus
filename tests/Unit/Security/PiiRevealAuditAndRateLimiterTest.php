<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Security;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tabula\Contracts\PiiRevealAuditStore;
use Tabula\Contracts\PiiRevealRateLimiter;
use Tabula\Exceptions\PiiRevealAuditException;
use Tabula\Exceptions\PiiRevealRateLimitException;
use Tabula\Security\BreakGlass\ArrayPiiRevealAuditStore;
use Tabula\Security\BreakGlass\ArrayPiiRevealRateLimiter;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;
use Tabula\Security\BreakGlass\CachePiiRevealRateLimiter;
use Tabula\Security\BreakGlass\DatabasePiiRevealAuditStore;
use Tabula\Security\BreakGlass\LogPiiRevealAuditStore;
use Tabula\Security\BreakGlass\NullPiiRevealAuditStore;
use Tabula\Security\BreakGlass\NullPiiRevealRateLimiter;
use Tabula\Security\BreakGlass\PiiRevealAuditManager;
use Tabula\Security\BreakGlass\PiiRevealAuditRecord;
use Tabula\Security\BreakGlass\PiiRevealQuotaContext;
use Tabula\Security\BreakGlass\PiiRevealQuotaStatus;
use Tabula\Security\BreakGlass\PiiRevealRateLimiterManager;
use Tabula\Security\BreakGlass\StepUpAuthEvaluator;
use Tabula\Tabula;
use Tabula\Tests\TestCase;

final class PiiRevealAuditAndRateLimiterTest extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_audit_stores_record_without_plaintext_and_database_store_fails_closed_when_missing(): void
    {
        $now = CarbonImmutable::now('UTC');
        $record = new PiiRevealAuditRecord(
            id: (string) Str::ulid(),
            eventType: 'reveal',
            outcome: 'granted',
            tableClass: 'App\\Tables\\OrdersTable',
            tableName: 'orders',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            rowKeyHash: hash('sha256', 'row-1'),
            tenantId: 'tenant-1',
            actorId: 'user:42',
            actorType: 'App\\Models\\User',
            actorIdentifier: '42',
            reasonCode: 'support_ticket',
            reasonNote: 'Customer verified identity over phone',
            ttlSeconds: 30,
            ipAddress: '127.0.0.1',
            userAgentHash: hash('sha256', 'TestAgent'),
            requestId: 'req-123',
            parentAuditId: null,
            grantedAt: $now->toIso8601ZuluString(),
            expiresAt: $now->addSeconds(30)->toIso8601ZuluString(),
            createdAt: $now->toIso8601ZuluString(),
        );

        // 1. Null store
        $nullStore = new NullPiiRevealAuditStore;
        $nullStore->record($record);
        $this->assertSame(0, $nullStore->pruneOlderThan(30));

        // 2. Log store
        Log::shouldReceive('info')
            ->once()
            ->with('Tabula break-glass PII reveal audit', $record->toArray());
        (new LogPiiRevealAuditStore)->record($record);

        // 3. Array store
        $arrayStore = new ArrayPiiRevealAuditStore;
        $arrayStore->record($record);
        $arrayStore->record(new PiiRevealAuditRecord(
            id: (string) Str::ulid(),
            eventType: 'reveal_denied',
            outcome: 'denied',
            tableClass: 'App\\Tables\\OrdersTable',
            tableName: 'orders',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            rowKeyHash: hash('sha256', 'row-2'),
            tenantId: 'tenant-1',
            actorId: 'user:42',
            actorType: null,
            actorIdentifier: '42',
            createdAt: $now->subDays(400)->toIso8601ZuluString(),
        ));
        $arrayStore->record(new PiiRevealAuditRecord(
            id: (string) Str::ulid(),
            eventType: 'reveal_copy',
            outcome: 'copied',
            tableClass: 'App\\Tables\\OrdersTable',
            tableName: 'orders',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            rowKeyHash: hash('sha256', 'row-1'),
            tenantId: 'tenant-1',
            actorId: 'user:42',
            actorType: null,
            actorIdentifier: '42',
            parentAuditId: $record->id,
            createdAt: $now->toIso8601ZuluString(),
        ));
        $this->assertCount(3, $arrayStore->all());
        $this->assertCount(1, $arrayStore->granted());
        $this->assertCount(1, $arrayStore->denied());
        $this->assertCount(1, $arrayStore->copied());
        $this->assertSame(1, $arrayStore->pruneOlderThan(365));
        $this->assertCount(2, $arrayStore->all());

        // 4. Database store fails closed when migration has not been run.
        $dbStore = new DatabasePiiRevealAuditStore;
        $this->assertFalse($dbStore->tableExists());

        try {
            $dbStore->record($record);
            $this->fail('Expected PiiRevealAuditException when audit table is missing.');
        } catch (PiiRevealAuditException $e) {
            $this->assertStringContainsString('tabula_pii_reveal_audits', $e->getMessage());
        }

        // 5. Run migration stub and verify DB insert & pruning.
        $migration = require __DIR__.'/../../../database/migrations/create_tabula_pii_reveal_audits_table.php.stub';
        $migration->up();
        $this->assertTrue(Schema::hasTable('tabula_pii_reveal_audits'));

        $dbStore->record($record);
        $agedId = (string) Str::ulid();
        $dbStore->record(new PiiRevealAuditRecord(
            id: $agedId,
            eventType: 'reveal_copy',
            outcome: 'copied',
            tableClass: 'App\\Tables\\OrdersTable',
            tableName: 'orders',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            rowKeyHash: hash('sha256', 'row-1'),
            tenantId: 'tenant-1',
            actorId: 'user:42',
            actorType: null,
            actorIdentifier: '42',
            parentAuditId: $record->id,
            createdAt: $now->subDays(400)->toIso8601ZuluString(),
        ));

        $this->assertSame(2, DB::table('tabula_pii_reveal_audits')->count());
        $this->assertSame(1, $dbStore->pruneOlderThan(365));
        $this->assertSame(1, DB::table('tabula_pii_reveal_audits')->count());
        $this->assertNull(DB::table('tabula_pii_reveal_audits')->where('id', $agedId)->first());
    }

    public function test_audit_manager_resolves_drivers_custom_extensions_and_fail_closed_behavior(): void
    {
        $customStore = new class implements PiiRevealAuditStore
        {
            public int $calls = 0;

            public function record(PiiRevealAuditRecord $record): void
            {
                $this->calls++;
                throw new RuntimeException('SIEM offline');
            }

            public function pruneOlderThan(int $retentionDays): int
            {
                return 0;
            }
        };

        Tabula::extendPiiRevealAuditStore('siem', static fn (): PiiRevealAuditStore => $customStore);
        $manager = $this->app->make(PiiRevealAuditManager::class);

        $this->assertInstanceOf(NullPiiRevealAuditStore::class, $manager->store('null'));
        $this->assertInstanceOf(NullPiiRevealAuditStore::class, $manager->store('event_only'));
        $this->assertInstanceOf(LogPiiRevealAuditStore::class, $manager->store('log'));
        $this->assertInstanceOf(ArrayPiiRevealAuditStore::class, $manager->store('array'));
        $this->assertInstanceOf(DatabasePiiRevealAuditStore::class, $manager->store('database'));

        $record = new PiiRevealAuditRecord(
            id: (string) Str::ulid(),
            eventType: 'reveal',
            outcome: 'granted',
            tableClass: 'OrdersTable',
            tableName: 'orders',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            rowKeyHash: 'hash',
            tenantId: null,
            actorId: 'user:1',
            actorType: null,
            actorIdentifier: '1',
            createdAt: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
        );

        // Fail-open does not throw.
        $manager->record($record, 'siem', failClosed: false);
        $this->assertSame(1, $customStore->calls);

        // Fail-closed throws PiiRevealAuditException.
        $this->expectException(PiiRevealAuditException::class);
        $manager->record($record, 'siem', failClosed: true);
    }

    public function test_rate_limiters_enforce_fixed_window_isolation_hmac_cache_keys_and_fail_closed(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 12:00:10', 'UTC'));

        // 1. Null limiter always allows.
        $ctx = new PiiRevealQuotaContext('user:sensitive-actor-99', 'tenant-secret-77', 'orders', 'ssn', 2, 60, 'user_table');
        $nullStatus = (new NullPiiRevealRateLimiter)->attempt($ctx);
        $this->assertTrue($nullStatus->allowed);
        $this->assertNull($nullStatus->limit);

        // 2. Array limiter enforces fixed window & resets after decay.
        $arrayLimiter = new ArrayPiiRevealRateLimiter;
        $s1 = $arrayLimiter->attempt($ctx);
        $this->assertTrue($s1->allowed);
        $this->assertSame(1, $s1->remaining);

        $s2 = $arrayLimiter->attempt($ctx);
        $this->assertTrue($s2->allowed);
        $this->assertSame(0, $s2->remaining);

        $s3 = $arrayLimiter->attempt($ctx);
        $this->assertFalse($s3->allowed);
        $this->assertSame(0, $s3->remaining);
        $this->assertSame(50, $s3->retryAfter);

        // Advance into next window -> quota resets.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 12:01:05', 'UTC'));
        $s4 = $arrayLimiter->attempt($ctx);
        $this->assertTrue($s4->allowed);
        $this->assertSame(1, $s4->remaining);

        // 3. Cache limiter hashes actor/tenant identifiers with HMAC and enforces quota.
        Cache::store('array')->flush();
        $cacheLimiter = new CachePiiRevealRateLimiter('array');
        $c1 = $cacheLimiter->attempt($ctx);
        $c2 = $cacheLimiter->attempt($ctx);
        $c3 = $cacheLimiter->attempt($ctx);
        $this->assertTrue($c1->allowed);
        $this->assertTrue($c2->allowed);
        $this->assertFalse($c3->allowed);

        // Inspect array cache backing store keys: raw actor/tenant identifiers must NOT appear.
        $storeReflection = new \ReflectionObject(Cache::store('array')->getStore());
        $storageProp = $storeReflection->getProperty('storage');
        $rawKeys = implode('|', array_keys($storageProp->getValue(Cache::store('array')->getStore())));
        $this->assertStringContainsString('tabula:bg:rl:', $rawKeys);
        $this->assertStringNotContainsString('sensitive-actor-99', $rawKeys);
        $this->assertStringNotContainsString('tenant-secret-77', $rawKeys);

        // 4. Manager custom extension & fail-closed on broken store.
        Tabula::extendPiiRevealRateLimiter('broken', static fn (): PiiRevealRateLimiter => new class implements PiiRevealRateLimiter
        {
            public function attempt(PiiRevealQuotaContext $context): PiiRevealQuotaStatus
            {
                throw new RuntimeException('Redis down');
            }

            public function status(PiiRevealQuotaContext $context): PiiRevealQuotaStatus
            {
                throw new RuntimeException('Redis down');
            }
        });

        $manager = $this->app->make(PiiRevealRateLimiterManager::class);
        config()->set('tabula.security.break_glass.rate_limit.fail_closed', false);
        $this->assertTrue($manager->attempt($ctx, 'broken')->allowed);

        config()->set('tabula.security.break_glass.rate_limit.fail_closed', true);
        $this->expectException(PiiRevealRateLimitException::class);
        $manager->attempt($ctx, 'broken');
    }

    public function test_step_up_auth_evaluator_checks_session_freshness_custom_resolver_and_safe_reauth_url(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 12:00:00', 'UTC'));
        $evaluator = new StepUpAuthEvaluator;

        // Disabled by default.
        $disabled = BreakGlassRevealConfig::make();
        $req = Request::create('/orders');
        $this->assertTrue($evaluator->evaluate($disabled, $req)['passed']);

        // Enabled with unsafe javascript: URL sanitized to null.
        $unsafeUrlCfg = BreakGlassRevealConfig::make()->requireRecentAuth(true, 900, 'javascript:alert(1)');
        $resUnsafe = $evaluator->evaluate($unsafeUrlCfg, $req);
        $this->assertFalse($resUnsafe['passed']);
        $this->assertNull($resUnsafe['reauth_url']);

        // Enabled with safe relative reauth_url & custom resolver.
        $freshTs = CarbonImmutable::now('UTC')->subSeconds(100)->getTimestamp();
        $staleTs = CarbonImmutable::now('UTC')->subSeconds(1000)->getTimestamp();

        $freshCfg = BreakGlassRevealConfig::make()->requireRecentAuth(true, 900, '/confirm-password', static fn (): int => $freshTs);
        $this->assertTrue($evaluator->evaluate($freshCfg, $req)['passed']);

        $staleCfg = BreakGlassRevealConfig::make()->requireRecentAuth(true, 900, '/confirm-password', static fn (): int => $staleTs);
        $staleRes = $evaluator->evaluate($staleCfg, $req);
        $this->assertFalse($staleRes['passed']);
        $this->assertSame('/confirm-password', $staleRes['reauth_url']);

        // Session auth.password_confirmed_at check.
        $session = $this->app['session']->driver();
        $session->start();
        $session->put('auth.password_confirmed_at', $freshTs);
        $sessionReq = Request::create('/orders');
        $sessionReq->setLaravelSession($session);

        $sessionCfg = BreakGlassRevealConfig::make()->requireRecentAuth(true, 900, '/user/confirm-password');
        $this->assertTrue($evaluator->evaluate($sessionCfg, $sessionReq)['passed']);

        $session->put('auth.password_confirmed_at', $staleTs);
        $this->assertFalse($evaluator->evaluate($sessionCfg, $sessionReq)['passed']);
    }
}
