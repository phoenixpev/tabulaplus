<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Tabula\Contracts\ImportMappingProfileStore;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\Exceptions\ImportMappingProfileQuotaException;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\Profiles\ImportMappingProfileConfig;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Imports\Profiles\ImportMappingProfileManager;
use Tabula\Imports\Profiles\ImportProfileSanitizer;
use Tabula\Imports\Profiles\Stores\ArrayImportMappingProfileStore;
use Tabula\Imports\Profiles\Stores\CacheImportMappingProfileStore;
use Tabula\Imports\Profiles\Stores\DatabaseImportMappingProfileStore;
use Tabula\Imports\Profiles\Stores\NullImportMappingProfileStore;
use Tabula\Tests\TestCase;

final class ImportProfileSanitizerTest extends TestCase
{
    public function test_strips_unauthorized_columns_fill_scope_and_coerces_match_mode(): void
    {
        $importConfig = ImportConfig::make()
            ->fillScope(['tenant_id' => 42])
            ->columns([
                ImportColumn::make('name', 'Name')->required(),
                ImportColumn::make('tenant_id', 'Tenant'),
            ]);

        $profile = new ImportMappingProfileData(
            id: 'p-1',
            tableName: 'orders',
            name: 'Shared Admin Profile',
            visibility: ImportProfileVisibility::Team,
            mapping: [
                'name' => 'Full Name',
                'secret_cost' => 'Cost Price',
            ],
            headerAliases: [
                'Secret Cost Alias' => 'secret_cost',
                'Customer Name' => 'name',
            ],
            transforms: [
                'secret_cost' => [['type' => 'parse_number']],
                'name' => [['type' => 'trim']],
            ],
            columnDefaults: [
                'secret_cost' => 99,
                'tenant_id' => 999,
                'name' => 'Anon',
            ],
            matchMode: ImportMatchMode::Upsert,
        );

        $outcome = (new ImportProfileSanitizer)->sanitize(
            $profile,
            $importConfig,
            ImportMappingProfileConfig::make(),
            Request::create('/'),
        );

        $sanitized = $outcome['profile'];

        $this->assertSame(1, $outcome['stripped_column_count']);
        $this->assertSame(['name' => 'Full Name'], $sanitized->mapping);
        $this->assertSame(['Customer Name' => 'name'], $sanitized->headerAliases);
        $this->assertSame(['name' => [['type' => 'trim']]], $sanitized->transforms);
        // tenant_id is inside fillScope so it must never persist from profile defaults.
        $this->assertSame(['name' => 'Anon'], $sanitized->columnDefaults);
        // Empty upsertBy forces InsertOnly cleanly.
        $this->assertSame(ImportMatchMode::InsertOnly, $sanitized->matchMode);
        $this->assertNotEmpty($outcome['warnings']);

        // Ensure stripped column key name is never leaked in warning strings.
        foreach ($outcome['warnings'] as $warning) {
            $this->assertStringNotContainsString('secret_cost', $warning);
        }
    }

