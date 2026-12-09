<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store as SessionStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\Ai\Prompts\AiPromptLibraryManager;
use Tabula\Ai\Prompts\AiPromptTemplateData;
use Tabula\Ai\Prompts\Stores\ArrayAiPromptLibraryStore;
use Tabula\Ai\Prompts\Stores\CacheAiPromptLibraryStore;
use Tabula\Ai\Prompts\Stores\DatabaseAiPromptLibraryStore;
use Tabula\Ai\Prompts\Stores\NullAiPromptLibraryStore;
use Tabula\Contracts\AiPromptLibraryStore;
use Tabula\Tabula;
use Tabula\TabulaServiceProvider;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiPromptLibraryStoresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        DatabaseAiPromptLibraryStore::flushRequestCache();
        Cache::flush();

        $migration = require __DIR__.'/../../../database/migrations/create_tabula_ai_prompt_templates_table.php.stub';
        $migration->up();
    }

    public function test_optional_migration_stub_and_publish_tag_are_isolated_from_core_migrations(): void
    {
        $corePublishes = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-migrations');
        $this->assertCount(4, $corePublishes);

        $promptPublishes = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-ai-prompt-library-migrations');
        $this->assertCount(1, $promptPublishes);
        $this->assertStringContainsString('create_tabula_ai_prompt_templates_table.php', array_values($promptPublishes)[0]);

        $this->assertTrue(Schema::hasColumns('tabula_ai_prompt_templates', [
            'id',
            'table_name',
            'owner_type',
            'owner_id',
            'owner_name',
            'tenant_scope',
            'scope',
            'target',
            'title',
            'description',
            'category',
            'merge_mode',
            'template',
            'parameters',
            'is_pinned',
            'visible_to_roles',
            'shared_with_users',
            'shared_with_teams',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_null_store_is_read_only_and_rejects_mutations(): void
    {
        $store = new NullAiPromptLibraryStore;
        $req = $this->makeAuthRequest(1);

        $this->assertFalse($store->isWritable());
        $this->assertSame([], $store->listTemplates($req, 'orders'));
        $this->assertNull($store->findTemplate($req, 'orders', 'id-1'));
        $this->assertSame(0, $store->countOwnedTemplates($req, 'orders'));
        $this->assertSame(0, $store->countSharedTemplates($req, 'orders'));

        $this->expectException(AuthorizationException::class);
        $store->createTemplate($req, 'orders', new AiPromptTemplateData(id: '', title: 'T', template: 'Show paid'));
    }

    public function test_array_cache_and_database_stores_enforce_tenancy_table_owner_and_team_visibility(): void
    {
        $scopeResolver = static fn (Request $req): ?string => $req->headers->get('X-Tenant');
        config()->set('cache.default', 'array');

        $stores = [
            new ArrayAiPromptLibraryStore(scopeResolver: $scopeResolver),
            new CacheAiPromptLibraryStore(cacheStore: 'array', ttlDays: 365, scopeResolver: $scopeResolver),
            new DatabaseAiPromptLibraryStore(scopeResolver: $scopeResolver),
        ];

        foreach ($stores as $store) {
            DatabaseAiPromptLibraryStore::flushRequestCache();
            Cache::flush();

            $this->assertTrue($store->isWritable());

            $userA = new GenericUser(['id' => 1, 'name' => 'Alice', 'role' => 'finance', 'team_id' => 10]);
            $userB = new GenericUser(['id' => 2, 'name' => 'Bob', 'role' => 'support', 'team_id' => 20]);
            $userC = new GenericUser(['id' => 3, 'name' => 'Carol', 'role' => 'finance', 'team_id' => 30]);

            $reqA = $this->makeUserRequest($userA, 'tenant-a');
            $reqB = $this->makeUserRequest($userB, 'tenant-a');
            $reqC = $this->makeUserRequest($userC, 'tenant-a');
            $reqATenantB = $this->makeUserRequest($userA, 'tenant-b');

            // 1. Personal template owned by Alice in tenant-a on 'orders'.
            $personal = $store->createTemplate($reqA, 'orders', new AiPromptTemplateData(
                id: '',
                title: 'Alice Personal',
                template: 'Show paid orders',
                scope: 'personal',
            ));
            $this->assertNotSame('', $personal->id);
            $this->assertSame('Alice', $personal->ownerName);
            $this->assertSame('tenant-a', $personal->tenantScope);

            // 2. Team template visible only to role 'finance' OR team '20' OR user '99'.
            $team = $store->createTemplate($reqA, 'orders', new AiPromptTemplateData(
                id: '',
                title: 'Finance Team Prompt',
                template: 'Summarize overdue orders',
                target: 'summarize',
                scope: 'team',
                isPinned: true,
                visibleToRoles: ['finance'],
                sharedWithUsers: ['99'],
                sharedWithTeams: ['20'],
            ));

            // 3. Team template strictly restricted to user '99' only.
            $restricted = $store->createTemplate($reqA, 'orders', new AiPromptTemplateData(
                id: '',
                title: 'User 99 Only',
                template: 'Show flagged orders',
                scope: 'team',
                sharedWithUsers: ['99'],
            ));

            // Alice sees all 3 on tenant-a 'orders', 0 on 'invoices', 0 on tenant-b.
            $this->assertCount(3, $store->listTemplates($reqA, 'orders'));
            $this->assertCount(0, $store->listTemplates($reqA, 'invoices'));
            $this->assertCount(0, $store->listTemplates($reqATenantB, 'orders'));
            $this->assertSame(3, $store->countOwnedTemplates($reqA, 'orders'));
            $this->assertSame(2, $store->countSharedTemplates($reqA, 'orders'));

            // Bob (team 20) sees 'Finance Team Prompt' (team match), not Alice Personal or User 99 Only.
            $bobList = $store->listTemplates($reqB, 'orders');
            $this->assertSame([$team->id], array_map(static fn (AiPromptTemplateData $t): string => $t->id, $bobList));
            $this->assertNull($store->findTemplate($reqB, 'orders', $personal->id));
            $this->assertNull($store->findTemplate($reqB, 'orders', $restricted->id));
            $this->assertNotNull($store->findTemplate($reqB, 'orders', $team->id));

            // Carol (role finance) sees 'Finance Team Prompt'.
            $carolList = $store->listTemplates($reqC, 'orders');
            $this->assertSame([$team->id], array_map(static fn (AiPromptTemplateData $t): string => $t->id, $carolList));

            // Cross-tenant find/update/delete returns null / NotFoundHttpException.
            $this->assertNull($store->findTemplate($reqATenantB, 'orders', $team->id));
            try {
                $store->updateTemplate($reqATenantB, 'orders', $team->id, $team);
                $this->fail('Expected NotFoundHttpException for cross-tenant update.');
            } catch (NotFoundHttpException) {
            }

            try {
                $store->deleteTemplate($reqB, 'orders', $personal->id);
                $this->fail('Expected NotFoundHttpException when Bob tries to delete Alice personal prompt.');
            } catch (NotFoundHttpException) {
            }

            // Bob updates team prompt (e.g. via manageSharedPrompts) -> owner metadata stays Alice's!
            $updated = $store->updateTemplate($reqB, 'orders', $team->id, new AiPromptTemplateData(
                id: $team->id,
                title: 'Finance Team Updated',
                template: 'Summarize overdue orders',
                target: 'summarize',
                scope: 'team',
                isPinned: false,
                visibleToRoles: ['finance'],
                sharedWithUsers: ['99'],
                sharedWithTeams: ['20'],
            ));
            $this->assertSame('Finance Team Updated', $updated->title);
            $this->assertSame('1', $updated->ownerId);
            $this->assertSame('Alice', $updated->ownerName);

            // Delete removes template cleanly.
            $store->deleteTemplate($reqA, 'orders', $personal->id);
            $this->assertNull($store->findTemplate($reqA, 'orders', $personal->id));
            $this->assertSame(2, $store->countOwnedTemplates($reqA, 'orders'));
        }
    }

    public function test_guest_protection_and_session_scoping_across_stores(): void
    {
        $guestReq = $this->makeGuestSessionRequest('sess-1');
        $otherGuestReq = $this->makeGuestSessionRequest('sess-2');

        // Database store denies all guest reads/writes.
        $dbStore = new DatabaseAiPromptLibraryStore;
        $this->assertSame([], $dbStore->listTemplates($guestReq, 'orders'));
        $this->assertSame(0, $dbStore->countOwnedTemplates($guestReq, 'orders'));

        try {
            $dbStore->createTemplate($guestReq, 'orders', new AiPromptTemplateData(id: '', title: 'Guest', template: 'Show paid'));
            $this->fail('Expected AuthorizationException on guest database create.');
        } catch (AuthorizationException) {
        }

        // Cache store allows personal session-scoped prompts, isolates sessions, and denies team scope for guests.
        $cacheStore = new CacheAiPromptLibraryStore(cacheStore: 'array', ttlDays: null);
        $created = $cacheStore->createTemplate($guestReq, 'orders', new AiPromptTemplateData(
            id: '',
            title: 'Session Personal',
            template: 'Show paid',
            scope: 'personal',
        ));
        $this->assertSame('session', $created->ownerType);
        $this->assertCount(1, $cacheStore->listTemplates($guestReq, 'orders'));
        $this->assertCount(0, $cacheStore->listTemplates($otherGuestReq, 'orders'));

        try {
            $cacheStore->createTemplate($guestReq, 'orders', new AiPromptTemplateData(
                id: '',
                title: 'Guest Team',
                template: 'Show paid',
                scope: 'team',
            ));
            $this->fail('Expected AuthorizationException when guest creates team prompt in cache store.');
        } catch (AuthorizationException) {
        }
    }

    public function test_database_store_weakmap_cache_is_octane_safe_and_flushes_cleanly(): void
    {
        $store = new DatabaseAiPromptLibraryStore(scopeResolver: static fn (Request $req): ?string => $req->headers->get('X-Tenant'));

        $reqA = $this->makeAuthRequest(1, 'tenant-1');
        $reqB = $this->makeAuthRequest(2, 'tenant-2');

        $store->createTemplate($reqA, 'orders', new AiPromptTemplateData(id: '', title: 'T1 Prompt', template: 'Show t1'));
        $store->createTemplate($reqB, 'orders', new AiPromptTemplateData(id: '', title: 'T2 Prompt', template: 'Show t2'));

        DB::enableQueryLog();
        DB::flushQueryLog();
        $listA1 = $store->listTemplates($reqA, 'orders');
        $listA2 = $store->listTemplates($reqA, 'orders');
        $queryCountA = count(DB::getQueryLog());
        $this->assertSame(1, $queryCountA);
        $this->assertCount(1, $listA1);
        $this->assertSame('T1 Prompt', $listA1[0]->title);
        $this->assertSame($listA1, $listA2);

        // Distinct request does NOT inherit reqA's WeakMap entry.
        $listB = $store->listTemplates($reqB, 'orders');
        $this->assertCount(1, $listB);
        $this->assertSame('T2 Prompt', $listB[0]->title);

        // Flushing cache forces a fresh DB read on reqA.
        DatabaseAiPromptLibraryStore::flushRequestCache($reqA);
        DB::flushQueryLog();
        $store->listTemplates($reqA, 'orders');
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_manager_resolves_builtin_custom_and_fake_stores_with_preference_tenant_fallback(): void
    {
        $manager = $this->app->make(AiPromptLibraryManager::class);
        $this->assertInstanceOf(NullAiPromptLibraryStore::class, $manager->driver('null'));
        $this->assertInstanceOf(ArrayAiPromptLibraryStore::class, $manager->driver('array'));
        $this->assertInstanceOf(CacheAiPromptLibraryStore::class, $manager->driver('cache'));
        $this->assertInstanceOf(DatabaseAiPromptLibraryStore::class, $manager->driver('database'));

        // Tenant scope falls back to PreferenceManager scope_resolver when AI-specific resolver is null.
        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (Request $req): ?string => $req->headers->get('X-Org'));
        $orgReq = Request::create('/orders', server: ['HTTP_X_ORG' => 'org-42']);
        $this->assertSame('org-42', $manager->resolveTenantScope($orgReq));

        // Custom store extension & fakeAiPromptLibrary.
        Tabula::extendAiPromptLibraryStore('custom-mem', static fn (): AiPromptLibraryStore => new ArrayAiPromptLibraryStore);
        $this->assertInstanceOf(ArrayAiPromptLibraryStore::class, $manager->driver('custom-mem'));

        $fake = Tabula::fakeAiPromptLibrary();
        $this->assertSame($fake, $manager->driver());
    }

    private function makeAuthRequest(int $userId, ?string $tenant = null): Request
    {
        return $this->makeUserRequest(new GenericUser(['id' => $userId, 'name' => "User {$userId}"]), $tenant);
    }

    private function makeUserRequest(GenericUser $user, ?string $tenant = null): Request
    {
        $req = Request::create('/orders');
        $req->setUserResolver(static fn (): GenericUser => $user);

        if ($tenant !== null) {
            $req->headers->set('X-Tenant', $tenant);
        }

        return $req;
    }

    private function makeGuestSessionRequest(string $sessionId): Request
    {
        $req = Request::create('/orders');
        $session = new SessionStore('tabula_test', new ArraySessionHandler(120));
        $session->setId($sessionId);
        $req->setLaravelSession($session);

        return $req;
    }
}
