<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\History;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tabula\Contracts\ChangeHistoryDriver;
use Tabula\History\ChangeHistoryConfig;
use Tabula\History\ChangeHistoryManager;
use Tabula\History\Drivers\ArrayChangeHistoryDriver;
use Tabula\History\Drivers\DatabaseChangeHistoryDriver;
use Tabula\History\Drivers\NullChangeHistoryDriver;
use Tabula\History\Drivers\OwenItAuditingHistoryDriver;
use Tabula\History\Drivers\SpatieActivityLogHistoryDriver;
use Tabula\History\DTO\ChangeHistoryActor;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\ChangeHistoryFilter;
use Tabula\History\DTO\ChangeHistoryPage;
use Tabula\History\DTO\FieldChange;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\TestCase;

final class ChangeHistoryConfigAndDriversTest extends TestCase
{
    public function test_config_is_strictly_opt_in_by_default_and_guards_null_driver(): void
    {
        $this->assertFalse((bool) config('tabula.change_history.enabled'));
        $this->assertSame('null', config('tabula.change_history.driver'));

        $defaultConfig = TableConfig::make();
        $this->assertNull($defaultConfig->getChangeHistoryConfig());
        $this->assertFalse($defaultConfig->hasChangeHistory());

        // Enabling globally while driver remains 'null' still keeps tables disabled (0 queries / 0 routes).
        config()->set('tabula.change_history.enabled', true);
        config()->set('tabula.change_history.driver', 'null');
        $this->assertNull(TableConfig::make()->getChangeHistoryConfig());
        $this->assertFalse(TableConfig::make()->hasChangeHistory());

        // Switching driver activates global opt-in unless explicitly turned off per table.
        config()->set('tabula.change_history.driver', 'database');
        $autoConfig = TableConfig::make();
        $this->assertNotNull($autoConfig->getChangeHistoryConfig());
        $this->assertTrue($autoConfig->hasChangeHistory());

        $optedOut = TableConfig::make()->changeHistory(false);
        $this->assertNull($optedOut->getChangeHistoryConfig());
        $this->assertFalse($optedOut->hasChangeHistory());
    }

    public function test_change_history_config_clamps_bounds_and_validates_drawer_width(): void
    {
        $config = ChangeHistoryConfig::make()
            ->perPage(1)
            ->maxSnapshotWalkEntries(50_000)
            ->requireRevertReason(true, 0)
            ->retentionDays(0)
            ->drawerWidth('2XL');

        $this->assertSame(5, $config->getPerPage());
        $this->assertSame(2000, $config->getMaxSnapshotWalkEntries());
        $this->assertSame(1, $config->getRevertReasonMinLength());
        $this->assertSame(1, $config->getRetentionDays());
        $this->assertSame('2xl', $config->getDrawerWidth());

        $config->perPage(999);
        $this->assertSame(100, $config->getPerPage());

        $this->expectException(InvalidArgumentException::class);
        $config->drawerWidth('fullscreen');
    }

    public function test_null_change_history_driver_is_inert_and_non_recording(): void
    {
        $driver = new NullChangeHistoryDriver;
        $this->assertFalse($driver->supportsRecording());

        $entry = $this->makeEntry(id: (string) Str::ulid(), field: 'status', old: 'pending', new: 'approved');
        $driver->record($entry);

        $page = $driver->listForRow('orders', '1', null, new ChangeHistoryFilter);
        $this->assertSame([], $page->entries);
        $this->assertNull($page->nextCursor);
        $this->assertFalse($page->hasMore);
        $this->assertNull($driver->findEntry($entry->id, 'orders', '1', null));
        $this->assertSame(['entries' => [], 'truncated' => false], $driver->entriesAfter($entry->id, 'orders', '1', null, 50));
        $this->assertSame(0, $driver->pruneBefore(CarbonImmutable::now('UTC')));
    }

