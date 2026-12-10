<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\BulkAction;
use Tabula\Actions\Merge\MergeConflict;
use Tabula\Actions\Merge\MergeField;
use Tabula\Actions\Merge\MergeFieldStrategy;
use Tabula\Actions\Merge\MergeMasterStrategy;
use Tabula\Actions\Merge\MergeRecordsExecutor;
use Tabula\Actions\Merge\MergeRelationImpact;
use Tabula\Actions\Merge\MergeTokenCodec;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalStage;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class MergeRecordsPreviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        $this->createMergeTestTables();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        MergePreviewTestPolicyState::reset();

        parent::tearDown();
    }

    public function test_opt_in_zero_overhead_action_group_and_public_embed_hardening(): void
    {
        $c1 = Customer::create(['name' => 'Alpha Co', 'email' => 'alpha@example.com', 'country' => 'US']);
        $c2 = Customer::create(['name' => 'Beta Co', 'email' => 'beta@example.com', 'country' => 'US']);

        Route::table('/mrg-baseline', BaselineNoMergeTable::class)->name('mrg.baseline');
        Route::table('/mrg-grouped', GroupedMergeTable::class)->name('mrg.grouped');

        // Clear any prior resolution to assert lazy instantiation strictly on unused tables
        $baselineRes = $this->getJson('/mrg-baseline')->assertOk();
        $baselineRes->assertJsonPath('schema.capabilities.record_merge', false);
        $this->assertFalse($this->app->resolved(MergeRecordsExecutor::class));
        $this->assertFalse($this->app->resolved(MergeTokenCodec::class));

        // Previewing a normal bulk action on a non-merge table behaves identically (dry_run_not_enabled)
        $baselineKeys = array_column($baselineRes->json('data'), '_key');
        $this->postJson('/mrg-baseline/action/preview', [
            'scope' => 'bulk',
            'action' => 'ping',
            'keys' => $baselineKeys,
        ])->assertStatus(422)->assertJsonPath('code', 'dry_run_not_enabled');
        $this->assertFalse($this->app->resolved(MergeRecordsExecutor::class));

        // Grouped MergeRecordsAction exposes capabilities.record_merge = true + ActionSchema fields
        $groupedRes = $this->getJson('/mrg-grouped')->assertOk();
        $groupedRes->assertJsonPath('schema.capabilities.record_merge', true);

        $groupSchema = $groupedRes->json('schema.bulk_actions.0');
        $this->assertSame('group', $groupSchema['type']);
        $mergeActionSchema = $groupSchema['actions'][0];
        $this->assertSame('merge_records', $mergeActionSchema['key']);
        $this->assertSame('git-merge', $mergeActionSchema['icon']);
        $this->assertSame('modal', $mergeActionSchema['type']);
        $this->assertSame('tabula:merge-records', $mergeActionSchema['modal']['component']);
        $this->assertSame('2xl', $mergeActionSchema['modal']['drawer_width']);
        $this->assertSame(2, $mergeActionSchema['min_rows']);
        $this->assertSame(5, $mergeActionSchema['max_rows']);
        $this->assertSame(5, $mergeActionSchema['max_records']);
        $this->assertTrue($mergeActionSchema['merge_config']['differences_only_default']);

        // Public embed stripping removes bulk_actions, nulls endpoints, and forces record_merge = false
        $groupedTable = $this->app->make(GroupedMergeTable::class);
        $stripped = $this->app->make(TablePayloadSerializer::class)->stripPayloadForEmbed(
            $groupedRes->json(),
            $groupedTable,
            $groupedTable->resolveConfig(),
            Request::create('/mrg-grouped'),
            '/mrg-grouped/embed',
        );

        $this->assertSame([], $stripped['schema']['bulk_actions']);
        $this->assertFalse($stripped['schema']['capabilities']['record_merge']);
    }

    public function test_bounds_select_all_matching_key_scope_and_tenant_isolation(): void
    {
        $userA = new GenericUser(['id' => 10, 'name' => 'Operator A']);
        $userB = new GenericUser(['id' => 20, 'name' => 'Operator B']);
        $this->actingAs($userA);

        $a1 = MergeAccount::create(['tenant_id' => 1, 'name' => 'Acme 1', 'email' => 'a1@test.com']);
        $a2 = MergeAccount::create(['tenant_id' => 1, 'name' => 'Acme 2', 'email' => 'a2@test.com']);
        $a3 = MergeAccount::create(['tenant_id' => 1, 'name' => 'Acme 3', 'email' => 'a3@test.com']);
        $a4 = MergeAccount::create(['tenant_id' => 1, 'name' => 'Acme 4', 'email' => 'a4@test.com']);
        $otherTenant = MergeAccount::create(['tenant_id' => 2, 'name' => 'Secret Tenant 2', 'email' => 't2@test.com']);

        MergePreviewTestPolicyState::$activeTenantId = 1;
        Route::table('/mrg-accounts', MergeAccountPreviewTable::class)->name('mrg.accounts');

        $list = $this->getJson('/mrg-accounts')->assertOk()->json('data');
        $keys = array_column($list, '_key');

        // select_all_matching = true -> 422
        $this->postJson('/mrg-accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_accounts',
            'select_all_matching' => true,
            'keys' => [$keys[0], $keys[1]],
        ])->assertStatus(422)->assertJsonValidationErrors(['select_all_matching']);

        // < min_rows (1 row) -> 422
        $this->postJson('/mrg-accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_accounts',
            'keys' => [$keys[0]],
        ])->assertStatus(422)->assertJsonValidationErrors(['keys']);

        // Duplicate identical key cannot satisfy min_rows=2 -> 422
        $this->postJson('/mrg-accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_accounts',
            'keys' => [$keys[0], $keys[0]],
        ])->assertStatus(422)->assertJsonValidationErrors(['keys']);

        // > max_rows (4 rows when max_rows=3) -> 422
        $this->postJson('/mrg-accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_accounts',
            'keys' => $keys,
        ])->assertStatus(422)->assertJsonValidationErrors(['keys']);

        // Forged / tampered row key -> 403
        $this->postJson('/mrg-accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_accounts',
            'keys' => [$keys[0], 'tb1_tampered_invalid_key'],
        ])->assertStatus(403);

        // When bind_row_keys_to_user=true, key encoded for Operator B cannot be replayed by Operator A -> 403
        config()->set('tabula.security.bind_row_keys_to_user', true);
        $this->actingAs($userA);
        $listBoundA = $this->getJson('/mrg-accounts')->assertOk()->json('data');
        $boundKeysA = array_column($listBoundA, '_key');

        $this->actingAs($userB);
        $listB = $this->getJson('/mrg-accounts')->assertOk()->json('data');
        $userBKey = $listB[1]['_key'];

        $this->actingAs($userA);
        $this->postJson('/mrg-accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_accounts',
            'keys' => [$boundKeysA[0], $userBKey],
        ])->assertStatus(403);

        // Out-of-tenant key minted manually for same user -> 404 (not in $table->query())
        $encoderManager = $this->app->make(RowKeyEncoderManager::class);
        $table = $this->app->make(MergeAccountPreviewTable::class);
        $reqA = Request::create('/');
        $reqA->setUserResolver(static fn (): GenericUser => $userA);
        $outOfTenantKey = $encoderManager->encoder($table->resolveConfig()->getRowKeyEncoder())->encode(
            $otherTenant->id,
            $encoderManager->tableScope($table),
            $encoderManager->routeScope($table),
            $encoderManager->actorScope($reqA),
        );

        $this->postJson('/mrg-accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_accounts',
            'keys' => [$boundKeysA[0], $outOfTenantKey],
        ])->assertStatus(404);
    }

    public function test_allowlist_hidden_masked_and_prototype_pollution_protection(): void
    {
        $user = new GenericUser(['id' => 1, 'name' => 'Operator']);
        $this->actingAs($user);

        MergeAccount::create([
            'tenant_id' => 1,
            'name' => 'Acme Corp',
            'email' => 'invalid-email',
            'secret_note' => 'TOP-SECRET-VALUE',
            'ssn' => '123-45-6789',
            'tax_id_masked_only' => '999-88-7777',
            'internal_flag' => 'admin_only',
            'phone' => '555-0100',
        ]);
        MergeAccount::create([
            'tenant_id' => 1,
            'name' => 'Acme LLC',
            'email' => 'ap@acme.test',
            'secret_note' => 'SECOND-SECRET',
            'ssn' => '987-65-4321',
            'tax_id_masked_only' => '111-22-3333',
            'internal_flag' => 'flagged',
            'phone' => '555-0199',
        ]);

        MergePreviewTestPolicyState::$activeTenantId = 1;
        MergePreviewTestPolicyState::$allowMaskedField = true;
        Route::table('/mrg-sensitive', SensitiveMergeAccountsTable::class)->name('mrg.sensitive');

        $list = $this->getJson('/mrg-sensitive')->assertOk()->json('data');
        $k1 = $list[0]['_key'];
        $k2 = $list[1]['_key'];

        // Preview excludes: hidden column (`secret_note`), masked column without allowMasked (`internal_flag`),
        // masked column WITH allowMasked ONLY without authorize (`tax_id_masked_only`).
        // Includes: `name`, `email`, `ssn` (both allowMasked + passing authorize), and masks `ssn` values!
        $res = $this->postJson('/mrg-sensitive/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_accounts',
            'keys' => [$k1, $k2],
        ])->assertOk();

        $fieldsByKey = collect($res->json('fields'))->keyBy('key');
        $this->assertArrayHasKey('name', $fieldsByKey);
        $this->assertArrayHasKey('email', $fieldsByKey);
        $this->assertArrayHasKey('ssn', $fieldsByKey);
        $this->assertArrayNotHasKey('secret_note', $fieldsByKey);
        $this->assertArrayNotHasKey('internal_flag', $fieldsByKey);
        $this->assertArrayNotHasKey('tax_id_masked_only', $fieldsByKey);
        $this->assertArrayNotHasKey('phone', $fieldsByKey);

        // Zero raw secret leak for MaskedTextCell column `ssn` in preview
        $rawBody = $res->getContent();
        $this->assertStringNotContainsString('123-45-6789', (string) $rawBody);
        $this->assertStringNotContainsString('987-65-4321', (string) $rawBody);
        $this->assertStringNotContainsString('TOP-SECRET-VALUE', (string) $rawBody);
        $this->assertStringContainsString('6789', (string) $fieldsByKey['ssn']['resolved_display']);
        $this->assertStringStartsWith('•••••', (string) $fieldsByKey['ssn']['resolved_display']);

        // Record #1 has 'invalid-email' which violates rules(['required', 'email']), so preview captures inline error & sets can_commit = false
        $this->assertNotEmpty($fieldsByKey['email']['validation_errors']);
        $this->assertFalse($res->json('can_commit'));

        // Picking Record #2's valid email clears validation error and sets can_commit = true
        $validRes = $this->postJson('/mrg-sensitive/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_accounts',
            'keys' => [$k1, $k2],
            'field_choices' => [
                'email' => ['source' => 'row', 'row_key' => $k2],
            ],
        ])->assertOk();
        $validFields = collect($validRes->json('fields'))->keyBy('key');
        $this->assertSame([], $validFields['email']['validation_errors']);
        $this->assertTrue($validRes->json('can_commit'));

        // Custom input rejected on field without allowCustomInput
        $this->postJson('/mrg-sensitive/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_accounts',
            'keys' => [$k1, $k2],
            'field_choices' => [
                'name' => ['source' => 'custom', 'value' => 'Override'],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['field_choices.name']);

        // Non-allowlisted attribute rejected with 422
        $this->postJson('/mrg-sensitive/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_accounts',
            'keys' => [$k1, $k2],
            'field_choices' => [
                'is_admin' => ['source' => 'custom', 'value' => true],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['field_choices.is_admin']);

        // Prototype-pollution keys rejected with 422
        foreach (['__proto__', 'constructor', 'prototype'] as $protoKey) {
            $this->postJson('/mrg-sensitive/action/preview', [
                'scope' => 'bulk',
                'action' => 'merge_accounts',
                'keys' => [$k1, $k2],
                'field_choices' => [$protoKey => ['source' => 'strategy']],
            ])->assertStatus(422)->assertJsonValidationErrors(["field_choices.{$protoKey}"]);
        }

        // If MergeField::authorize fails on even one row, `ssn` is excluded
        MergePreviewTestPolicyState::$allowMaskedField = false;
        $deniedSsnRes = $this->postJson('/mrg-sensitive/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_accounts',
            'keys' => [$k1, $k2],
        ])->assertOk();
        $deniedFields = collect($deniedSsnRes->json('fields'))->keyBy('key');
        $this->assertArrayNotHasKey('ssn', $deniedFields);
    }

    public function test_master_strategies_batched_relation_impacts_conflicts_and_row_locks(): void
    {
        $alice = new GenericUser(['id' => 1, 'name' => 'Alice']);
        $bob = new GenericUser(['id' => 2, 'name' => 'Bob']);
        $this->actingAs($alice);

        $olderSparse = MergeAccount::create([
            'tenant_id' => 1,
            'name' => 'Old Sparse',
            'email' => null,
            'phone' => null,
            'created_at' => CarbonImmutable::parse('2025-01-01T00:00:00Z'),
        ]);
        $newerFull = MergeAccount::create([
            'tenant_id' => 1,
            'name' => 'New Complete',
            'email' => 'full@acme.test',
            'phone' => '555-1234',
            'credit_limit' => 25000,
            'tags' => ['vip', 'wholesale'],
            'created_at' => CarbonImmutable::parse('2026-06-01T00:00:00Z'),
        ]);
        $newestMid = MergeAccount::create([
            'tenant_id' => 1,
            'name' => 'Newest Mid',
            'email' => 'mid@acme.test',
            'phone' => null,
            'credit_limit' => 75000,
            'tags' => ['wholesale', 'emea'],
            'created_at' => CarbonImmutable::parse('2026-10-01T00:00:00Z'),
        ]);

        // Seed child relations on duplicates + master:
        // Orders (HasMany): 2 on $newerFull, 1 on $newestMid
        MergeOrder::create(['account_id' => $newerFull->id, 'total_cents' => 1000]);
        MergeOrder::create(['account_id' => $newerFull->id, 'total_cents' => 2000]);
        MergeOrder::create(['account_id' => $newestMid->id, 'total_cents' => 3000]);

        // MorphNotes (MorphMany): 1 on $newerFull
        MergeNote::create(['noteable_type' => MergeAccount::class, 'noteable_id' => $newerFull->id, 'body' => 'VIP note']);

        // Profiles (HasOne): BOTH $olderSparse and $newerFull own profiles -> HasOne conflict!
        MergeProfile::create(['account_id' => $olderSparse->id, 'website' => 'https://old.test']);
        MergeProfile::create(['account_id' => $newerFull->id, 'website' => 'https://new.test']);

        // Segments (BelongsToMany): seg1 on $olderSparse + $newerFull (overlap), seg2 on $newerFull, seg3 on $newestMid
        $seg1 = MergeSegment::create(['slug' => 'seg-1']);
        $seg2 = MergeSegment::create(['slug' => 'seg-2']);
        $seg3 = MergeSegment::create(['slug' => 'seg-3']);
        DB::table('merge_account_segment')->insert([
            ['account_id' => $olderSparse->id, 'segment_id' => $seg1->id, 'role' => 'primary'],
            ['account_id' => $newerFull->id, 'segment_id' => $seg1->id, 'role' => 'dup'],
            ['account_id' => $newerFull->id, 'segment_id' => $seg2->id, 'role' => 'beta'],
            ['account_id' => $newestMid->id, 'segment_id' => $seg3->id, 'role' => 'gamma'],
        ]);

        MergePreviewTestPolicyState::$activeTenantId = 1;
        MergePreviewTestPolicyState::$masterStrategy = MergeMasterStrategy::MostComplete;
        Route::table('/mrg-rich', RichRelationsMergeTable::class)->name('mrg.rich');

        $rows = $this->getJson('/mrg-rich')->assertOk()->json('data');
        $kOld = $rows[0]['_key'];
        $kFull = $rows[1]['_key'];
        $kMid = $rows[2]['_key'];

        // Verify batched relation impact query count (no N+1 across 3 accounts):
        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->postJson('/mrg-rich/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_rich',
            'keys' => [$kOld, $kFull, $kMid],
            'master_key' => $kOld, // Override master to test HasOne + BelongsToMany overlap with $olderSparse as master
        ])->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $orderQueries = array_filter($queries, static fn (array $q): bool => str_contains((string) $q['query'], 'merge_orders'));
        $noteQueries = array_filter($queries, static fn (array $q): bool => str_contains((string) $q['query'], 'merge_notes'));
        $this->assertCount(1, $orderQueries, 'Expected 1 grouped query for HasMany orders.');
        $this->assertCount(1, $noteQueries, 'Expected 1 grouped query for MorphMany notes.');

        // MostComplete picks $newerFull (even though $kOld was selected first and overridden as master_key)
        $res->assertJsonPath('recommended_master_key', $kFull)
            ->assertJsonPath('master_key', $kOld)
            ->assertJsonPath('requires_approval', true)
            ->assertJsonPath('approval_chain.key', 'merge_high_value')
            ->assertJsonPath('approval_chain.maker_checker', true)
            ->assertJsonPath('can_commit', false);

        $impacts = collect($res->json('relation_impacts'))->keyBy('relation');
        $this->assertSame(3, $impacts['orders']['count']);
        $this->assertSame(2, $impacts['orders']['counts_by_row'][$kFull]);
        $this->assertSame(1, $impacts['orders']['counts_by_row'][$kMid]);
        $this->assertSame(1, $impacts['notes']['count']);
        $this->assertSame(2, $impacts['segments']['count']); // seg2 + seg3
        $this->assertSame(1, $impacts['segments']['overlap_count']); // seg1 overlap

        $conflicts = collect($res->json('conflicts'))->keyBy('code');
        $this->assertSame('blocker', $conflicts['has_one_conflict']['severity']);
        $this->assertSame('warning', $conflicts['credit_notice']['severity']);

        // Switch strategy test: FirstSelected, Newest, Oldest, Closure
        foreach ([
            ['strategy' => MergeMasterStrategy::Oldest, 'expected' => $kOld],
            ['strategy' => MergeMasterStrategy::Newest, 'expected' => $kMid],
            ['strategy' => MergeMasterStrategy::FirstSelected, 'expected' => $kMid],
            ['strategy' => static fn (EloquentCollection $recs): Model => $recs->last(), 'expected' => $kFull],
        ] as $case) {
            MergePreviewTestPolicyState::$masterStrategy = $case['strategy'];
            $check = $this->postJson('/mrg-rich/action/preview', [
                'scope' => 'bulk',
                'action' => 'merge_rich',
                'keys' => [$kMid, $kOld, $kFull],
            ])->assertOk();
            $check->assertJsonPath('recommended_master_key', $case['expected']);
        }

        // Pivot conflict 'fail' + foreign RowLockManager lock reporting
        MergePreviewTestPolicyState::$masterStrategy = MergeMasterStrategy::Oldest;
        MergePreviewTestPolicyState::$pivotMode = 'fail';
        $richTableName = $this->app->make(RichRelationsMergeTable::class)->name();
        $lockManager = $this->app->make(RowLockManager::class);
        $bobRequest = Request::create('/');
        $bobRequest->setUserResolver(static fn (): GenericUser => $bob);
        $lockManager->acquire($richTableName, $newerFull->id, $bobRequest, ttlSeconds: 60, blockOtherEditors: true);

        $lockedPreview = $this->postJson('/mrg-rich/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_rich',
            'keys' => [$kOld, $kFull],
        ])->assertOk();

        $lockedPreview->assertJsonPath('can_commit', false)
            ->assertJsonPath('locks.0.row_key', $kFull)
            ->assertJsonPath('locks.0.locked_by.name', 'Bob');

        $conflictCodes = array_column($lockedPreview->json('conflicts'), 'code');
        $this->assertContains('pivot_conflict', $conflictCodes);
        $this->assertContains('has_one_conflict', $conflictCodes);
    }

    public function test_policy_enforcement_prevents_merging_non_deletable_record_as_duplicate(): void
    {
        $user = new GenericUser(['id' => 1, 'name' => 'Editor']);
        $this->actingAs($user);

        // Model #1 is protected (can update, CANNOT delete); Model #2 allows both update & delete.
        $protected = MergeAccount::create(['tenant_id' => 1, 'name' => 'Protected Corp', 'protected' => true]);
        $disposable = MergeAccount::create(['tenant_id' => 1, 'name' => 'Disposable Corp', 'protected' => false]);

        Gate::policy(MergeAccount::class, MergeAccountTestPolicy::class);
        MergePreviewTestPolicyState::$activeTenantId = 1;
        Route::table('/mrg-policy', PolicyMergeAccountsTable::class)->name('mrg.policy');

        $rows = $this->getJson('/mrg-policy')->assertOk()->json('data');
        $kProtected = $rows[0]['_key'];
        $kDisposable = $rows[1]['_key'];

        // Choosing $protected as master and $disposable as duplicate -> ALLOWED (update master + delete dup)
        $this->postJson('/mrg-policy/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$kProtected, $kDisposable],
            'master_key' => $kProtected,
        ])->assertOk();

        // Attempting to flip $disposable as master and $protected as duplicate -> 403 Forbidden (cannot delete protected!)
        $this->postJson('/mrg-policy/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$kProtected, $kDisposable],
            'master_key' => $kDisposable,
        ])->assertStatus(403);
    }

    public function test_column_sensitive_dlp_protection_order_independence_and_display_labels(): void
    {
        $user = new GenericUser(['id' => 1, 'name' => 'Operator']);
        $this->actingAs($user);

        $a1 = MergeAccount::create([
            'tenant_id' => 1,
            'name' => 'Acme Alpha',
            'email' => 'alice-secret@acme.test',
            'secret_note' => 'SECRET-ALPHA',
            'ssn' => '123-45-6789',
            'tax_id_masked_only' => '999-88-7777',
            'tags' => ['tier' => 'gold-secret'],
        ]);
        $a2 = MergeAccount::create([
            'tenant_id' => 1,
            'name' => 'Acme Beta',
            'email' => null,
            'secret_note' => 'SECRET-BETA',
            'ssn' => '987-65-4321',
            'tax_id_masked_only' => '111-22-3333',
            'tags' => ['tier' => 'platinum-secret'],
        ]);

        MergePreviewTestPolicyState::$activeTenantId = 1;
        MergePreviewTestPolicyState::$allowMaskedField = true;

        Route::table('/mrg-dlp-a', SensitiveDlpOrderATable::class)->name('mrg.dlp.a');
        Route::table('/mrg-dlp-b', SensitiveDlpOrderBTable::class)->name('mrg.dlp.b');
        Route::table('/mrg-dlp-fallback', SensitiveDlpOnlyFallbackTable::class)->name('mrg.dlp.fallback');

        // 1. sensitive(true) BEFORE plain alias column on same attribute + display_label skip + JSON path sensitive
        $listA = $this->getJson('/mrg-dlp-a')->assertOk()->json('data');
        $kA1 = $listA[0]['_key'];
        $kA2 = $listA[1]['_key'];

        $resA = $this->postJson('/mrg-dlp-a/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_dlp',
            'keys' => [$kA1, $kA2],
        ])->assertOk();

        $fieldsA = collect($resA->json('fields'))->keyBy('key');
        $this->assertArrayHasKey('name', $fieldsA);
        $this->assertArrayHasKey('secret_note', $fieldsA);
        $this->assertArrayHasKey('email', $fieldsA);
        $this->assertArrayNotHasKey('ssn', $fieldsA);
        $this->assertArrayNotHasKey('ssn_plain_alias', $fieldsA);
        $this->assertArrayNotHasKey('tax_id_masked_only', $fieldsA);
        $this->assertArrayNotHasKey('tier', $fieldsA);

        // Non-MaskedTextCell sensitive columns emit '[REDACTED]' for non-empty and null/'' for empty, never plaintext
        $rawBodyA = (string) $resA->getContent();
        $this->assertStringNotContainsString('123-45-6789', $rawBodyA);
        $this->assertStringNotContainsString('987-65-4321', $rawBodyA);
        $this->assertStringNotContainsString('SECRET-ALPHA', $rawBodyA);
        $this->assertStringNotContainsString('SECRET-BETA', $rawBodyA);
        $this->assertStringNotContainsString('alice-secret@acme.test', $rawBodyA);
        $this->assertStringNotContainsString('999-88-7777', $rawBodyA);
        $this->assertStringNotContainsString('gold-secret', $rawBodyA);

        $this->assertSame('[REDACTED]', $fieldsA['secret_note']['values_by_row'][$kA1]['raw']);
        $this->assertSame('[REDACTED]', $fieldsA['secret_note']['values_by_row'][$kA1]['display']);
        $this->assertFalse($fieldsA['secret_note']['values_by_row'][$kA1]['is_empty']);
        $this->assertSame('[REDACTED]', $fieldsA['secret_note']['resolved_value']);
        $this->assertSame('[REDACTED]', $fieldsA['secret_note']['resolved_display']);

        $this->assertSame('[REDACTED]', $fieldsA['email']['values_by_row'][$kA1]['raw']);
        $this->assertSame('[REDACTED]', $fieldsA['email']['values_by_row'][$kA1]['display']);
        $this->assertNull($fieldsA['email']['values_by_row'][$kA2]['raw']);
        $this->assertSame('', $fieldsA['email']['values_by_row'][$kA2]['display']);
        $this->assertTrue($fieldsA['email']['values_by_row'][$kA2]['is_empty']);

        // Picking empty sensitive row yields null / '' resolved_value & resolved_display
        $emptyPickRes = $this->postJson('/mrg-dlp-a/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_dlp',
            'keys' => [$kA1, $kA2],
            'field_choices' => [
                'email' => ['source' => 'row', 'row_key' => $kA2],
            ],
        ])->assertOk();
        $emptyPickFields = collect($emptyPickRes->json('fields'))->keyBy('key');
        $this->assertNull($emptyPickFields['email']['resolved_value']);
        $this->assertSame('', $emptyPickFields['email']['resolved_display']);

        // display_label skips sensitive columns and plain alias referencing sensitive attribute, picking `name`
        $recordsA = collect($resA->json('records'))->keyBy('_key');
        $this->assertSame('Acme Alpha', $recordsA[$kA1]['display_label']);
        $this->assertSame('Acme Beta', $recordsA[$kA2]['display_label']);

        // Tampering excluded sensitive fields into field_choices -> 422
        foreach (['ssn', 'ssn_plain_alias', 'tax_id_masked_only', 'tier'] as $blockedField) {
            $this->postJson('/mrg-dlp-a/action/preview', [
                'scope' => 'bulk',
                'action' => 'merge_dlp',
                'keys' => [$kA1, $kA2],
                'field_choices' => [$blockedField => ['source' => 'row', 'row_key' => $kA1]],
            ])->assertStatus(422)->assertJsonValidationErrors(["field_choices.{$blockedField}"]);
        }

        // JSON path arrow alias with allowMasked + authorize is redacted as '[REDACTED]'
        $this->assertArrayHasKey('tier_allowed', $fieldsA);
        $this->assertSame('[REDACTED]', $fieldsA['tier_allowed']['values_by_row'][$kA1]['raw']);
        $this->assertSame('[REDACTED]', $fieldsA['tier_allowed']['resolved_value']);

        // When authorize() denies on a sensitive(true) column, it is omitted
        MergePreviewTestPolicyState::$allowMaskedField = false;
        $deniedDlpRes = $this->postJson('/mrg-dlp-a/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_dlp',
            'keys' => [$kA1, $kA2],
        ])->assertOk();
        $this->assertArrayNotHasKey('secret_note', collect($deniedDlpRes->json('fields'))->keyBy('key'));
        MergePreviewTestPolicyState::$allowMaskedField = true;

        // 2. Plain alias column FIRST, sensitive(true) column SECOND on same attribute (`ssn`) -> still protected & redacted
        $listB = $this->getJson('/mrg-dlp-b')->assertOk()->json('data');
        $kB1 = $listB[0]['_key'];
        $kB2 = $listB[1]['_key'];

        $resB = $this->postJson('/mrg-dlp-b/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_dlp_order_b',
            'keys' => [$kB1, $kB2],
        ])->assertOk();

        $fieldsB = collect($resB->json('fields'))->keyBy('key');
        $this->assertArrayHasKey('ssn_plain_alias', $fieldsB);
        $this->assertArrayNotHasKey('ssn_blocked_alias', $fieldsB);
        $this->assertStringNotContainsString('123-45-6789', (string) $resB->getContent());
        $this->assertStringNotContainsString('987-65-4321', (string) $resB->getContent());
        $this->assertSame('[REDACTED]', $fieldsB['ssn_plain_alias']['values_by_row'][$kB1]['raw']);
        $this->assertSame('[REDACTED]', $fieldsB['ssn_plain_alias']['resolved_value']);
        $this->assertSame('[REDACTED]', $fieldsB['ssn_plain_alias']['resolved_display']);

        $recordsB = collect($resB->json('records'))->keyBy('_key');
        $this->assertSame('Acme Alpha', $recordsB[$kB1]['display_label']);
        $this->assertSame('Acme Beta', $recordsB[$kB2]['display_label']);

        // 3. Table with ONLY sensitive visible columns falls back to '#{id}' for display_label
        $listFallback = $this->getJson('/mrg-dlp-fallback')->assertOk()->json('data');
        $resFallback = $this->postJson('/mrg-dlp-fallback/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_dlp_fallback',
            'keys' => [$listFallback[0]['_key'], $listFallback[1]['_key']],
        ])->assertOk();
        $this->assertSame('#'.$a1->id, $resFallback->json('records.0.display_label'));
        $this->assertSame('#'.$a2->id, $resFallback->json('records.1.display_label'));

        // 4. MaskedTextCell column followed by plain TextCell alias on same attribute:
        //    - MaskedTextCell field delegates to MaskedTextCell::serializeValue() ('•••••6789')
        //    - Plain TextCell alias field stays masked and redacts to '[REDACTED]' (never calls TextCell::serializeValue())
        Route::table('/mrg-dlp-mixed', SensitiveDlpMixedCellTable::class)->name('mrg.dlp.mixed');
        $listMixed = $this->getJson('/mrg-dlp-mixed')->assertOk()->json('data');
        $resMixed = $this->postJson('/mrg-dlp-mixed/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_dlp_mixed',
            'keys' => [$listMixed[0]['_key'], $listMixed[1]['_key']],
        ])->assertOk();

        $fieldsMixed = collect($resMixed->json('fields'))->keyBy('key');
        $this->assertStringNotContainsString('123-45-6789', (string) $resMixed->getContent());
        $this->assertStringNotContainsString('987-65-4321', (string) $resMixed->getContent());
        $this->assertStringStartsWith('•••••', (string) $fieldsMixed['ssn']['resolved_display']);
        $this->assertStringContainsString('6789', (string) $fieldsMixed['ssn']['resolved_display']);
        $this->assertSame('[REDACTED]', $fieldsMixed['ssn_plain_alias']['resolved_value']);
        $this->assertSame('[REDACTED]', $fieldsMixed['ssn_plain_alias']['resolved_display']);
    }

    public function test_column_sensitive_dlp_hidden_columns_non_text_cells_auth_only_and_lock_labels(): void
    {
        $operator = new GenericUser(['id' => 1, 'name' => 'Operator']);
        $bob = new GenericUser(['id' => 2, 'name' => 'Bob Locker']);
        $this->actingAs($operator);

        $a1 = MergeAccount::create([
            'tenant_id' => 1,
            'name' => 'Visible Safe Name 1',
            'email' => 'safe1@acme.test',
            'ssn' => '123-45-6789',
            'secret_note' => 'gold_tier',
            'credit_limit' => 25000,
            'phone' => '555-0101',
            'internal_flag' => 'cleared-flag',
        ]);
        $a2 = MergeAccount::create([
            'tenant_id' => 1,
            'name' => 'Visible Safe Name 2',
            'email' => null,
            'ssn' => '987-65-4321',
            'secret_note' => 'platinum_tier',
            'credit_limit' => 90000,
            'phone' => '555-0102',
            'internal_flag' => '',
        ]);

        MergePreviewTestPolicyState::$activeTenantId = 1;

        // 1. Hidden sensitive(true)->visible(false) column protects visible plain aliases & display_label & locks[*].display_label
        Route::table('/mrg-dlp-hidden', SensitiveDlpHiddenAliasTable::class)->name('mrg.dlp.hidden');
        $hiddenRows = $this->getJson('/mrg-dlp-hidden')->assertOk()->json('data');
        $kh1 = $hiddenRows[0]['_key'];
        $kh2 = $hiddenRows[1]['_key'];

        // Lock row 2 by Bob so preview returns locks[*].display_label -> must skip sensitive plain alias & hidden sensitive col!
        $lockManager = $this->app->make(RowLockManager::class);
        $hiddenTableName = $this->app->make(SensitiveDlpHiddenAliasTable::class)->name();
        $bobReq = Request::create('/');
        $bobReq->setUserResolver(static fn (): GenericUser => $bob);
        $lockManager->acquire($hiddenTableName, $a2->id, $bobReq, ttlSeconds: 60, blockOtherEditors: true);

        $hiddenRes = $this->postJson('/mrg-dlp-hidden/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_dlp_hidden',
            'keys' => [$kh1, $kh2],
            'field_choices' => [
                'ssn_plain_allowed' => ['source' => 'custom', 'value' => 'CUSTOM-SECRET-999'],
                'credit_limit' => ['source' => 'strategy'],
                'secret_note' => ['source' => 'strategy'],
            ],
        ])->assertOk();

        $rawHidden = (string) $hiddenRes->getContent();
        $this->assertStringNotContainsString('123-45-6789', $rawHidden);
        $this->assertStringNotContainsString('987-65-4321', $rawHidden);
        $this->assertStringNotContainsString('CUSTOM-SECRET-999', $rawHidden);
        $this->assertStringNotContainsString('gold_tier', $rawHidden);
        $this->assertStringNotContainsString('Gold Secret Label', $rawHidden);
        $this->assertStringNotContainsString('Platinum Secret Label', $rawHidden);
        $this->assertStringNotContainsString('$250.00', $rawHidden);
        $this->assertStringNotContainsString('$900.00', $rawHidden);
        $this->assertStringNotContainsString('90000', $rawHidden);

        $hiddenFields = collect($hiddenRes->json('fields'))->keyBy('key');
        // Hidden column `ssn` excluded even with allowMasked+authorize; auth-only & plain alias without allowMasked excluded
        $this->assertArrayNotHasKey('ssn', $hiddenFields);
        $this->assertArrayNotHasKey('ssn_plain_blocked', $hiddenFields);
        $this->assertArrayNotHasKey('ssn_auth_only', $hiddenFields);

        // Allowed plain alias of hidden sensitive col + sensitive SelectCell + sensitive MoneyCell all redact to '[REDACTED]'
        $this->assertArrayHasKey('ssn_plain_allowed', $hiddenFields);
        $this->assertSame('[REDACTED]', $hiddenFields['ssn_plain_allowed']['values_by_row'][$kh1]['raw']);
        $this->assertSame('[REDACTED]', $hiddenFields['ssn_plain_allowed']['resolved_value']);
        $this->assertSame('[REDACTED]', $hiddenFields['ssn_plain_allowed']['resolved_display']);

        $this->assertSame('[REDACTED]', $hiddenFields['secret_note']['values_by_row'][$kh1]['raw']);
        $this->assertSame('[REDACTED]', $hiddenFields['secret_note']['resolved_value']);
        $this->assertSame('[REDACTED]', $hiddenFields['secret_note']['resolved_display']);

        $this->assertSame('[REDACTED]', $hiddenFields['credit_limit']['values_by_row'][$kh1]['raw']);
        $this->assertSame('[REDACTED]', $hiddenFields['credit_limit']['resolved_value']);
        $this->assertSame('[REDACTED]', $hiddenFields['credit_limit']['resolved_display']);

        // sensitive(false) and sensitive('') do NOT falsely redact non-sensitive fields
        $this->assertSame('555-0101', $hiddenFields['phone']['resolved_value']);
        $this->assertSame('cleared-flag', $hiddenFields['internal_flag']['resolved_value']);

        // display_label and locks[0].display_label skip leading sensitive aliases/columns and pick `name`
        $this->assertSame('Visible Safe Name 1', $hiddenRes->json('records.0.display_label'));
        $this->assertSame('Visible Safe Name 2', $hiddenRes->json('records.1.display_label'));
        $this->assertSame('Visible Safe Name 2', $hiddenRes->json('locks.0.display_label'));

        // Missing allowMasked (authorize-only) and blocked alias return 422 on tampering
        foreach (['ssn', 'ssn_plain_blocked', 'ssn_auth_only'] as $blockedKey) {
            $this->postJson('/mrg-dlp-hidden/action/preview', [
                'scope' => 'bulk',
                'action' => 'merge_dlp_hidden',
                'keys' => [$kh1, $kh2],
                'field_choices' => [$blockedKey => ['source' => 'row', 'row_key' => $kh1]],
            ])->assertStatus(422)->assertJsonValidationErrors(["field_choices.{$blockedKey}"]);
        }

        // 2. Reverse order: plain alias FIRST, MaskedTextCell SECOND (with no column keyed `ssn`)
        //    - display_label skips `ssn_plain_first`
        //    - `ssn_plain_first` redacts to '[REDACTED]'
        //    - `ssn` (attribute match with no exact key) selects `ssn_masked_second` and formats via MaskedTextCell ('•••••6789')
        Route::table('/mrg-dlp-reverse-masked', SensitiveDlpReverseMixedCellTable::class)->name('mrg.dlp.reverse.masked');
        $revRows = $this->getJson('/mrg-dlp-reverse-masked')->assertOk()->json('data');
        $revRes = $this->postJson('/mrg-dlp-reverse-masked/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_dlp_reverse',
            'keys' => [$revRows[0]['_key'], $revRows[1]['_key']],
        ])->assertOk();

        $this->assertStringNotContainsString('123-45-6789', (string) $revRes->getContent());
        $this->assertStringNotContainsString('987-65-4321', (string) $revRes->getContent());
        $this->assertSame('Visible Safe Name 1', $revRes->json('records.0.display_label'));
        $revFields = collect($revRes->json('fields'))->keyBy('key');
        $this->assertSame('[REDACTED]', $revFields['ssn_plain_first']['resolved_value']);
        $this->assertSame('[REDACTED]', $revFields['ssn_plain_first']['resolved_display']);
        $this->assertStringStartsWith('•••••', (string) $revFields['ssn']['resolved_display']);
        $this->assertStringContainsString('6789', (string) $revFields['ssn']['resolved_display']);
    }

    private function createMergeTestTables(): void
    {
        Schema::create('merge_accounts', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->integer('credit_limit')->nullable();
            $table->json('tags')->nullable();
            $table->text('notes')->nullable();
            $table->string('secret_note')->nullable();
            $table->string('ssn')->nullable();
            $table->string('tax_id_masked_only')->nullable();
            $table->string('internal_flag')->nullable();
            $table->boolean('is_admin')->default(false);
            $table->boolean('protected')->default(false);
            $table->string('archived_status')->nullable();
            $table->unsignedBigInteger('merged_into_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('merge_orders', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained('merge_accounts')->cascadeOnDelete();
            $table->integer('total_cents')->default(0);
            $table->timestamps();
        });

        Schema::create('merge_notes', static function (Blueprint $table): void {
            $table->id();
            $table->string('noteable_type');
            $table->unsignedBigInteger('noteable_id');
            $table->string('body');
            $table->timestamps();
        });

        Schema::create('merge_profiles', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained('merge_accounts')->cascadeOnDelete();
            $table->string('website');
            $table->timestamps();
        });

        Schema::create('merge_segments', static function (Blueprint $table): void {
            $table->id();
            $table->string('slug');
            $table->timestamps();
        });

        Schema::create('merge_account_segment', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained('merge_accounts')->cascadeOnDelete();
            $table->foreignId('segment_id')->constrained('merge_segments')->cascadeOnDelete();
            $table->string('role')->default('member');
            $table->unique(['account_id', 'segment_id']);
        });
    }
}

