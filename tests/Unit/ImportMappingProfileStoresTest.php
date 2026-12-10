<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Contracts\ImportMappingProfileStore;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\Profiles\ImportMappingProfileConfig;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Imports\Profiles\ImportMappingProfileManager;
use Tabula\Imports\Profiles\ImportMappingProfileResolver;
use Tabula\Imports\Profiles\Stores\ArrayImportMappingProfileStore;
use Tabula\Imports\Profiles\Stores\CacheImportMappingProfileStore;
use Tabula\Imports\Profiles\Stores\DatabaseImportMappingProfileStore;
use Tabula\Imports\Profiles\Stores\NullImportMappingProfileStore;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ImportMappingProfileStoresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Cache::flush();
        DatabaseImportMappingProfileStore::flushRequestCache();
        ImportMappingProfileResolver::flushRequestCache();
        Tabula::clearFakeImportProfiles();

        $migration = require dirname(__DIR__, 2).'/database/migrations/create_tabula_import_mapping_profiles_table.php.stub';
        $migration->up();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        DatabaseImportMappingProfileStore::flushRequestCache();
        ImportMappingProfileResolver::flushRequestCache();
        Tabula::clearFakeImportProfiles();

        parent::tearDown();
    }

    public function test_null_store_is_read_only_and_rejects_save(): void
    {
        $store = new NullImportMappingProfileStore;
        $req = $this->makeUserRequest(1);

        $this->assertFalse($store->isServerBacked());
        $this->assertSame([], $store->list($req, 'orders', 't1'));
        $this->assertNull($store->find($req, 'orders', 'p1', 't1'));
        $this->assertNull($store->findSystemById('orders', 'p1', 't1'));
        $this->assertSame([], $store->listSystem('orders', 't1'));
        $this->assertSame(0, $store->countOwned($req, 'orders', 't1'));
        $this->assertSame(0, $store->countTeam('orders', 't1'));
        $this->assertFalse($store->delete($req, 'orders', 'p1', 't1'));

        $this->expectException(RuntimeException::class);
        $store->save($req, 'orders', new ImportMappingProfileData(
            id: '',
            tableName: 'orders',
            name: 'Blocked',
            mapping: ['order_number' => 'Order'],
        ), 't1');
    }

    public function test_array_store_and_tabula_fake_helpers_enforce_isolation_and_assertions(): void
    {
        $seed = new ImportMappingProfileData(
            id: 'seed-team-1',
            tableName: 'orders',
            name: 'Seeded Team Profile',
            visibility: ImportProfileVisibility::Team,
            mapping: ['order_number' => 'Order #'],
            tenantScope: 'acme',
        );

        $fake = Tabula::fakeImportProfiles([$seed]);
        $manager = $this->app->make(ImportMappingProfileManager::class);
        $importConfig = ImportConfig::make()->mappingProfiles(ImportMappingProfileConfig::make()->driver('database'));

        // Active fake overrides driver resolution.
        $this->assertSame($fake, $manager->driver('database'));
        $this->assertSame($fake, $manager->resolveForTable($importConfig));

        $reqAcme = $this->makeUserRequest(10);
        $created = $fake->save($reqAcme, 'orders', new ImportMappingProfileData(
            id: '',
            tableName: 'orders',
            name: 'Acme Personal',
            visibility: ImportProfileVisibility::Personal,
            mapping: ['order_number' => 'Ref'],
            matchMode: ImportMatchMode::SkipDuplicates,
        ), 'acme');

        $fake->recordUsage($created->id, CarbonImmutable::now('UTC'));
        $fake->assertProfileSaved('Acme Personal');
        $fake->assertProfileSaved($created->id);
        $fake->assertProfileUsed($created->id);

        // System lookups honor tenant_scope and teamOnly flags.
        $this->assertNotNull($fake->findSystemById('orders', $seed->id, 'acme'));
        $this->assertNull($fake->findSystemById('orders', $seed->id, 'other-tenant'));
        $this->assertCount(1, $fake->listSystem('orders', 'acme', teamOnly: true));
        $this->assertCount(2, $fake->listSystem('orders', 'acme', teamOnly: false));
        $this->assertSame(1, $fake->countOwned($reqAcme, 'orders', 'acme'));
        $this->assertSame(1, $fake->countTeam('orders', 'acme'));

        $this->assertTrue($fake->delete($reqAcme, 'orders', $created->id, 'acme'));
        $fake->assertProfileDeleted($created->id);

        Tabula::clearFakeImportProfiles();
        $this->assertInstanceOf(DatabaseImportMappingProfileStore::class, $manager->driver('database'));
    }

    public function test_cache_store_supports_crud_system_queries_and_prune_expired(): void
    {
        config()->set('cache.default', 'array');
        $now = CarbonImmutable::parse('2026-06-01T12:00:00Z');
        CarbonImmutable::setTestNow($now);

        $store = new CacheImportMappingProfileStore(cacheStore: 'array', ttlDays: 30);
        $user = $this->makeUserRequest(5);

        $expiredCandidate = $store->save($user, 'orders', new ImportMappingProfileData(
            id: '',
            tableName: 'orders',
            name: 'Old Profile',
            visibility: ImportProfileVisibility::Team,
            mapping: ['order_number' => 'Old Col'],
        ), 't1');

        // Advance 20 days: save a newer profile that expires 30 days from day 20.
        CarbonImmutable::setTestNow($now->addDays(20));
        $freshProfile = $store->save($user, 'orders', new ImportMappingProfileData(
            id: '',
            tableName: 'orders',
            name: 'Fresh Profile',
            visibility: ImportProfileVisibility::Personal,
            mapping: ['order_number' => 'Fresh Col'],
        ), 't1');

        $this->assertSame(2, $store->countOwned($user, 'orders', 't1'));
        $this->assertSame(1, $store->countTeam('orders', 't1'));
        $this->assertCount(1, $store->listSystem('orders', 't1', teamOnly: true));
        $this->assertCount(2, $store->listSystem('orders', 't1', teamOnly: false));

        // Advance to day 31: Old Profile expired (at day 30), Fresh Profile still valid (expires day 50).
        CarbonImmutable::setTestNow($now->addDays(31));
        $pruned = $store->pruneExpired();
        $this->assertSame(1, $pruned);

        $this->assertNull($store->findSystemById('orders', $expiredCandidate->id, 't1'));
        $this->assertNotNull($store->findSystemById('orders', $freshProfile->id, 't1'));
        $this->assertCount(1, $store->list($user, 'orders', 't1'));
    }

    public function test_database_store_persists_all_fields_counts_and_flushes_octane_request_cache(): void
    {
        $this->assertTrue(Schema::hasColumns('tabula_import_mapping_profiles', [
            'id',
            'table_name',
            'tenant_scope',
            'owner_id',
            'visibility',
            'name',
            'description',
            'header_signature',
            'mapping',
            'header_aliases',
            'slot_mappings',
            'sheet_mappings',
            'transforms',
            'column_defaults',
            'match_mode',
            'is_default',
        ]));

        $store = new DatabaseImportMappingProfileStore;
        $this->assertTrue($store->tableExists());

        $reqA = $this->makeUserRequest(100);
        $saved = $store->save($reqA, 'orders', new ImportMappingProfileData(
            id: '',
            tableName: 'orders',
            name: 'EU SEPA',
            description: 'Weekly bank CSV',
            visibility: ImportProfileVisibility::Team,
            isDefault: true,
            mapping: ['order_number' => 'Ref', 'amount_cents' => 'Amount'],
            headerAliases: ['RefNo' => 'order_number'],
            slotMappings: ['tags' => ['Tag [1]', 'Tag [2]']],
            sheetMappings: ['LineItems' => 'items'],
            transforms: ['amount_cents' => [['type' => 'parse_number', 'params' => ['decimal_separator' => ',', 'thousands_separator' => '.']]]],
            columnDefaults: ['currency' => 'EUR'],
            matchMode: ImportMatchMode::UpdateOnly,
        ), 'tenant-eu');

        $loaded = $store->findSystemById('orders', $saved->id, 'tenant-eu');
        $this->assertNotNull($loaded);
        $this->assertSame('Weekly bank CSV', $loaded->description);
        $this->assertSame(['tags' => ['Tag [1]', 'Tag [2]']], $loaded->slotMappings);
        $this->assertSame(['LineItems' => 'items'], $loaded->sheetMappings);
        $this->assertSame(['currency' => 'EUR'], $loaded->columnDefaults);
        $this->assertSame(ImportMatchMode::UpdateOnly, $loaded->matchMode);
        $this->assertTrue($loaded->isDefault);
        $this->assertNotNull($loaded->headerSignature);

        // Warm WeakMap request cache on $reqA, then mutate DB directly and verify flushRequestCache refreshes.
        $this->assertCount(1, $store->list($reqA, 'orders', 'tenant-eu'));
        DB::table('tabula_import_mapping_profiles')
            ->where('id', $saved->id)
            ->update(['name' => 'EU SEPA Direct Update']);

        // Still cached for same Request until flushed.
        $this->assertSame('EU SEPA', $store->list($reqA, 'orders', 'tenant-eu')[0]->name);

        DatabaseImportMappingProfileStore::flushRequestCache($reqA);
        $this->assertSame('EU SEPA Direct Update', $store->list($reqA, 'orders', 'tenant-eu')[0]->name);

        // Also test Tabula::extendImportProfileStore custom driver resolution.
        $customStore = new ArrayImportMappingProfileStore;
        Tabula::extendImportProfileStore('custom_mem', static fn (): ImportMappingProfileStore => $customStore);
        $manager = $this->app->make(ImportMappingProfileManager::class);
        $this->assertSame($customStore, $manager->driver('custom_mem'));
    }

    public function test_octane_request_cache_flushes_database_store_and_resolver_state(): void
    {
        $reqA = $this->makeUserRequest(77);
        $reqB = $this->makeUserRequest(78);

        $store = new DatabaseImportMappingProfileStore;
        $store->save($reqA, 'orders', new ImportMappingProfileData(
            id: '',
            tableName: 'orders',
            name: 'Octane Cached',
            visibility: ImportProfileVisibility::Team,
            mapping: ['order_number' => 'Order'],
        ), null);

        $table = new class extends AbstractTable
        {
            public function name(): string
            {
                return 'orders';
            }

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [];
            }
        };

        $importConfig = ImportConfig::make()
            ->columns([ImportColumn::make('order_number', 'Order Number')])
            ->mappingProfiles(ImportMappingProfileConfig::make()->driver('database'));

        $resolver = $this->app->make(ImportMappingProfileResolver::class);

        $this->assertCount(1, $store->list($reqA, 'orders'));
        $this->assertCount(1, $resolver->listVisible($table, $importConfig, $reqA));

        DB::table('tabula_import_mapping_profiles')
            ->where('table_name', 'orders')
            ->delete();

        // Warm WeakMap keeps entries for $reqA until flushed; $reqB is already isolated and sees 0.
        $this->assertCount(1, $store->list($reqA, 'orders'));
        $this->assertCount(1, $resolver->listVisible($table, $importConfig, $reqA));
        $this->assertCount(0, $store->list($reqB, 'orders'));

        DatabaseImportMappingProfileStore::flushRequestCache($reqA);
        ImportMappingProfileResolver::flushRequestCache($reqA);

        $this->assertCount(0, $store->list($reqA, 'orders'));
        $this->assertCount(0, $resolver->listVisible($table, $importConfig, $reqA));
    }

    private function makeUserRequest(int $userId): Request
    {
        $request = Request::create('/');
        $user = new GenericUser(['id' => $userId]);
        $request->setUserResolver(static fn (): GenericUser => $user);

        return $request;
    }
}
