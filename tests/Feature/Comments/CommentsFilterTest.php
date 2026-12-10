<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Comments;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Comments\CommentsConfig;
use Tabula\Comments\DTO\MentionCandidate;
use Tabula\Comments\DTO\MentionContext;
use Tabula\Contracts\MentionCandidateResolver;
use Tabula\Filters\CommentsFilter;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class CommentsFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        foreach ([
            'create_tabula_comments_table.php.stub',
            'create_tabula_comment_mentions_table.php.stub',
            'create_tabula_comment_reads_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }
    }

    public function test_comments_filter_all_modes_and_boolean_shortcuts_on_database_and_array_stores(): void
    {
        $maya = new GenericUser(['id' => 42, 'name' => 'Maya Lin', 'handle' => 'maya']);
        $alex = new GenericUser(['id' => 10, 'name' => 'Alex Rivera', 'handle' => 'alex']);

        foreach (['database', 'array'] as $driver) {
            Order::query()->forceDelete();
            Tabula::clearFakeComments();

            if ($driver === 'array') {
                Tabula::fakeComments();
            } else {
                config()->set('tabula.comments.driver', 'database');
            }

            $oUnresolved = Order::create(['order_number' => 'ORD-UNRES', 'amount_cents' => 100]);
            $oResolved = Order::create(['order_number' => 'ORD-RES', 'amount_cents' => 200]);
            $oMentionedRead = Order::create(['order_number' => 'ORD-MENTION-READ', 'amount_cents' => 300]);
            $oNone = Order::create(['order_number' => 'ORD-NONE', 'amount_cents' => 400]);

            Route::table("/cf-{$driver}", FilterableCommentsTable::class)->name("cf.{$driver}");

            // Fetch encoded keys as Alex
            $list = $this->actingAs($alex)->getJson("/cf-{$driver}");
            $list->assertOk();
            $keys = [];

            foreach ($list->json('data') as $row) {
                $keys[$row['cells']['order_number']] = $row['_key'];
            }

            $now = CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC');
            CarbonImmutable::setTestNow($now);

            // 1. oUnresolved: unresolved comment by Alex (no mention) -> unread for Maya
            $cUnresRes = $this->actingAs($alex)->postJson("/cf-{$driver}/set", [
                'operation' => 'create_comment',
                'row_key' => $keys['ORD-UNRES'],
                'body' => 'Needs review',
            ])->assertCreated();
            $cUnresId = (string) $cUnresRes->json('comment.id');

            // 2. oResolved: resolved comment by Alex mentioning Maya -> resolved & mentioned & unread for Maya
            $cResRes = $this->actingAs($alex)->postJson("/cf-{$driver}/set", [
                'operation' => 'create_comment',
                'row_key' => $keys['ORD-RES'],
                'body' => 'Fixed @maya',
                'mention_ids' => ['42'],
            ])->assertCreated();
            $cResId = (string) $cResRes->json('comment.id');

            $this->actingAs($alex)->postJson("/cf-{$driver}/set", [
                'operation' => 'resolve_comment',
                'row_key' => $keys['ORD-RES'],
                'comment_id' => $cResId,
            ])->assertOk();

            // 3. oMentionedRead: unresolved comment by Alex mentioning Maya, then Maya marks read
            CarbonImmutable::setTestNow($now->addMinutes(2));
            $cMentionReadRes = $this->actingAs($alex)->postJson("/cf-{$driver}/set", [
                'operation' => 'create_comment',
                'row_key' => $keys['ORD-MENTION-READ'],
                'body' => 'Ping @maya please',
                'mention_ids' => ['42'],
            ])->assertCreated();
            $cMentionReadId = (string) $cMentionReadRes->json('comment.id');

            CarbonImmutable::setTestNow($now->addMinutes(3));
            $this->actingAs($maya)->postJson("/cf-{$driver}/set", [
                'operation' => 'mark_comments_read',
                'row_key' => $keys['ORD-MENTION-READ'],
            ])->assertOk();

            // Helper closure to extract sorted order numbers for Maya
            $queryForMaya = function (array $params) use ($driver, $maya): array {
                $url = "/cf-{$driver}".($params !== [] ? '?'.http_build_query(['filters' => $params]) : '');
                $res = $this->actingAs($maya)->getJson($url)->assertOk();
                $nums = array_map(static fn (array $r): string => $r['cells']['order_number'], $res->json('data'));
                sort($nums);

                return $nums;
            };

            // Verify all 6 select modes
            $this->assertSame(['ORD-MENTION-READ', 'ORD-UNRES'], $queryForMaya(['comments' => 'unresolved']), "[{$driver}] unresolved");
            $this->assertSame(['ORD-RES'], $queryForMaya(['comments' => 'resolved']), "[{$driver}] resolved");
            $this->assertSame(['ORD-MENTION-READ', 'ORD-RES', 'ORD-UNRES'], $queryForMaya(['comments' => 'any']), "[{$driver}] any");
            $this->assertSame(['ORD-NONE'], $queryForMaya(['comments' => 'none']), "[{$driver}] none");
            $this->assertSame(['ORD-MENTION-READ', 'ORD-RES'], $queryForMaya(['comments' => 'mentioned_me']), "[{$driver}] mentioned_me");
            $this->assertSame(['ORD-RES', 'ORD-UNRES'], $queryForMaya(['comments' => 'unread']), "[{$driver}] unread");

            // Boolean toggle shortcuts
            $this->assertSame(['ORD-MENTION-READ', 'ORD-UNRES'], $queryForMaya(['has_unresolved_comments' => '1']), "[{$driver}] hasUnresolved");
            $this->assertSame(['ORD-MENTION-READ', 'ORD-RES'], $queryForMaya(['mentioned_me' => '1']), "[{$driver}] mentionedMe");

            // Deleting oMentionedRead's comment immediately excludes it from mentioned_me and unresolved
            $this->actingAs($alex)->postJson("/cf-{$driver}/set", [
                'operation' => 'delete_comment',
                'row_key' => $keys['ORD-MENTION-READ'],
                'comment_id' => $cMentionReadId,
            ])->assertOk();

            $this->assertSame(['ORD-RES'], $queryForMaya(['comments' => 'mentioned_me']), "[{$driver}] deleted excluded from mentioned_me");
            $this->assertSame(['ORD-UNRES'], $queryForMaya(['comments' => 'unresolved']), "[{$driver}] deleted excluded from unresolved");
            $this->assertSame(['ORD-MENTION-READ', 'ORD-NONE'], $queryForMaya(['comments' => 'none']), "[{$driver}] deleted moves row to none");

            // Clean unused variable notice suppression
            unset($oUnresolved, $oResolved, $oMentionedRead, $oNone, $cUnresId);
            CarbonImmutable::setTestNow();
        }
    }

    public function test_guest_omits_and_rejects_mentioned_me_and_unread_and_modes_subset_enforced(): void
    {
        config()->set('tabula.comments.driver', 'database');
        Order::create(['order_number' => 'ORD-G1', 'amount_cents' => 100]);

        Route::table('/cf-guest', SubsetFilterCommentsTable::class)->name('cf.guest');

        // Guest sees only allowed subset without mentioned_me / unread
        $guestSchema = $this->getJson('/cf-guest')->assertOk();
        $filters = $guestSchema->json('schema.filters');
        $selectFilter = collect($filters)->firstWhere('key', 'comments');
        $optionValues = array_map(static fn (array $o): string => $o['value'], $selectFilter['options']);
        $this->assertSame(['unresolved', 'any'], $optionValues);

        // Guest passing mentioned_me or disallowed mode returns 422
        $this->getJson('/cf-guest?filters[comments]=resolved')->assertStatus(422);
        $this->getJson('/cf-guest?filters[comments]=unread')->assertStatus(422);
        $this->getJson('/cf-guest?filters[mentioned_me]=1')->assertStatus(422);

        // Authenticated actor sees subset options configured via modes()
        $user = new GenericUser(['id' => 42, 'name' => 'Maya Lin', 'handle' => 'maya']);
        $authSchema = $this->actingAs($user)->getJson('/cf-guest')->assertOk();
        $authFilter = collect($authSchema->json('schema.filters'))->firstWhere('key', 'comments');
        $authValues = array_map(static fn (array $o): string => $o['value'], $authFilter['options']);
        $this->assertSame(['unresolved', 'any', 'mentioned_me'], $authValues);
    }

    public function test_hidden_column_privacy_and_string_row_key_in_comments_filter(): void
    {
        config()->set('tabula.comments.driver', 'database');

        $admin = new GenericUser(['id' => 1, 'name' => 'Admin', 'is_admin' => true]);
        $viewer = new GenericUser(['id' => 2, 'name' => 'Viewer', 'is_admin' => false]);

        $oHiddenOnly = Order::create(['order_number' => 'ORD-STR-1', 'status' => 'open', 'amount_cents' => 500, 'internal_secret' => 'x']);
        $oVisible = Order::create(['order_number' => 'ORD-STR-2', 'status' => 'open', 'amount_cents' => 600, 'internal_secret' => 'y']);

        Route::table('/cf-str', StringKeyCommentsFilterTable::class)->name('cf.str');

        $adminList = $this->actingAs($admin)->getJson('/cf-str')->assertOk();
        $adminKeys = [];
        foreach ($adminList->json('data') as $r) {
            $adminKeys[$r['cells']['order_number']] = $r['_key'];
        }

        // Admin comments on admin_only hidden column on ORD-STR-1 mentioning Viewer
        $this->actingAs($admin)->postJson('/cf-str/set', [
            'operation' => 'create_comment',
            'row_key' => $adminKeys['ORD-STR-1'],
            'column_key' => 'admin_only',
            'body' => 'Secret ping @viewer',
            'mention_ids' => ['2'],
        ])->assertCreated();

        // Admin comments on visible column on ORD-STR-2
        $this->actingAs($admin)->postJson('/cf-str/set', [
            'operation' => 'create_comment',
            'row_key' => $adminKeys['ORD-STR-2'],
            'column_key' => 'amount_cents',
            'body' => 'Visible comment',
        ])->assertCreated();

        // Admin filtering 'any' sees BOTH ORD-STR-1 and ORD-STR-2; 'mentioned_me' for Admin sees none
        $adminAny = $this->actingAs($admin)->getJson('/cf-str?filters[comments]=any')->assertOk();
        $this->assertCount(2, $adminAny->json('data'));

        // Viewer CANNOT see admin_only column, so ORD-STR-1 must NOT appear in Viewer's 'any', 'unresolved', or 'mentioned_me'!
        $viewerAny = $this->actingAs($viewer)->getJson('/cf-str?filters[comments]=any')->assertOk();
        $this->assertCount(1, $viewerAny->json('data'));
        $this->assertSame('ORD-STR-2', $viewerAny->json('data.0.cells.order_number'));

        $viewerMentioned = $this->actingAs($viewer)->getJson('/cf-str?filters[mentioned_me]=1')->assertOk();
        $this->assertCount(0, $viewerMentioned->json('data'));

        $viewerNone = $this->actingAs($viewer)->getJson('/cf-str?filters[comments]=none')->assertOk();
        $this->assertCount(1, $viewerNone->json('data'));
        $this->assertSame('ORD-STR-1', $viewerNone->json('data.0.cells.order_number'));

        unset($oHiddenOnly, $oVisible);
    }

    public function test_comments_filter_omitted_and_no_op_when_comments_disabled(): void
    {
        config()->set('tabula.comments.driver', 'null');
        Order::create(['order_number' => 'ORD-DIS-1', 'amount_cents' => 100]);

        Route::table('/cf-disabled', FilterableCommentsTable::class)->name('cf.disabled');

        $res = $this->getJson('/cf-disabled')->assertOk();
        $this->assertFalse($res->json('schema.capabilities.comments'));
        $this->assertNull($res->json('schema.comments'));
        $this->assertSame([], $res->json('schema.filters'));
    }
}