final class MergePreviewTestPolicyState
{
    public static int $activeTenantId = 1;

    public static bool $allowMaskedField = true;

    public static MergeMasterStrategy|\Closure $masterStrategy = MergeMasterStrategy::Oldest;

    public static string $pivotMode = 'deduplicate';

    public static function reset(): void
    {
        self::$activeTenantId = 1;
        self::$allowMaskedField = true;
        self::$masterStrategy = MergeMasterStrategy::Oldest;
        self::$pivotMode = 'deduplicate';
    }
}

final class MergeAccount extends Model
{
    use SoftDeletes;

    protected $table = 'merge_accounts';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'credit_limit' => 'integer',
            'is_admin' => 'boolean',
            'protected' => 'boolean',
        ];
    }

    /**
     * @return HasMany<MergeOrder, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(MergeOrder::class, 'account_id');
    }

    /**
     * @return MorphMany<MergeNote, $this>
     */
    public function notes(): MorphMany
    {
        return $this->morphMany(MergeNote::class, 'noteable');
    }

    /**
     * @return HasOne<MergeProfile, $this>
     */
    public function profile(): HasOne
    {
        return $this->hasOne(MergeProfile::class, 'account_id');
    }

    /**
     * @return BelongsToMany<MergeSegment, $this>
     */
    public function segments(): BelongsToMany
    {
        return $this->belongsToMany(MergeSegment::class, 'merge_account_segment', 'account_id', 'segment_id')
            ->withPivot('role');
    }
}