    public function test_array_driver_and_tabula_fake_helpers_paginate_filter_and_assert(): void
    {
        $fake = Tabula::fakeChangeHistory();
        $this->assertSame('array', config('tabula.change_history.driver'));
        $this->assertInstanceOf(ArrayChangeHistoryDriver::class, $fake);

        $t1 = CarbonImmutable::parse('2026-12-01T10:00:00Z');
        $t2 = CarbonImmutable::parse('2026-12-01T11:00:00Z');
        $t3 = CarbonImmutable::parse('2026-12-01T12:00:00Z');

        $e1 = $this->makeEntry('01J00000000000000000000001', 'status', 'draft', 'pending', 'inline_edit', '10', 'Alice', $t1);
        $e2 = $this->makeEntry('01J00000000000000000000002', 'amount_cents', 1000, 2500, 'batch_edit', '20', 'Bob', $t2);
        $e3 = $this->makeEntry('01J00000000000000000000003', 'status', 'pending', 'approved', 'revert_field', '10', 'Alice', $t3, revertedFromEntryId: $e1->id);

        $fake->record($e1);
        $fake->record($e2);
        $fake->record($e3);

        $fake->assertRecorded();
        $fake->assertFieldRecorded('status', 'draft', 'pending');
        $fake->assertRevertRecorded('status', $e1->id);

        // Keyset pagination page 1 (perPage = 2) -> newest first [e3, e2]
        $page1 = $fake->listForRow('orders', '1', null, new ChangeHistoryFilter(perPage: 2));
        $this->assertCount(2, $page1->entries);
        $this->assertTrue($page1->hasMore);
        $this->assertNotNull($page1->nextCursor);
        $this->assertSame([$e3->id, $e2->id], array_map(static fn (ChangeHistoryEntry $e): string => $e->id, $page1->entries));

        // Page 2 -> [e1]
        $page2 = $fake->listForRow('orders', '1', null, new ChangeHistoryFilter(cursor: $page1->nextCursor, perPage: 2));
        $this->assertCount(1, $page2->entries);
        $this->assertFalse($page2->hasMore);
        $this->assertSame([$e1->id], array_map(static fn (ChangeHistoryEntry $e): string => $e->id, $page2->entries));

        // Filter by column + actor
        $filtered = $fake->listForRow('orders', '1', null, new ChangeHistoryFilter(column: 'amount_cents', actorId: '20'));
        $this->assertCount(1, $filtered->entries);
        $this->assertSame($e2->id, $filtered->entries[0]->id);

        // entriesAfter($e1->id, limit: 1) detects truncation cleanly
        $walk = $fake->entriesAfter($e1->id, 'orders', '1', null, 1);
        $this->assertTrue($walk['truncated']);
        $this->assertCount(1, $walk['entries']);
        $this->assertSame($e3->id, $walk['entries'][0]->id);

        $fake->reset();
        $fake->assertNothingRecorded();
    }