final class FilterCommentsMentionResolver implements MentionCandidateResolver
{
    public function search(string $query, MentionContext $context, int $limit = 10): array
    {
        return $this->candidates();
    }

    public function resolveByIds(array $actorIds, MentionContext $context): array
    {
        $map = [];
        foreach ($this->candidates() as $c) {
            if (in_array($c->id, $actorIds, true)) {
                $map[$c->id] = $c;
            }
        }

        return $map;
    }

    /**
     * @return list<MentionCandidate>
     */
    private function candidates(): array
    {
        return [
            new MentionCandidate('10', 'Alex Rivera', 'alex'),
            new MentionCandidate('42', 'Maya Lin', 'maya'),
            new MentionCandidate('2', 'Viewer User', 'viewer'),
        ];
    }
}

final class FilterableCommentsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents'),
        ];
    }

    public function filters(): array
    {
        return [
            CommentsFilter::make(),
            CommentsFilter::hasUnresolved(),
            CommentsFilter::mentionedMe(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->comments(
            CommentsConfig::make()
                ->mentions(FilterCommentsMentionResolver::class)
                ->authorizeView(true)
                ->authorizeCreate(static fn (Request $req): bool => $req->user() !== null)
                ->authorizeResolve(static fn (Request $req): bool => $req->user() !== null)
                ->authorizeModerate(static fn (Request $req): bool => (int) ($req->user()?->id ?? 0) === 10),
        );
    }
}

final class SubsetFilterCommentsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function filters(): array
    {
        return [
            CommentsFilter::make()->modes(['unresolved', 'any', 'mentioned_me', 'unread']),
            CommentsFilter::mentionedMe(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->comments(
            CommentsConfig::make()
                ->trackUnread(false)
                ->authorizeView(true),
        );
    }
}

final class StringKeyCommentsFilterTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('order_number');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents'),
            TextColumn::make('admin_only')
                ->attribute('internal_secret')
                ->visible(static fn (Request $req): bool => (bool) ($req->user()?->is_admin ?? false)),
        ];
    }

    public function filters(): array
    {
        return [
            CommentsFilter::make(),
            CommentsFilter::mentionedMe(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->rowKey('order_number')
            ->comments(
                CommentsConfig::make()
                    ->mentions(FilterCommentsMentionResolver::class)
                    ->authorizeView(true)
                    ->authorizeCreate(static fn (Request $req): bool => $req->user() !== null),
            );
    }
}