final class MergeOrder extends Model
{
    protected $table = 'merge_orders';

    protected $guarded = [];
}

final class MergeNote extends Model
{
    protected $table = 'merge_notes';

    protected $guarded = [];
}

final class MergeProfile extends Model
{
    protected $table = 'merge_profiles';

    protected $guarded = [];
}

final class MergeSegment extends Model
{
    protected $table = 'merge_segments';

    protected $guarded = [];
}

final class MergeAccountTestPolicy
{
    public function viewAny(mixed $user): bool
    {
        return true;
    }

    public function view(mixed $user, MergeAccount $account): bool
    {
        return true;
    }

    public function update(mixed $user, MergeAccount $account): bool
    {
        return true;
    }

    public function delete(mixed $user, MergeAccount $account): bool
    {
        return ! $account->protected;
    }
}

final class BaselineNoMergeTable extends AbstractTable
{
    public function query(): Builder
    {
        return Customer::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name')];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('ping', 'Ping')->handle(static fn () => null),
        ];
    }
}

final class GroupedMergeTable extends AbstractTable
{
    public function query(): Builder
    {
        return Customer::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name')];
    }

    public function bulkActions(): array
    {
        return [
            ActionGroup::make('dedup_group', 'Deduplication')
                ->actions([
                    MergeRecordsAction::make('merge_records', 'Merge')
                        ->minRows(2)
                        ->maxRows(5)
                        ->highlightDifferencesOnly()
                        ->mergeableFields([MergeField::make('name'), MergeField::make('email')]),
                ]),
        ];
    }
}

