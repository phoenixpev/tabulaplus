<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\History;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalDecision;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStage;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Approvals\ApprovalStepData;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Events\ApprovalStageRejected;
use Tabula\Events\TableSensitiveValueRevealed;
use Tabula\History\ApprovalLifecycleHistoryListener;
use Tabula\History\ChangeHistoryConfig;
use Tabula\History\ChangeHistoryContext;
use Tabula\History\ChangeHistoryRecorder;
use Tabula\History\ChangeHistorySerializer;
use Tabula\History\Concerns\TracksTabulaChangeHistory;
use Tabula\History\DTO\ChangeHistoryActor;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\FieldChange;
use Tabula\History\PointInTimeSnapshotReconstructor;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ChangeHistoryPrivacyAndSnapshotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_two_stage_redaction_firewall_prevents_plaintext_storage_and_audits_explicit_reveal(): void
    {
        $fake = Tabula::fakeChangeHistory();
        $recorder = $this->app->make(ChangeHistoryRecorder::class);
        $serializer = $this->app->make(ChangeHistorySerializer::class);

        $order = Order::create([
            'order_number' => 'ORD-100',
            'status' => 'pending',
            'amount_cents' => 1500,
            'notes' => 'VIP customer',
            'internal_secret' => 'sec-old',
        ]);

        // Stage 1: Default storeRedactedForSensitive(true) NEVER persists plaintext sensitive values
        $table = new PrivacyTestTable(storeRedacted: true, allowUnredacted: false);
        $config = $table->resolveConfig();
        $history = $config->getChangeHistoryConfig();
        $this->assertNotNull($history);

        $req = Request::create('/orders', 'POST');
        $req->setUserResolver(static fn () => new GenericUser(['id' => 10, 'name' => 'Auditor']));

        $snapshot = $recorder->snapshotModel($table, $config, $history, $order, $req);
        $order->forceFill([
            'internal_secret' => 'sec-new',
            'notes' => 'Updated secret note',
            'status' => 'approved',
        ])->save();

        $entry = $recorder->recordDiff($table, $config, 'inline_edit', $snapshot, $order->fresh(), $req);
        $this->assertNotNull($entry);

        $changesByField = [];

        foreach ($entry->changes as $change) {
            $changesByField[$change->field] = $change;
        }

        $this->assertArrayHasKey('internal_secret', $changesByField);
        $this->assertTrue($changesByField['internal_secret']->redacted);
        $this->assertNull($changesByField['internal_secret']->oldValue);
        $this->assertNull($changesByField['internal_secret']->newValue);
        $this->assertNotNull($changesByField['internal_secret']->oldHash);
        $this->assertNotNull($changesByField['internal_secret']->newHash);
        $this->assertNotSame($changesByField['internal_secret']->oldHash, $changesByField['internal_secret']->newHash);

        // notes listed in redactColumns() -> also stored redacted
        $this->assertArrayHasKey('notes', $changesByField);
        $this->assertTrue($changesByField['notes']->redacted);
        $this->assertNull($changesByField['notes']->oldValue);
        $this->assertNull($changesByField['notes']->newValue);

        // Serialized payload for unauthorized actor also exposes null + redacted label
        $builder = TableBuilder::resolve($table, $config, $req);
        $serialized = $serializer->serializeEntry($entry, $table, $config, $history, $builder, $order, 'tb1_1', $req);
        $this->assertNotNull($serialized);

        $serializedMap = array_column($serialized['changes'], null, 'field');
        $this->assertTrue($serializedMap['internal_secret']['redacted']);
        $this->assertFalse($serializedMap['internal_secret']['revertible']);
        $this->assertNull($serializedMap['internal_secret']['old_value']);
        $this->assertNull($serializedMap['internal_secret']['new_value']);
        $this->assertSame('Changed (redacted)', $serializedMap['internal_secret']['redacted_label']);

        // Stage 2: Opt-in unredacted storage + explicit allowUnredactedHistory + revealable authorization
        $fake->reset();
        Event::fake([TableSensitiveValueRevealed::class]);

        $revealTable = new PrivacyTestTable(storeRedacted: false, allowUnredacted: true);
        $revealConfig = $revealTable->resolveConfig();
        $revealHistory = $revealConfig->getChangeHistoryConfig();
        $this->assertNotNull($revealHistory);

        $rawEntry = new ChangeHistoryEntry(
            id: '01J000000000000000000000R1',
            tableName: $revealTable->name(),
            subjectType: $order->getMorphClass(),
            subjectId: (string) $order->getKey(),
            tenantScope: null,
            event: 'inline_edit',
            changes: [
                new FieldChange('internal_secret', 'sec-old', 'sec-new'),
            ],
            actor: new ChangeHistoryActor('users', '10', 'Auditor'),
            occurredAt: CarbonImmutable::now('UTC'),
        );

        // Unauthorized request still gets redacted without event dispatch
        $deniedReq = Request::create('/orders');
        $deniedReq->setUserResolver(static fn () => new GenericUser(['id' => 99, 'name' => 'Viewer']));
        $deniedSerialized = $serializer->serializeEntry($rawEntry, $revealTable, $revealConfig, $revealHistory, $builder, $order, 'tb1_1', $deniedReq);
        $this->assertNotNull($deniedSerialized);
        $this->assertTrue($deniedSerialized['changes'][0]['redacted']);
        Event::assertNotDispatched(TableSensitiveValueRevealed::class);

        // Authorized reveal request gets plaintext AND emits TableSensitiveValueRevealed
        $allowedReq = Request::create('/orders', 'GET', ['reveal' => '1']);
        $allowedReq->setUserResolver(static fn () => new GenericUser(['id' => 1, 'name' => 'Compliance Officer', 'can_reveal' => true]));
        $allowedSerialized = $serializer->serializeEntry($rawEntry, $revealTable, $revealConfig, $revealHistory, $builder, $order, 'tb1_1', $allowedReq);
        $this->assertNotNull($allowedSerialized);
        $this->assertFalse($allowedSerialized['changes'][0]['redacted']);
        $this->assertSame('sec-old', $allowedSerialized['changes'][0]['old_value']);
        $this->assertSame('sec-new', $allowedSerialized['changes'][0]['new_value']);
        Event::assertDispatched(TableSensitiveValueRevealed::class, 1);
    }

    public function test_hidden_columns_are_stripped_empty_entries_suppressed_and_ips_anonymized(): void
    {
        $serializer = $this->app->make(ChangeHistorySerializer::class);
        $table = new PrivacyTestTable(storeRedacted: true, allowUnredacted: false, showIp: true, anonymizeIp: true);
        $config = $table->resolveConfig();
        $history = $config->getChangeHistoryConfig();
        $this->assertNotNull($history);

        $order = Order::create([
            'order_number' => 'ORD-200',
            'status' => 'pending',
            'amount_cents' => 2500,
        ]);

        $req = Request::create('/orders');
        $builder = TableBuilder::resolve($table, $config, $req);

        $schema = $serializer->buildSchemaPayload($table, $config, $builder, $req);
        $this->assertNotNull($schema);
        $trackedKeys = array_column($schema['tracked_columns'], 'key');
        $this->assertNotContains('hidden_margin', $trackedKeys);
        $this->assertContains('status', $trackedKeys);

        // Entry touching ONLY hidden_margin is completely omitted when hideEmptyEntriesAfterFiltering = true
        $hiddenOnlyEntry = new ChangeHistoryEntry(
            id: '01J000000000000000000000H1',
            tableName: $table->name(),
            subjectType: $order->getMorphClass(),
            subjectId: (string) $order->getKey(),
            tenantScope: null,
            event: 'inline_edit',
            changes: [new FieldChange('hidden_margin', 100, 250)],
            actor: new ChangeHistoryActor('users', '5', 'Ops'),
            occurredAt: CarbonImmutable::now('UTC'),
        );

        $this->assertNull($serializer->serializeEntry($hiddenOnlyEntry, $table, $config, $history, $builder, $order, 'tb1_200', $req));

        // When visible change exists, hidden change is stripped and IP is anonymized (/24 IPv4, /48 IPv6)
        $mixedEntry = new ChangeHistoryEntry(
            id: '01J000000000000000000000H2',
            tableName: $table->name(),
            subjectType: $order->getMorphClass(),
            subjectId: (string) $order->getKey(),
            tenantScope: null,
            event: 'inline_edit',
            changes: [
                new FieldChange('hidden_margin', 100, 250),
                new FieldChange('amount_cents', 1000, 2500),
            ],
            actor: new ChangeHistoryActor('users', '5', 'Ops'),
            occurredAt: CarbonImmutable::now('UTC'),
            ipAddress: '203.0.113.42',
            userAgent: 'SecretAgent/1.0',
        );

        $serializedMixed = $serializer->serializeEntry($mixedEntry, $table, $config, $history, $builder, $order, 'tb1_200', $req);
        $this->assertNotNull($serializedMixed);
        $this->assertCount(1, $serializedMixed['changes']);
        $this->assertSame('amount_cents', $serializedMixed['changes'][0]['field']);
        $this->assertSame('203.0.113.0', $serializedMixed['ip_address']);
        $this->assertNull($serializedMixed['user_agent']);
        $this->assertSame('2001:db8:85a3::', ChangeHistoryRecorder::anonymizeIp('2001:db8:85a3:0:0:8a2e:370:7334'));
    }

    public function test_point_in_time_reconstructor_walks_reverse_chain_formats_displays_and_truncates_safely(): void
    {
        $fake = Tabula::fakeChangeHistory();
        $reconstructor = $this->app->make(PointInTimeSnapshotReconstructor::class);

        // Live state on row after 3 edits: status='approved', amount_cents=3500, is_priority=true
        $order = Order::create([
            'order_number' => 'ORD-300',
            'status' => 'approved',
            'amount_cents' => 3500,
            'is_priority' => true,
            'internal_secret' => 'live-secret',
        ]);

        $t0 = CarbonImmutable::parse('2026-12-01T10:00:00Z');
        $t1 = CarbonImmutable::parse('2026-12-01T11:00:00Z');
        $t2 = CarbonImmutable::parse('2026-12-01T12:00:00Z');
        $t3 = CarbonImmutable::parse('2026-12-01T13:00:00Z');

        $rev0 = new ChangeHistoryEntry(
            id: '01J000000000000000000000R0',
            tableName: 'orders',
            subjectType: $order->getMorphClass(),
            subjectId: (string) $order->getKey(),
            tenantScope: null,
            event: 'created',
            changes: [
                new FieldChange('status', null, 'draft'),
                new FieldChange('amount_cents', null, 1000),
                new FieldChange('is_priority', null, false),
            ],
            actor: ChangeHistoryActor::system(),
            occurredAt: $t0,
        );

        $rev1 = new ChangeHistoryEntry(
            id: '01J000000000000000000000R1',
            tableName: 'orders',
            subjectType: $order->getMorphClass(),
            subjectId: (string) $order->getKey(),
            tenantScope: null,
            event: 'inline_edit',
            changes: [
                new FieldChange('status', 'draft', 'pending'),
                new FieldChange('amount_cents', 1000, 2000),
            ],
            actor: new ChangeHistoryActor('users', '1', 'Alice'),
            occurredAt: $t1,
        );

        $rev2 = new ChangeHistoryEntry(
            id: '01J000000000000000000000R2',
            tableName: 'orders',
            subjectType: $order->getMorphClass(),
            subjectId: (string) $order->getKey(),
            tenantScope: null,
            event: 'inline_edit',
            changes: [
                new FieldChange('amount_cents', 2000, 3500),
                new FieldChange('is_priority', false, true),
            ],
            actor: new ChangeHistoryActor('users', '2', 'Bob'),
            occurredAt: $t2,
        );

        $rev3 = new ChangeHistoryEntry(
            id: '01J000000000000000000000R3',
            tableName: 'orders',
            subjectType: $order->getMorphClass(),
            subjectId: (string) $order->getKey(),
            tenantScope: null,
            event: 'inline_edit',
            changes: [
                new FieldChange('status', 'pending', 'approved'),
                new FieldChange('internal_secret', null, null, redacted: true),
            ],
            actor: new ChangeHistoryActor('users', '3', 'Carol'),
            occurredAt: $t3,
        );

        foreach ([$rev0, $rev1, $rev2, $rev3] as $entry) {
            $fake->record($entry);
        }

        $table = new SnapshotWalkTable(maxWalk: 10);
        $config = $table->resolveConfig();
        $req = Request::create('/orders');
        $req->setUserResolver(static fn () => new GenericUser(['id' => 1, 'name' => 'Admin']));
        $builder = TableBuilder::resolve($table, $config, $req);

        // Compare Rev #1 vs live current row
        $diffVsLive = $reconstructor->reconstruct($table, $config, $builder, $order, $rev1->id, null, $req);
        $this->assertNotNull($diffVsLive);
        $this->assertFalse($diffVsLive->truncated);
        $this->assertSame(2, $diffVsLive->walkedEntries);

        $byField = array_column($diffVsLive->fields, null, 'field');
        $this->assertSame('pending', $byField['status']['snapshot_value']);
        $this->assertSame('approved', $byField['status']['compare_value']);
        $this->assertTrue($byField['status']['changed']);
        $this->assertTrue($byField['status']['revertible']);

        $this->assertSame(2000, $byField['amount_cents']['snapshot_value']);
        $this->assertSame(3500, $byField['amount_cents']['compare_value']);
        $this->assertSame('USD 20.00', $byField['amount_cents']['snapshot_display']);
        $this->assertSame('USD 35.00', $byField['amount_cents']['compare_display']);

        $this->assertFalse($byField['is_priority']['snapshot_value']);
        $this->assertTrue($byField['is_priority']['compare_value']);
        $this->assertSame('No', $byField['is_priority']['snapshot_display']);
        $this->assertSame('Yes', $byField['is_priority']['compare_display']);

        // Masked column remains redacted with null values and revertible=false
        $this->assertTrue($byField['internal_secret']['redacted']);
        $this->assertNull($byField['internal_secret']['snapshot_value']);
        $this->assertNull($byField['internal_secret']['compare_value']);
        $this->assertFalse($byField['internal_secret']['revertible']);

        // Revision-vs-Revision: Rev #1 vs Rev #2
        $diffRevVsRev = $reconstructor->reconstruct($table, $config, $builder, $order, $rev1->id, $rev2->id, $req);
        $this->assertNotNull($diffRevVsRev);
        $revFields = array_column($diffRevVsRev->fields, null, 'field');
        $this->assertSame('pending', $revFields['status']['snapshot_value']);
        $this->assertSame('pending', $revFields['status']['compare_value']);
        $this->assertFalse($revFields['status']['changed']);
        $this->assertSame(2000, $revFields['amount_cents']['snapshot_value']);
        $this->assertSame(3500, $revFields['amount_cents']['compare_value']);
        $this->assertTrue($revFields['amount_cents']['changed']);

        // Truncated walk fails closed: maxWalk = 1 with 2 newer entries after Rev #1
        $boundedTable = new SnapshotWalkTable(maxWalk: 1);
        $boundedConfig = $boundedTable->resolveConfig();
        $boundedDiff = $reconstructor->reconstruct($boundedTable, $boundedConfig, $builder, $order, $rev1->id, null, $req);
        $this->assertNotNull($boundedDiff);
        $this->assertTrue($boundedDiff->truncated);
        $this->assertSame(1, $boundedDiff->walkedEntries);

        $boundedFields = array_column($boundedDiff->fields, null, 'field');
        $this->assertFalse($boundedFields['status']['revertible']);
        $this->assertFalse($boundedFields['status']['reconstructed']);
    }

    public function test_eloquent_observer_records_out_of_band_edits_and_respects_octane_request_scoped_suppression(): void
    {
        $fake = Tabula::fakeChangeHistory();

        Schema::create('observed_widgets', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('status')->default('draft');
            $table->string('secret_token')->nullable();
            $table->string('internal_hash')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        // 1. Out-of-band create, update, soft-delete/restore record cleanly with exclude + redact properties
        $widget = ObservedWidget::create([
            'name' => 'Widget A',
            'status' => 'draft',
            'secret_token' => 'tok-1',
            'internal_hash' => 'ignored-hash',
        ]);

        $widget->forceFill([
            'status' => 'active',
            'secret_token' => 'tok-2',
            'internal_hash' => 'ignored-hash-2',
        ])->save();

        $widget->delete();
        $widget->restore();

        $all = $fake->all();
        $this->assertCount(3, $all);
        $this->assertSame('eloquent_created', $all[0]->event);
        $this->assertSame('eloquent_updated', $all[1]->event);
        $this->assertSame('eloquent_restored', $all[2]->event);

        $updatedChanges = array_column(
            array_map(static fn (FieldChange $c): array => ['field' => $c->field, 'change' => $c], $all[1]->changes),
            'change',
            'field',
        );
        $this->assertArrayHasKey('status', $updatedChanges);
        $this->assertFalse($updatedChanges['status']->redacted);
        $this->assertSame('draft', $updatedChanges['status']->oldValue);
        $this->assertSame('active', $updatedChanges['status']->newValue);

        $this->assertArrayHasKey('secret_token', $updatedChanges);
        $this->assertTrue($updatedChanges['secret_token']->redacted);
        $this->assertNull($updatedChanges['secret_token']->oldValue);
        $this->assertNull($updatedChanges['secret_token']->newValue);

        $this->assertArrayNotHasKey('internal_hash', $updatedChanges);

        // 2. Request-scoped suppression never emits observer entries and never leaks across Octane requests
        $fake->reset();
        $req1 = Request::create('/request-1');
        $req2 = Request::create('/request-2');

        ChangeHistoryContext::suppressingObserver($req1, static function () use ($widget, $req1, $req2): void {
            self::assertTrue(ChangeHistoryContext::isObserverSuppressed($req1));
            self::assertFalse(ChangeHistoryContext::isObserverSuppressed($req2));

            $widget->forceFill(['name' => 'Widget Suppressed'])->save();
        });

        $fake->assertNothingRecorded();
        $this->assertFalse(ChangeHistoryContext::isObserverSuppressed($req1));
        $this->assertFalse(ChangeHistoryContext::isObserverSuppressed($req2));

        // After exiting suppression, out-of-band update records again cleanly
        $widget->forceFill(['name' => 'Widget Unsuppressed'])->save();
        $this->assertCount(1, $fake->all());
        $this->assertSame('eloquent_updated', $fake->all()[0]->event);
    }

    public function test_observer_and_recorder_respect_disabled_flag_when_database_driver_is_configured(): void
    {
        $migration = require __DIR__.'/../../../database/migrations/create_tabula_change_history_table.php.stub';
        $migration->up();

        Schema::create('observed_widgets', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('status')->default('draft');
            $table->string('secret_token')->nullable();
            $table->string('internal_hash')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        config()->set('tabula.change_history.enabled', false);
        config()->set('tabula.change_history.driver', 'database');

        $widget = ObservedWidget::create([
            'name' => 'Widget Opt-Out',
            'status' => 'draft',
        ]);
        $widget->forceFill(['status' => 'active'])->save();

        $this->assertSame(0, DB::table('tabula_change_history')->count());

        $recorder = $this->app->make(ChangeHistoryRecorder::class);
        $direct = $recorder->recordDirectChanges(
            tableName: 'observed_widgets',
            model: $widget,
            event: 'external',
            changes: [new FieldChange('status', 'draft', 'active')],
            historyConfig: null,
        );
        $this->assertNull($direct);
        $this->assertSame(0, DB::table('tabula_change_history')->count());

        // Even when global enabled=true, a matching table that explicitly calls changeHistory(false) suppresses observer inserts.
        config()->set('tabula.change_history.enabled', true);
        Route::table('/disabled-widgets', DisabledWidgetTable::class)->name('disabled.widgets');

        $widget->forceFill(['name' => 'Still Not Logged'])->save();
        $this->assertSame(0, DB::table('tabula_change_history')->count());
    }

    public function test_serializer_revertible_flag_aligns_with_explicit_allowlist_and_editable_interaction_rules(): void
    {
        $fake = Tabula::fakeChangeHistory();
        $serializer = $this->app->make(ChangeHistorySerializer::class);
        $reconstructor = $this->app->make(PointInTimeSnapshotReconstructor::class);

        $order = Order::create([
            'order_number' => 'ORD-ALIGN',
            'status' => 'pending',
            'amount_cents' => 1000,
            'notes' => 'note',
        ]);

        $table = new ImplicitAllowlistAlignmentTable;
        $config = $table->resolveConfig();
        $history = $config->getChangeHistoryConfig();
        $this->assertNotNull($history);

        $req = Request::create('/align-orders');
        $req->setUserResolver(static fn () => new GenericUser(['id' => 1, 'name' => 'Editor']));
        $builder = TableBuilder::resolve($table, $config, $req);

        $schema = $serializer->buildSchemaPayload($table, $config, $builder, $req);
        $this->assertNotNull($schema);
        $schemaCols = array_column($schema['tracked_columns'], null, 'key');

        // Without explicit allowFieldRevert([...]) or revertUsing(), only interactive cells without authorize(false) are revertible
        $this->assertTrue($schemaCols['status']['revertible']);
        $this->assertFalse($schemaCols['order_number']['revertible']);
        $this->assertFalse($schemaCols['notes']['revertible']);

        $entry = new ChangeHistoryEntry(
            id: '01J000000000000000000ALIGN',
            tableName: $table->name(),
            subjectType: $order->getMorphClass(),
            subjectId: (string) $order->getKey(),
            tenantScope: null,
            event: 'inline_edit',
            changes: [
                new FieldChange('status', 'draft', 'pending'),
                new FieldChange('order_number', 'ORD-0', 'ORD-ALIGN'),
                new FieldChange('notes', 'old', 'note'),
            ],
            actor: new ChangeHistoryActor('users', '1', 'Editor'),
            occurredAt: CarbonImmutable::now('UTC'),
        );
        $fake->record($entry);

        $serialized = $serializer->serializeEntry($entry, $table, $config, $history, $builder, $order, 'tb1_align', $req);
        $this->assertNotNull($serialized);
        $entryChanges = array_column($serialized['changes'], null, 'field');
        $this->assertTrue($entryChanges['status']['revertible']);
        $this->assertFalse($entryChanges['order_number']['revertible']);
        $this->assertFalse($entryChanges['notes']['revertible']);

        $diff = $reconstructor->reconstruct($table, $config, $builder, $order, $entry->id, null, $req);
        $this->assertNotNull($diff);
        $diffFields = array_column($diff->fields, null, 'field');
        $this->assertTrue($diffFields['status']['revertible']);
        $this->assertFalse($diffFields['order_number']['revertible']);
        $this->assertFalse($diffFields['notes']['revertible']);
    }

    public function test_observer_resolves_table_columns_redacts_sensitive_ignores_unmapped_and_hydrates_casts(): void
    {
        $fake = Tabula::fakeChangeHistory();

        Schema::create('table_observed_items', static function (Blueprint $table): void {
            $table->id();
            $table->string('status')->default('draft');
            $table->string('api_secret')->nullable();
            $table->string('masked_pin')->nullable();
            $table->string('unmapped_col')->nullable();
            $table->string('opted_in_unmapped')->nullable();
            $table->json('secret_json')->nullable();
            $table->json('metadata')->nullable();
            $table->boolean('is_priority')->default(false);
            $table->string('phase')->default('alpha');
            $table->timestamps();
        });

        Route::table('/table-observed-items', TableBackedObservedItemTable::class)->name('table.observed.items');

        $item = TableObservedItem::create([
            'status' => 'draft',
            'api_secret' => 'sec-initial',
            'masked_pin' => '1234',
            'unmapped_col' => 'never-record',
            'opted_in_unmapped' => 'opt-1',
            'secret_json' => ['token' => 'secret-tok-1'],
            'metadata' => ['env' => 'staging'],
            'is_priority' => false,
            'phase' => ObserverTestPhase::Alpha,
        ]);

        $item->forceFill([
            'status' => 'active',
            'api_secret' => 'sec-updated',
            'masked_pin' => '5678',
            'unmapped_col' => 'never-record-2',
            'opted_in_unmapped' => 'opt-2',
            'secret_json' => ['token' => 'secret-tok-2'],
            'metadata' => ['env' => 'prod'],
            'is_priority' => true,
            'phase' => ObserverTestPhase::Beta,
        ])->save();

        $all = $fake->all();
        $this->assertCount(2, $all);

        $createdChanges = array_column(
            array_map(static fn (FieldChange $c): array => ['field' => $c->field, 'change' => $c], $all[0]->changes),
            'change',
            'field',
        );

        $this->assertArrayNotHasKey('unmapped_col', $createdChanges);
        $this->assertArrayHasKey('opted_in_unmapped', $createdChanges);
        $this->assertArrayHasKey('api_secret', $createdChanges);
        $this->assertTrue($createdChanges['api_secret']->redacted);
        $this->assertNull($createdChanges['api_secret']->newValue);
        $this->assertSame('API Secret', $createdChanges['api_secret']->columnLabel);
        $this->assertArrayHasKey('masked_pin', $createdChanges);
        $this->assertTrue($createdChanges['masked_pin']->redacted);
        $this->assertNull($createdChanges['masked_pin']->newValue);

        $updatedChanges = array_column(
            array_map(static fn (FieldChange $c): array => ['field' => $c->field, 'change' => $c], $all[1]->changes),
            'change',
            'field',
        );

        $this->assertArrayNotHasKey('unmapped_col', $updatedChanges);
        $this->assertSame('opt-1', $updatedChanges['opted_in_unmapped']->oldValue);
        $this->assertSame('opt-2', $updatedChanges['opted_in_unmapped']->newValue);
        $this->assertTrue($updatedChanges['api_secret']->redacted);
        $this->assertNull($updatedChanges['api_secret']->oldValue);
        $this->assertNull($updatedChanges['api_secret']->newValue);
        $this->assertNotSame($updatedChanges['api_secret']->oldHash, $updatedChanges['api_secret']->newHash);
        $this->assertTrue($updatedChanges['masked_pin']->redacted);
        $this->assertNull($updatedChanges['masked_pin']->oldValue);
        $this->assertNull($updatedChanges['masked_pin']->newValue);
        $this->assertArrayHasKey('secret_json', $updatedChanges);
        $this->assertTrue($updatedChanges['secret_json']->redacted);
        $this->assertNull($updatedChanges['secret_json']->oldValue);
        $this->assertNull($updatedChanges['secret_json']->newValue);

        // Casted previous values are hydrated properly instead of raw strings / ints
        $this->assertSame(['env' => 'staging'], $updatedChanges['metadata']->oldValue);
        $this->assertSame(['env' => 'prod'], $updatedChanges['metadata']->newValue);
        $this->assertFalse($updatedChanges['is_priority']->oldValue);
        $this->assertTrue($updatedChanges['is_priority']->newValue);
        $this->assertSame('alpha', $updatedChanges['phase']->oldValue);
        $this->assertSame('beta', $updatedChanges['phase']->newValue);

        // ApprovalLifecycleHistoryListener also hydrates casted previous status values
        $fake->reset();
        $item->forceFill(['phase' => ObserverTestPhase::Alpha])->save();
        $fake->reset();

        $listener = $this->app->make(ApprovalLifecycleHistoryListener::class);
        $approvalReq = new ApprovalRequestData(
            id: 'app-req-1',
            chainKey: 'item_chain',
            subjectType: $item->getMorphClass(),
            subjectId: (string) $item->getKey(),
            tenantScope: null,
            status: ApprovalStatus::Rejected,
            currentStageKey: 'review',
            submittedById: '1',
            submittedByLabel: 'Sub',
            submittedAt: CarbonImmutable::now('UTC'),
        );
        $step = new ApprovalStepData(
            id: 'step-1',
            approvalRequestId: 'app-req-1',
            submissionAttempt: 1,
            stageKey: 'review',
            stageLabel: 'Review',
            stageAttempt: 1,
            decision: ApprovalDecision::Reject,
            actorId: '2',
            actorLabel: 'Reviewer',
            comment: 'Rejected',
            decidedAt: CarbonImmutable::now('UTC'),
        );

        $req = Request::create('/table-observed-items');
        $req->attributes->set('tabula.table', new TableBackedObservedItemTable);
        $req->attributes->set('tabula.config', (new TableBackedObservedItemTable)->resolveConfig());
        ChangeHistoryContext::suppressingObserver($req, static function () use ($item, $listener, $approvalReq, $step): void {
            $item->forceFill(['phase' => ObserverTestPhase::Beta])->save();
            $listener->onStageRejected(new ApprovalStageRejected(
                model: $item,
                approvalRequest: $approvalReq,
                step: $step,
            ));
        });

        $approvalEntries = $fake->all();
        $this->assertCount(1, $approvalEntries);
        $this->assertSame('phase', $approvalEntries[0]->changes[0]->field);
        $this->assertSame('alpha', $approvalEntries[0]->changes[0]->oldValue);
        $this->assertSame('beta', $approvalEntries[0]->changes[0]->newValue);
    }
}

final class PrivacyTestTable extends AbstractTable
{
    public function __construct(
        private readonly bool $storeRedacted = true,
        private readonly bool $allowUnredacted = false,
        private readonly bool $showIp = false,
        private readonly bool $anonymizeIp = false,
    ) {}

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->redactColumns(['notes'])
                ->storeRedactedForSensitive($this->storeRedacted)
                ->showIp($this->showIp)
                ->anonymizeIp($this->anonymizeIp)
                ->allowFieldRevert(['status', 'amount_cents']);

            if ($this->allowUnredacted) {
                $ch->allowUnredactedHistory(static fn (Request $req): bool => (bool) ($req->user()->can_reveal ?? false));
            }
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            MoneyColumn::make('amount_cents', 'Amount')->inCents()->currency('USD'),
            TextColumn::make('notes', 'Notes'),
            TextColumn::make('internal_secret', 'Secret')
                ->component(
                    MaskedTextCell::make()
                        ->revealable(
                            static fn (Request $req): bool => (bool) ($req->user()->can_reveal ?? false),
                            auditEvent: true,
                        ),
                ),
            TextColumn::make('hidden_margin', 'Margin')
                ->visible(static fn (): bool => false),
        ];
    }
}