    public function test_database_driver_handles_cursor_ties_json_filter_tenant_isolation_and_pruning(): void
    {
        $manager = $this->app->make(ChangeHistoryManager::class);
        $driver = $manager->driver('database');
        $this->assertInstanceOf(DatabaseChangeHistoryDriver::class, $driver);

        // Pruning before migration exists must safely return 0 without throwing.
        $this->assertSame(0, $driver->pruneBefore(CarbonImmutable::now('UTC')));

        $migration = require __DIR__.'/../../../database/migrations/create_tabula_change_history_table.php.stub';
        $migration->up();

        $sameTimestamp = CarbonImmutable::parse('2026-12-05T09:00:00.123456Z');
        $eA = $this->makeEntry('01J0000000000000000000000A', 'status', 'open', 'closed', 'inline_edit', '1', 'Sarah', $sameTimestamp, tenantScope: 'tenant-1');
        $eB = $this->makeEntry('01J0000000000000000000000B', 'amount_cents', 500, 900, 'inline_edit', '2', 'Marcus', $sameTimestamp, tenantScope: 'tenant-1');
        $eOld = $this->makeEntry('01J00000000000000000000001', 'notes', 'a', 'b', 'inline_edit', '1', 'Sarah', CarbonImmutable::parse('2026-01-01T00:00:00Z'), tenantScope: 'tenant-1');
        $eOtherTenant = $this->makeEntry('01J0000000000000000000000C', 'status', 'x', 'y', 'inline_edit', '9', 'Eve', $sameTimestamp, tenantScope: 'tenant-2');

        foreach ([$eOld, $eA, $eB, $eOtherTenant] as $entry) {
            $driver->record($entry);
        }

        // Keyset tiebreaker on identical occurred_at sorts id DESC cleanly.
        $p1 = $driver->listForRow('orders', '1', 'tenant-1', new ChangeHistoryFilter(perPage: 1));
        $this->assertCount(1, $p1->entries);
        $this->assertSame('01J0000000000000000000000B', $p1->entries[0]->id);
        $this->assertTrue($p1->hasMore);

        $p2 = $driver->listForRow('orders', '1', 'tenant-1', new ChangeHistoryFilter(cursor: $p1->nextCursor, perPage: 1));
        $this->assertSame('01J0000000000000000000000A', $p2->entries[0]->id);

        // Portable whereJsonContains filter for column
        $byAmount = $driver->listForRow('orders', '1', 'tenant-1', new ChangeHistoryFilter(column: 'amount_cents'));
        $this->assertCount(1, $byAmount->entries);
        $this->assertSame('01J0000000000000000000000B', $byAmount->entries[0]->id);

        // Tenant isolation: tenant-1 cannot find tenant-2 entry, and null cannot leak tenant-1 entry
        $this->assertNull($driver->findEntry($eOtherTenant->id, 'orders', '1', 'tenant-1'));
        $this->assertNull($driver->findEntry($eA->id, 'orders', '1', null));
        $this->assertNotNull($driver->findEntry($eA->id, 'orders', '1', 'tenant-1'));

        // Pruning deletes only entries older than cutoff
        $pruned = $driver->pruneBefore(CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        $this->assertSame(1, $pruned);
        $this->assertNull($driver->findEntry($eOld->id, 'orders', '1', 'tenant-1'));
        $this->assertNotNull($driver->findEntry($eA->id, 'orders', '1', 'tenant-1'));
    }

    public function test_custom_driver_extension_and_optional_spatie_owen_it_adapters(): void
    {
        $customDriver = new class implements ChangeHistoryDriver
        {
            public function record(ChangeHistoryEntry $entry): void {}

            public function listForRow(string $subjectType, string $subjectId, ?string $tenantScope, ChangeHistoryFilter $filter): ChangeHistoryPage
            {
                return new ChangeHistoryPage(entries: [], nextCursor: null, hasMore: false, availableActors: [], availableEvents: ['custom_ping']);
            }

            public function findEntry(string $entryId, string $subjectType, string $subjectId, ?string $tenantScope): ?ChangeHistoryEntry
            {
                return null;
            }

            public function entriesAfter(string $entryId, string $subjectType, string $subjectId, ?string $tenantScope, int $limit): array
            {
                return ['entries' => [], 'truncated' => false];
            }

            public function supportsRecording(): bool
            {
                return false;
            }

            public function pruneBefore(CarbonImmutable $cutoff, ?string $tableName = null): int
            {
                return 0;
            }
        };

        Tabula::extendChangeHistoryDriver('custom_audit', static fn (): ChangeHistoryDriver => $customDriver);
        $manager = $this->app->make(ChangeHistoryManager::class);
        $resolved = $manager->driver('custom_audit');
        $this->assertSame($customDriver, $resolved);
        $this->assertSame(['custom_audit'], $manager->driver('custom_audit')->listForRow('a', '1', null, new ChangeHistoryFilter)->availableEvents === ['custom_ping'] ? ['custom_audit'] : []);

        // Offline synthetic tables verifying Spatie and Owen-It hydration & write adapters
        Schema::create('test_spatie_activities', static function (Blueprint $table): void {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description')->nullable();
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->string('event')->nullable();
            $table->string('causer_type')->nullable();
            $table->string('causer_id')->nullable();
            $table->json('properties')->nullable();
            $table->string('batch_uuid')->nullable();
            $table->timestamps();
        });

        $spatie = new SpatieActivityLogHistoryDriver(
            logName: 'orders',
            modelClass: FakeSpatieActivityModel::class,
            recordTabulaWrites: true,
        );
        $this->assertTrue($spatie->supportsRecording());

        $entry = $this->makeEntry('1', 'status', 'draft', 'active', 'inline_edit', '7', 'Claire', CarbonImmutable::parse('2026-12-08T10:00:00Z'), tenantScope: 'team-1');
        $spatie->record($entry);

        $spatiePage = $spatie->listForRow('orders', '1', 'team-1', new ChangeHistoryFilter);
        $this->assertCount(1, $spatiePage->entries);
        $this->assertSame('Claire', $spatiePage->entries[0]->actor->label);
        $this->assertSame('draft', $spatiePage->entries[0]->changes[0]->oldValue);
        $this->assertSame('active', $spatiePage->entries[0]->changes[0]->newValue);
        $this->assertSame([], $spatie->listForRow('orders', '1', 'team-2', new ChangeHistoryFilter)->entries);

        Schema::create('test_owen_it_audits', static function (Blueprint $table): void {
            $table->id();
            $table->string('user_type')->nullable();
            $table->string('user_id')->nullable();
            $table->string('event');
            $table->string('auditable_type');
            $table->string('auditable_id');
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->string('tags')->nullable();
            $table->timestamps();
        });

        FakeOwenItAuditModel::create([
            'user_type' => 'users',
            'user_id' => '55',
            'event' => 'updated',
            'auditable_type' => 'orders',
            'auditable_id' => '1',
            'old_values' => ['amount_cents' => 100],
            'new_values' => ['amount_cents' => 200],
            'tags' => 'ticket:FIN-12,reason:Adjustment',
            'created_at' => '2026-12-08 11:00:00',
            'updated_at' => '2026-12-08 11:00:00',
        ]);

        $owenIt = new OwenItAuditingHistoryDriver(modelClass: FakeOwenItAuditModel::class);
        $this->assertFalse($owenIt->supportsRecording());
        $owenPage = $owenIt->listForRow('orders', '1', null, new ChangeHistoryFilter);
        $this->assertCount(1, $owenPage->entries);
        $this->assertSame('FIN-12', $owenPage->entries[0]->ticketId);
        $this->assertSame('Adjustment', $owenPage->entries[0]->reason);
        $this->assertSame(100, $owenPage->entries[0]->changes[0]->oldValue);
        $this->assertSame(200, $owenPage->entries[0]->changes[0]->newValue);
    }

    public function test_spatie_and_owen_it_drivers_handle_numeric_id_tiebreaks_beyond_9_and_bounded_sql_queries(): void
    {
        Schema::create('test_spatie_activities', static function (Blueprint $table): void {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description')->nullable();
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->string('event')->nullable();
            $table->string('causer_type')->nullable();
            $table->string('causer_id')->nullable();
            $table->json('properties')->nullable();
            $table->string('batch_uuid')->nullable();
            $table->timestamps();
        });

        Schema::create('test_owen_it_audits', static function (Blueprint $table): void {
            $table->id();
            $table->string('user_type')->nullable();
            $table->string('user_id')->nullable();
            $table->string('event');
            $table->string('auditable_type');
            $table->string('auditable_id');
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->string('tags')->nullable();
            $table->timestamps();
        });

        $tiedTimestamp = '2026-12-08 11:00:00';

        for ($i = 1; $i <= 12; $i++) {
            FakeSpatieActivityModel::create([
                'id' => $i,
                'log_name' => 'orders',
                'description' => "Edit {$i}",
                'subject_type' => 'orders',
                'subject_id' => '1',
                'event' => 'updated',
                'causer_type' => 'users',
                'causer_id' => '7',
                'properties' => [
                    'old' => ['amount_cents' => $i - 1],
                    'attributes' => ['amount_cents' => $i],
                    'tabula' => ['actor_label' => 'Claire'],
                ],
                'created_at' => $tiedTimestamp,
                'updated_at' => $tiedTimestamp,
            ]);

            FakeOwenItAuditModel::create([
                'id' => $i,
                'user_type' => 'users',
                'user_id' => '7',
                'event' => 'updated',
                'auditable_type' => 'orders',
                'auditable_id' => '1',
                'old_values' => ['amount_cents' => $i - 1],
                'new_values' => ['amount_cents' => $i],
                'created_at' => $tiedTimestamp,
                'updated_at' => $tiedTimestamp,
            ]);
        }

        $drivers = [
            new SpatieActivityLogHistoryDriver(logName: 'orders', modelClass: FakeSpatieActivityModel::class),
            new OwenItAuditingHistoryDriver(modelClass: FakeOwenItAuditModel::class),
        ];

        foreach ($drivers as $driver) {
            // Cursor pagination across tied timestamps spanning id 10 -> 9 must not drop or duplicate entries.
            $collectedIds = [];
            $cursor = null;

            for ($pageNum = 0; $pageNum < 4; $pageNum++) {
                $page = $driver->listForRow('orders', '1', null, new ChangeHistoryFilter(cursor: $cursor, perPage: 3));
                foreach ($page->entries as $entry) {
                    $collectedIds[] = $entry->id;
                }
                $cursor = $page->nextCursor;

                if ($pageNum < 3) {
                    $this->assertTrue($page->hasMore);
                    $this->assertNotNull($cursor);
                } else {
                    $this->assertFalse($page->hasMore);
                }
            }

            $this->assertSame(['12', '11', '10', '9', '8', '7', '6', '5', '4', '3', '2', '1'], $collectedIds);

            // entriesAfter('2') must include ids 12, 11, 10 (not drop them due to strcmp('10', '2') < 0)
            DB::flushQueryLog();
            DB::enableQueryLog();
            $walkFrom2 = $driver->entriesAfter('2', 'orders', '1', null, 5);
            $queries = array_map(static fn (array $q): string => strtolower($q['query']), DB::getQueryLog());
            DB::disableQueryLog();

            $this->assertTrue($walkFrom2['truncated']);
            $this->assertSame(
                ['12', '11', '10', '9', '8'],
                array_map(static fn (ChangeHistoryEntry $e): string => $e->id, $walkFrom2['entries']),
            );

            $afterQuery = $queries[1] ?? '';
            $this->assertStringContainsString('created_at', $afterQuery);
            $this->assertStringContainsString('limit', $afterQuery);

            $walkFrom8 = $driver->entriesAfter('8', 'orders', '1', null, 5);
            $this->assertFalse($walkFrom8['truncated']);
            $this->assertSame(
                ['12', '11', '10', '9'],
                array_map(static fn (ChangeHistoryEntry $e): string => $e->id, $walkFrom8['entries']),
            );
        }
    }

    public function test_spatie_driver_throws_clear_exception_when_package_missing(): void
    {
        if (class_exists('Spatie\\Activitylog\\Models\\Activity')) {
            $this->markTestSkipped('spatie/laravel-activitylog is installed in this environment.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('spatie/laravel-activitylog');

        new SpatieActivityLogHistoryDriver;
    }

    public function test_owen_it_driver_throws_clear_exception_when_package_missing(): void
    {
        if (class_exists('OwenIt\\Auditing\\Models\\Audit')) {
            $this->markTestSkipped('owen-it/laravel-auditing is installed in this environment.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('owen-it/laravel-auditing');

        new OwenItAuditingHistoryDriver;
    }

    public function test_all_drivers_exclude_hidden_only_entries_from_facets_when_allowed_fields_is_set(): void
    {
        $migration = require __DIR__.'/../../../database/migrations/create_tabula_change_history_table.php.stub';
        $migration->up();

        Schema::create('test_spatie_activities', static function (Blueprint $table): void {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description')->nullable();
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->string('event')->nullable();
            $table->string('causer_type')->nullable();
            $table->string('causer_id')->nullable();
            $table->json('properties')->nullable();
            $table->string('batch_uuid')->nullable();
            $table->timestamps();
        });

        Schema::create('test_owen_it_audits', static function (Blueprint $table): void {
            $table->id();
            $table->string('user_type')->nullable();
            $table->string('user_id')->nullable();
            $table->string('event');
            $table->string('auditable_type');
            $table->string('auditable_id');
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->string('tags')->nullable();
            $table->timestamps();
        });

        $t1 = CarbonImmutable::parse('2026-12-08T09:00:00Z');
        $t2 = CarbonImmutable::parse('2026-12-08T10:00:00Z');
        $t3 = CarbonImmutable::parse('2026-12-08T11:00:00Z');

        $visibleEntry = $this->makeEntry('01J0000000000000000FACET02', 'status', 'draft', 'active', 'inline_edit', '10', 'Alice Visible', $t2);
        $hiddenOnlyEntry = $this->makeEntry('01J0000000000000000FACET03', 'secret_margin', 100, 200, 'bulk_action', '99', 'Secret Actor', $t3);
        $createdEntry = $this->makeEntry('01J0000000000000000FACET01', 'secret_margin', null, 100, 'created', '1', 'Creator Actor', $t1);

        // 1. Array driver + 2. Database driver
        foreach ([new ArrayChangeHistoryDriver, $this->app->make(ChangeHistoryManager::class)->driver('database')] as $driver) {
            foreach ([$createdEntry, $visibleEntry, $hiddenOnlyEntry] as $entry) {
                $driver->record($entry);
            }

            $page = $driver->listForRow('orders', '1', null, new ChangeHistoryFilter(allowedFields: ['status']));
            $actorIds = array_column($page->availableActors, 'id');
            $this->assertContains('10', $actorIds);
            $this->assertContains('1', $actorIds);
            $this->assertNotContains('99', $actorIds);
            $this->assertContains('inline_edit', $page->availableEvents);
            $this->assertContains('created', $page->availableEvents);
            $this->assertNotContains('bulk_action', $page->availableEvents);
        }

        // 3. Spatie driver
        $spatie = new SpatieActivityLogHistoryDriver(logName: 'orders', modelClass: FakeSpatieActivityModel::class, recordTabulaWrites: true);
        $spatie->record(new ChangeHistoryEntry('1', 'orders', 'orders', '1', null, 'created', [new FieldChange('secret_margin', null, 100)], new ChangeHistoryActor('users', '1', 'Creator Actor'), $t1));
        $spatie->record(new ChangeHistoryEntry('2', 'orders', 'orders', '1', null, 'inline_edit', [new FieldChange('status', 'draft', 'active')], new ChangeHistoryActor('users', '10', 'Alice Visible'), $t2));
        $spatie->record(new ChangeHistoryEntry('3', 'orders', 'orders', '1', null, 'bulk_action', [new FieldChange('secret_margin', 100, 200)], new ChangeHistoryActor('users', '99', 'Secret Actor'), $t3));

        $spatiePage = $spatie->listForRow('orders', '1', null, new ChangeHistoryFilter(allowedFields: ['status']));
        $spatieActorIds = array_column($spatiePage->availableActors, 'id');
        $this->assertContains('10', $spatieActorIds);
        $this->assertContains('1', $spatieActorIds);
        $this->assertNotContains('99', $spatieActorIds);
        $this->assertNotContains('bulk_action', $spatiePage->availableEvents);

        // 4. OwenIt driver
        FakeOwenItAuditModel::create([
            'user_type' => 'users',
            'user_id' => '1',
            'event' => 'created',
            'auditable_type' => 'orders',
            'auditable_id' => '1',
            'old_values' => [],
            'new_values' => ['secret_margin' => 100],
            'created_at' => '2026-12-08 09:00:00',
            'updated_at' => '2026-12-08 09:00:00',
        ]);
        FakeOwenItAuditModel::create([
            'user_type' => 'users',
            'user_id' => '10',
            'event' => 'updated',
            'auditable_type' => 'orders',
            'auditable_id' => '1',
            'old_values' => ['status' => 'draft'],
            'new_values' => ['status' => 'active'],
            'created_at' => '2026-12-08 10:00:00',
            'updated_at' => '2026-12-08 10:00:00',
        ]);
        FakeOwenItAuditModel::create([
            'user_type' => 'users',
            'user_id' => '99',
            'event' => 'deleted',
            'auditable_type' => 'orders',
            'auditable_id' => '1',
            'old_values' => ['secret_margin' => 100],
            'new_values' => ['secret_margin' => 200],
            'created_at' => '2026-12-08 11:00:00',
            'updated_at' => '2026-12-08 11:00:00',
        ]);

        $owenIt = new OwenItAuditingHistoryDriver(modelClass: FakeOwenItAuditModel::class);
        $owenPage = $owenIt->listForRow('orders', '1', null, new ChangeHistoryFilter(allowedFields: ['status']));
        $owenActorIds = array_column($owenPage->availableActors, 'id');
        $this->assertContains('10', $owenActorIds);
        $this->assertContains('1', $owenActorIds);
        $this->assertNotContains('99', $owenActorIds);
        $this->assertNotContains('deleted', $owenPage->availableEvents);
    }

    public function test_decode_cursor_validates_strict_utc_timestamps_and_database_driver_uses_anchored_range_bounds(): void
    {
        $encodeRaw = static fn (array $payload): string => rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        $this->assertSame(
            ['o' => '2026-12-05 09:00:00.123456', 'i' => '01J1'],
            ArrayChangeHistoryDriver::decodeCursor($encodeRaw(['o' => '2026-12-05 09:00:00.123456', 'i' => '01J1'])),
        );
        $this->assertSame(
            ['o' => '2026-12-05 09:00:00.120000', 'i' => '01J1'],
            ArrayChangeHistoryDriver::decodeCursor($encodeRaw(['o' => '2026-12-05 09:00:00.12', 'i' => '01J1'])),
        );
        $this->assertSame(
            ['o' => '2026-12-05 09:00:00.000000', 'i' => '01J1'],
            ArrayChangeHistoryDriver::decodeCursor($encodeRaw(['o' => '2026-12-05 09:00:00', 'i' => '01J1'])),
        );

        foreach ([
            'not-base64-json',
            $encodeRaw(['o' => 'invalid', 'i' => '1']),
            $encodeRaw(['o' => '2026-02-30 12:00:00', 'i' => '1']),
            $encodeRaw(['o' => '2026-12-05 25:00:00', 'i' => '1']),
            $encodeRaw(['o' => '2026-12-05T09:00:00Z', 'i' => '1']),
            $encodeRaw(['o' => '2026-12-05 09:00:00.1234567', 'i' => '1']),
            $encodeRaw(['o' => '2026-12-05 09:00:00', 'i' => '']),
        ] as $badCursor) {
            $this->assertNull(ArrayChangeHistoryDriver::decodeCursor($badCursor));
        }

        $migration = require __DIR__.'/../../../database/migrations/create_tabula_change_history_table.php.stub';
        $migration->up();

        $driver = $this->app->make(ChangeHistoryManager::class)->driver('database');
        $e1 = $this->makeEntry('01J0000000000000000SQL0001', 'status', 'a', 'b', occurredAt: CarbonImmutable::parse('2026-12-05T09:00:00Z'));
        $e2 = $this->makeEntry('01J0000000000000000SQL0002', 'status', 'b', 'c', occurredAt: CarbonImmutable::parse('2026-12-05T10:00:00Z'));
        $e3 = $this->makeEntry('01J0000000000000000SQL0003', 'status', 'c', 'd', occurredAt: CarbonImmutable::parse('2026-12-05T11:00:00Z'));

        foreach ([$e1, $e2, $e3] as $e) {
            $driver->record($e);
        }

        $cursor = ArrayChangeHistoryDriver::encodeCursor($e3);
        $malformedCursor = $encodeRaw(['o' => 'invalid', 'i' => '1']);
        $this->assertCount(3, $driver->listForRow('orders', '1', null, new ChangeHistoryFilter(cursor: $malformedCursor, perPage: 10))->entries);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $driver->listForRow('orders', '1', null, new ChangeHistoryFilter(cursor: $cursor, perPage: 2));
        $driver->entriesAfter($e1->id, 'orders', '1', null, 10);
        $queries = array_map(static fn (array $q): string => strtolower($q['query']), DB::getQueryLog());
        DB::disableQueryLog();

        $listSql = implode(' ', array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'limit 3')));
        $afterSql = implode(' ', array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'limit 11')));

        $this->assertMatchesRegularExpression('/"occurred_at"\s*<=|occurred_at\s*<=/', $listSql);
        $this->assertMatchesRegularExpression('/"occurred_at"\s*>=|occurred_at\s*>=/', $afterSql);
    }

    private function makeEntry(
        string $id,
        string $field,
        mixed $old,
        mixed $new,
        string $event = 'inline_edit',
        ?string $actorId = '1',
        string $actorLabel = 'System User',
        ?CarbonImmutable $occurredAt = null,
        ?string $tenantScope = null,
        ?string $revertedFromEntryId = null,
    ): ChangeHistoryEntry {
        return new ChangeHistoryEntry(
            id: $id,
            tableName: 'orders',
            subjectType: 'orders',
            subjectId: '1',
            tenantScope: $tenantScope,
            event: $event,
            changes: [new FieldChange(field: $field, oldValue: $old, newValue: $new)],
            actor: new ChangeHistoryActor(type: 'users', id: $actorId, label: $actorLabel),
            occurredAt: $occurredAt ?? CarbonImmutable::now('UTC'),
            revertedFromEntryId: $revertedFromEntryId,
        );
    }
}

final class FakeSpatieActivityModel extends Model
{
    protected $table = 'test_spatie_activities';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'properties' => 'array',
        ];
    }
}

final class FakeOwenItAuditModel extends Model
{
    protected $table = 'test_owen_it_audits';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
        ];
    }
}