final class MergeAccountPreviewTable extends AbstractTable
{
    public function query(): Builder
    {
        return MergeAccount::query()
            ->where('tenant_id', MergePreviewTestPolicyState::$activeTenantId)
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name'), TextColumn::make('email')];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_accounts')
                ->minRows(2)
                ->maxRows(3)
                ->mergeableFields([MergeField::make('name'), MergeField::make('email')]),
        ];
    }
}

final class SensitiveMergeAccountsTable extends AbstractTable
{
    public function query(): Builder
    {
        return MergeAccount::query()
            ->where('tenant_id', MergePreviewTestPolicyState::$activeTenantId)
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name'),
            TextColumn::make('email'),
            TextColumn::make('secret_note')->visible(false),
            TextColumn::make('ssn')->component(MaskedTextCell::make()),
            TextColumn::make('tax_id_masked_only')->component(MaskedTextCell::make()),
            TextColumn::make('internal_flag')->component(MaskedTextCell::make()),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_accounts')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('email')
                        ->allowCustomInput()
                        ->rules(['required', 'email']),
                    MergeField::make('secret_note'),
                    MergeField::make('internal_flag'),
                    MergeField::make('tax_id_masked_only')->allowMasked(true),
                    MergeField::make('ssn')
                        ->allowMasked(true)
                        ->authorize(static fn (Request $req, MergeAccount $acc): bool => MergePreviewTestPolicyState::$allowMaskedField),
                ]),
        ];
    }
}