final class SnapshotWalkTable extends AbstractTable
{
    public function __construct(
        private readonly int $maxWalk = 500,
    ) {}

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->allowFieldRevert(['status', 'amount_cents', 'is_priority'])
                ->allowVersionRestore(true)
                ->maxSnapshotWalkEntries($this->maxWalk);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            MoneyColumn::make('amount_cents', 'Amount')->inCents()->currency('USD'),
            BooleanColumn::make('is_priority', 'Priority'),
            TextColumn::make('internal_secret', 'Secret')->sensitive(),
        ];
    }
}

final class ObservedWidget extends Model
{
    use SoftDeletes;
    use TracksTabulaChangeHistory;

    protected $table = 'observed_widgets';

    protected $guarded = [];

    /** @var list<string> */
    public array $tabulaHistoryExclude = ['internal_hash'];

    /** @var list<string> */
    public array $tabulaHistoryRedact = ['secret_token'];
}

final class DisabledWidgetTable extends AbstractTable
{
    public function query(): Builder
    {
        return ObservedWidget::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(false);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name'),
            TextColumn::make('status', 'Status'),
        ];
    }
}

final class ImplicitAllowlistAlignmentTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->allowFieldRevert(true)->allowVersionRestore(true);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status')
                ->component(
                    EditableTextCell::make()
                        ->saveUsing(static fn (Order $o, mixed $v): mixed => $o->forceFill(['status' => (string) $v])->save()),
                ),
            TextColumn::make('notes', 'Notes')
                ->component(
                    EditableTextCell::make()
                        ->authorize(false)
                        ->saveUsing(static fn (Order $o, mixed $v): mixed => $o->forceFill(['notes' => (string) $v])->save()),
                ),
        ];
    }
}

