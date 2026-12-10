<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Comments;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tabula\Comments\CommentStoreSupport;
use Tabula\Comments\DTO\CommentMentionData;
use Tabula\Comments\DTO\CreateCommentInput;
use Tabula\Comments\DTO\UpdateCommentInput;
use Tabula\Comments\Stores\DatabaseCommentStore;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class DatabaseCommentStoreTest extends TestCase
{
    private DatabaseCommentStore $store;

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

        $this->store = new DatabaseCommentStore;
    }

    public function test_summarize_for_rows_uses_strictly_one_batched_query_for_50_rows_and_omits_zero_and_hidden_columns(): void
    {
        $now = CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC');
        $columns = ['order_number', 'amount_cents', 'currency', 'status', 'secret_col'];

        // Seed 200 comments across rows 1..40 (40 rows x 5 columns, leaving rows 41..50 empty)
        for ($i = 0; $i < 200; $i++) {
            $rowId = (string) (($i % 40) + 1);
            $col = $columns[intdiv($i, 40) % 5];

            $this->store->create(new CreateCommentInput(
                id: sprintf('01cmt%021d', $i),
                tableName: 'orders',
                subjectType: Order::class,
                subjectId: $rowId,
                tenantScope: null,
                columnKey: $col,
                parentId: null,
                authorType: 'User',
                authorId: ($i % 2 === 0) ? '10' : '20',
                authorLabel: 'User',
                authorHandle: 'user',
                authorAvatarUrl: null,
                body: "Comment #{$i}",
                mentions: [],
                now: $now->addSeconds($i),
            ));
        }

        // Mark odd rows read for actor 10 up to +1000s (reads are cleared)
        for ($r = 1; $r <= 40; $r += 2) {
            $this->store->markRowRead('orders', Order::class, (string) $r, null, '10', $now->addSeconds(1000));
        }

        // Prime cached tableExists check, then assert strictly 1 SQL query for all 50 rows
        $this->assertTrue($this->store->readsTableExists());

        $subjectIds = array_map('strval', range(1, 50));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $summaries = $this->store->summarizeForRows(
            tableName: 'orders',
            subjectType: Order::class,
            subjectIds: $subjectIds,
            tenantScope: null,
            viewerActorId: '10',
            allowedCellColumns: ['order_number', 'amount_cents', 'currency', 'status'],
            trackUnread: true,
        );
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertCount(40, $summaries);

        for ($r = 41; $r <= 50; $r++) {
            $this->assertArrayNotHasKey((string) $r, $summaries);
        }

        // Each row 1..40 had 5 comments total across 5 cols, minus 1 in blocked 'secret_col' => 4 visible comments
        $row1Summary = $summaries['1'];
        $this->assertSame(4, $row1Summary->total);
        $this->assertArrayNotHasKey('secret_col', $row1Summary->cells);
        $this->assertFalse($row1Summary->unread);
        $this->assertTrue($summaries['2']->unread);
    }

    public function test_list_threads_for_row_uses_at_most_two_queries_and_keyset_pagination_with_ties(): void
    {
        $ts = CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC');

        // 10 root threads sharing identical timestamps to exercise tie-breaker (created_at, id)
        for ($i = 0; $i < 10; $i++) {
            $rootId = sprintf('01root%020d', $i);
            $this->store->create(new CreateCommentInput(
                id: $rootId,
                tableName: 'orders',
                subjectType: Order::class,
                subjectId: '7',
                tenantScope: null,
                columnKey: $i % 2 === 0 ? null : 'amount_cents',
                parentId: null,
                authorType: 'User',
                authorId: '1',
                authorLabel: 'Alex',
                authorHandle: 'alex',
                authorAvatarUrl: null,
                body: "Thread {$i}",
                mentions: [],
                now: $ts,
            ));

            // 2 replies per root
            for ($r = 0; $r < 2; $r++) {
                $this->store->create(new CreateCommentInput(
                    id: sprintf('01rpl%010d_%09d', $i, $r),
                    tableName: 'orders',
                    subjectType: Order::class,
                    subjectId: '7',
                    tenantScope: null,
                    columnKey: $i % 2 === 0 ? null : 'amount_cents',
                    parentId: $rootId,
                    authorType: 'User',
                    authorId: '2',
                    authorLabel: 'Maya',
                    authorHandle: 'maya',
                    authorAvatarUrl: null,
                    body: "Reply {$i}-{$r}",
                    mentions: [],
                    now: $ts->addSeconds($r + 1),
                ));
            }
        }

        // Hidden column root must never appear in listThreadsForRow
        $this->store->create(new CreateCommentInput(
            id: '01hidden000000000000000000',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '7',
            tenantScope: null,
            columnKey: 'secret_col',
            parentId: null,
            authorType: 'User',
            authorId: '1',
            authorLabel: 'Alex',
            authorHandle: 'alex',
            authorAvatarUrl: null,
            body: 'Secret',
            mentions: [],
            now: $ts,
        ));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $page1 = $this->store->listThreadsForRow(
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '7',
            tenantScope: null,
            viewerActorId: '1',
            allowedCellColumns: ['amount_cents'],
            limit: 4,
        );
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(2, count($queries));
        $this->assertCount(4, $page1->threads);
        $this->assertTrue($page1->hasMore);
        $this->assertNotNull($page1->nextCursor);
        $this->assertCount(2, $page1->threads[0]->replies);

        $page2 = $this->store->listThreadsForRow('orders', Order::class, '7', null, '1', ['amount_cents'], cursor: $page1->nextCursor, limit: 4);
        $page3 = $this->store->listThreadsForRow('orders', Order::class, '7', null, '1', ['amount_cents'], cursor: $page2->nextCursor, limit: 4);

        $this->assertCount(4, $page2->threads);
        $this->assertTrue($page2->hasMore);
        $this->assertCount(2, $page3->threads);
        $this->assertFalse($page3->hasMore);
        $this->assertNull($page3->nextCursor);

        $collected = array_merge(
            array_map(static fn ($t): string => $t->id, $page1->threads),
            array_map(static fn ($t): string => $t->id, $page2->threads),
            array_map(static fn ($t): string => $t->id, $page3->threads),
        );
        $this->assertCount(10, array_unique($collected));

        // Scope filter: __row__ only returns row-level threads (5 of 10)
        $rowOnly = $this->store->listThreadsForRow('orders', Order::class, '7', null, '1', ['amount_cents'], columnKey: '__row__', limit: 25);
        $this->assertCount(5, $rowOnly->threads);

        foreach ($rowOnly->threads as $thread) {
            $this->assertNull($thread->columnKey);
        }
    }

    public function test_update_delete_cascade_resolve_unread_reply_and_pruning(): void
    {
        $old = CarbonImmutable::parse('2026-06-01 10:00:00', 'UTC');
        $recent = CarbonImmutable::parse('2026-11-25 10:00:00', 'UTC');
        $now = CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC');

        $root = $this->store->create(new CreateCommentInput(
            id: '01root_prune_keep_00000001',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'acme',
            columnKey: 'amount_cents',
            parentId: null,
            authorType: 'User',
            authorId: '10',
            authorLabel: 'Alex',
            authorHandle: 'alex',
            authorAvatarUrl: 'https://cdn.example.test/alex.png',
            body: 'Ping @maya',
            mentions: [new CommentMentionData('42', 'maya', 'Maya Lin', null)],
            now: $recent,
        ));

        $reply = $this->store->create(new CreateCommentInput(
            id: '01reply_cascade_0000000002',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'acme',
            columnKey: 'amount_cents',
            parentId: $root->id,
            authorType: 'User',
            authorId: '42',
            authorLabel: 'Maya Lin',
            authorHandle: 'maya',
            authorAvatarUrl: null,
            body: 'Check @bob',
            mentions: [new CommentMentionData('77', 'bob', 'Bob Lee', null)],
            now: $recent->addMinute(),
        ));

        // Viewer 10 marks row read right after root, BEFORE reply arrives -> reply triggers unread!
        $this->store->markRowRead('orders', Order::class, '1', 'acme', '10', $recent);
        $summaryBefore = $this->store->summarizeForRows('orders', Order::class, ['1'], 'acme', '10', ['amount_cents'], true);
        $this->assertTrue($summaryBefore['1']->unread);
        $this->assertTrue($summaryBefore['1']->cells['amount_cents']->unread);

        $this->assertSame(2, DB::table('tabula_comment_mentions')->count());

        // Update root replaces mention rows cleanly
        $updated = $this->store->update(new UpdateCommentInput(
            commentId: $root->id,
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'acme',
            body: 'Ping @bob',
            mentions: [new CommentMentionData('77', 'bob', 'Bob Lee', null)],
            editedAt: $now,
        ));
        $this->assertSame('77', $updated->mentions[0]->actorId);
        $this->assertSame('0', (string) DB::table('tabula_comment_mentions')->where('mentioned_actor_id', '42')->count());

        // Resolve and reopen root thread
        $resolved = $this->store->setResolved($root->id, 'orders', Order::class, '1', 'acme', true, '42', 'Maya Lin', $now);
        $this->assertTrue($resolved->isResolved);
        $this->assertSame('42', $resolved->resolvedById);
        $this->assertSame('Maya Lin', $resolved->resolvedByLabel);

        $reopened = $this->store->setResolved($root->id, 'orders', Order::class, '1', 'acme', false, null, null, $now->addSecond());
        $this->assertFalse($reopened->isResolved);
        $this->assertNull($reopened->resolvedAt);
        $this->assertNull($reopened->resolvedById);

        // Tenant isolation on findComment
        $this->assertNull($this->store->findComment($root->id, 'orders', Order::class, '1', 'other-tenant'));

        // Delete cascades soft-delete to reply AND purges mention rows immediately
        $deletedCount = $this->store->delete($root->id, 'orders', Order::class, '1', 'acme');
        $this->assertSame(2, $deletedCount);
        $this->assertSame(0, DB::table('tabula_comment_mentions')->count());

        // Create aged soft-deleted comment directly and verify pruneDeletedBefore()
        DB::table('tabula_comments')->insert([
            'id' => '01aged_deleted_00000000003',
            'table_name' => 'orders',
            'subject_type' => Order::class,
            'subject_id' => '2',
            'tenant_scope' => 'acme',
            'column_key' => null,
            'parent_id' => null,
            'author_id' => '10',
            'author_label' => 'Alex',
            'body' => 'Old deleted',
            'is_resolved' => false,
            'deleted_at' => $old->format('Y-m-d H:i:s'),
            'created_at' => $old->format('Y-m-d H:i:s'),
            'updated_at' => $old->format('Y-m-d H:i:s'),
        ]);

        // Also keep a recent active comment
        $active = $this->store->create(new CreateCommentInput(
            id: '01active_keep_000000000004',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '3',
            tenantScope: 'acme',
            columnKey: null,
            parentId: null,
            authorType: 'User',
            authorId: '10',
            authorLabel: 'Alex',
            authorHandle: 'alex',
            authorAvatarUrl: null,
            body: 'Active comment',
            mentions: [],
            now: $now,
        ));

        $purged = $this->store->pruneDeletedBefore($now->subDays(30));
        $this->assertSame(1, $purged);
        $this->assertNull(DB::table('tabula_comments')->where('id', '01aged_deleted_00000000003')->first());
        // Recent deleted ($root + $reply deleted around current real clock > cutoff) and active comment remain
        $this->assertNotNull(DB::table('tabula_comments')->where('id', $root->id)->first());
        $this->assertNotNull(DB::table('tabula_comments')->where('id', $reply->id)->first());
        $this->assertNotNull(DB::table('tabula_comments')->where('id', $active->id)->first());
    }

    public function test_graceful_degradation_when_reads_table_is_absent(): void
    {
        $this->store->create(new CreateCommentInput(
            id: '01graceful_000000000000001',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: null,
            columnKey: null,
            parentId: null,
            authorType: 'User',
            authorId: '1',
            authorLabel: 'Alex',
            authorHandle: 'alex',
            authorAvatarUrl: null,
            body: 'Hello',
            mentions: [],
            now: CarbonImmutable::now('UTC'),
        ));

        Schema::dropIfExists('tabula_comment_reads');
        DatabaseCommentStore::clearTableExistsCache();

        $this->assertFalse($this->store->readsTableExists());

        // Safe no-ops & unread=false when reads table absent
        $this->store->markRowRead('orders', Order::class, '1', null, '2', CarbonImmutable::now('UTC'));
        $summaries = $this->store->summarizeForRows('orders', Order::class, ['1'], null, '2', [], true);
        $this->assertSame(1, $summaries['1']->total);
        $this->assertFalse($summaries['1']->unread);

        Order::create(['id' => 1, 'order_number' => 'O-1']);
        $q = Order::query();
        $this->store->applyCommentsFilter($q, 'orders.id', 'orders', Order::class, null, 'unread', '2', [], true);
        $this->assertSame([], $q->pluck('id')->all());
    }

    public function test_create_reply_validates_locked_parent_state_and_rejects_deleted_depth_or_mismatched_scope_and_column(): void
    {
        $now = CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC');

        $root = $this->store->create(new CreateCommentInput(
            id: '01parent_lock_root_000001',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'acme',
            columnKey: 'amount_cents',
            parentId: null,
            authorType: 'User',
            authorId: '10',
            authorLabel: 'Alex',
            authorHandle: 'alex',
            authorAvatarUrl: null,
            body: 'Root comment',
            mentions: [],
            now: $now,
        ));

        $reply = $this->store->create(new CreateCommentInput(
            id: '01parent_lock_reply_00001',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'acme',
            columnKey: 'amount_cents',
            parentId: $root->id,
            authorType: 'User',
            authorId: '42',
            authorLabel: 'Maya',
            authorHandle: 'maya',
            authorAvatarUrl: null,
            body: 'Valid reply',
            mentions: [],
            now: $now->addSecond(),
        ));

        // 1. Depth-2 reply (parent is already a reply) -> rejected with 422
        try {
            $this->store->create(new CreateCommentInput(
                id: '01depth2_reject_000000001',
                tableName: 'orders',
                subjectType: Order::class,
                subjectId: '1',
                tenantScope: 'acme',
                columnKey: 'amount_cents',
                parentId: $reply->id,
                authorType: 'User',
                authorId: '10',
                authorLabel: 'Alex',
                authorHandle: 'alex',
                authorAvatarUrl: null,
                body: 'Depth 2',
                mentions: [],
                now: $now->addSeconds(2),
            ));
            $this->fail('Expected DomainException for reply-to-reply.');
        } catch (DomainException $e) {
            $this->assertSame(422, $e->getCode());
        }

        // 2. Column mismatch -> rejected with 422
        try {
            $this->store->create(new CreateCommentInput(
                id: '01col_mismatch_0000000001',
                tableName: 'orders',
                subjectType: Order::class,
                subjectId: '1',
                tenantScope: 'acme',
                columnKey: 'order_number',
                parentId: $root->id,
                authorType: 'User',
                authorId: '10',
                authorLabel: 'Alex',
                authorHandle: 'alex',
                authorAvatarUrl: null,
                body: 'Wrong column',
                mentions: [],
                now: $now->addSeconds(3),
            ));
            $this->fail('Expected DomainException for mismatched column.');
        } catch (DomainException $e) {
            $this->assertSame(422, $e->getCode());
        }

        // 3. Cross-tenant / wrong subject parent -> rejected with 404
        try {
            $this->store->create(new CreateCommentInput(
                id: '01scope_mismatch_00000001',
                tableName: 'orders',
                subjectType: Order::class,
                subjectId: '1',
                tenantScope: 'other-tenant',
                columnKey: 'amount_cents',
                parentId: $root->id,
                authorType: 'User',
                authorId: '10',
                authorLabel: 'Alex',
                authorHandle: 'alex',
                authorAvatarUrl: null,
                body: 'Wrong tenant',
                mentions: [],
                now: $now->addSeconds(4),
            ));
            $this->fail('Expected DomainException for cross-tenant parent.');
        } catch (DomainException $e) {
            $this->assertSame(404, $e->getCode());
        }

        // 4. Soft-deleted parent -> rejected with 404 and leaves zero orphaned active replies
        $this->assertSame(2, $this->store->delete($root->id, 'orders', Order::class, '1', 'acme'));

        try {
            $this->store->create(new CreateCommentInput(
                id: '01orphan_reply_0000000001',
                tableName: 'orders',
                subjectType: Order::class,
                subjectId: '1',
                tenantScope: 'acme',
                columnKey: 'amount_cents',
                parentId: $root->id,
                authorType: 'User',
                authorId: '42',
                authorLabel: 'Maya',
                authorHandle: 'maya',
                authorAvatarUrl: null,
                body: 'Orphan reply',
                mentions: [new CommentMentionData('10', 'alex', 'Alex', null)],
                now: $now->addSeconds(5),
            ));
            $this->fail('Expected DomainException for soft-deleted parent.');
        } catch (DomainException $e) {
            $this->assertSame(404, $e->getCode());
        }

        $this->assertSame(0, DB::table('tabula_comments')->whereNull('deleted_at')->count());
        $this->assertNull(DB::table('tabula_comments')->where('id', '01orphan_reply_0000000001')->first());
        $this->assertSame(0, DB::table('tabula_comment_mentions')->count());
    }

    public function test_update_and_set_resolved_on_soft_deleted_comment_throw_and_write_zero_mentions(): void
    {
        $now = CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC');

        $root = $this->store->create(new CreateCommentInput(
            id: '01upd_del_root_0000000001',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'acme',
            columnKey: null,
            parentId: null,
            authorType: 'User',
            authorId: '10',
            authorLabel: 'Alex',
            authorHandle: 'alex',
            authorAvatarUrl: null,
            body: 'Initial body',
            mentions: [new CommentMentionData('42', 'maya', 'Maya', null)],
            now: $now,
        ));

        // Identical timestamp + identical payload update succeeds cleanly without false 404
        $sameSecond = $this->store->update(new UpdateCommentInput(
            commentId: $root->id,
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'acme',
            body: 'Initial body',
            mentions: [new CommentMentionData('42', 'maya', 'Maya', null)],
            editedAt: $now,
        ));
        $this->assertSame('Initial body', $sameSecond->body);
        $this->assertSame(1, DB::table('tabula_comment_mentions')->count());

        // Soft-delete clears mentions; subsequent update() must throw 404 DomainException and insert ZERO mentions
        $this->assertSame(1, $this->store->delete($root->id, 'orders', Order::class, '1', 'acme'));
        $this->assertSame(0, DB::table('tabula_comment_mentions')->count());

        try {
            $this->store->update(new UpdateCommentInput(
                commentId: $root->id,
                tableName: 'orders',
                subjectType: Order::class,
                subjectId: '1',
                tenantScope: 'acme',
                body: 'Should not write mentions',
                mentions: [new CommentMentionData('77', 'bob', 'Bob', null)],
                editedAt: $now->addMinute(),
            ));
            $this->fail('Expected DomainException when updating soft-deleted comment.');
        } catch (DomainException $e) {
            $this->assertSame(404, $e->getCode());
        }

        $this->assertSame(0, DB::table('tabula_comment_mentions')->count());

        try {
            $this->store->setResolved($root->id, 'orders', Order::class, '1', 'acme', true, '10', 'Alex', $now->addMinute());
            $this->fail('Expected DomainException when resolving soft-deleted comment.');
        } catch (DomainException $e) {
            $this->assertSame(404, $e->getCode());
        }
    }

    public function test_decode_cursor_rejects_malformed_and_impossible_timestamps_while_preserving_valid_cursors(): void
    {
        $encodeRaw = static function (array $payload): string {
            return rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        };

        $invalidTimestamps = [
            'not-a-timestamp',
            '2026-12-01T12:00:00Z',
            '2026-12-01 12:00:00.123456',
            '2026-02-31 00:00:00',
            '2025-02-29 12:00:00',
            '2026-13-01 00:00:00',
            '2026-01-01 24:00:00',
            '0000-00-00 00:00:00',
            '2026-01-01 00:00:60',
            '',
        ];

        foreach ($invalidTimestamps as $ts) {
            $cursor = $encodeRaw(['t' => $ts, 'id' => '01cmt0000000000000000001']);
            $this->assertNull(CommentStoreSupport::decodeCursor($cursor), "Expected null for timestamp [{$ts}]");
        }

        $this->assertNull(CommentStoreSupport::decodeCursor(null));
        $this->assertNull(CommentStoreSupport::decodeCursor(''));
        $this->assertNull(CommentStoreSupport::decodeCursor('!!!invalid-base64!!!'));
        $this->assertNull(CommentStoreSupport::decodeCursor($encodeRaw(['t' => '2026-12-01 12:00:00', 'id' => ''])));

        $leapTs = CarbonImmutable::parse('2024-02-29 23:59:59', 'UTC');
        $leapCursor = CommentStoreSupport::encodeCursor($leapTs, '01leap000000000000000001');
        $this->assertSame([
            't' => '2024-02-29 23:59:59',
            'id' => '01leap000000000000000001',
        ], CommentStoreSupport::decodeCursor($leapCursor));

        // Direct store caller ignores invalid cursors cleanly without throwing SQL errors
        $this->store->create(new CreateCommentInput(
            id: '01cursor_safe_00000000001',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: null,
            columnKey: null,
            parentId: null,
            authorType: 'User',
            authorId: '10',
            authorLabel: 'Alex',
            authorHandle: 'alex',
            authorAvatarUrl: null,
            body: 'Visible with bad direct cursor',
            mentions: [],
            now: $leapTs,
        ));

        foreach (['not-a-timestamp', '2026-02-31 00:00:00'] as $badTs) {
            $page = $this->store->listThreadsForRow(
                tableName: 'orders',
                subjectType: Order::class,
                subjectId: '1',
                tenantScope: null,
                viewerActorId: '10',
                allowedCellColumns: null,
                cursor: $encodeRaw(['t' => $badTs, 'id' => '1']),
            );

            $this->assertCount(1, $page->threads);
            $this->assertSame('01cursor_safe_00000000001', $page->threads[0]->id);
        }
    }
}