final class RichRelationsMergeTable extends AbstractTable
{
    public function query(): Builder
    {
        return MergeAccount::query()
            ->where('tenant_id', MergePreviewTestPolicyState::$activeTenantId)
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name')];
    }

    public function bulkActions(): array
    {
        $chain = ApprovalChain::make('merge_high_value')->stages([
            ApprovalStage::make('finance')->label('Finance'),
        ])->preventSelfApproval();

        return [
            MergeRecordsAction::make('merge_rich', 'Merge Accounts')
                ->minRows(2)
                ->maxRows(4)
                ->defaultMasterStrategy(MergePreviewTestPolicyState::$masterStrategy)
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('email'),
                    MergeField::make('phone'),
                    MergeField::make('credit_limit')->strategy(MergeFieldStrategy::Max),
                    MergeField::make('tags')->strategy(MergeFieldStrategy::ConcatUnique),
                ])
                ->impactRelations([
                    MergeRelationImpact::make('orders', 'Orders'),
                    MergeRelationImpact::make('notes', 'Notes'),
                    MergeRelationImpact::make('profile', 'Profile'),
                    MergeRelationImpact::make('segments', 'Segments')
                        ->onPivotConflict(MergePreviewTestPolicyState::$pivotMode),
                ])
                ->validateMergeUsing(static function (MergeAccount $master, EloquentCollection $dups, array $fields): array {
                    if ((int) ($fields['credit_limit'] ?? 0) >= 50000) {
                        return [
                            MergeConflict::warning('credit_notice', 'Combined credit limit exceeds $500.'),
                        ];
                    }

                    return [];
                })
                ->requireApproval(
                    chain: $chain,
                    when: static fn (MergeAccount $master, EloquentCollection $dups, array $fields, array $impacts): bool => ($impacts['orders']['count'] ?? 0) > 0,
                ),
        ];
    }
}