    public function test_null_array_cache_and_database_stores_enforce_tenant_and_actor_isolation(): void
    {
        $nullStore = new NullImportMappingProfileStore;
        $this->assertFalse($nullStore->isServerBacked());
        $this->assertSame([], $nullStore->list(Request::create('/'), 'orders'));

        // Run optional migration table in in-memory SQLite for Database store test.
        $migration = require dirname(__DIR__, 2).'/database/migrations/create_tabula_import_mapping_profiles_table.php.stub';
        $migration->up();
        $this->assertTrue(Schema::hasTable('tabula_import_mapping_profiles'));

        $stores = [
            new ArrayImportMappingProfileStore,
            new CacheImportMappingProfileStore('array'),
            new DatabaseImportMappingProfileStore,
        ];

        $userA = new class
        {
            public function getAuthIdentifier(): int
            {
                return 101;
            }
        };
        $userB = new class
        {
            public function getAuthIdentifier(): int
            {
                return 202;
            }
        };

        $reqA = Request::create('/');
        $reqA->setUserResolver(static fn () => $userA);

        $reqB = Request::create('/');
        $reqB->setUserResolver(static fn () => $userB);

        $guestReq = Request::create('/');

        foreach ($stores as $store) {
            /** @var ImportMappingProfileStore $store */
            $this->assertTrue($store->isServerBacked());

            $p1 = $store->save($reqA, 'orders', new ImportMappingProfileData(
                id: '',
                tableName: 'orders',
                name: 'User A Personal',
                visibility: ImportProfileVisibility::Personal,
                isDefault: true,
                mapping: ['name' => 'Customer'],
                matchMode: ImportMatchMode::Upsert,
            ), 'tenant-1');

            $p2 = $store->save($reqA, 'orders', new ImportMappingProfileData(
                id: '',
                tableName: 'orders',
                name: 'User A Personal 2',
                visibility: ImportProfileVisibility::Personal,
                isDefault: true,
                mapping: ['name' => 'Buyer'],
                matchMode: ImportMatchMode::Upsert,
            ), 'tenant-1');

            $team = $store->save($reqA, 'orders', new ImportMappingProfileData(
                id: '',
                tableName: 'orders',
                name: 'Team Shared',
                visibility: ImportProfileVisibility::Team,
                isDefault: true,
                mapping: ['name' => 'Client'],
                matchMode: ImportMatchMode::Upsert,
            ), 'tenant-1');

            // Saving p2 with isDefault=true clears p1's default, without clearing team's default.
            $reloadedP1 = $store->find($reqA, 'orders', $p1->id, 'tenant-1');
            $reloadedTeam = $store->find($reqB, 'orders', $team->id, 'tenant-1');
            $this->assertNotNull($reloadedP1);
            $this->assertFalse($reloadedP1->isDefault);
            $this->assertNotNull($reloadedTeam);
            $this->assertTrue($reloadedTeam->isDefault);

            // User B sees team profile only in tenant-1, NOT User A's personal profiles.
            $visibleB = $store->list($reqB, 'orders', 'tenant-1');
            $this->assertCount(1, $visibleB);
            $this->assertSame($team->id, $visibleB[0]->id);
            $this->assertNull($store->find($reqB, 'orders', $p2->id, 'tenant-1'));

            // Cross-tenant isolation returns empty & null.
            $this->assertSame([], $store->list($reqA, 'orders', 'tenant-2'));
            $this->assertNull($store->find($reqA, 'orders', $team->id, 'tenant-2'));

            // Delete respects ownership.
            $this->assertFalse($store->delete($reqB, 'orders', $p1->id, 'tenant-1'));
            $this->assertTrue($store->delete($reqA, 'orders', $p1->id, 'tenant-1'));

            if ($store instanceof DatabaseImportMappingProfileStore) {
                // Database store denies guests gracefully.
                $this->assertSame([], $store->list($guestReq, 'orders', 'tenant-1'));
                $this->assertNull($store->find($guestReq, 'orders', $team->id, 'tenant-1'));
            }
        }

        // Verify quota exception on manager.
        $quotaStore = new ArrayImportMappingProfileStore;
        $config = ImportMappingProfileConfig::make()->maxProfilesPerTable(1);
        $manager = new ImportMappingProfileManager;
        $quotaStore->save($reqA, 'orders', new ImportMappingProfileData(
            id: '',
            tableName: 'orders',
            name: 'First',
            mapping: ['name' => 'A'],
        ));

        $this->expectException(ImportMappingProfileQuotaException::class);
        $manager->enforceQuota($quotaStore, $config, $reqA, 'orders', ImportProfileVisibility::Personal, isNew: true);
    }

