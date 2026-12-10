<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Comments;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Comments\CommentColumnGuard;
use Tabula\Comments\CommentsConfig;
use Tabula\Comments\DTO\CommentMentionData;
use Tabula\Comments\DTO\CreateCommentInput;
use Tabula\Comments\DTO\MentionCandidate;
use Tabula\Comments\DTO\UpdateCommentInput;
use Tabula\Comments\Stores\ArrayCommentStore;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class CommentsConfigAndGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_comments_config_defaults_clamping_validation_and_table_config_opt_in(): void
    {
        $tableConfig = TableConfig::make();
        $this->assertFalse($tableConfig->hasComments());
        $this->assertNull($tableConfig->getCommentsConfig());

        $cfg = CommentsConfig::make();
        $this->assertTrue($cfg->allowsCellComments());
        $this->assertTrue($cfg->showsRowIndicator());
        $this->assertTrue($cfg->showsCellIndicators());
        $this->assertTrue($cfg->allowsReplies());
        $this->assertTrue($cfg->allowsResolve());
        $this->assertTrue($cfg->tracksUnread());
        $this->assertTrue($cfg->allowsAuthorDelete());
        $this->assertFalse($cfg->allowsModeratorEdit());
        $this->assertSame(15, $cfg->getEditWindowMinutes());
        $this->assertSame(2000, $cfg->getMaxBodyLength());
        $this->assertSame(10, $cfg->getMaxMentionsPerComment());
        $this->assertSame(500, $cfg->getMaxCommentsPerRow());
        $this->assertSame(100, $cfg->getMaxRepliesPerThread());
        $this->assertSame('lg', $cfg->getDrawerWidth());

        // Fluent overrides and clamping bounds
        $cfg
            ->maxBodyLength(0)
            ->maxMentionsPerComment(-3)
            ->maxCommentsPerRow(0)
            ->maxRepliesPerThread(-5)
            ->allowEditWindowMinutes(null)
            ->allowModeratorEdit(true)
            ->drawerWidth('2xl');

        $this->assertSame(1, $cfg->getMaxBodyLength());
        $this->assertSame(0, $cfg->getMaxMentionsPerComment());
        $this->assertSame(1, $cfg->getMaxCommentsPerRow());
        $this->assertSame(1, $cfg->getMaxRepliesPerThread());
        $this->assertNull($cfg->getEditWindowMinutes());
        $this->assertTrue($cfg->allowsModeratorEdit());
        $this->assertSame('2xl', $cfg->getDrawerWidth());

        $cfg->maxBodyLength(99999)->maxMentionsPerComment(50)->allowEditWindowMinutes(0);
        $this->assertSame(10000, $cfg->getMaxBodyLength());
        $this->assertSame(25, $cfg->getMaxMentionsPerComment());
        $this->assertSame(0, $cfg->getEditWindowMinutes());

        $schema = $cfg->toSchema(['order_number'], canCreate: true, canResolve: false, canModerate: false, mentionsEnabled: true);
        $this->assertTrue($schema['enabled']);
        $this->assertSame(['order_number'], $schema['commentable_columns']);
        $this->assertSame('2xl', $schema['drawer_width']);
        $this->assertSame(0, $schema['edit_window_minutes']);

        $unlimitedSchema = CommentsConfig::make()->allowEditWindowMinutes(null)->toSchema([], true, true, false, false);
        $this->assertNull($unlimitedSchema['edit_window_minutes']);

        // TableConfig::comments(true) / (false) toggle
        $tableConfig->comments(true);
        $this->assertTrue($tableConfig->hasComments());
        $this->assertInstanceOf(CommentsConfig::class, $tableConfig->getCommentsConfig());

        $tableConfig->comments(false);
        $this->assertFalse($tableConfig->hasComments());
        $this->assertNull($tableConfig->getCommentsConfig());

        $this->expectException(InvalidArgumentException::class);
        CommentsConfig::make()->drawerWidth('invalid-size');
    }

    public function test_comment_column_guard_enforces_all_four_privacy_layers(): void
    {
        $table = new GuardedCommentsTestTable;

        // Layer checks for normal user (cannot see actor_secret)
        $userRequest = Request::create('/orders');
        $builderUser = TableBuilder::resolve($table, $table->resolveConfig(), $userRequest);

        $keys = CommentColumnGuard::allowedColumnKeys($builderUser, $table->resolveConfig()->getCommentsConfig(), $userRequest);
        $this->assertSame(['order_number', 'amount_cents', 'safe_total'], $keys);

        $this->assertFalse(CommentColumnGuard::isColumnCommentable('internal_secret', $builderUser, $table->resolveConfig()->getCommentsConfig(), $userRequest));
        $this->assertFalse(CommentColumnGuard::isColumnCommentable('masked_notes', $builderUser, $table->resolveConfig()->getCommentsConfig(), $userRequest));
        $this->assertFalse(CommentColumnGuard::isColumnCommentable('hidden_col', $builderUser, $table->resolveConfig()->getCommentsConfig(), $userRequest));
        $this->assertFalse(CommentColumnGuard::isColumnCommentable('actor_secret', $builderUser, $table->resolveConfig()->getCommentsConfig(), $userRequest));
        $this->assertFalse(CommentColumnGuard::isColumnCommentable('excluded_status', $builderUser, $table->resolveConfig()->getCommentsConfig(), $userRequest));
        $this->assertFalse(CommentColumnGuard::isColumnCommentable('leaked_formula', $builderUser, $table->resolveConfig()->getCommentsConfig(), $userRequest));
        $this->assertTrue(CommentColumnGuard::isColumnCommentable('safe_total', $builderUser, $table->resolveConfig()->getCommentsConfig(), $userRequest));

        // onlyColumns() narrows further
        $onlyCfg = CommentsConfig::make()->onlyColumns(['order_number', 'internal_secret']);
        $this->assertSame(['order_number'], CommentColumnGuard::allowedColumnKeys($builderUser, $onlyCfg, $userRequest));

        // allowCellComments(false) yields zero columns
        $rowOnlyCfg = CommentsConfig::make()->allowCellComments(false);
        $this->assertSame([], CommentColumnGuard::allowedColumnKeys($builderUser, $rowOnlyCfg, $userRequest));
    }

    public function test_mention_candidate_sanitizes_avatar_url_schemes(): void
    {
        $safeHttps = new MentionCandidate('1', 'Maya', 'maya', 'https://cdn.example.test/a.png', 'Lead');
        $safeHttp = new MentionCandidate('2', 'Bob', 'bob', 'http://localhost/b.png');
        $safeRel = new MentionCandidate('3', 'Cara', 'cara', '/avatars/c.png');
        $unsafeJs = new MentionCandidate('4', 'Eve', 'eve', 'javascript:alert(1)');
        $unsafeData = new MentionCandidate('5', 'Dan', 'dan', 'data:text/html,<script>alert(1)</script>');
        $unsafeProtoRel = new MentionCandidate('6', 'Fay', 'fay', '//evil.test/x.png');

        $this->assertSame('https://cdn.example.test/a.png', $safeHttps->avatarUrl);
        $this->assertSame('http://localhost/b.png', $safeHttp->avatarUrl);
        $this->assertSame('/avatars/c.png', $safeRel->avatarUrl);
        $this->assertNull($unsafeJs->avatarUrl);
        $this->assertNull($unsafeData->avatarUrl);
        $this->assertNull($unsafeProtoRel->avatarUrl);
    }

    public function test_array_comment_store_crud_threading_reads_filtering_pruning_and_assertions(): void
    {
        $store = new ArrayCommentStore;
        $this->assertTrue($store->isEnabled());

        $t0 = CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC');
        $t1 = $t0->addMinutes(5);
        $t2 = $t0->addMinutes(10);
        $t3 = $t0->addMinutes(15);

        $root1 = $store->create(new CreateCommentInput(
            id: 'c_root_1',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'tenant-a',
            columnKey: 'amount_cents',
            parentId: null,
            authorType: 'User',
            authorId: '10',
            authorLabel: 'Alex',
            authorHandle: 'alex',
            authorAvatarUrl: null,
            body: 'Check @maya tax exemption',
            mentions: [new CommentMentionData('42', 'maya', 'Maya Lin', null)],
            now: $t0,
        ));

        $reply1 = $store->create(new CreateCommentInput(
            id: 'c_reply_1',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'tenant-a',
            columnKey: 'amount_cents',
            parentId: $root1->id,
            authorType: 'User',
            authorId: '42',
            authorLabel: 'Maya Lin',
            authorHandle: 'maya',
            authorAvatarUrl: null,
            body: 'Verified!',
            mentions: [],
            now: $t1,
        ));

        $root2 = $store->create(new CreateCommentInput(
            id: 'c_root_2',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'tenant-a',
            columnKey: null,
            parentId: null,
            authorType: 'User',
            authorId: '10',
            authorLabel: 'Alex',
            authorHandle: 'alex',
            authorAvatarUrl: null,
            body: 'Hidden-free row note',
            mentions: [],
            now: $t2,
        ));

        $store->create(new CreateCommentInput(
            id: 'c_hidden_col',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'tenant-a',
            columnKey: 'secret',
            parentId: null,
            authorType: 'User',
            authorId: '10',
            authorLabel: 'Alex',
            authorHandle: 'alex',
            authorAvatarUrl: null,
            body: 'Secret column comment',
            mentions: [new CommentMentionData('42', 'maya', 'Maya Lin', null)],
            now: $t2,
        ));

        // Other tenant row with same ID must stay completely isolated
        $store->create(new CreateCommentInput(
            id: 'c_other_tenant',
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'tenant-b',
            columnKey: 'amount_cents',
            parentId: null,
            authorType: 'User',
            authorId: '99',
            authorLabel: 'Tenant B User',
            authorHandle: 'tb',
            authorAvatarUrl: null,
            body: 'Tenant B only',
            mentions: [],
            now: $t2,
        ));

        // Summary excludes hidden column ('secret') and tenant-b
        $summaries = $store->summarizeForRows(
            tableName: 'orders',
            subjectType: Order::class,
            subjectIds: ['1', '2'],
            tenantScope: 'tenant-a',
            viewerActorId: '42',
            allowedCellColumns: ['amount_cents'],
            trackUnread: true,
        );

        $this->assertArrayHasKey('1', $summaries);
        $this->assertArrayNotHasKey('2', $summaries);
        $this->assertSame(3, $summaries['1']->total);
        $this->assertSame(2, $summaries['1']->unresolved);
        $this->assertSame(0, $summaries['1']->resolved);
        $this->assertSame(1, $summaries['1']->rowUnresolved);
        $this->assertTrue($summaries['1']->unread);
        $this->assertSame(2, $summaries['1']->cells['amount_cents']->total);

        // Mark read clears unread for viewer 42 (and later new comment marks unread again)
        $store->markRowRead('orders', Order::class, '1', 'tenant-a', '42', $t2);
        $afterRead = $store->summarizeForRows('orders', Order::class, ['1'], 'tenant-a', '42', ['amount_cents'], true);
        $this->assertFalse($afterRead['1']->unread);

        // Update root1 & resolve root1
        $updated = $store->update(new UpdateCommentInput(
            commentId: $root1->id,
            tableName: 'orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: 'tenant-a',
            body: 'Updated @maya tax exemption',
            mentions: [new CommentMentionData('42', 'maya', 'Maya Lin', null)],
            editedAt: $t3,
        ));
        $this->assertSame('Updated @maya tax exemption', $updated->body);
        $this->assertNotNull($updated->editedAt);

        $store->setResolved($root1->id, 'orders', Order::class, '1', 'tenant-a', true, '42', 'Maya Lin', $t3);
        $store->assertThreadResolved($root1->id, true);

        // Cursor pagination limit=1
        $page1 = $store->listThreadsForRow('orders', Order::class, '1', 'tenant-a', '42', ['amount_cents'], limit: 1);
        $this->assertCount(1, $page1->threads);
        $this->assertTrue($page1->hasMore);
        $this->assertNotNull($page1->nextCursor);
        $this->assertCount(1, $page1->threads[0]->replies);
        $this->assertSame($reply1->id, $page1->threads[0]->replies[0]->id);

        $page2 = $store->listThreadsForRow('orders', Order::class, '1', 'tenant-a', '42', ['amount_cents'], cursor: $page1->nextCursor, limit: 1);
        $this->assertCount(1, $page2->threads);
        $this->assertFalse($page2->hasMore);
        $this->assertSame($root2->id, $page2->threads[0]->id);

        // Assertion helpers (5 total active across both tenants on orders)
        $store->assertCommentCount(5, 'orders');
        $store->assertCommentExists('1', 'amount_cents', 'Updated');
        $store->assertMentioned('42', '1');

        // Delete cascades root1 + reply1 and clears mentions at $t3
        CarbonImmutable::setTestNow($t3);
        $deleted = $store->delete($root1->id, 'orders', Order::class, '1', 'tenant-a');
        $this->assertSame(2, $deleted);
        $store->assertCommentCount(3, 'orders');

        // Prune preserves active comments; purges deleted comments older than cutoff
        $purgedFuture = $store->pruneDeletedBefore($t3->addDays(1));
        $this->assertSame(2, $purgedFuture);
        $store->assertCommentCount(3, 'orders');
        CarbonImmutable::setTestNow();

        // Filter on SQLite query (excluding hidden columns)
        Order::create(['id' => 1, 'order_number' => 'O-1']);
        Order::create(['id' => 2, 'order_number' => 'O-2']);

        $unresolvedQ = Order::query();
        $store->applyCommentsFilter($unresolvedQ, 'orders.id', 'orders', Order::class, 'tenant-a', 'unresolved', '42', ['amount_cents'], true);
        $this->assertSame([1], $unresolvedQ->pluck('id')->all());

        $noneQ = Order::query();
        $store->applyCommentsFilter($noneQ, 'orders.id', 'orders', Order::class, 'tenant-a', 'none', '42', ['amount_cents'], true);
        $this->assertSame([2], $noneQ->pluck('id')->all());

        // Hidden column comment must NOT trigger mentioned_me for actor 42 when secret is blocked
        $mentionedHiddenQ = Order::query();
        $store->applyCommentsFilter($mentionedHiddenQ, 'orders.id', 'orders', Order::class, 'tenant-a', 'mentioned_me', '42', ['amount_cents'], true);
        $this->assertSame([], $mentionedHiddenQ->pluck('id')->all());

        $store->reset();
        $store->assertCommentCount(0);
    }
}

final class GuardedCommentsTestTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents'),
            TextColumn::make('internal_secret')->sensitive(),
            TextColumn::make('masked_notes')->component(MaskedTextCell::make()),
            TextColumn::make('hidden_col')->visible(false),
            TextColumn::make('actor_secret')->visible(static fn (Request $req): bool => $req->boolean('reveal_actor')),
            TextColumn::make('excluded_status')->attribute('status'),
            FormulaColumn::make('safe_total')->expression('amount_cents * 2'),
            FormulaColumn::make('leaked_formula')->expression('internal_secret'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->comments(
            CommentsConfig::make()
                ->excludeColumns(['excluded_status']),
        );
    }
}