final class PolicyMergeAccountsTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->usePolicy();
    }

    public function query(): Builder
    {
        return MergeAccount::query()
            ->where('tenant_id', MergePreviewTestPolicyState::$activeTenantId)
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name')];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_records')
                ->mergeableFields([MergeField::make('name')]),
        ];
    }
}

final class SensitiveDlpOrderATable extends AbstractTable
{
    public function query(): Builder
    {
        return MergeAccount::query()
            ->where('tenant_id', MergePreviewTestPolicyState::$activeTenantId)
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('ssn')->sensitive(true),
            TextColumn::make('ssn_plain_alias')->attribute('ssn'),
            TextColumn::make('secret_note')->sensitive('pii'),
            TextColumn::make('tax_id_masked_only')->sensitive(true),
            TextColumn::make('email')->sensitive(true),
            TextColumn::make('tags_tier')->jsonPath('tags.tier')->sensitive(true),
            TextColumn::make('name'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_dlp')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('ssn'),
                    MergeField::make('ssn_plain_alias')->column('ssn'),
                    MergeField::make('tax_id_masked_only')->allowMasked(true),
                    MergeField::make('tier')->column('tags.tier'),
                    MergeField::make('tier_allowed')
                        ->column('tags->tier')
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                    MergeField::make('secret_note')
                        ->allowMasked(true)
                        ->authorize(static fn (Request $req, MergeAccount $acc): bool => MergePreviewTestPolicyState::$allowMaskedField),
                    MergeField::make('email')
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                ]),
        ];
    }
}