    public function test_assert_request_overrides_authorized_and_assert_overrides_authorized_boundary_inputs(): void
    {
        // Allowed empty/null/whitespace/core-import inputs must never throw.
        $allowedRequests = [
            Request::create('/import/preview', 'POST', []),
            Request::create('/import/preview', 'POST', [
                'profile_id' => null,
                'match_mode' => '',
                'transforms' => '{}',
                'column_defaults' => '[]',
                'sheet_mappings' => 'null',
                'mapping' => ['order_number' => 'Order #'],
                'slot_mappings' => ['tags' => ['Tag1']],
            ]),
            Request::create('/import/preview', 'POST', [
                'profile_id' => '   ',
                'match_mode' => '   ',
                'transforms' => '   ',
                'column_defaults' => '  {}  ',
                'sheet_mappings' => '  []  ',
            ]),
            Request::create('/import/preview', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
                'profile_id' => null,
                'match_mode' => '',
                'transforms' => null,
                'column_defaults' => [],
                'sheet_mappings' => [],
            ], JSON_THROW_ON_ERROR)),
        ];

        foreach ($allowedRequests as $req) {
            ImportProfileSanitizer::assertRequestOverridesAuthorized($req);
            $this->addToAssertionCount(1);
        }

        ImportProfileSanitizer::assertOverridesAuthorized();
        ImportProfileSanitizer::assertOverridesAuthorized(
            profileId: '   ',
            transforms: [],
            columnDefaults: [],
            sheetMappings: [],
            matchMode: '',
        );
        $this->addToAssertionCount(2);

        // Non-empty, falsy non-string, malformed JSON, query-smuggled, and scalar inputs must throw AuthorizationException.
        $deniedRequests = [
            Request::create('/import/preview?profile_id=team-secret', 'POST'),
            Request::create('/import/preview?match_mode=insert_only', 'POST'),
            Request::create('/import/preview', 'POST', ['profile_id' => '0']),
            Request::create('/import/preview', 'POST', ['match_mode' => '0']),
            Request::create('/import/preview', 'POST', ['transforms' => '{"order_number":[]}']),
            Request::create('/import/preview', 'POST', ['transforms' => '{malformed']),
            Request::create('/import/preview', 'POST', ['transforms' => 'false']),
            Request::create('/import/preview', 'POST', ['transforms' => '0']),
            Request::create('/import/preview', 'POST', ['transforms' => '""']),
            Request::create('/import/preview', 'POST', ['column_defaults' => '123']),
            Request::create('/import/preview', 'POST', ['sheet_mappings' => 'true']),
            Request::create('/import/preview', 'POST', ['transforms' => ['']]),
            Request::create('/import/preview', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['profile_id' => 0], JSON_THROW_ON_ERROR)),
            Request::create('/import/preview', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['profile_id' => false], JSON_THROW_ON_ERROR)),
            Request::create('/import/preview', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['profile_id' => []], JSON_THROW_ON_ERROR)),
            Request::create('/import/preview', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['match_mode' => 0], JSON_THROW_ON_ERROR)),
            Request::create('/import/preview', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['match_mode' => []], JSON_THROW_ON_ERROR)),
            Request::create('/import/preview', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['transforms' => 0], JSON_THROW_ON_ERROR)),
            Request::create('/import/preview', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['column_defaults' => false], JSON_THROW_ON_ERROR)),
            Request::create('/import/preview', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['sheet_mappings' => true], JSON_THROW_ON_ERROR)),
        ];

        foreach ($deniedRequests as $req) {
            try {
                ImportProfileSanitizer::assertRequestOverridesAuthorized($req);
                $this->fail('Expected AuthorizationException from assertRequestOverridesAuthorized().');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([
            ['profileId' => '0'],
            ['matchMode' => '0'],
            ['transforms' => ['order_number' => []]],
            ['columnDefaults' => ['notes' => 'x']],
            ['sheetMappings' => ['S' => 'items']],
        ] as $args) {
            try {
                ImportProfileSanitizer::assertOverridesAuthorized(...$args);
                $this->fail('Expected AuthorizationException from assertOverridesAuthorized().');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
