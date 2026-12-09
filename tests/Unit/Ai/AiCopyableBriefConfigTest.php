<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Columns\TextColumn;
use Tabula\Security\PolicyResolver;
use Tabula\Snapshots\SnapshotManager;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\SavedViewData;

final class AiCopyableBriefConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_ai_config_copyable_brief_defaults_and_sanitizes_title(): void
    {
        $default = AiConfig::make();
        $this->assertFalse($default->allowsCopyableBrief());
        $this->assertFalse($default->copyableBriefDefaultIncludeSnapshot());
        $this->assertFalse($default->shouldAuditBriefCopies());
        $this->assertNull($default->getBriefTitle());

        $enabled = AiConfig::make()->copyableBrief(true);
        $this->assertTrue($enabled->allowsCopyableBrief());
        $this->assertFalse($enabled->copyableBriefDefaultIncludeSnapshot());
        $this->assertFalse($enabled->shouldAuditBriefCopies());

        $full = AiConfig::make()->copyableBrief(
            enabled: true,
            defaultIncludeSnapshot: true,
            auditCopies: true,
        );
        $this->assertTrue($full->allowsCopyableBrief());
        $this->assertTrue($full->copyableBriefDefaultIncludeSnapshot());
        $this->assertTrue($full->shouldAuditBriefCopies());

        // Disabling copyableBrief forces defaultIncludeSnapshot and auditBriefCopies to false.
        $disabled = AiConfig::make()->copyableBrief(
            enabled: false,
            defaultIncludeSnapshot: true,
            auditCopies: true,
        );
        $this->assertFalse($disabled->allowsCopyableBrief());
        $this->assertFalse($disabled->copyableBriefDefaultIncludeSnapshot());
        $this->assertFalse($disabled->shouldAuditBriefCopies());

        // Control chars and BiDi overrides are stripped; multibyte titles cap cleanly at 120 chars.
        $dirtyTitle = "  \x00Enterprise\nOrders\u{202E}Brief\u{2066}2026\x7F  ";
        $full->briefTitle($dirtyTitle);
        $this->assertSame('Enterprise OrdersBrief2026', $full->getBriefTitle());

        $longMultibyte = str_repeat('é', 135);
        $full->briefTitle($longMultibyte);
        $this->assertSame(120, mb_strlen((string) $full->getBriefTitle()));

        $full->briefTitle(" \x00\x1F\u{202A}\u{202E}\u{2069} ");
        $this->assertNull($full->getBriefTitle());

        $full->briefTitle(null);
        $this->assertNull($full->getBriefTitle());
    }

    public function test_table_config_and_policy_resolver_authorize_shareable_snapshots_with_octane_isolation(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }
        };

        $disabledConfig = TableConfig::make();
        $this->assertFalse($disabledConfig->allowsShareableSnapshots());
        $this->assertNull($disabledConfig->getShareableSnapshotAuthorize());

        $reqAdmin = Request::create('/orders');
        $reqAdmin->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'admin']));

        $reqViewer = Request::create('/orders');
        $reqViewer->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2, 'role' => 'viewer']));

        $this->assertFalse(PolicyResolver::authorizeShareableSnapshot($table, $disabledConfig, $reqAdmin));

        // Explicit closure takes precedence and clamps ttlDays >= 1.
        $closureConfig = TableConfig::make()->shareableSnapshots(
            enabled: true,
            ttlDays: 0,
            authorize: static fn (Request $request): bool => ($request->user()?->role ?? null) === 'admin',
        );
        $this->assertSame(1, $closureConfig->getShareableSnapshotTtlDays());
        $this->assertNotNull($closureConfig->getShareableSnapshotAuthorize());
        $this->assertTrue(PolicyResolver::authorizeShareableSnapshot($table, $closureConfig, $reqAdmin));
        $this->assertFalse(PolicyResolver::authorizeShareableSnapshot($table, $closureConfig, $reqViewer));

        // Policy defining createSnapshot() controls access per request via WeakMap memoization.
        $policyConfig = TableConfig::make()
            ->shareableSnapshots(enabled: true, ttlDays: 14)
            ->usePolicy(SnapshotAbilityPolicy::class);

        $this->assertTrue(PolicyResolver::authorizeShareableSnapshot($table, $policyConfig, $reqAdmin));
        $this->assertFalse(PolicyResolver::authorizeShareableSnapshot($table, $policyConfig, $reqViewer));

        // Policy NOT defining createSnapshot() fails open unless Gate::has('createSnapshot') denies.
        $failOpenConfig = TableConfig::make()
            ->shareableSnapshots(enabled: true)
            ->usePolicy(SnapshotNoAbilityPolicy::class);

        $this->assertTrue(PolicyResolver::authorizeShareableSnapshot($table, $failOpenConfig, $reqViewer));

        Gate::define('createSnapshot', static fn (?GenericUser $user): bool => ($user?->role ?? null) === 'admin');
        $reqViewerFresh = Request::create('/orders');
        $reqViewerFresh->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 3, 'role' => 'viewer']));
        $reqAdminFresh = Request::create('/orders');
        $reqAdminFresh->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 4, 'role' => 'admin']));

        $this->assertFalse(PolicyResolver::authorizeShareableSnapshot($table, $failOpenConfig, $reqViewerFresh));
        $this->assertTrue(PolicyResolver::authorizeShareableSnapshot($table, $failOpenConfig, $reqAdminFresh));
    }

    public function test_snapshot_manager_is_store_available_and_create_with_metadata(): void
    {
        $manager = $this->app->make(SnapshotManager::class);

        config()->set('tabula.snapshots.driver', 'cache');
        $this->assertTrue($manager->isStoreAvailable());
        $this->assertTrue($manager->isStoreAvailable('database'));

        config()->set('tabula.snapshots.driver', 'invalid_driver');
        $this->assertFalse($manager->isStoreAvailable());
        $this->assertFalse($manager->isStoreAvailable('nonexistent'));

        config()->set('tabula.snapshots.driver', 'cache');

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }
        };

        $config = TableConfig::make()->shareableSnapshots(true, ttlDays: 7);
        $request = Request::create('/orders');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 42]));

        $created = $manager->createWithMetadata($table, $config, $request, ['search' => 'ORD-1']);

        $this->assertTrue(Str::isUlid($created['id']));
        $this->assertInstanceOf(CarbonImmutable::class, $created['expires_at']);
        $this->assertNull($created['tenant_scope']);
        $this->assertGreaterThan(
            CarbonImmutable::now()->addDays(6)->timestamp,
            $created['expires_at']->timestamp,
        );

        $resolved = $manager->resolve($created['id'], $table, $request);
        $this->assertSame(['search' => 'ORD-1'], $resolved);

        // create() delegates cleanly and resolves identically.
        $idOnly = $manager->create($table, $config, $request, ['search' => 'ORD-2']);
        $this->assertTrue(Str::isUlid($idOnly));
        $this->assertSame(['search' => 'ORD-2'], $manager->resolve($idOnly, $table, $request));
    }

    public function test_saved_view_data_sanitize_state_validates_and_preserves_date_window(): void
    {
        $config = TableConfig::make();
        $columns = [TextColumn::make('order_number')];

        // Valid date window and case-insensitive date_period are preserved and normalized.
        $valid = SavedViewData::sanitizeState([
            'mode' => 'calendar',
            'date_start' => '2026-11-01',
            'date_end' => '2026-11-30',
            'date_period' => 'MONTH',
        ], $config, $columns, []);

        $this->assertSame([
            'mode' => 'calendar',
            'date_start' => '2026-11-01',
            'date_end' => '2026-11-30',
            'date_period' => 'month',
        ], $valid);

        // Equal start/end date (single-day window) is valid.
        $sameDay = SavedViewData::sanitizeState([
            'date_start' => '2026-12-06',
            'date_end' => '2026-12-06',
            'date_period' => 'day',
        ], $config, $columns, []);
        $this->assertSame('2026-12-06', $sameDay['date_start']);
        $this->assertSame('2026-12-06', $sameDay['date_end']);
        $this->assertSame('day', $sameDay['date_period']);

        // Inverted range (date_end < date_start) preserves date_start and strips date_end; invalid period stripped.
        $inverted = SavedViewData::sanitizeState([
            'date_start' => '2026-12-10',
            'date_end' => '2026-12-01',
            'date_period' => 'year',
        ], $config, $columns, []);
        $this->assertSame('2026-12-10', $inverted['date_start']);
        $this->assertArrayNotHasKey('date_end', $inverted);
        $this->assertArrayNotHasKey('date_period', $inverted);

        // Invalid calendar dates and non-strings are stripped; valid date_end alone is preserved.
        $invalidStart = SavedViewData::sanitizeState([
            'date_start' => '2026-02-30',
            'date_end' => '2026-11-30',
            'date_period' => ['week'],
        ], $config, $columns, []);
        $this->assertArrayNotHasKey('date_start', $invalidStart);
        $this->assertSame('2026-11-30', $invalidStart['date_end']);
        $this->assertArrayNotHasKey('date_period', $invalidStart);

        $garbage = SavedViewData::sanitizeState([
            'date_start' => 'not-a-date',
            'date_end' => 12345,
            'date_period' => ' ',
        ], $config, $columns, []);
        $this->assertSame([], $garbage);
    }
}

final class SnapshotAbilityPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return true;
    }

    public function createSnapshot(?GenericUser $user = null): bool
    {
        return ($user?->role ?? null) === 'admin';
    }
}

final class SnapshotNoAbilityPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return true;
    }
}