final class SensitiveDlpOrderBTable extends AbstractTable
{
    public function query(): Builder
    {
        return MergeAccount::query()
            ->where('tenant_id', MergePreviewTestPolicyState::$activeTenantId)
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('ssn_plain_alias')->attribute('ssn'),
            TextColumn::make('ssn')->sensitive(true),
            TextColumn::make('name'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_dlp_order_b')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('ssn_blocked_alias')->column('ssn'),
                    MergeField::make('ssn_plain_alias')
                        ->column('ssn')
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                ]),
        ];
    }
}

final class SensitiveDlpOnlyFallbackTable extends AbstractTable
{
    public function query(): Builder
    {
        return MergeAccount::query()
            ->where('tenant_id', MergePreviewTestPolicyState::$activeTenantId)
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('ssn')->sensitive(true),
            TextColumn::make('secret_note')->sensitive(true),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_dlp_fallback')
                ->mergeableFields([
                    MergeField::make('name'),
                ]),
        ];
    }
}

final class SensitiveDlpMixedCellTable extends AbstractTable
{
    public function query(): Builder
    {
        return MergeAccount::query()
            ->where('tenant_id', MergePreviewTestPolicyState::$activeTenantId)
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('ssn')->component(MaskedTextCell::make()),
            TextColumn::make('ssn_plain_alias')->attribute('ssn'),
            TextColumn::make('name'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_dlp_mixed')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('ssn')
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                    MergeField::make('ssn_plain_alias')
                        ->column('ssn')
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                ]),
        ];
    }
}