enum ObserverTestPhase: string
{
    case Alpha = 'alpha';
    case Beta = 'beta';
}

final class TableObservedItem extends Model
{
    use TracksTabulaChangeHistory;

    protected $table = 'table_observed_items';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'secret_json' => 'array',
            'metadata' => 'array',
            'is_priority' => 'boolean',
            'phase' => ObserverTestPhase::class,
        ];
    }
}

final class TableBackedObservedItemTable extends AbstractTable
{
    public function query(): Builder
    {
        return TableObservedItem::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->includeUnmappedAttributes(['opted_in_unmapped', 'secret_json']);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('status', 'Status'),
            TextColumn::make('secret_alias', 'API Secret')->attribute('api_secret')->sensitive(true),
            TextColumn::make('masked_pin', 'PIN')->component(MaskedTextCell::make()),
            TextColumn::make('secret_json_token', 'Secret JSON Token')->jsonPath('secret_json.token')->sensitive(true),
            TextColumn::make('metadata', 'Metadata'),
            BooleanColumn::make('is_priority', 'Priority'),
            TextColumn::make('phase', 'Phase'),
        ];
    }

    public function approvalChains(): array
    {
        return [
            ApprovalChain::make('item_chain')
                ->statusColumn('phase')
                ->stages([
                    ApprovalStage::make('review', 'Review')->authorize(static fn (): bool => true),
                ]),
        ];
    }
}
