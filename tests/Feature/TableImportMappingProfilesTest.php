<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\AssertionFailedError;
use Tabula\AbstractTable;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Events\ImportDryRunCompleted;
use Tabula\Events\ImportMappingProfileAutoMatched;
use Tabula\Events\ImportMappingProfileDeleted;
use Tabula\Events\ImportMappingProfileSaved;
use Tabula\Exports\XlsxChildColumn;
use Tabula\Exports\XlsxChildSheet;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Imports\Profiles\ImportMappingProfileConfig;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Imports\Profiles\ImportMappingProfilePreset;
use Tabula\Imports\Profiles\ImportMappingProfileResolver;
use Tabula\Imports\Profiles\Stores\DatabaseImportMappingProfileStore;
use Tabula\Imports\Transforms\ImportTransform;
use Tabula\Jobs\ImportTableRowsJob;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableImportMappingProfilesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Cache::flush();
        Storage::fake('local');

        $migration = require dirname(__DIR__, 2).'/database/migrations/create_tabula_import_mapping_profiles_table.php.stub';
        $migration->up();

        config()->set('tabula.routing.throttle', null);
        config()->set('tabula.routing.export_throttle', null);
        config()->set('tabula.imports.throttle', null);

        DatabaseImportMappingProfileStore::flushRequestCache();
        ImportMappingProfileResolver::flushRequestCache();
        Tabula::clearFakeImportProfiles();
        ImpProfTenancy::$tenant = null;
        ImpProfSecretColTable::$hideSecret = false;
        ImpProfMatchOrdersTable::$mode = ExecutionMode::Sync;
        ImpProfMatchOrdersTable::$allowUpsertKeys = true;
        ImpProfPolicyViewAuthTable::$mode = ExecutionMode::Sync;
        ImpProfDynamicViewAuthTable::$allowView = false;
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        DatabaseImportMappingProfileStore::flushRequestCache();
        ImportMappingProfileResolver::flushRequestCache();
        Tabula::clearFakeImportProfiles();
        ImpProfTenancy::$tenant = null;
        ImpProfSecretColTable::$hideSecret = false;
        ImpProfMatchOrdersTable::$mode = ExecutionMode::Sync;
        ImpProfMatchOrdersTable::$allowUpsertKeys = true;
        ImpProfPolicyViewAuthTable::$mode = ExecutionMode::Sync;
        ImpProfDynamicViewAuthTable::$allowView = false;

        parent::tearDown();
    }

    public function test_disabled_by_default_emits_no_profile_schema_endpoints_or_db_queries(): void
    {
        DB::table('tabula_import_mapping_profiles')->insert([
            'id' => 'seed-ignored-1',
            'table_name' => 'imp_prof_disabled_orders',
            'visibility' => 'team',
            'name' => 'Ignored Seed',
            'mapping' => json_encode(['order_number' => 'Order'], JSON_THROW_ON_ERROR),
            'header_aliases' => '{}',
            'slot_mappings' => '{}',
            'sheet_mappings' => '{}',
            'transforms' => '{}',
            'column_defaults' => '{}',
            'match_mode' => 'upsert',
            'is_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Route::table('/imp-prof-disabled', ImpProfDisabledTable::class)->name('imp_prof.disabled');
        $user = new GenericUser(['id' => 1]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $payload = $this->actingAs($user)
                ->getJson('/imp-prof-disabled')
                ->assertOk();

            $payload->assertJsonPath('schema.capabilities.imports', true)
                ->assertJsonPath('schema.capabilities.import_mapping_profiles', false)
                ->assertJsonPath('endpoints.import_profiles', null)
                ->assertJsonMissingPath('schema.imports.mapping_profiles');

            $this->actingAs($user)
                ->getJson('/imp-prof-disabled/import/profiles')
                ->assertNotFound();

            $csv = $this->makeCsvUpload("Order #,Status,Amount\nORD-10,paid,500\n");
            $preview = $this->actingAs($user)
                ->post('/imp-prof-disabled/import/preview', ['file' => $csv])
                ->assertOk();

            $preview->assertJsonMissingPath('active_profile_id')
                ->assertJsonMissingPath('suggested_profiles')
                ->assertJsonMissingPath('dry_run');

            $queries = array_map(
                static fn (array $entry): string => (string) ($entry['query'] ?? ''),
                DB::getQueryLog(),
            );
            $profileQueries = array_filter(
                $queries,
                static fn (string $sql): bool => str_contains($sql, 'tabula_import_mapping_profiles'),
            );
            $this->assertSame([], array_values($profileQueries));
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_preset_only_with_null_store_auto_matches_applies_transforms_and_blocks_crud(): void
    {
        Event::fake([
            ImportMappingProfileAutoMatched::class,
            ImportDryRunCompleted::class,
        ]);

        config()->set('tabula.imports.profiles.driver', 'null');
        Route::table('/imp-prof-preset', ImpProfPresetTable::class)->name('imp_prof.preset');
        $user = new GenericUser(['id' => 7]);

        $schemaRes = $this->actingAs($user)->getJson('/imp-prof-preset')->assertOk();
        $schemaRes->assertJsonPath('schema.capabilities.import_mapping_profiles', true)
            ->assertJsonPath('schema.imports.mapping_profiles.enabled', true)
            ->assertJsonPath('schema.imports.mapping_profiles.store_server_backed', false)
            ->assertJsonPath('schema.imports.mapping_profiles.can_manage', false)
            ->assertJsonPath('schema.imports.mapping_profiles.can_share', false)
            ->assertJsonPath('schema.imports.mapping_profiles.preset_profiles.0.id', 'preset:eu_bank');

        $this->actingAs($user)
            ->postJson('/imp-prof-preset/import/profiles', [
                'name' => 'Cannot Save On Null Store',
                'mapping' => ['order_number' => 'Ref'],
            ])
            ->assertForbidden();

        $csv = $this->makeCsvUpload(
            "SEPA_Ref,Pay_State,Gross_Amount,Booking_Date,Is_VIP,Tags_List\n"
            ."  ord-9001  ,SETTLED,\"1.234,50\",15/06/2026,oui,\"vip|eu\"\n",
            'sepa.csv',
        );

        $preview = $this->actingAs($user)
            ->post('/imp-prof-preset/import/preview', ['file' => $csv])
            ->assertOk();

        $preview->assertJsonPath('active_profile_id', 'preset:eu_bank')
            ->assertJsonPath('profile_auto_matched', true)
            ->assertJsonPath('profile_match_reason', 'header_fingerprint')
            ->assertJsonPath('active_column_defaults.currency', 'EUR')
            ->assertJsonPath('dry_run.total', 1)
            ->assertJsonPath('dry_run.inserts', 1)
            ->assertJsonPath('dry_run.updates', 0)
            ->assertJsonPath('dry_run.skips', 0)
            ->assertJsonPath('dry_run.invalid', 0)
            ->assertJsonPath('sample_rows.0.order_number', 'ORD-9001')
            ->assertJsonPath('sample_rows.0.status', 'completed')
            ->assertJsonPath('sample_rows.0.amount_cents', 1234.5)
            ->assertJsonPath('sample_rows.0.currency', 'EUR')
            ->assertJsonPath('sample_rows.0.is_priority', true);

        Event::assertDispatched(ImportMappingProfileAutoMatched::class, static function (ImportMappingProfileAutoMatched $e): bool {
            return $e->profileId === 'preset:eu_bank';
        });
        Event::assertDispatched(ImportDryRunCompleted::class);

        $token = (string) $preview->json('import_token');

        $this->actingAs($user)->postJson('/imp-prof-preset/import', [
            'import_token' => $token,
            'mapping' => $preview->json('detected_mapping'),
            'profile_id' => 'preset:eu_bank',
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $order = Order::query()->where('order_number', 'ORD-9001')->firstOrFail();
        $this->assertSame('completed', $order->status);
        $this->assertSame('EUR', $order->currency);
        $this->assertTrue($order->is_priority);
        $this->assertSame('2026-06-15', $order->ordered_at?->toDateString());
        $this->assertSame(['vip', 'eu'], $order->metadata);
    }

    public function test_rest_crud_idempotency_route_ordering_visibility_tenant_isolation_policy_and_quotas(): void
    {
        Event::fake([
            ImportMappingProfileSaved::class,
            ImportMappingProfileDeleted::class,
        ]);

        config()->set('tabula.imports.profiles.driver', 'database');
        Tabula::resolveTenantUsing(static fn (): ?string => ImpProfTenancy::$tenant);
        Gate::policy(ImpProfPolicyOrder::class, ImpProfProfilePolicy::class);

        Route::table('/imp-prof-crud', ImpProfCrudTable::class)->name('imp_prof.crud');

        $managerA = new GenericUser(['id' => 11, 'can_view_profiles' => true, 'can_manage_profiles' => true, 'can_share_profiles' => true]);
        $otherSameTenant = new GenericUser(['id' => 12, 'can_view_profiles' => true, 'can_manage_profiles' => true, 'can_share_profiles' => false]);
        $tenantBUser = new GenericUser(['id' => 13, 'can_view_profiles' => true, 'can_manage_profiles' => true, 'can_share_profiles' => true]);
        $viewOnlyUser = new GenericUser(['id' => 14, 'can_view_profiles' => true, 'can_manage_profiles' => false, 'can_share_profiles' => false]);

        ImpProfTenancy::$tenant = 'tenant-alpha';

        // Route ordering: /import/profiles hits profile index, while /import/{importId} hits import status 404.
        $this->actingAs($managerA)->getJson('/imp-prof-crud/import/profiles')
            ->assertOk()
            ->assertJsonPath('profiles', [])
            ->assertJsonPath('can_manage', true)
            ->assertJsonPath('can_share', true);
        $this->actingAs($managerA)->getJson('/imp-prof-crud/import/nonexistent_import_id')->assertNotFound();

        // Create personal profile with Idempotency-Key replay.
        $payload = [
            'name' => 'Alpha Bank Feed',
            'description' => 'Morning statement',
            'visibility' => 'personal',
            'mapping' => ['order_number' => 'Ref', 'amount_cents' => 'Total'],
            'header_aliases' => ['Reference' => 'order_number'],
            'transforms' => ['order_number' => [['type' => 'trim'], ['type' => 'uppercase']]],
            'column_defaults' => ['currency' => 'USD'],
            'match_mode' => 'insert_only',
        ];

        $createRes1 = $this->actingAs($managerA)
            ->postJson('/imp-prof-crud/import/profiles', $payload, ['Idempotency-Key' => 'create-prof-1'])
            ->assertCreated();
        $profileId1 = (string) $createRes1->json('profile.id');
        $this->assertNotSame('', $profileId1);
        $this->assertSame(0, $createRes1->json('stripped_column_count'));
        $this->assertSame('personal', $createRes1->json('profile.visibility'));
        $this->assertTrue($createRes1->json('profile.can_edit'));

        // Idempotent replay returns exact same profile ID without creating a second DB row.
        $createRes2 = $this->actingAs($managerA)
            ->postJson('/imp-prof-crud/import/profiles', $payload, ['Idempotency-Key' => 'create-prof-1'])
            ->assertCreated();
        $this->assertSame($profileId1, $createRes2->json('profile.id'));
        Event::assertDispatchedTimes(ImportMappingProfileSaved::class, 1);

        // Another user in the same tenant does NOT see $managerA's personal profile and gets 404 on PATCH/DELETE.
        $this->actingAs($otherSameTenant)->getJson('/imp-prof-crud/import/profiles')
            ->assertOk()
            ->assertJsonCount(0, 'profiles')
            ->assertJsonPath('can_share', false);
        $this->actingAs($otherSameTenant)->patchJson("/imp-prof-crud/import/profiles/{$profileId1}", ['name' => 'Hijack'])->assertNotFound();
        $this->actingAs($otherSameTenant)->deleteJson("/imp-prof-crud/import/profiles/{$profileId1}")->assertNotFound();

        // User without shareImportProfiles policy permission is blocked (403) from creating team profiles.
        $this->actingAs($otherSameTenant)->postJson('/imp-prof-crud/import/profiles', [
            'name' => 'Blocked Team Profile',
            'visibility' => 'team',
            'mapping' => ['order_number' => 'Ref'],
        ])->assertForbidden();

        // View-only user cannot create profiles (403).
        $this->actingAs($viewOnlyUser)->postJson('/imp-prof-crud/import/profiles', [
            'name' => 'Blocked Manage',
            'visibility' => 'personal',
            'mapping' => ['order_number' => 'Ref'],
        ])->assertForbidden();

        // ManagerA shares a team profile, visible to otherSameTenant with can_edit=false, can_delete=false.
        $teamRes = $this->actingAs($managerA)->postJson('/imp-prof-crud/import/profiles', [
            'name' => 'Shared Ops Template',
            'visibility' => 'team',
            'mapping' => ['order_number' => 'OpsRef'],
        ])->assertCreated();
        $teamProfileId = (string) $teamRes->json('profile.id');

        $otherList = $this->actingAs($otherSameTenant)->getJson('/imp-prof-crud/import/profiles')->assertOk();
        $otherList->assertJsonCount(1, 'profiles')
            ->assertJsonPath('profiles.0.id', $teamProfileId)
            ->assertJsonPath('profiles.0.can_edit', false)
            ->assertJsonPath('profiles.0.can_delete', false);

        // Tenant isolation: Tenant B cannot list, update, or delete Tenant Alpha's team profile (404).
        ImpProfTenancy::$tenant = 'tenant-beta';
        $this->actingAs($tenantBUser)->getJson('/imp-prof-crud/import/profiles')->assertOk()->assertJsonCount(0, 'profiles');
        $this->actingAs($tenantBUser)->patchJson("/imp-prof-crud/import/profiles/{$teamProfileId}", ['name' => 'CrossTenant'])->assertNotFound();
        $this->actingAs($tenantBUser)->deleteJson("/imp-prof-crud/import/profiles/{$teamProfileId}")->assertNotFound();

        // Switch back to Tenant Alpha: test PATCH, Quota (maxProfilesPerUser = 3 including team profiles owned by user), and DELETE.
        ImpProfTenancy::$tenant = 'tenant-alpha';
        $this->actingAs($managerA)->patchJson("/imp-prof-crud/import/profiles/{$profileId1}", [
            'name' => 'Alpha Bank Feed v2',
            'match_mode' => 'upsert',
        ])->assertOk()->assertJsonPath('profile.name', 'Alpha Bank Feed v2');

        // Owned count for $managerA is currently 2 (1 personal + 1 team); third owned profile succeeds (3), fourth hits user quota 422.
        $secondPersonal = $this->actingAs($managerA)->postJson('/imp-prof-crud/import/profiles', [
            'name' => 'Alpha Personal 2',
            'visibility' => 'personal',
            'mapping' => ['order_number' => 'Order'],
        ])->assertCreated();

        $this->actingAs($managerA)->postJson('/imp-prof-crud/import/profiles', [
            'name' => 'Alpha Personal Quota Exceeded',
            'visibility' => 'personal',
            'mapping' => ['order_number' => 'Order'],
        ])->assertStatus(422)->assertJsonPath('code', 'import_profile_quota_exceeded');

        // Also test cache driver CRUD parity.
        Route::table('/imp-prof-cache', ImpProfCacheTable::class)->name('imp_prof.cache');
        $cachedCreated = $this->actingAs($managerA)->postJson('/imp-prof-cache/import/profiles', [
            'name' => 'Cache Stored Profile',
            'visibility' => 'personal',
            'mapping' => ['order_number' => 'OrderNum'],
        ])->assertCreated();
        $cacheProfileId = (string) $cachedCreated->json('profile.id');
        $this->actingAs($managerA)->getJson('/imp-prof-cache/import/profiles')
            ->assertOk()
            ->assertJsonCount(1, 'profiles')
            ->assertJsonPath('profiles.0.id', $cacheProfileId);

        // Delete personal profile cleanly.
        $this->actingAs($managerA)->deleteJson("/imp-prof-crud/import/profiles/{$secondPersonal->json('profile.id')}")
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('id', $secondPersonal->json('profile.id'));

        Event::assertDispatched(ImportMappingProfileDeleted::class);
    }

    public function test_stale_profile_sanitization_does_not_leak_stripped_keys_and_token_repreview_is_secured(): void
    {
        config()->set('tabula.imports.profiles.driver', 'database');

        $team = Team::create(['name' => 'Sanitize Co', 'slug' => 'sanitize-co']);
        Route::model('profTeam', Team::class);
        Route::table('/prof-teams/{profTeam}/orders', ImpProfSecretColTable::class)
            ->name('prof_teams.orders')
            ->scopeBindings();

        $admin = new GenericUser(['id' => 21]);
        $otherUser = new GenericUser(['id' => 22]);

        // Seed a shared team profile containing `internal_secret` + a fillScope column default override attempt (`team_id`)
        // to simulate a stale profile stored before column permissions changed.
        ImpProfSecretColTable::$hideSecret = false;
        $profileId = 'stale-secret-team-1';
        $staleMapping = [
            'order_number' => 'Order Ref',
            'status' => 'State',
            'amount_cents' => 'Total',
            'internal_secret' => 'Secret Col',
        ];
        DB::table('tabula_import_mapping_profiles')->insert([
            'id' => $profileId,
            'table_name' => (new ImpProfSecretColTable)->name(),
            'tenant_scope' => null,
            'owner_id' => '21',
            'visibility' => 'team',
            'name' => 'Legacy Team Profile',
            'description' => null,
            'header_signature' => ImportMappingProfileData::computeHeaderSignature($staleMapping),
            'mapping' => json_encode($staleMapping, JSON_THROW_ON_ERROR),
            'header_aliases' => '{}',
            'slot_mappings' => '{}',
            'sheet_mappings' => '{}',
            'transforms' => '{}',
            'column_defaults' => json_encode(['team_id' => 999999, 'currency' => 'GBP'], JSON_THROW_ON_ERROR),
            'match_mode' => 'upsert',
            'is_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Now restrict `internal_secret` on the table!
        ImpProfSecretColTable::$hideSecret = true;
        $listRes = $this->actingAs($otherUser)->getJson('/prof-teams/sanitize-co/orders/import/profiles')->assertOk();
        $listedProfile = $listRes->json('profiles.0');
        $this->assertArrayNotHasKey('internal_secret', $listedProfile['mapping']);
        $this->assertArrayNotHasKey('team_id', $listedProfile['column_defaults']);
        $this->assertSame('GBP', $listedProfile['column_defaults']['currency']);

        // Preview file with formula injection payload in an invalid row and auto-matched stale profile.
        $csv = $this->makeCsvUpload(
            "Order Ref,State,Total,Secret Col\n"
            ."ORD-SAN-1,paid,4200,hidden-val\n"
            ."=CMD('calc'),invalid_status_bad,100,hidden-val\n",
        );

        $preview = $this->actingAs($admin)->post('/prof-teams/sanitize-co/orders/import/preview', [
            'file' => $csv,
            'profile_id' => $profileId,
        ])->assertOk();

        $preview->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 1)
            ->assertJsonPath('active_column_defaults.currency', 'GBP')
            ->assertJsonMissingPath('active_column_defaults.team_id');

        $warnings = json_encode($preview->json('profile_warnings'), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('internal_secret', $warnings);
        $this->assertStringNotContainsString('team_id', $warnings);
        $this->assertStringContainsString('unavailable', $warnings);

        // Formula-neutralized CSV error report.
        $errorUrl = (string) $preview->json('error_report_url');
        $this->assertNotSame('', $errorUrl);
        $relativeErrPath = (string) parse_url($errorUrl, PHP_URL_PATH).'?'.(string) parse_url($errorUrl, PHP_URL_QUERY);
        $errorCsvRes = $this->actingAs($admin)->get($relativeErrPath)->assertOk();
        $this->assertStringContainsString("'=CMD('calc')", $errorCsvRes->streamedContent());

        // Foreign user cannot re-preview using admin's import_token (403).
        $token = (string) $preview->json('import_token');
        $this->actingAs($otherUser)->postJson('/prof-teams/sanitize-co/orders/import/preview', [
            'import_token' => $token,
            'transforms' => ['order_number' => [['type' => 'lowercase']]],
        ])->assertForbidden();

        // Owner re-previews using import_token updating transforms & defaults without re-uploading file.
        $repreview = $this->actingAs($admin)->postJson('/prof-teams/sanitize-co/orders/import/preview', [
            'import_token' => $token,
            'transforms' => ['status' => [['type' => 'trim'], ['type' => 'lowercase'], ['type' => 'map_values', 'params' => ['map' => ['invalid_status_bad' => 'pending', 'paid' => 'completed']]]]],
            'column_defaults' => ['currency' => 'CAD'],
        ])->assertOk();

        $repreview->assertJsonPath('import_token', $token)
            ->assertJsonPath('valid_rows', 2)
            ->assertJsonPath('invalid_rows', 0)
            ->assertJsonPath('active_column_defaults.currency', 'CAD');

        // Commit, verifying fillScope `team_id` overrides any attempted default (`999999`), then verify committed token re-preview returns 409.
        $this->actingAs($admin)->postJson('/prof-teams/sanitize-co/orders/import', [
            'import_token' => $token,
            'mapping' => $repreview->json('detected_mapping'),
            'transforms' => $repreview->json('active_transforms'),
            'column_defaults' => $repreview->json('active_column_defaults'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 2);

        $savedOrder = Order::query()->where('order_number', 'ORD-SAN-1')->firstOrFail();
        $this->assertSame($team->id, $savedOrder->team_id);
        $this->assertSame('CAD', $savedOrder->currency);
        $this->assertNull($savedOrder->internal_secret);

        $this->actingAs($admin)->postJson('/prof-teams/sanitize-co/orders/import/preview', [
            'import_token' => $token,
        ])->assertStatus(409)->assertJsonPath('code', 'import_already_committed');
    }

    public function test_dry_run_analyzer_and_all_four_match_modes_match_across_sync_and_queued_jobs(): void
    {
        Route::table('/imp-prof-match', ImpProfMatchOrdersTable::class)->name('imp_prof.match');
        $user = new GenericUser(['id' => 31]);

        foreach ([ExecutionMode::Sync, ExecutionMode::Queued] as $execMode) {
            ImpProfMatchOrdersTable::$mode = $execMode;
            ImpProfMatchOrdersTable::$allowUpsertKeys = true;

            foreach (ImportMatchMode::cases() as $matchMode) {
                Order::withTrashed()->forceDelete();
                Order::create(['order_number' => 'ORD-EX-1', 'status' => 'pending', 'amount_cents' => 100]);
                Order::create(['order_number' => 'ORD-EX-2', 'status' => 'pending', 'amount_cents' => 200]);

                // File contains:
                // - ORD-EX-1 (existing) -> update / skip depending on mode
                // - ORD-NEW-1 (new)
                // - ORD-NEW-1 (intra-file duplicate of new key!)
                // - BAD-STATUS-ROW (invalid)
                $csv = $this->makeCsvUpload(
                    "order_number,status,amount_cents\n"
                    ."ORD-EX-1,completed,150\n"
                    ."ORD-NEW-1,completed,300\n"
                    ."ORD-NEW-1,completed,350\n"
                    ."ORD-BAD-1,not_a_valid_status,999\n",
                    "mode_{$execMode->value}_{$matchMode->value}.csv",
                );

                $preview = $this->actingAs($user)->post('/imp-prof-match/import/preview', [
                    'file' => $csv,
                    'match_mode' => $matchMode->value,
                ])->assertOk();

                $dryRun = $preview->json('dry_run');
                $this->assertIsArray($dryRun);
                $this->assertSame(4, $dryRun['total']);
                $this->assertSame(1, $dryRun['invalid']);

                $token = (string) $preview->json('import_token');

                $commitRes = $this->actingAs($user)->postJson('/imp-prof-match/import', [
                    'import_token' => $token,
                    'mapping' => $preview->json('detected_mapping'),
                    'match_mode' => $matchMode->value,
                    'skip_invalid_rows' => true,
                ]);

                if ($execMode === ExecutionMode::Queued) {
                    $commitRes->assertStatus(202);
                    $statusRes = $this->actingAs($user)->getJson('/imp-prof-match/import/'.$commitRes->json('import_id'))->assertOk();
                    $statusRes->assertJsonPath('status', 'completed');
                    $actualImported = (int) $statusRes->json('imported');
                    $actualUpdated = (int) $statusRes->json('updated');
                    $actualSkipped = (int) $statusRes->json('skipped');
                } else {
                    $commitRes->assertOk();
                    $actualImported = (int) $commitRes->json('imported');
                    $actualUpdated = (int) $commitRes->json('updated');
                    $actualSkipped = (int) $commitRes->json('skipped');
                }

                // Exact parity: dry_run inserts/updates must match actual persisted inserts/updates,
                // and dry_run skips + dry_run invalid must match actual total skipped!
                $this->assertSame($dryRun['inserts'], $actualImported, "Mode {$matchMode->value} ({$execMode->value}) inserts mismatch");
                $this->assertSame($dryRun['updates'], $actualUpdated, "Mode {$matchMode->value} ({$execMode->value}) updates mismatch");
                $this->assertSame($dryRun['skips'] + $dryRun['invalid'], $actualSkipped, "Mode {$matchMode->value} ({$execMode->value}) skips mismatch");

                match ($matchMode) {
                    ImportMatchMode::Upsert => $this->assertSame(150, Order::query()->where('order_number', 'ORD-EX-1')->value('amount_cents')),
                    ImportMatchMode::InsertOnly => $this->assertSame(100, Order::query()->where('order_number', 'ORD-EX-1')->value('amount_cents')),
                    ImportMatchMode::UpdateOnly => $this->assertSame(150, Order::query()->where('order_number', 'ORD-EX-1')->value('amount_cents')),
                    ImportMatchMode::SkipDuplicates => $this->assertSame(100, Order::query()->where('order_number', 'ORD-EX-1')->value('amount_cents')),
                };

                if ($matchMode === ImportMatchMode::UpdateOnly) {
                    $this->assertSame(0, Order::query()->where('order_number', 'ORD-NEW-1')->count());
                } else {
                    $this->assertGreaterThanOrEqual(1, Order::query()->where('order_number', 'ORD-NEW-1')->count());
                }
            }
        }

        // Table with upsertBy([]) rejects update_only and skip_duplicates with 422.
        ImpProfMatchOrdersTable::$mode = ExecutionMode::Sync;
        ImpProfMatchOrdersTable::$allowUpsertKeys = false;
        $csvNoUpsert = $this->makeCsvUpload("order_number,status,amount_cents\nORD-NU-1,pending,10\n");
        $this->actingAs($user)->postJson('/imp-prof-match/import/profiles', [
            'name' => 'Disallowed Match Mode',
            'mapping' => ['order_number' => 'order_number'],
            'match_mode' => 'update_only',
        ])->assertStatus(422);
        $this->actingAs($user)
            ->withHeaders(['Accept' => 'application/json'])
            ->post('/imp-prof-match/import/preview', [
                'file' => $csvNoUpsert,
                'match_mode' => 'skip_duplicates',
            ])
            ->assertStatus(422);
    }

    public function test_feat11_xlsx_slot_and_companion_sheets_public_embed_stripping_and_octane_isolation(): void
    {
        config()->set('tabula.imports.profiles.driver', 'database');
        Tabula::resolveTenantUsing(static fn (Request $req): ?string => $req->user()?->tenant_id ?? null);

        Route::table('/imp-prof-xlsx', ImpProfXlsxTable::class)->name('imp_prof.xlsx');

        $userA = new GenericUser(['id' => 41, 'tenant_id' => 't-xlsx-a']);
        $userB = new GenericUser(['id' => 42, 'tenant_id' => 't-xlsx-b']);

        $profileRes = $this->actingAs($userA)->postJson('/imp-prof-xlsx/import/profiles', [
            'name' => 'ERP Multi-Sheet Workbook',
            'visibility' => 'personal',
            'mapping' => [
                'order_number' => 'ERP_Order',
                'status' => 'ERP_State',
            ],
            'slot_mappings' => [
                'tags' => ['ERP_Tag_A', 'ERP_Tag_B'],
            ],
            'sheet_mappings' => [
                'VendorLines' => 'items',
                'VendorFlags' => 'flags',
            ],
        ])->assertCreated();
        $profileId = (string) $profileRes->json('profile.id');

        // Build multi-sheet XLSX with renamed slot columns AND renamed child/matrix sheets.
        $xlsxPath = $this->createMultiSheetXlsx([
            'MainOrders' => [
                ['ERP_Order', 'ERP_State', 'ERP_Tag_A', 'ERP_Tag_B'],
                ['ORD-X-100', 'paid', 'express', 'insured'],
            ],
            'VendorLines' => [
                ['order_number', 'sku', 'qty'],
                ['ORD-X-100', 'SKU-RED', 3],
                ['ORD-X-100', 'SKU-BLUE', 2],
            ],
            'VendorFlags' => [
                ['order_number', 'expedite', 'fragile'],
                ['ORD-X-100', 'YES', ''],
            ],
        ]);

        try {
            $upload = new UploadedFile($xlsxPath, 'erp-workbook.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

            $preview = $this->actingAs($userA)->post('/imp-prof-xlsx/import/preview', [
                'file' => $upload,
                'profile_id' => $profileId,
            ])->assertOk();

            $preview->assertJsonPath('valid_rows', 1)
                ->assertJsonPath('active_profile_id', $profileId)
                ->assertJsonPath('detected_slot_mappings.tags.0', 'ERP_Tag_A')
                ->assertJsonPath('detected_slot_mappings.tags.1', 'ERP_Tag_B')
                ->assertJsonPath('active_sheet_mappings.VendorLines', 'items')
                ->assertJsonPath('active_sheet_mappings.VendorFlags', 'flags');

            $token = (string) $preview->json('import_token');

            $this->actingAs($userA)->postJson('/imp-prof-xlsx/import', [
                'import_token' => $token,
                'mapping' => $preview->json('detected_mapping'),
                'slot_mappings' => $preview->json('detected_slot_mappings'),
                'sheet_mappings' => $preview->json('active_sheet_mappings'),
                'profile_id' => $profileId,
                'skip_invalid_rows' => false,
            ])->assertOk()->assertJsonPath('imported', 1);

            $order = Order::query()->where('order_number', 'ORD-X-100')->firstOrFail();
            $this->assertSame(['tags' => ['express', 'insured'], 'flags' => ['expedite']], $order->metadata);
            $this->assertSame(2, OrderItem::query()->where('order_id', $order->id)->count());
            $this->assertSame(3, OrderItem::query()->where('order_id', $order->id)->where('sku', 'SKU-RED')->value('qty'));

            // Sequential Octane isolation on the same container: User B / Tenant B cannot see User A's profile or commit with User A's token.
            $this->actingAs($userB)->getJson('/imp-prof-xlsx/import/profiles')->assertOk()->assertJsonCount(0, 'profiles');
            $this->actingAs($userB)->postJson('/imp-prof-xlsx/import/preview', ['import_token' => $token])->assertForbidden();

            // Public signed embed strips imports, import_mapping_profiles, and import_profiles endpoint completely.
            $signedEmbedUrl = URL::signedRoute('imp_prof.xlsx.embed');
            $embedRes = $this->getJson($signedEmbedUrl)->assertOk();
            $embedRes->assertJsonPath('schema.capabilities.import_mapping_profiles', false)
                ->assertJsonPath('schema.capabilities.embed_read_only', true)
                ->assertJsonPath('schema.imports', null)
                ->assertJsonPath('endpoints.import_profiles', null);
        } finally {
            @unlink($xlsxPath);
        }
    }

    public function test_blocks_transform_default_sheet_and_match_mode_bypass_when_disabled_or_restricted(): void
    {
        Route::table('/imp-prof-disabled-sec', ImpProfDisabledTable::class)->name('imp_prof.disabled_sec');
        Route::table('/imp-prof-restricted', ImpProfRestrictedTable::class)->name('imp_prof.restricted');

        $user = new GenericUser(['id' => 51]);

        // 1. Table without mappingProfiles rejects transforms, column_defaults, sheet_mappings, and match_mode on preview & commit.
        $baseCsv = $this->makeCsvUpload("Order #,Status,Amount\nORD-SEC-1,paid,500\n");
        $cleanPreview = $this->actingAs($user)
            ->post('/imp-prof-disabled-sec/import/preview', ['file' => $baseCsv])
            ->assertOk();
        $cleanToken = (string) $cleanPreview->json('import_token');

        foreach ([
            ['transforms' => json_encode(['order_number' => [['type' => 'lowercase']]])],
            ['column_defaults' => json_encode(['status' => 'pending'])],
            ['sheet_mappings' => json_encode(['Sheet2' => 'items'])],
            ['match_mode' => 'insert_only'],
        ] as $bypassParams) {
            $this->actingAs($user)
                ->withHeaders(['Accept' => 'application/json'])
                ->post('/imp-prof-disabled-sec/import/preview', array_merge([
                    'file' => $this->makeCsvUpload("Order #,Status,Amount\nORD-SEC-1,paid,500\n"),
                ], $bypassParams))
                ->assertStatus(422);

            $this->actingAs($user)
                ->postJson('/imp-prof-disabled-sec/import', array_merge([
                    'import_token' => $cleanToken,
                    'mapping' => $cleanPreview->json('detected_mapping'),
                    'skip_invalid_rows' => false,
                ], array_map(
                    static fn (mixed $v): mixed => is_string($v) && str_starts_with($v, '{') ? json_decode($v, true) : $v,
                    $bypassParams,
                )))
                ->assertStatus(422);
        }

        // 2. Table with allowCustomTransforms(false), allowDefaultValues(false), allowMatchModeOverride(false)
        // rejects direct overrides on preview, re-preview, and commit, while still allowing preset application!
        $restrictedCsv = $this->makeCsvUpload("Ref,State\n  ord-res-1  ,paid\n");
        $this->actingAs($user)
            ->withHeaders(['Accept' => 'application/json'])
            ->post('/imp-prof-restricted/import/preview', [
                'file' => $restrictedCsv,
                'transforms' => json_encode(['order_number' => [['type' => 'lowercase']]]),
            ])
            ->assertStatus(422);

        $this->actingAs($user)
            ->withHeaders(['Accept' => 'application/json'])
            ->post('/imp-prof-restricted/import/preview', [
                'file' => $this->makeCsvUpload("Ref,State\n  ord-res-1  ,paid\n"),
                'column_defaults' => json_encode(['currency' => 'JPY']),
            ])
            ->assertStatus(422);

        $this->actingAs($user)
            ->withHeaders(['Accept' => 'application/json'])
            ->post('/imp-prof-restricted/import/preview', [
                'file' => $this->makeCsvUpload("Ref,State\n  ord-res-1  ,paid\n"),
                'match_mode' => 'insert_only',
            ])
            ->assertStatus(422);

        // Clean upload auto-matches preset, and submitting the preset's own transforms/defaults on commit succeeds.
        $presetPreview = $this->actingAs($user)
            ->post('/imp-prof-restricted/import/preview', [
                'file' => $this->makeCsvUpload("Ref,State\n  ord-res-1  ,paid\n"),
            ])
            ->assertOk();
        $presetPreview->assertJsonPath('active_profile_id', 'preset:locked_vendor');
        $restrictedToken = (string) $presetPreview->json('import_token');

        // Re-preview tampering with custom transforms/defaults/match_mode fails 422.
        $this->actingAs($user)->postJson('/imp-prof-restricted/import/preview', [
            'import_token' => $restrictedToken,
            'profile_id' => 'preset:locked_vendor',
            'transforms' => ['order_number' => [['type' => 'lowercase']]],
        ])->assertStatus(422);

        $this->actingAs($user)->postJson('/imp-prof-restricted/import', [
            'import_token' => $restrictedToken,
            'mapping' => $presetPreview->json('detected_mapping'),
            'match_mode' => 'skip_duplicates',
            'skip_invalid_rows' => false,
        ])->assertStatus(422);

        // Committing the exact preset payload succeeds cleanly.
        $this->actingAs($user)->postJson('/imp-prof-restricted/import', [
            'import_token' => $restrictedToken,
            'mapping' => $presetPreview->json('detected_mapping'),
            'profile_id' => 'preset:locked_vendor',
            'transforms' => $presetPreview->json('active_transforms'),
            'column_defaults' => $presetPreview->json('active_column_defaults'),
            'match_mode' => $presetPreview->json('active_match_mode'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $saved = Order::query()->where('order_number', 'ORD-RES-1')->firstOrFail();
        $this->assertSame('EUR', $saved->currency);
    }

    public function test_controller_returns_404_for_presets_enforces_view_auth_before_lookup_and_accepts_nullable_unmapped_fields(): void
    {
        config()->set('tabula.imports.profiles.driver', 'database');
        Gate::policy(ImpProfPolicyOrder::class, ImpProfProfilePolicy::class);
        Route::table('/imp-prof-ctrl', ImpProfCrudTable::class)->name('imp_prof.ctrl');

        $manager = new GenericUser(['id' => 61, 'can_view_profiles' => true, 'can_manage_profiles' => true, 'can_share_profiles' => true]);
        $noViewUser = new GenericUser(['id' => 62, 'can_view_profiles' => false, 'can_manage_profiles' => false, 'can_share_profiles' => false]);

        // Unprivileged user receives 403 even when probing nonexistent or preset IDs (zero existence oracle).
        $this->actingAs($noViewUser)->patchJson('/imp-prof-ctrl/import/profiles/missing_id', ['name' => 'X'])->assertForbidden();
        $this->actingAs($noViewUser)->deleteJson('/imp-prof-ctrl/import/profiles/missing_id')->assertForbidden();

        // Attempting to update or delete a preset (by prefixed or raw ID) returns 404 (not 403).
        Route::table('/imp-prof-preset-404', ImpProfPresetTable::class)->name('imp_prof.preset404');
        $this->actingAs($manager)->patchJson('/imp-prof-preset-404/import/profiles/eu_bank', ['name' => 'Mutate Preset'])->assertNotFound();
        $this->actingAs($manager)->deleteJson('/imp-prof-preset-404/import/profiles/eu_bank')->assertNotFound();

        // Nullable/empty unmapped strings in mapping, header_aliases, and slot_mappings succeed cleanly.
        $created = $this->actingAs($manager)->postJson('/imp-prof-ctrl/import/profiles', [
            'name' => 'Sparse Mapping',
            'visibility' => 'personal',
            'mapping' => [
                'order_number' => 'OrderNum',
                'amount_cents' => '',
                'currency' => null,
            ],
            'header_aliases' => [
                'Alias1' => 'order_number',
                'UnusedAlias' => '',
            ],
        ])->assertCreated();

        $this->assertSame(['order_number' => 'OrderNum'], $created->json('profile.mapping'));
        $this->assertSame(['Alias1' => 'order_number'], $created->json('profile.header_aliases'));
    }

    public function test_dry_run_composite_upsert_never_writes_create_if_missing_parents_batches_queries_and_honors_target_attribute(): void
    {
        Route::table('/imp-prof-composite', ImpProfCompositeDryRunTable::class)->name('imp_prof.composite');
        $user = new GenericUser(['id' => 71]);

        $existingCust = Customer::create(['name' => 'Alice', 'email' => 'alice@example.test']);
        Order::create([
            'customer_id' => $existingCust->id,
            'order_number' => 'COMP-1',
            'status' => 'pending',
            'amount_cents' => 100,
        ]);

        // 4 rows:
        // - alice + COMP-1 (existing composite match -> update)
        // - alice + COMP-2 (new order for existing customer -> insert)
        // - new1@example.test + COMP-3 (missing createIfMissing customer -> insert, NO DB write during preview!)
        // - new2@example.test + COMP-4 (missing createIfMissing customer -> insert, NO DB write during preview!)
        $csv = $this->makeCsvUpload(
            "ext_ref,customer,status,amount_cents\n"
            ."COMP-1,alice@example.test,completed,150\n"
            ."COMP-2,alice@example.test,completed,250\n"
            ."COMP-3,new1@example.test,completed,350\n"
            ."COMP-4,new2@example.test,completed,450\n",
        );

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $preview = $this->actingAs($user)
                ->post('/imp-prof-composite/import/preview', ['file' => $csv])
                ->assertOk();

            $queries = array_map(
                static fn (array $entry): string => (string) ($entry['query'] ?? ''),
                DB::getQueryLog(),
            );
        } finally {
            DB::disableQueryLog();
        }

        // Zero Customer inserts or updates during dry-run preview!
        $this->assertSame(1, Customer::query()->count());
        $writeQueries = array_filter(
            $queries,
            static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1,
        );
        $this->assertSame([], array_values($writeQueries));

        // Batched composite lookup instead of per-row N+1 exists() queries (<= 2 order queries total).
        $orderSelects = array_filter(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'from "orders"') || str_contains($sql, 'from `orders`'),
        );
        $this->assertLessThanOrEqual(2, count($orderSelects));

        $preview->assertJsonPath('dry_run.total', 4)
            ->assertJsonPath('dry_run.inserts', 3)
            ->assertJsonPath('dry_run.updates', 1)
            ->assertJsonPath('dry_run.skips', 0)
            ->assertJsonPath('dry_run.invalid', 0);

        $token = (string) $preview->json('import_token');

        $this->actingAs($user)->postJson('/imp-prof-composite/import', [
            'import_token' => $token,
            'mapping' => $preview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()
            ->assertJsonPath('imported', 3)
            ->assertJsonPath('updated', 1);

        $this->assertSame(3, Customer::query()->count());
        $this->assertSame(150, Order::query()->where('customer_id', $existingCust->id)->where('order_number', 'COMP-1')->value('amount_cents'));
    }

    public function test_enforces_authorize_view_false_across_preview_repreview_commit_and_allows_plain_import(): void
    {
        config()->set('tabula.imports.profiles.driver', 'database');
        Event::fake([
            ImportMappingProfileAutoMatched::class,
            ImportDryRunCompleted::class,
        ]);

        Route::table('/imp-prof-view-false', ImpProfAuthorizeViewFalseTable::class)->name('imp_prof.view_false');
        $user = new GenericUser(['id' => 81]);
        $tableName = (new ImpProfAuthorizeViewFalseTable)->name();

        $teamMapping = [
            'order_number' => 'Order #',
            'status' => 'Status',
            'amount_cents' => 'Amount',
        ];

        DB::table('tabula_import_mapping_profiles')->insert([
            'id' => 'team-secret-prof-1',
            'table_name' => $tableName,
            'tenant_scope' => null,
            'owner_id' => '999',
            'visibility' => 'team',
            'name' => 'Secret Team Profile',
            'description' => 'Should never leak',
            'header_signature' => ImportMappingProfileData::computeHeaderSignature($teamMapping),
            'mapping' => json_encode($teamMapping, JSON_THROW_ON_ERROR),
            'header_aliases' => '{}',
            'slot_mappings' => '{}',
            'sheet_mappings' => '{}',
            'transforms' => json_encode(['order_number' => [['type' => 'uppercase']]], JSON_THROW_ON_ERROR),
            'column_defaults' => json_encode(['notes' => 'secret-team-note'], JSON_THROW_ON_ERROR),
            'match_mode' => 'insert_only',
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Schema hides profile capabilities/endpoints while keeping import enabled.
        $this->actingAs($user)
            ->getJson('/imp-prof-view-false')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.imports', true)
            ->assertJsonPath('schema.capabilities.import_mapping_profiles', false)
            ->assertJsonPath('endpoints.import_profiles', null)
            ->assertJsonMissingPath('schema.imports.mapping_profiles');

        $this->actingAs($user)
            ->getJson('/imp-prof-view-false/import/profiles')
            ->assertForbidden();

        // Plain CSV matching BOTH the hidden preset headers (if tested) and hidden team profile headers succeeds with zero profile queries/events/keys.
        $matchingCsv = "Order #,Status,Amount\nord-vf-1,pending,250\n";

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $preview = $this->actingAs($user)
                ->post('/imp-prof-view-false/import/preview', [
                    'file' => $this->makeCsvUpload($matchingCsv),
                ])
                ->assertOk();

            // Empty overrides must also succeed as plain preview (not 403 or 422).
            $this->actingAs($user)
                ->post('/imp-prof-view-false/import/preview', [
                    'file' => $this->makeCsvUpload($matchingCsv),
                    'profile_id' => '',
                    'match_mode' => '',
                    'transforms' => '{}',
                    'column_defaults' => '[]',
                    'sheet_mappings' => '',
                ])
                ->assertOk();

            $queries = $this->capturedProfileQueries();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame([], $queries);
        $this->assertPreviewOmitsAllProfileKeys($preview->json());
        // Hidden team profile's uppercase transform and notes default must NOT be applied.
        $preview->assertJsonPath('sample_rows.0.order_number', 'ord-vf-1')
            ->assertJsonPath('sample_rows.0.notes', null);

        $token = (string) $preview->json('import_token');
        $this->assertNotSame('', $token);

        // Non-empty overrides (including unknown IDs and invalid JSON strings) fail 403 on preview, Precognition preview, re-preview, and commit.
        $overridePayloads = [
            ['profile_id' => 'team-secret-prof-1'],
            ['profile_id' => 'preset:secret_preset'],
            ['profile_id' => 'nonexistent_profile_id'],
            ['profile_id' => 123],
            ['transforms' => ['order_number' => [['type' => 'uppercase']]]],
            ['transforms' => '{not-valid-json'],
            ['transforms' => 123],
            ['column_defaults' => ['notes' => 'override-note']],
            ['column_defaults' => '{not-valid-json'],
            ['sheet_mappings' => ['Sheet2' => 'items']],
            ['match_mode' => 'insert_only'],
            ['match_mode' => 'invalid_mode'],
        ];

        foreach ($overridePayloads as $idx => $override) {
            $multipartOverride = array_map(
                static fn (mixed $v): mixed => is_array($v) ? json_encode($v, JSON_THROW_ON_ERROR) : $v,
                $override,
            );

            $this->actingAs($user)
                ->post('/imp-prof-view-false/import/preview', array_merge([
                    'file' => $this->makeCsvUpload($matchingCsv),
                ], $multipartOverride), ['Accept' => 'application/json'])
                ->assertForbidden();

            $this->actingAs($user)
                ->post('/imp-prof-view-false/import/preview', array_merge([
                    'file' => $this->makeCsvUpload($matchingCsv),
                ], $multipartOverride), ['Accept' => 'application/json', 'Precognition' => 'true'])
                ->assertForbidden();

            $this->actingAs($user)
                ->postJson('/imp-prof-view-false/import/preview', array_merge([
                    'import_token' => $token,
                ], $override))
                ->assertForbidden();

            $this->actingAs($user)
                ->post('/imp-prof-view-false/import/preview', array_merge([
                    'import_token' => $token,
                ], $multipartOverride), ['Accept' => 'application/json'])
                ->assertForbidden();

            $this->actingAs($user)
                ->postJson('/imp-prof-view-false/import/preview', array_merge([
                    'import_token' => $token,
                ], $override), ['Precognition' => 'true'])
                ->assertForbidden();

            $this->actingAs($user)
                ->postJson('/imp-prof-view-false/import', array_merge([
                    'import_token' => $token,
                    'mapping' => $preview->json('detected_mapping'),
                    'skip_invalid_rows' => false,
                ], $override), ['Idempotency-Key' => "vf-blocked-{$idx}"])
                ->assertForbidden();
        }

        // Plain Precognition preview without overrides returns 204 without querying profiles.
        $this->actingAs($user)
            ->post('/imp-prof-view-false/import/preview', [
                'file' => $this->makeCsvUpload($matchingCsv),
            ], ['Accept' => 'application/json', 'Precognition' => 'true'])
            ->assertNoContent();

        // Plain re-preview (including empty overrides) succeeds without profile leakage or DB queries.
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $repreview = $this->actingAs($user)
                ->postJson('/imp-prof-view-false/import/preview', [
                    'import_token' => $token,
                    'mapping' => $preview->json('detected_mapping'),
                    'profile_id' => '',
                    'match_mode' => null,
                    'transforms' => [],
                    'column_defaults' => [],
                    'sheet_mappings' => [],
                ])
                ->assertOk();

            $repreviewQueries = $this->capturedProfileQueries();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame([], $repreviewQueries);
        $this->assertPreviewOmitsAllProfileKeys($repreview->json());

        // Plain commit succeeds with HTTP 200 and imports row without hidden profile transforms/defaults.
        // Reusing an Idempotency-Key from a previously rejected 403 request confirms 403 happened before IdempotencyStore caching.
        $this->actingAs($user)
            ->postJson('/imp-prof-view-false/import', [
                'import_token' => $token,
                'mapping' => $preview->json('detected_mapping'),
                'profile_id' => '',
                'transforms' => [],
                'column_defaults' => [],
                'sheet_mappings' => [],
                'match_mode' => '',
                'skip_invalid_rows' => false,
            ], ['Idempotency-Key' => 'vf-blocked-0'])
            ->assertOk()
            ->assertJsonPath('imported', 1);

        $saved = Order::query()->where('order_number', 'ord-vf-1')->firstOrFail();
        $this->assertNull($saved->notes);
        $this->assertSame('pending', $saved->status);

        Event::assertNotDispatched(ImportMappingProfileAutoMatched::class);
        Event::assertNotDispatched(ImportDryRunCompleted::class);
    }

    public function test_enforces_policy_view_import_profiles_across_http_revocation_and_direct_service_calls(): void
    {
        config()->set('tabula.imports.profiles.driver', 'database');
        Gate::policy(ImpProfPolicyOrder::class, ImpProfProfilePolicy::class);
        Route::table('/imp-prof-policy-view', ImpProfPolicyViewAuthTable::class)->name('imp_prof.policy_view');

        $table = new ImpProfPolicyViewAuthTable;
        $tableName = $table->name();
        $config = $table->resolveConfig();
        $importConfig = $table->import();
        $this->assertNotNull($importConfig);

        $deniedUser = new GenericUser(['id' => 91, 'can_view_profiles' => false]);
        $revokedUser = new GenericUser(['id' => 92, 'can_view_profiles' => true]);

        $teamMapping = [
            'order_number' => 'Ref',
            'status' => 'State',
            'amount_cents' => 'Total',
        ];

        DB::table('tabula_import_mapping_profiles')->insert([
            'id' => 'policy-team-prof-1',
            'table_name' => $tableName,
            'tenant_scope' => null,
            'owner_id' => '999',
            'visibility' => 'team',
            'name' => 'Policy Protected Team Profile',
            'description' => null,
            'header_signature' => ImportMappingProfileData::computeHeaderSignature($teamMapping),
            'mapping' => json_encode($teamMapping, JSON_THROW_ON_ERROR),
            'header_aliases' => '{}',
            'slot_mappings' => '{}',
            'sheet_mappings' => json_encode(['VendorLines' => 'items'], JSON_THROW_ON_ERROR),
            'transforms' => json_encode(['order_number' => [['type' => 'uppercase']]], JSON_THROW_ON_ERROR),
            'column_defaults' => json_encode(['notes' => 'policy-team-note'], JSON_THROW_ON_ERROR),
            'match_mode' => 'insert_only',
            'is_default' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. User with import()=true and viewImportProfiles()=false gets 403 on overrides, 200 on plain import (preset headers do NOT auto-match).
        Event::fake([
            ImportMappingProfileAutoMatched::class,
            ImportDryRunCompleted::class,
        ]);

        $presetCsv = "SEPA_Ref,Pay_State,Gross_Amount\n  ord-pol-1  ,pending,300\n";

        $this->actingAs($deniedUser)
            ->withHeaders(['Accept' => 'application/json'])
            ->post('/imp-prof-policy-view/import/preview', [
                'file' => $this->makeCsvUpload($presetCsv),
                'profile_id' => 'preset:policy_preset',
            ])
            ->assertForbidden();

        $deniedPreview = $this->actingAs($deniedUser)
            ->post('/imp-prof-policy-view/import/preview', [
                'file' => $this->makeCsvUpload("Order #,Status,Amount\nord-pol-plain,pending,400\n"),
            ])
            ->assertOk();

        $this->assertPreviewOmitsAllProfileKeys($deniedPreview->json());
        $deniedToken = (string) $deniedPreview->json('import_token');

        foreach ([
            ['profile_id' => 'policy-team-prof-1'],
            ['transforms' => ['order_number' => [['type' => 'uppercase']]]],
            ['column_defaults' => ['notes' => 'override-note']],
            ['sheet_mappings' => ['VendorLines' => 'items']],
            ['match_mode' => 'insert_only'],
        ] as $override) {
            $this->actingAs($deniedUser)
                ->postJson('/imp-prof-policy-view/import/preview', array_merge(['import_token' => $deniedToken], $override))
                ->assertForbidden();

            $this->actingAs($deniedUser)
                ->postJson('/imp-prof-policy-view/import', array_merge([
                    'import_token' => $deniedToken,
                    'mapping' => $deniedPreview->json('detected_mapping'),
                    'skip_invalid_rows' => false,
                ], $override))
                ->assertForbidden();
        }

        $this->actingAs($deniedUser)
            ->postJson('/imp-prof-policy-view/import', [
                'import_token' => $deniedToken,
                'mapping' => $deniedPreview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])
            ->assertOk()
            ->assertJsonPath('imported', 1);

        Event::assertNotDispatched(ImportMappingProfileAutoMatched::class);
        Event::assertNotDispatched(ImportDryRunCompleted::class);

        // 2. Permission revocation between preview and re-preview / commit:
        //    Preview while authorized stores profile_id, transforms, column_defaults, sheet_mappings, match_mode in metadata.
        $previewService = $this->app->make(ImportPreviewService::class);
        $executor = $this->app->make(ImportExecutor::class);

        $authPreviewA = $this->actingAs($revokedUser)
            ->post('/imp-prof-policy-view/import/preview', [
                'file' => $this->makeCsvUpload("Ref,State,Total\nord-rev-1,pending,500\n"),
                'profile_id' => 'policy-team-prof-1',
            ])
            ->assertOk();
        $authPreviewA->assertJsonPath('active_profile_id', 'policy-team-prof-1')
            ->assertJsonPath('active_column_defaults.notes', 'policy-team-note');
        $revokedTokenRepreview = (string) $authPreviewA->json('import_token');

        $authPreviewB = $this->actingAs($revokedUser)
            ->post('/imp-prof-policy-view/import/preview', [
                'file' => $this->makeCsvUpload("Ref,State,Total\nord-rev-2,pending,600\n"),
                'profile_id' => 'policy-team-prof-1',
            ])
            ->assertOk();
        $revokedTokenCommit = (string) $authPreviewB->json('import_token');

        // Revoke permission on the user!
        $revokedUser = new GenericUser(['id' => 92, 'can_view_profiles' => false]);

        Event::fake([
            ImportMappingProfileAutoMatched::class,
            ImportDryRunCompleted::class,
        ]);

        // Re-preview after revocation: explicit override => 403; plain re-preview => 200 without profile keys/queries/transforms, strips stale metadata.
        $this->actingAs($revokedUser)
            ->postJson('/imp-prof-policy-view/import/preview', [
                'import_token' => $revokedTokenRepreview,
                'profile_id' => 'policy-team-prof-1',
            ])
            ->assertForbidden();

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $afterRevokeRepreview = $this->actingAs($revokedUser)
                ->postJson('/imp-prof-policy-view/import/preview', [
                    'import_token' => $revokedTokenRepreview,
                ])
                ->assertOk();

            $revokeQueries = $this->capturedProfileQueries();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame([], $revokeQueries);
        $this->assertPreviewOmitsAllProfileKeys($afterRevokeRepreview->json());
        $afterRevokeRepreview->assertJsonPath('sample_rows.0.order_number', 'ord-rev-1')
            ->assertJsonPath('sample_rows.0.notes', null);

        $cleanedMeta = $previewService->readMetadata($revokedTokenRepreview);
        $this->assertIsArray($cleanedMeta);
        foreach (['profile_id', 'match_mode', 'transforms', 'column_defaults', 'sheet_mappings'] as $staleKey) {
            $this->assertArrayNotHasKey($staleKey, $cleanedMeta);
        }

        // Commit on token B directly after revocation (metadata still had stale profile_id/transforms/defaults/match_mode):
        // Explicit override => 403; plain commit => 200 ignoring stale metadata & skipping recordProfileUsage.
        $this->actingAs($revokedUser)
            ->postJson('/imp-prof-policy-view/import', [
                'import_token' => $revokedTokenCommit,
                'mapping' => $authPreviewB->json('detected_mapping'),
                'profile_id' => 'policy-team-prof-1',
                'skip_invalid_rows' => false,
            ])
            ->assertForbidden();

        $fakeStore = Tabula::fakeImportProfiles();

        $this->actingAs($revokedUser)
            ->postJson('/imp-prof-policy-view/import', [
                'import_token' => $revokedTokenCommit,
                'mapping' => $authPreviewB->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])
            ->assertOk()
            ->assertJsonPath('imported', 1);

        // Revoked profile's uppercase transform & notes default were NOT applied, and stale metadata was stripped.
        $revokedOrder = Order::query()->where('order_number', 'ord-rev-2')->firstOrFail();
        $this->assertNull($revokedOrder->notes);
        $this->assertNull(Order::query()->where('order_number', 'ORD-REV-2')->first());

        $committedMeta = $previewService->readMetadata($revokedTokenCommit);
        $this->assertIsArray($committedMeta);
        foreach (['profile_id', 'match_mode', 'transforms', 'column_defaults', 'sheet_mappings'] as $staleKey) {
            $this->assertArrayNotHasKey($staleKey, $committedMeta);
        }

        Event::assertNotDispatched(ImportMappingProfileAutoMatched::class);
        Event::assertNotDispatched(ImportDryRunCompleted::class);

        // Verify recordProfileUsage was not called on the fake store.
        try {
            $fakeStore->assertProfileUsed('policy-team-prof-1', 1);
            $this->fail('Expected recordProfileUsage() not to be called when viewImportProfiles is revoked.');
        } catch (AssertionFailedError) {
            $this->addToAssertionCount(1);
        }

        Tabula::clearFakeImportProfiles();

        // 3. Direct PHP service calls (ImportPreviewService::preview, repreview, and ImportExecutor::commit) without $canViewProfiles arg.
        $makeReq = static function () use ($deniedUser): Request {
            $req = Request::create('/imp-prof-policy-view/import', 'POST');
            $req->setUserResolver(static fn (): GenericUser => $deniedUser);

            return $req;
        };

        foreach ([
            ['requestedProfileId' => 'policy-team-prof-1'],
            ['requestedTransforms' => ['order_number' => [['type' => 'uppercase']]]],
            ['requestedColumnDefaults' => ['notes' => 'override-note']],
            ['requestedSheetMappings' => ['VendorLines' => 'items']],
            ['requestedMatchMode' => 'insert_only'],
        ] as $serviceArgs) {
            try {
                $previewService->preview(...[
                    'table' => $table,
                    'config' => $config,
                    'importConfig' => $importConfig,
                    'file' => $this->makeCsvUpload("Order #,Status,Amount\nord-php-1,pending,100\n"),
                    'request' => $makeReq(),
                    ...$serviceArgs,
                ]);
                $this->fail('Expected AuthorizationException from ImportPreviewService::preview().');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $directPlain = $previewService->preview(
            table: $table,
            config: $config,
            importConfig: $importConfig,
            file: $this->makeCsvUpload("Order #,Status,Amount\nord-php-1,pending,100\n"),
            request: $makeReq(),
        );
        $this->assertPreviewOmitsAllProfileKeys($directPlain);
        $directToken = (string) $directPlain['import_token'];

        try {
            $previewService->repreview(
                table: $table,
                config: $config,
                importConfig: $importConfig,
                importToken: $directToken,
                request: $makeReq(),
                requestedMatchMode: 'insert_only',
            );
            $this->fail('Expected AuthorizationException from ImportPreviewService::repreview().');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $directRepreview = $previewService->repreview(
            table: $table,
            config: $config,
            importConfig: $importConfig,
            importToken: $directToken,
            request: $makeReq(),
        );
        $this->assertPreviewOmitsAllProfileKeys($directRepreview);

        try {
            $executor->commit(
                table: $table,
                config: $config,
                importConfig: $importConfig,
                importToken: $directToken,
                mapping: $directPlain['detected_mapping'],
                skipInvalidRows: false,
                request: $makeReq(),
                columnDefaults: ['notes' => 'override-note'],
            );
            $this->fail('Expected AuthorizationException from ImportExecutor::commit().');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $directCommit = $executor->commit(
            table: $table,
            config: $config,
            importConfig: $importConfig,
            importToken: $directToken,
            mapping: $directPlain['detected_mapping'],
            skipInvalidRows: false,
            request: $makeReq(),
        );
        $this->assertSame(200, $directCommit['http_status']);
        $this->assertSame(1, $directCommit['body']['imported']);
        $this->assertNull(Order::query()->where('order_number', 'ord-php-1')->value('notes'));

        // Tables with hasMappingProfiles() === false preserve HTTP 422 on profile_id / override inputs.
        Route::table('/imp-prof-disabled-422', ImpProfDisabledTable::class)->name('imp_prof.disabled_422');
        $this->actingAs($deniedUser)
            ->post('/imp-prof-disabled-422/import/preview', [
                'file' => $this->makeCsvUpload("Order #,Status,Amount\nord-dis-1,pending,100\n"),
                'profile_id' => 'any-id',
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_authorize_view_false_enforces_pre_lock_pre_validation_smuggling_and_preserves_mapping_slots_and_xlsx_child_imports(): void
    {
        config()->set('tabula.imports.profiles.driver', 'database');
        Route::table('/imp-prof-vf-adv', ImpProfAuthorizeViewFalseTable::class)->name('imp_prof.vf_adv');
        Route::table('/imp-prof-xlsx-vf', ImpProfXlsxViewFalseTable::class)->name('imp_prof.xlsx_vf');

        $user = new GenericUser(['id' => 111]);
        $matchingCsv = "Order #,Status,Amount\nord-adv-1,pending,250\n";

        // 1. Authorization override check runs BEFORE request validation (missing file/token -> 403, not 422)
        //    and catches query-string smuggling as well as falsy scalar/JSON-string traps.
        $this->actingAs($user)
            ->postJson('/imp-prof-vf-adv/import/preview', ['profile_id' => 'team-secret-prof-1'])
            ->assertForbidden();

        $this->actingAs($user)
            ->post('/imp-prof-vf-adv/import/preview?profile_id=team-secret-prof-1', [
                'file' => $this->makeCsvUpload($matchingCsv),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->actingAs($user)
            ->post('/imp-prof-vf-adv/import/preview?match_mode=insert_only', [
                'file' => $this->makeCsvUpload($matchingCsv),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        foreach ([
            ['profile_id' => '0'],
            ['match_mode' => '0'],
            ['transforms' => 'false'],
            ['transforms' => '0'],
            ['column_defaults' => '""'],
            ['sheet_mappings' => '123'],
        ] as $multipartTrap) {
            $this->actingAs($user)
                ->post('/imp-prof-vf-adv/import/preview', array_merge([
                    'file' => $this->makeCsvUpload($matchingCsv),
                ], $multipartTrap), ['Accept' => 'application/json'])
                ->assertForbidden();
        }

        foreach ([
            ['profile_id' => false],
            ['profile_id' => []],
            ['match_mode' => 0],
            ['transforms' => 0],
            ['column_defaults' => false],
            ['sheet_mappings' => true],
        ] as $jsonTrap) {
            $this->actingAs($user)
                ->postJson('/imp-prof-vf-adv/import/preview', array_merge([
                    'import_token' => 'nonexistent_token_still_403',
                ], $jsonTrap))
                ->assertForbidden();
        }

        // Whitespace-only scalar / padded empty JSON strings / JSON null are treated as no overrides supplied.
        $plainPreview = $this->actingAs($user)
            ->post('/imp-prof-vf-adv/import/preview', [
                'file' => $this->makeCsvUpload($matchingCsv),
                'profile_id' => '   ',
                'match_mode' => '   ',
                'transforms' => '  {}  ',
                'column_defaults' => '  []  ',
                'sheet_mappings' => '   ',
            ], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertPreviewOmitsAllProfileKeys($plainPreview->json());
        $token = (string) $plainPreview->json('import_token');

        $this->actingAs($user)
            ->postJson('/imp-prof-vf-adv/import/preview', [
                'import_token' => $token,
                'profile_id' => null,
                'match_mode' => '   ',
                'transforms' => null,
                'column_defaults' => null,
                'sheet_mappings' => null,
            ])
            ->assertOk();

        // Multipart string 'null' is excluded from 403 and fails normal JSON-map validation (422, not 403/500).
        $this->actingAs($user)
            ->post('/imp-prof-vf-adv/import/preview', [
                'file' => $this->makeCsvUpload($matchingCsv),
                'transforms' => 'null',
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        // 2. Override check runs BEFORE Cache::lock acquisition on POST /import and direct ImportExecutor::commit().
        $lock = Cache::lock("tabula:import:commit:{$token}", 10);
        $this->assertTrue($lock->get());

        try {
            $this->actingAs($user)
                ->postJson('/imp-prof-vf-adv/import', [
                    'import_token' => $token,
                    'mapping' => $plainPreview->json('detected_mapping'),
                    'profile_id' => 'team-secret-prof-1',
                    'skip_invalid_rows' => false,
                ])
                ->assertForbidden();

            $executor = $this->app->make(ImportExecutor::class);
            $table = new ImpProfAuthorizeViewFalseTable;
            $req = Request::create('/imp-prof-vf-adv/import', 'POST');
            $req->setUserResolver(static fn (): GenericUser => $user);

            try {
                $executor->commit(
                    table: $table,
                    config: $table->resolveConfig(),
                    importConfig: $table->import(),
                    importToken: $token,
                    mapping: $plainPreview->json('detected_mapping'),
                    skipInvalidRows: false,
                    request: $req,
                    transforms: ['order_number' => [['type' => 'uppercase']]],
                );
                $this->fail('Expected AuthorizationException before Cache::lock acquisition.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        } finally {
            $lock->release();
        }

        // 3. Core `mapping` + `slot_mappings` remain permitted and standard XLSX child sheet (`Rel_Items`) works
        //    without capturing unmapped `VendorLines` or leaking hidden profile `sheet_mappings`.
        $xlsxTableName = (new ImpProfXlsxViewFalseTable)->name();
        DB::table('tabula_import_mapping_profiles')->insert([
            'id' => 'hidden-xlsx-prof-1',
            'table_name' => $xlsxTableName,
            'tenant_scope' => null,
            'owner_id' => '999',
            'visibility' => 'team',
            'name' => 'Hidden XLSX Profile',
            'description' => null,
            'header_signature' => ImportMappingProfileData::computeHeaderSignature(['order_number' => 'CustOrder', 'status' => 'CustState']),
            'mapping' => json_encode(['order_number' => 'CustOrder', 'status' => 'CustState'], JSON_THROW_ON_ERROR),
            'header_aliases' => '{}',
            'slot_mappings' => json_encode(['tags' => ['TagA', 'TagB']], JSON_THROW_ON_ERROR),
            'sheet_mappings' => json_encode(['VendorLines' => 'items'], JSON_THROW_ON_ERROR),
            'transforms' => json_encode(['order_number' => [['type' => 'uppercase']]], JSON_THROW_ON_ERROR),
            'column_defaults' => '{}',
            'match_mode' => 'upsert',
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $xlsxPath = $this->createMultiSheetXlsx([
            'Orders' => [
                ['CustOrder', 'CustState', 'TagA', 'TagB'],
                ['ord-xvf-1', 'paid', 'express', 'vip'],
            ],
            'Rel_Items' => [
                ['order_number', 'sku', 'qty'],
                ['ord-xvf-1', 'STD-SKU-1', 4],
            ],
            'VendorLines' => [
                ['order_number', 'sku', 'qty'],
                ['ord-xvf-1', 'HIDDEN-SKU-9', 9],
            ],
        ]);

        try {
            $upload = new UploadedFile($xlsxPath, 'vf-workbook.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

            $xlsxPreview = $this->actingAs($user)
                ->post('/imp-prof-xlsx-vf/import/preview', [
                    'file' => $upload,
                    'mapping' => json_encode(['order_number' => 'CustOrder', 'status' => 'CustState'], JSON_THROW_ON_ERROR),
                    'slot_mappings' => json_encode(['tags' => ['TagA', 'TagB']], JSON_THROW_ON_ERROR),
                ], ['Accept' => 'application/json'])
                ->assertOk();

            $this->assertPreviewOmitsAllProfileKeys($xlsxPreview->json());
            $xlsxPreview->assertJsonPath('detected_mapping.order_number', 'CustOrder')
                ->assertJsonPath('detected_mapping.status', 'CustState')
                ->assertJsonPath('detected_slot_mappings.tags.0', 'TagA')
                ->assertJsonPath('detected_slot_mappings.tags.1', 'TagB')
                ->assertJsonPath('sample_rows.0.order_number', 'ord-xvf-1');

            $xlsxToken = (string) $xlsxPreview->json('import_token');
            $sheetsPayload = $this->app->make(ImportPreviewService::class)->readSheetsPayload($xlsxToken);
            $this->assertIsArray($sheetsPayload);
            $this->assertArrayNotHasKey('unmapped', $sheetsPayload);

            // Re-preview with core mapping/slot_mappings succeeds without profile keys.
            $xlsxRepreview = $this->actingAs($user)
                ->postJson('/imp-prof-xlsx-vf/import/preview', [
                    'import_token' => $xlsxToken,
                    'mapping' => ['order_number' => 'CustOrder', 'status' => 'CustState'],
                    'slot_mappings' => ['tags' => ['TagA', 'TagB']],
                ])
                ->assertOk();
            $this->assertPreviewOmitsAllProfileKeys($xlsxRepreview->json());

            // Non-JSON multipart commit also succeeds cleanly and ignores VendorLines.
            $this->actingAs($user)
                ->post('/imp-prof-xlsx-vf/import', [
                    'import_token' => $xlsxToken,
                    'mapping' => json_encode(['order_number' => 'CustOrder', 'status' => 'CustState'], JSON_THROW_ON_ERROR),
                    'slot_mappings' => json_encode(['tags' => ['TagA', 'TagB']], JSON_THROW_ON_ERROR),
                    'skip_invalid_rows' => false,
                ], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath('imported', 1);

            $saved = Order::query()->where('order_number', 'ord-xvf-1')->firstOrFail();
            $this->assertSame(['tags' => ['express', 'vip']], $saved->metadata);
            $this->assertSame(1, OrderItem::query()->where('order_id', $saved->id)->count());
            $this->assertSame(4, OrderItem::query()->where('order_id', $saved->id)->where('sku', 'STD-SKU-1')->value('qty'));
            $this->assertNull(OrderItem::query()->where('order_id', $saved->id)->where('sku', 'HIDDEN-SKU-9')->first());
        } finally {
            @unlink($xlsxPath);
        }
    }

    public function test_authorize_import_false_policy_precedence_queued_revocation_and_scoped_sub_table_enforcement(): void
    {
        config()->set('tabula.imports.profiles.driver', 'database');
        Gate::policy(ImpProfPolicyOrder::class, ImpProfProfilePolicy::class);

        Route::table('/imp-prof-pol-adv', ImpProfPolicyViewAuthTable::class)->name('imp_prof.pol_adv');
        Route::table('/imp-prof-pol-ov-false', ImpProfPolicyOverrideFalseTable::class)->name('imp_prof.pol_ov_false');
        Route::table('/imp-prof-pol-ov-true', ImpProfPolicyOverrideTrueTable::class)->name('imp_prof.pol_ov_true');
        Route::table('/imp-prof-dyn-view', ImpProfDynamicViewAuthTable::class)->name('imp_prof.dyn_view');
        Route::table('/imp-prof-dis-adv', ImpProfDisabledTable::class)->name('imp_prof.dis_adv');
        Route::table('/imp-prof-scoped', ImpProfScopedParentTable::class)->name('imp_prof.scoped');

        // 1. Case 1: authorizeImport() === false denies ALL import preview & commit requests unconditionally (even plain).
        $noImportUser = new GenericUser([
            'id' => 121,
            'can_import' => false,
            'can_view_profiles' => true,
            'can_manage_profiles' => true,
            'can_share_profiles' => true,
        ]);
        $this->actingAs($noImportUser)
            ->post('/imp-prof-pol-adv/import/preview', [
                'file' => $this->makeCsvUpload("Order #,Status,Amount\nord-no-imp,pending,100\n"),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->actingAs($noImportUser)
            ->postJson('/imp-prof-pol-adv/import', [
                'import_token' => 'any_token_123',
                'mapping' => ['order_number' => 'Order #'],
                'skip_invalid_rows' => false,
            ])
            ->assertForbidden();

        // 2. Policy::viewImportProfiles() === false blocks all profile CRUD routes even when manage/share return true.
        $manageDeniedViewUser = new GenericUser([
            'id' => 122,
            'can_view_profiles' => false,
            'can_manage_profiles' => true,
            'can_share_profiles' => true,
        ]);
        $this->actingAs($manageDeniedViewUser)->getJson('/imp-prof-pol-adv/import/profiles')->assertForbidden();
        $this->actingAs($manageDeniedViewUser)->postJson('/imp-prof-pol-adv/import/profiles', [
            'name' => 'Blocked Create',
            'mapping' => ['order_number' => 'Order #'],
        ])->assertForbidden();
        $this->actingAs($manageDeniedViewUser)->patchJson('/imp-prof-pol-adv/import/profiles/any_id', ['name' => 'X'])->assertForbidden();
        $this->actingAs($manageDeniedViewUser)->deleteJson('/imp-prof-pol-adv/import/profiles/any_id')->assertForbidden();

        // 3. Explicit authorizeView(false/true) precedence over Policy::viewImportProfiles(), plus closure toggle.
        $policyAllowUser = new GenericUser(['id' => 123, 'can_view_profiles' => true]);
        $policyDenyUser = new GenericUser(['id' => 124, 'can_view_profiles' => false]);

        $this->actingAs($policyAllowUser)
            ->post('/imp-prof-pol-ov-false/import/preview', [
                'file' => $this->makeCsvUpload("Order #,Status,Amount\nord-ov-1,pending,100\n"),
                'match_mode' => 'insert_only',
            ], ['Accept' => 'application/json'])
            ->assertForbidden();
        $ovFalsePlain = $this->actingAs($policyAllowUser)
            ->post('/imp-prof-pol-ov-false/import/preview', [
                'file' => $this->makeCsvUpload("Order #,Status,Amount\nord-ov-1,pending,100\n"),
            ], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertPreviewOmitsAllProfileKeys($ovFalsePlain->json());

        $ovTrueRes = $this->actingAs($policyDenyUser)
            ->post('/imp-prof-pol-ov-true/import/preview', [
                'file' => $this->makeCsvUpload("Order #,Status,Amount\nord-ov-2,pending,100\n"),
                'match_mode' => 'insert_only',
            ], ['Accept' => 'application/json'])
            ->assertOk();
        $ovTrueRes->assertJsonPath('active_match_mode', 'insert_only');

        ImpProfDynamicViewAuthTable::$allowView = false;
        $this->actingAs($policyAllowUser)
            ->post('/imp-prof-dyn-view/import/preview', [
                'file' => $this->makeCsvUpload("Order #,Status,Amount\nord-dyn-1,pending,100\n"),
                'match_mode' => 'insert_only',
            ], ['Accept' => 'application/json'])
            ->assertForbidden();
        ImpProfDynamicViewAuthTable::$allowView = true;
        $this->actingAs($policyAllowUser)
            ->post('/imp-prof-dyn-view/import/preview', [
                'file' => $this->makeCsvUpload("Order #,Status,Amount\nord-dyn-1,pending,100\n"),
                'match_mode' => 'insert_only',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('active_match_mode', 'insert_only');

        // 4. Plain CSV matching hidden preset headers (`SEPA_Ref,Pay_State,Gross_Amount`) must NOT auto-match or map headers.
        $presetHeaderRes = $this->actingAs($policyDenyUser)
            ->post('/imp-prof-pol-adv/import/preview', [
                'file' => $this->makeCsvUpload("SEPA_Ref,Pay_State,Gross_Amount\n  ord-hdr-1  ,pending,300\n"),
            ], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertPreviewOmitsAllProfileKeys($presetHeaderRes->json());
        $this->assertSame([], $presetHeaderRes->json('detected_mapping'));

        // 5. Revocation with existing DB row, custom-override-only metadata (no profile_id), XLSX unmapped sheet,
        //    match_mode fallback to Upsert, and ExecutionMode::Queued job dispatch enforcement.
        Order::create(['order_number' => 'ord-rev-upd', 'status' => 'pending', 'amount_cents' => 100]);

        $xlsxPath = $this->createMultiSheetXlsx([
            'Orders' => [
                ['Order #', 'Status', 'Amount'],
                ['ord-rev-upd', 'completed', 600],
            ],
            'VendorLines' => [
                ['order_number', 'sku', 'qty'],
                ['ord-rev-upd', 'REV-UNMAPPED-SKU', 5],
            ],
        ]);

        try {
            $authUser = new GenericUser(['id' => 125, 'can_view_profiles' => true]);
            $revokedUser = new GenericUser(['id' => 125, 'can_view_profiles' => false]);

            $tokenReprev = (string) $this->actingAs($authUser)
                ->post('/imp-prof-pol-adv/import/preview', [
                    'file' => new UploadedFile($xlsxPath, 'rev-sync.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                    'transforms' => json_encode(['order_number' => [['type' => 'uppercase']]], JSON_THROW_ON_ERROR),
                    'column_defaults' => json_encode(['notes' => 'rev-custom-note'], JSON_THROW_ON_ERROR),
                    'sheet_mappings' => json_encode(['VendorLines' => 'items'], JSON_THROW_ON_ERROR),
                    'match_mode' => 'insert_only',
                ], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath('active_match_mode', 'insert_only')
                ->assertJsonPath('sample_rows.0.order_number', 'ORD-REV-UPD')
                ->json('import_token');

            // Create second staged preview where `VendorLines` stays in `unmapped` (via profile or no direct sheet_mappings parse)
            // and metadata stores `match_mode = 'insert_only'`, `transforms`, `column_defaults`, `sheet_mappings` without profile_id.
            $previewService = $this->app->make(ImportPreviewService::class);
            $authPreviewQueued = $this->actingAs($authUser)
                ->post('/imp-prof-pol-adv/import/preview', [
                    'file' => new UploadedFile($xlsxPath, 'rev-queued.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                    'transforms' => json_encode(['order_number' => [['type' => 'uppercase']]], JSON_THROW_ON_ERROR),
                    'column_defaults' => json_encode(['notes' => 'rev-queued-note'], JSON_THROW_ON_ERROR),
                    'match_mode' => 'insert_only',
                ], ['Accept' => 'application/json'])
                ->assertOk();
            $tokenQueued = (string) $authPreviewQueued->json('import_token');

            // Inject sheet_mappings into staged metadata to simulate a previously stored profile-derived sheet remap in unmapped sheets.
            $stagedQueuedMeta = $previewService->readMetadata($tokenQueued);
            $this->assertIsArray($stagedQueuedMeta);
            $stagedQueuedMeta['sheet_mappings'] = ['VendorLines' => 'items'];
            $previewService->writeMetadata($previewService->disk(), $tokenQueued, $stagedQueuedMeta);

            // Revoke viewImportProfiles! Plain re-preview strips custom metadata and ignores transforms/defaults/sheet_mappings.
            $reprevAfterRevoke = $this->actingAs($revokedUser)
                ->postJson('/imp-prof-pol-adv/import/preview', ['import_token' => $tokenReprev])
                ->assertOk();
            $this->assertPreviewOmitsAllProfileKeys($reprevAfterRevoke->json());
            $reprevAfterRevoke->assertJsonPath('sample_rows.0.order_number', 'ord-rev-upd')
                ->assertJsonPath('sample_rows.0.notes', null);

            $cleanedMeta = $previewService->readMetadata($tokenReprev);
            $this->assertIsArray($cleanedMeta);
            foreach (['profile_id', 'match_mode', 'transforms', 'column_defaults', 'sheet_mappings'] as $k) {
                $this->assertArrayNotHasKey($k, $cleanedMeta);
            }

            // Switch table to ExecutionMode::Queued and verify override -> 403 before Queue dispatch,
            // while plain commit -> 202 dispatching ImportTableRowsJob with profileId=null & matchMode='upsert' (ignoring insert_only!).
            ImpProfPolicyViewAuthTable::$mode = ExecutionMode::Queued;
            Queue::fake();

            $this->actingAs($revokedUser)
                ->postJson('/imp-prof-pol-adv/import', [
                    'import_token' => $tokenQueued,
                    'mapping' => $authPreviewQueued->json('detected_mapping'),
                    'match_mode' => 'insert_only',
                    'skip_invalid_rows' => false,
                ])
                ->assertForbidden();
            Queue::assertNothingPushed();

            $this->actingAs($revokedUser)
                ->postJson('/imp-prof-pol-adv/import', [
                    'import_token' => $tokenQueued,
                    'mapping' => ['order_number' => 'Order #', 'status' => 'Status', 'amount_cents' => 'Amount'],
                    'transforms' => [],
                    'skip_invalid_rows' => false,
                ])
                ->assertStatus(202)
                ->assertJsonPath('mode', 'queued');

            Queue::assertPushed(ImportTableRowsJob::class, function (ImportTableRowsJob $job) use ($tokenQueued): bool {
                return $job->importId === $tokenQueued
                    && $job->profileId === null
                    && $job->matchMode === ImportMatchMode::Upsert->value;
            });

            // Execute dispatched job synchronously to confirm Upsert updates existing `ord-rev-upd`
            // (ignoring stale insert_only, uppercase transform, notes default, and VendorLines sheet remap).
            $dispatched = Queue::pushed(ImportTableRowsJob::class)->first();
            $this->assertInstanceOf(ImportTableRowsJob::class, $dispatched);
            $this->app->call([$dispatched, 'handle']);

            $this->assertSame(1, Order::query()->where('order_number', 'ord-rev-upd')->count());
            $this->assertNull(Order::query()->where('order_number', 'ORD-REV-UPD')->first());
            $updatedOrder = Order::query()->where('order_number', 'ord-rev-upd')->firstOrFail();
            $this->assertSame(600, $updatedOrder->amount_cents);
            $this->assertNull($updatedOrder->notes);
            $this->assertSame(0, OrderItem::query()->where('sku', 'REV-UNMAPPED-SKU')->count());
        } finally {
            @unlink($xlsxPath);
        }

        // 6. Direct PHP repreview() & commit() enforce 403 across ALL 5 override args;
        //    hasMappingProfiles()===false preserves 422 across Precognition preview, repreview, commit, and direct PHP calls.
        $previewService = $this->app->make(ImportPreviewService::class);
        $executor = $this->app->make(ImportExecutor::class);
        $polTable = new ImpProfPolicyViewAuthTable;
        $polConfig = $polTable->resolveConfig();
        $polImportConfig = $polTable->import();
        $this->assertNotNull($polImportConfig);

        $makePolicyReq = static function () use ($policyDenyUser): Request {
            $req = Request::create('/imp-prof-pol-adv/import', 'POST');
            $req->setUserResolver(static fn (): GenericUser => $policyDenyUser);

            return $req;
        };

        $directPlain = $previewService->preview(
            table: $polTable,
            config: $polConfig,
            importConfig: $polImportConfig,
            file: $this->makeCsvUpload("Order #,Status,Amount\nord-dir-all,pending,100\n"),
            request: $makePolicyReq(),
        );
        $directToken = (string) $directPlain['import_token'];

        foreach ([
            ['requestedProfileId' => 'policy-team-prof-1'],
            ['requestedTransforms' => ['order_number' => [['type' => 'uppercase']]]],
            ['requestedColumnDefaults' => ['notes' => 'x']],
            ['requestedSheetMappings' => ['VendorLines' => 'items']],
            ['requestedMatchMode' => 'insert_only'],
        ] as $repreviewArgs) {
            try {
                $previewService->repreview(...[
                    'table' => $polTable,
                    'config' => $polConfig,
                    'importConfig' => $polImportConfig,
                    'importToken' => $directToken,
                    'request' => $makePolicyReq(),
                    ...$repreviewArgs,
                ]);
                $this->fail('Expected AuthorizationException from direct repreview().');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([
            ['profileId' => 'policy-team-prof-1'],
            ['transforms' => ['order_number' => [['type' => 'uppercase']]]],
            ['columnDefaults' => ['notes' => 'x']],
            ['sheetMappings' => ['VendorLines' => 'items']],
            ['matchMode' => 'insert_only'],
        ] as $commitArgs) {
            try {
                $executor->commit(...[
                    'table' => $polTable,
                    'config' => $polConfig,
                    'importConfig' => $polImportConfig,
                    'importToken' => $directToken,
                    'mapping' => $directPlain['detected_mapping'],
                    'skipInvalidRows' => false,
                    'request' => $makePolicyReq(),
                    ...$commitArgs,
                ]);
                $this->fail('Expected AuthorizationException from direct commit().');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        // Explicit $canViewProfiles = false overrides an otherwise-authorized actor on direct service calls.
        $authReq = Request::create('/imp-prof-pol-adv/import', 'POST');
        $authReq->setUserResolver(static fn (): GenericUser => $policyAllowUser);
        $forcedDeniedPreview = $previewService->preview(
            table: $polTable,
            config: $polConfig,
            importConfig: $polImportConfig,
            file: $this->makeCsvUpload("Order #,Status,Amount\nord-forced-deny,pending,100\n"),
            request: $authReq,
            canViewProfiles: false,
        );
        $this->assertPreviewOmitsAllProfileKeys($forcedDeniedPreview);

        try {
            $previewService->repreview(
                table: $polTable,
                config: $polConfig,
                importConfig: $polImportConfig,
                importToken: (string) $forcedDeniedPreview['import_token'],
                request: $authReq,
                requestedProfileId: 'policy-team-prof-1',
                canViewProfiles: false,
            );
            $this->fail('Expected AuthorizationException when canViewProfiles: false on direct repreview().');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        try {
            $executor->commit(
                table: $polTable,
                config: $polConfig,
                importConfig: $polImportConfig,
                importToken: (string) $forcedDeniedPreview['import_token'],
                mapping: $forcedDeniedPreview['detected_mapping'],
                skipInvalidRows: false,
                request: $authReq,
                profileId: 'policy-team-prof-1',
                canViewProfiles: false,
            );
            $this->fail('Expected AuthorizationException when canViewProfiles: false on direct commit().');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Non-profile table 422 parity on Precognition preview & repreview.
        $disabledPreview = $this->actingAs($policyDenyUser)
            ->post('/imp-prof-dis-adv/import/preview', [
                'file' => $this->makeCsvUpload("Order #,Status,Amount\nord-dis-adv,pending,100\n"),
            ], ['Accept' => 'application/json'])
            ->assertOk();
        $disabledToken = (string) $disabledPreview->json('import_token');

        foreach ([
            ['profile_id' => 'any-id'],
            ['transforms' => ['order_number' => [['type' => 'uppercase']]]],
            ['column_defaults' => ['status' => 'pending']],
            ['sheet_mappings' => ['S' => 'items']],
            ['match_mode' => 'insert_only'],
        ] as $disOverride) {
            $multipartDis = array_map(
                static fn (mixed $v): mixed => is_array($v) ? json_encode($v, JSON_THROW_ON_ERROR) : $v,
                $disOverride,
            );
            $this->actingAs($policyDenyUser)
                ->post('/imp-prof-dis-adv/import/preview', array_merge([
                    'file' => $this->makeCsvUpload("Order #,Status,Amount\nord-dis-adv,pending,100\n"),
                ], $multipartDis), ['Accept' => 'application/json', 'Precognition' => 'true'])
                ->assertStatus(422);

            $this->actingAs($policyDenyUser)
                ->postJson('/imp-prof-dis-adv/import/preview', array_merge([
                    'import_token' => $disabledToken,
                ], $disOverride))
                ->assertStatus(422);
        }

        // Direct PHP service calls on non-profile table also preserve ValidationException (422).
        $disTable = new ImpProfDisabledTable;
        $disConfig = $disTable->resolveConfig();
        $disImportConfig = $disTable->import();
        $this->assertNotNull($disImportConfig);

        try {
            $executor->commit(
                table: $disTable,
                config: $disConfig,
                importConfig: $disImportConfig,
                importToken: $disabledToken,
                mapping: $disabledPreview->json('detected_mapping'),
                skipInvalidRows: false,
                request: $makePolicyReq(),
                profileId: 'any-id',
            );
            $this->fail('Expected ValidationException on non-profile table direct commit.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // 7. Scoped sub-table endpoints (TableSubTableController) enforce authorizeViewImportProfiles identically.
        $parentOrder = Order::create(['order_number' => 'ORD-SCOPED-1', 'status' => 'pending', 'amount_cents' => 500]);
        $parentList = $this->actingAs($policyDenyUser)->getJson('/imp-prof-scoped')->assertOk();
        $rowKey = (string) $parentList->json('data.0._key');
        $details = $this->actingAs($policyDenyUser)->getJson("/imp-prof-scoped/row/{$rowKey}/details")->assertOk();

        $details->assertJsonPath('sub_tables.items.schema.capabilities.imports', true)
            ->assertJsonPath('sub_tables.items.schema.capabilities.import_mapping_profiles', false)
            ->assertJsonPath('sub_tables.items.endpoints.import_profiles', null)
            ->assertJsonMissingPath('sub_tables.items.schema.imports.mapping_profiles');

        $scopedPreviewUrl = (string) $details->json('sub_tables.items.endpoints.import_preview');
        $scopedCommitUrl = (string) $details->json('sub_tables.items.endpoints.import');
        $scopedBaseUrl = substr($scopedPreviewUrl, 0, -strlen('/import/preview'));

        $this->actingAs($policyDenyUser)->getJson("{$scopedBaseUrl}/import/profiles")->assertForbidden();

        $this->actingAs($policyDenyUser)
            ->post($scopedPreviewUrl, [
                'file' => $this->makeCsvUpload("sku,qty\nSCOPED-SKU-1,7\n"),
                'profile_id' => 'secret-scoped-prof',
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        $scopedPreview = $this->actingAs($policyDenyUser)
            ->post($scopedPreviewUrl, [
                'file' => $this->makeCsvUpload("sku,qty\nSCOPED-SKU-1,7\n"),
            ], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertPreviewOmitsAllProfileKeys($scopedPreview->json());
        $scopedToken = (string) $scopedPreview->json('import_token');

        $this->actingAs($policyDenyUser)
            ->postJson($scopedPreviewUrl, [
                'import_token' => $scopedToken,
                'match_mode' => 'insert_only',
            ])
            ->assertForbidden();

        $scopedRepreview = $this->actingAs($policyDenyUser)
            ->postJson($scopedPreviewUrl, [
                'import_token' => $scopedToken,
            ])
            ->assertOk();
        $this->assertPreviewOmitsAllProfileKeys($scopedRepreview->json());

        $this->actingAs($policyDenyUser)
            ->postJson($scopedCommitUrl, [
                'import_token' => $scopedToken,
                'mapping' => $scopedPreview->json('detected_mapping'),
                'transforms' => ['sku' => [['type' => 'lowercase']]],
                'skip_invalid_rows' => false,
            ])
            ->assertForbidden();

        $this->actingAs($policyDenyUser)
            ->postJson($scopedCommitUrl, [
                'import_token' => $scopedToken,
                'mapping' => $scopedPreview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])
            ->assertOk()
            ->assertJsonPath('imported', 1);

        $this->assertSame(7, OrderItem::query()->where('order_id', $parentOrder->id)->where('sku', 'SCOPED-SKU-1')->value('qty'));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertPreviewOmitsAllProfileKeys(array $payload): void
    {
        foreach ([
            'active_profile_id',
            'profile_auto_matched',
            'profile_match_reason',
            'profile_match_score',
            'active_match_mode',
            'active_transforms',
            'active_column_defaults',
            'active_sheet_mappings',
            'suggested_profiles',
            'dry_run',
            'profile_warnings',
        ] as $key) {
            $this->assertArrayNotHasKey($key, $payload, "Unexpected profile/dry-run key [{$key}] in preview payload.");
        }
    }

    /**
     * @return list<string>
     */
    private function capturedProfileQueries(): array
    {
        $queries = array_map(
            static fn (array $entry): string => (string) ($entry['query'] ?? ''),
            DB::getQueryLog(),
        );

        return array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'tabula_import_mapping_profiles'),
        ));
    }

    private function makeCsvUpload(string $csvContents, string $filename = 'import.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($filename, $csvContents);
    }

    /**
     * @param  array<string, list<list<string|int|float|bool|null>>>  $sheets
     */
    private function createMultiSheetXlsx(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tabula_prof_xlsx_');
        $this->assertIsString($path);
        $xlsxPath = $path.'.xlsx';
        @unlink($path);

        $writer = new Writer;
        $writer->openToFile($xlsxPath);

        $first = true;

        foreach ($sheets as $sheetName => $rows) {
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($sheetName);
            $first = false;

            foreach ($rows as $rowValues) {
                $writer->addRow(Row::fromValues($rowValues));
            }
        }

        $writer->close();

        return $xlsxPath;
    }
}

final class ImpProfTenancy
{
    public static ?string $tenant = null;
}

final class ImpProfDisabledTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->columns([
                ImportColumn::make('order_number', 'Order #')->required(),
                ImportColumn::make('status', 'Status'),
                ImportColumn::make('amount_cents', 'Amount')->rules(['integer']),
            ]);
    }
}

final class ImpProfPresetTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            BooleanColumn::make('is_priority'),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order Number')->required(),
                ImportColumn::make('status', 'Status')->rules([Rule::in(['pending', 'completed'])]),
                ImportColumn::make('amount_cents', 'Amount'),
                ImportColumn::make('currency', 'Currency'),
                ImportColumn::make('is_priority', 'Priority')->rules(['boolean']),
                ImportColumn::make('ordered_at', 'Ordered At'),
                ImportColumn::make('metadata', 'Metadata'),
            ])
            ->presetMappingProfiles([
                ImportMappingProfilePreset::make('eu_bank', 'EU SEPA Bank CSV')
                    ->mapping([
                        'order_number' => 'SEPA_Ref',
                        'status' => 'Pay_State',
                        'amount_cents' => 'Gross_Amount',
                        'ordered_at' => 'Booking_Date',
                        'is_priority' => 'Is_VIP',
                        'metadata' => 'Tags_List',
                    ])
                    ->transforms([
                        'order_number' => [ImportTransform::trim(), ImportTransform::uppercase()],
                        'status' => [
                            ImportTransform::trim(),
                            ImportTransform::lowercase(),
                            ImportTransform::regexReplace('/[^a-z]/', ''),
                            ImportTransform::mapValues(['settled' => 'completed'], caseInsensitive: true),
                            ImportTransform::defaultIfEmpty('pending'),
                        ],
                        'amount_cents' => [ImportTransform::parseNumber(',', '.')],
                        'ordered_at' => [ImportTransform::formatDate('d/m/Y', 'Y-m-d')],
                        'is_priority' => [ImportTransform::parseBoolean(trueValues: ['oui', 'yes'], falseValues: ['non', 'no'])],
                        'metadata' => [ImportTransform::splitDelimiter('|')],
                    ])
                    ->defaults(['currency' => 'EUR']),
            ]);
    }
}

final class ImpProfPolicyOrder extends Model
{
    protected $table = 'orders';

    protected $guarded = [];
}

final class ImpProfProfilePolicy
{
    public function viewAny(mixed $user): bool
    {
        return true;
    }

    public function import(mixed $user): bool
    {
        return (bool) ($user->can_import ?? true);
    }

    public function viewImportProfiles(mixed $user): bool
    {
        return (bool) ($user->can_view_profiles ?? false);
    }

    public function manageImportProfiles(mixed $user): bool
    {
        return (bool) ($user->can_manage_profiles ?? false);
    }

    public function shareImportProfiles(mixed $user): bool
    {
        return (bool) ($user->can_share_profiles ?? false);
    }
}

final class ImpProfCrudTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->usePolicy(ImpProfProfilePolicy::class);
    }

    public function query(): Builder
    {
        return ImpProfPolicyOrder::query();
    }

    public function model(): string
    {
        return ImpProfPolicyOrder::class;
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order Number')->required(),
                ImportColumn::make('amount_cents', 'Amount'),
                ImportColumn::make('currency', 'Currency'),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()
                    ->driver('database')
                    ->allowTeamSharing()
                    ->maxProfilesPerUser(3)
                    ->maxTeamProfiles(5)
                    ->maxProfilesPerTable(20),
            );
    }
}

final class ImpProfCacheTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->columns([
                ImportColumn::make('order_number', 'Order Number')->required(),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()->driver('cache'),
            );
    }
}

final class ImpProfSecretColTable extends AbstractTable
{
    public static bool $hideSecret = false;

    public function query(): Builder
    {
        $team = $this->context()->route('profTeam');
        $teamId = $team instanceof Team ? $team->id : null;

        return Order::query()->where('team_id', $teamId);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('profTeam');
        $teamId = $team instanceof Team ? $team->id : null;

        $cols = [
            ImportColumn::make('order_number', 'Order Number')->required(),
            ImportColumn::make('status', 'Status')->rules([Rule::in(['pending', 'paid', 'completed'])]),
            ImportColumn::make('amount_cents', 'Amount')->rules(['integer']),
            ImportColumn::make('currency', 'Currency'),
        ];

        if (! self::$hideSecret) {
            $cols[] = ImportColumn::make('internal_secret', 'Secret');
        }

        return ImportConfig::make()
            ->fillScope(['team_id' => $teamId])
            ->columns($cols)
            ->mappingProfiles(
                ImportMappingProfileConfig::make()
                    ->driver('database')
                    ->allowTeamSharing()
                    ->authorizeShare(true),
            );
    }
}

final class ImpProfMatchOrdersTable extends AbstractTable
{
    public static ExecutionMode $mode = ExecutionMode::Sync;

    public static bool $allowUpsertKeys = true;

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $config = ImportConfig::make()
            ->mode(self::$mode)
            ->chunkSize(2)
            ->columns([
                ImportColumn::make('order_number', 'order_number')->required(),
                ImportColumn::make('status', 'status')->required()->rules([Rule::in(['pending', 'completed'])]),
                ImportColumn::make('amount_cents', 'amount_cents')->rules(['integer']),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()->driver('database'),
            );

        if (self::$allowUpsertKeys) {
            $config->upsertBy(['order_number']);
        }

        return $config;
    }
}

final class ImpProfXlsxTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(true);
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->multiSelectMode(XlsxMultiSelectMode::Slots)
            ->columns([
                ImportColumn::make('order_number', 'Order Number')->required(),
                ImportColumn::make('status', 'Status')->rules([Rule::in(['pending', 'paid'])]),
                ImportColumn::make('tags', 'Tags')
                    ->slots(minSlots: 2)
                    ->jsonPath('metadata.tags'),
                ImportColumn::make('flags', 'Flags')
                    ->matrix(sheetName: 'Rel_Flags', checkedValue: 'YES', parentKeyColumn: 'order_number')
                    ->lookupOptions(['expedite', 'fragile'])
                    ->jsonPath('metadata.flags'),
            ])
            ->childSheets([
                XlsxChildSheet::make('items', 'items')
                    ->parentKey('order_number')
                    ->columns([
                        XlsxChildColumn::make('sku', 'SKU')->required(),
                        XlsxChildColumn::make('qty', 'Qty')->rules(['integer']),
                    ]),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()
                    ->driver('database')
                    ->allowTeamSharing()
                    ->authorizeShare(true),
            );
    }
}

final class ImpProfRestrictedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Ref')->required(),
                ImportColumn::make('status', 'State'),
                ImportColumn::make('currency', 'Currency'),
            ])
            ->presetMappingProfiles([
                ImportMappingProfilePreset::make('locked_vendor', 'Locked Vendor Preset')
                    ->mapping([
                        'order_number' => 'Ref',
                        'status' => 'State',
                    ])
                    ->transforms([
                        'order_number' => [ImportTransform::trim(), ImportTransform::uppercase()],
                    ])
                    ->defaults(['currency' => 'EUR'])
                    ->matchMode(ImportMatchMode::Upsert),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()
                    ->driver('null')
                    ->allowCustomTransforms(false)
                    ->allowDefaultValues(false)
                    ->allowMatchModeOverride(false),
            );
    }
}

final class ImpProfCompositeDryRunTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->upsertBy(['customer_id', 'order_number'])
            ->columns([
                ImportColumn::make('ext_ref', 'ext_ref')->targetAttribute('order_number')->required(),
                ImportColumn::make('customer', 'customer')->required()->belongsTo(
                    Customer::class,
                    lookupColumn: 'email',
                    createIfMissing: true,
                    createDefaults: static fn (mixed $email): array => ['name' => (string) $email],
                ),
                ImportColumn::make('status', 'status')->rules([Rule::in(['pending', 'completed'])]),
                ImportColumn::make('amount_cents', 'amount_cents')->rules(['integer']),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()->driver('null'),
            );
    }
}

final class ImpProfAuthorizeViewFalseTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order #')->required(),
                ImportColumn::make('status', 'Status')->rules([Rule::in(['pending', 'completed'])]),
                ImportColumn::make('amount_cents', 'Amount')->rules(['integer']),
                ImportColumn::make('notes', 'Notes'),
            ])
            ->childSheets([
                XlsxChildSheet::make('items', 'items')
                    ->parentKey('order_number')
                    ->columns([
                        XlsxChildColumn::make('sku', 'SKU')->required(),
                    ]),
            ])
            ->presetMappingProfiles([
                ImportMappingProfilePreset::make('secret_preset', 'Secret Preset')
                    ->mapping(['order_number' => 'Order #'])
                    ->transforms(['order_number' => [ImportTransform::uppercase()]])
                    ->defaults(['notes' => 'preset-note']),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()
                    ->driver('database')
                    ->allowTeamSharing()
                    ->authorizeView(false),
            );
    }
}

final class ImpProfPolicyViewAuthTable extends AbstractTable
{
    public static ExecutionMode $mode = ExecutionMode::Sync;

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(ImpProfProfilePolicy::class);
    }

    public function query(): Builder
    {
        return ImpProfPolicyOrder::query();
    }

    public function model(): string
    {
        return ImpProfPolicyOrder::class;
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->mode(self::$mode)
            ->formats(['csv', 'xlsx'])
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order #')->required(),
                ImportColumn::make('status', 'Status')->rules([Rule::in(['pending', 'completed'])]),
                ImportColumn::make('amount_cents', 'Amount')->rules(['integer']),
                ImportColumn::make('notes', 'Notes'),
            ])
            ->childSheets([
                XlsxChildSheet::make('items', 'items')
                    ->parentKey('order_number')
                    ->columns([
                        XlsxChildColumn::make('sku', 'SKU')->required(),
                    ]),
            ])
            ->presetMappingProfiles([
                ImportMappingProfilePreset::make('policy_preset', 'Policy Preset')
                    ->mapping([
                        'order_number' => 'SEPA_Ref',
                        'status' => 'Pay_State',
                        'amount_cents' => 'Gross_Amount',
                    ])
                    ->transforms([
                        'order_number' => [ImportTransform::trim(), ImportTransform::uppercase()],
                    ])
                    ->defaults(['notes' => 'preset-note']),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()
                    ->driver('database')
                    ->allowTeamSharing(),
            );
    }
}

final class ImpProfXlsxViewFalseTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->multiSelectMode(XlsxMultiSelectMode::Slots)
            ->columns([
                ImportColumn::make('order_number', 'Order #')->required(),
                ImportColumn::make('status', 'Status')->rules([Rule::in(['pending', 'paid', 'completed'])]),
                ImportColumn::make('tags', 'Tags')->slots(minSlots: 2)->jsonPath('metadata.tags'),
            ])
            ->childSheets([
                XlsxChildSheet::make('items', 'items')
                    ->parentKey('order_number')
                    ->columns([
                        XlsxChildColumn::make('sku', 'SKU')->required(),
                        XlsxChildColumn::make('qty', 'Qty')->rules(['integer']),
                    ]),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()
                    ->driver('database')
                    ->allowTeamSharing()
                    ->authorizeView(false),
            );
    }
}

final class ImpProfPolicyOverrideFalseTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->usePolicy(ImpProfProfilePolicy::class);
    }

    public function query(): Builder
    {
        return ImpProfPolicyOrder::query();
    }

    public function model(): string
    {
        return ImpProfPolicyOrder::class;
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order #')->required(),
                ImportColumn::make('status', 'Status'),
                ImportColumn::make('amount_cents', 'Amount'),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()
                    ->driver('database')
                    ->authorizeView(false),
            );
    }
}

final class ImpProfPolicyOverrideTrueTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->usePolicy(ImpProfProfilePolicy::class);
    }

    public function query(): Builder
    {
        return ImpProfPolicyOrder::query();
    }

    public function model(): string
    {
        return ImpProfPolicyOrder::class;
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order #')->required(),
                ImportColumn::make('status', 'Status'),
                ImportColumn::make('amount_cents', 'Amount'),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()
                    ->driver('database')
                    ->authorizeView(true),
            );
    }
}

final class ImpProfDynamicViewAuthTable extends AbstractTable
{
    public static bool $allowView = false;

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order #')->required(),
                ImportColumn::make('status', 'Status'),
                ImportColumn::make('amount_cents', 'Amount'),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()
                    ->driver('database')
                    ->authorizeView(static fn (Request $request): bool => self::$allowView),
            );
    }
}

final class ImpProfScopedParentTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->where('order_number', 'ORD-SCOPED-1');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function rowComponent(): ExpandableRow
    {
        return ExpandableRow::make()
            ->detail(static function (RowDetail $detail, Order $order): void {
                $detail
                    ->heading("Order {$order->order_number}")
                    ->subTable('items', ImpProfScopedDenyItemsTable::class, static function (ImpProfScopedDenyItemsTable $sub, Order $parent): void {
                        $sub->forOrderId($parent->id);
                    });
            });
    }
}

final class ImpProfScopedDenyItemsTable extends AbstractTable
{
    private ?int $orderId = null;

    public function forOrderId(int $orderId): static
    {
        $this->orderId = $orderId;

        return $this;
    }

    public function query(): Builder
    {
        $orderId = $this->orderId;

        return OrderItem::query()->when($orderId !== null, static fn (Builder $q) => $q->where('order_id', $orderId));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            TextColumn::make('qty'),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->fillScope(['order_id' => $this->orderId])
            ->columns([
                ImportColumn::make('sku', 'sku')->required(),
                ImportColumn::make('qty', 'qty')->rules(['integer']),
            ])
            ->mappingProfiles(
                ImportMappingProfileConfig::make()
                    ->driver('database')
                    ->authorizeView(false),
            );
    }
}