final class SensitiveDlpHiddenAliasTable extends AbstractTable
{
    public function query(): Builder
    {
        return MergeAccount::query()
            ->where('tenant_id', MergePreviewTestPolicyState::$activeTenantId)
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('ssn_plain_blocked')->attribute('ssn'),
            TextColumn::make('ssn_plain_allowed')->attribute('ssn'),
            TextColumn::make('ssn_auth_only')->attribute('ssn'),
            TextColumn::make('ssn')->visible(false)->sensitive(true),
            TextColumn::make('secret_note')
                ->component(SelectCell::make()->options([
                    'gold_tier' => 'Gold Secret Label',
                    'platinum_tier' => 'Platinum Secret Label',
                ]))
                ->sensitive('pii'),
            TextColumn::make('credit_limit')
                ->component(MoneyCell::make()->currency('USD'))
                ->sensitive(true),
            TextColumn::make('name'),
            TextColumn::make('phone')->sensitive(false),
            TextColumn::make('internal_flag')->sensitive(''),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_dlp_hidden')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('phone'),
                    MergeField::make('internal_flag'),
                    MergeField::make('ssn')
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                    MergeField::make('ssn_plain_blocked')->column('ssn'),
                    MergeField::make('ssn_auth_only')
                        ->column('ssn')
                        ->authorize(static fn (): bool => true),
                    MergeField::make('ssn_plain_allowed')
                        ->column('ssn')
                        ->allowCustomInput()
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                    MergeField::make('secret_note')
                        ->strategy(MergeFieldStrategy::ConcatUnique)
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                    MergeField::make('credit_limit')
                        ->strategy(MergeFieldStrategy::Max)
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                ]),
        ];
    }
}

final class SensitiveDlpReverseMixedCellTable extends AbstractTable
{
    public function query(): Builder
    {
        return MergeAccount::query()
            ->where('tenant_id', MergePreviewTestPolicyState::$activeTenantId)
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('ssn_plain_first')->attribute('ssn'),
            TextColumn::make('ssn_masked_second')->attribute('ssn')->component(MaskedTextCell::make()),
            TextColumn::make('name'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_dlp_reverse')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('ssn_plain_first')
                        ->column('ssn')
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                    MergeField::make('ssn')
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                ]),
        ];
    }
}
