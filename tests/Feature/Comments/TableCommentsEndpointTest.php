<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Comments;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Comments\CommentManager;
use Tabula\Comments\CommentsConfig;
use Tabula\Comments\DTO\CommentData;
use Tabula\Comments\DTO\MentionCandidate;
use Tabula\Comments\DTO\MentionContext;
use Tabula\Comments\Stores\ArrayCommentStore;
use Tabula\Comments\Stores\DatabaseCommentStore;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Contracts\CommentStore;
use Tabula\Contracts\MentionCandidateResolver;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Details\RowDetail;
use Tabula\Events\TableCommentCreated;
use Tabula\Events\TableCommentDeleted;
use Tabula\Events\TableCommentMentioned;
use Tabula\Events\TableCommentResolved;
use Tabula\Filters\CommentsFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\TabulaServiceProvider;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableCommentsEndpointTest extends TestCase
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

    public function test_opt_in_zero_routes_zero_queries_when_disabled_or_null_driver(): void
    {
        Order::create(['order_number' => 'ORD-1', 'amount_cents' => 100]);

        Route::table('/plain-orders', PlainNoCommentsTable::class)->name('plain.orders');
        Route::table('/opted-in-null-driver', CommentEnabledOrdersTable::class)->name('null.driver.orders');
        Route::table('/excluded-comments', CommentEnabledOrdersTable::class)
            ->withoutComments()
            ->name('excluded.comments');

        // 1. No comments.* routes registered for plain or withoutComments() tables
        $routeNames = collect(Route::getRoutes()->getRoutes())
            ->map(static fn ($r): ?string => $r->getName())
            ->filter()
            ->values()
            ->all();

        $this->assertNotContains('plain.orders.comments.index', $routeNames);
        $this->assertNotContains('plain.orders.comments.mentions', $routeNames);
        $this->assertNotContains('plain.orders.scoped.comments.index', $routeNames);
        $this->assertNotContains('excluded.comments.comments.index', $routeNames);
        $this->assertNotContains('excluded.comments.scoped.comments.index', $routeNames);
        $this->assertContains('null.driver.orders.comments.index', $routeNames);
        $this->assertContains('null.driver.orders.comments.mentions', $routeNames);
        $this->assertContains('null.driver.orders.scoped.comments.index', $routeNames);
        $this->assertContains('null.driver.orders.scoped.comments.mentions', $routeNames);

        // Mention route carries throttle middleware
        $mentionRoute = Route::getRoutes()->getByName('null.driver.orders.comments.mentions');
        $this->assertNotNull($mentionRoute);
        $this->assertContains('throttle:60,1', $mentionRoute->gatherMiddleware());

        // 2. Plain table: 0 tabula_comments queries, null schema/endpoints, no _comments on row
        DB::flushQueryLog();
        DB::enableQueryLog();
        $plainRes = $this->getJson('/plain-orders')->assertOk();
        $plainQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $commentQueries = array_filter($plainQueries, static fn (array $q): bool => str_contains($q['query'], 'tabula_comments'));
        $this->assertSame([], $commentQueries);
        $plainRes->assertJsonPath('schema.capabilities.comments', false)
            ->assertJsonPath('schema.comments', null)
            ->assertJsonPath('endpoints.comments', null)
            ->assertJsonPath('endpoints.comment_mentions', null);
        $this->assertArrayNotHasKey('_comments', $plainRes->json('data.0'));

        $this->assertSame('null', config('tabula.comments.driver'));
        $this->assertSame('60,1', config('tabula.routing.comments_mentions_throttle'));

        // 3. Opted-in table with default 'null' driver: stays cleanly disabled + 404 on comment endpoints
        config()->set('tabula.comments.driver', 'null');
        $nullRes = $this->getJson('/opted-in-null-driver')->assertOk();
        $nullRes->assertJsonPath('schema.capabilities.comments', false)
            ->assertJsonPath('schema.comments', null)
            ->assertJsonPath('endpoints.comments', null)
            ->assertJsonPath('endpoints.comment_mentions', null);

        $rowKey = (string) $nullRes->json('data.0._key');
        $this->getJson("/opted-in-null-driver/row/{$rowKey}/comments")->assertStatus(404);
        $this->getJson("/opted-in-null-driver/comments/mentions?row_key={$rowKey}")->assertStatus(404);
        $this->postJson('/opted-in-null-driver/set', [
            'operation' => 'create_comment',
            'row_key' => $rowKey,
            'body' => 'Should 404',
        ])->assertStatus(404);
    }

    public function test_fake_comments_custom_store_extension_and_embed_stripping(): void
    {
        $alex = new GenericUser(['id' => 10, 'name' => 'Alex Rivera', 'handle' => 'alex']);
        $order = Order::create(['order_number' => 'ORD-FAKE-1', 'amount_cents' => 500]);

        Route::table('/fake-orders', CommentEnabledOrdersTable::class)
            ->name('fake.orders');

        // 1. Tabula::fakeComments() swaps in ArrayCommentStore cleanly without DB writes
        $fakeStore = Tabula::fakeComments();
        $this->assertInstanceOf(ArrayCommentStore::class, $fakeStore);

        $initial = $this->actingAs($alex)->getJson('/fake-orders')->assertOk();
        $initial->assertJsonPath('schema.capabilities.comments', true)
            ->assertJsonPath('schema.comments.enabled', true);
        $rowKey = (string) $initial->json('data.0._key');

        $this->actingAs($alex)->postJson('/fake-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $rowKey,
            'body' => 'Fake store comment',
        ])->assertCreated();

        // Guest cannot call mark_comments_read even when table & view allow guests -> 403
        $this->app['auth']->forgetGuards();
        $guestInit = $this->getJson('/fake-orders')->assertOk();
        $guestKey = (string) $guestInit->json('data.0._key');
        $this->postJson('/fake-orders/set', [
            'operation' => 'mark_comments_read',
            'row_key' => $guestKey,
        ])->assertStatus(403);

        $fakeStore->assertCommentCount(1, (new CommentEnabledOrdersTable)->name());
        $fakeStore->assertCommentExists((string) $order->id, bodyContains: 'Fake store comment');
        $this->assertSame(0, DB::table('tabula_comments')->count());

        // 2. Public embed strips ALL comments capability/schema/filters/endpoints/_comments (even with 0 sensitive columns)
        $embedUrl = URL::signedRoute('fake.orders.embed');
        $embedJson = $this->getJson($embedUrl)->assertOk();
        $embedJson->assertJsonPath('schema.capabilities.comments', false)
            ->assertJsonPath('schema.comments', null)
            ->assertJsonPath('endpoints.comments', null)
            ->assertJsonPath('endpoints.comment_mentions', null)
            ->assertJsonPath('schema.filters', []);
        $this->assertArrayNotHasKey('_comments', $embedJson->json('data.0'));

        // Explicit unit check of stripPayloadForEmbed() with zero sensitive attributes
        /** @var TablePayloadSerializer $serializer */
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $fullPayload = $initial->json();
        $request = Request::create('/fake-orders/embed');
        $tableObj = new CommentEnabledOrdersTable;
        $configObj = $tableObj->resolveConfig();
        $stripped = $serializer->stripPayloadForEmbed($fullPayload, $tableObj, $configObj, $request);
        $this->assertFalse($stripped['schema']['capabilities']['comments']);
        $this->assertNull($stripped['schema']['comments']);
        $this->assertNull($stripped['endpoints']['comments']);
        $this->assertNull($stripped['endpoints']['comment_mentions']);
        $this->assertSame([], $stripped['schema']['filters']);
        $this->assertArrayNotHasKey('_comments', $stripped['data'][0]);

        Tabula::clearFakeComments();
        $this->getJson('/fake-orders')->assertOk()->assertJsonPath('schema.capabilities.comments', false);

        // 3. Invalid custom store extension throws InvalidArgumentException
        Tabula::extendCommentStore('broken_custom', static fn (): object => new \stdClass);
        config()->set('tabula.comments.driver', 'broken_custom');

        $this->expectException(InvalidArgumentException::class);
        $this->app->make(CommentManager::class)->driver('broken_custom');
    }

    public function test_full_http_lifecycle_batch_query_mentions_security_policies_events_and_idempotency(): void
    {
        config()->set('tabula.comments.driver', 'database');
        Event::fake([
            TableCommentCreated::class,
            TableCommentMentioned::class,
            TableCommentResolved::class,
            TableCommentDeleted::class,
        ]);

        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $alex = new GenericUser(['id' => 10, 'name' => 'Alex Rivera', 'handle' => 'alex', 'tenant' => 'alpha', 'is_admin' => true, 'role' => 'moderator']);
        $maya = new GenericUser(['id' => 42, 'name' => 'Maya Lin', 'handle' => 'maya', 'tenant' => 'alpha', 'is_admin' => false, 'role' => 'member']);
        $bobTenantB = new GenericUser(['id' => 99, 'name' => 'Bob Beta', 'handle' => 'bob', 'tenant' => 'beta', 'is_admin' => false, 'role' => 'member']);

        $orders = [];
        for ($i = 1; $i <= 5; $i++) {
            $orders[$i] = Order::create([
                'team_id' => $teamA->id,
                'order_number' => "ORD-LC-{$i}",
                'status' => 'pending',
                'amount_cents' => $i * 1000,
                'notes' => 'note',
                'internal_secret' => 'classified',
            ]);
        }
        $outOfScopeOrder = Order::create([
            'team_id' => $teamB->id,
            'order_number' => 'ORD-BETA-OUT',
            'status' => 'pending',
            'amount_cents' => 9999,
        ]);

        Route::table('/lifecycle-orders', FullLifecycleCommentsTable::class)->name('lc.orders');
        Route::table('/other-orders', PlainNoCommentsTable::class)->name('other.orders');

        // Seed 1 comment each on orders 1, 2, 3 (orders 4 and 5 remain comment-free)
        $init = $this->actingAs($alex)->getJson('/lifecycle-orders')->assertOk();
        $init->assertJsonPath('schema.capabilities.comments', true)
            ->assertJsonPath('schema.comments.mentions_enabled', true)
            ->assertJsonPath('schema.comments.can_create', true)
            ->assertJsonPath('schema.comments.can_resolve', true)
            ->assertJsonPath('schema.comments.can_moderate', true);

        // Verify 4-layer guard excluded masked_notes, internal_secret, admin_only (for Maya), excluded_status
        $mayaSchema = $this->actingAs($maya)->getJson('/lifecycle-orders')->assertOk();
        $commentable = $mayaSchema->json('schema.comments.commentable_columns');
        $this->assertContains('order_number', $commentable);
        $this->assertContains('amount_cents', $commentable);
        $this->assertNotContains('masked_notes', $commentable);
        $this->assertNotContains('internal_secret', $commentable);
        $this->assertNotContains('admin_only', $commentable);
        $this->assertNotContains('excluded_status', $commentable);

        $keys = [];
        foreach ($init->json('data') as $row) {
            $keys[$row['cells']['order_number']] = $row['_key'];
        }
        $rowKey1 = $keys['ORD-LC-1'];

        // Attempting to comment on blocked/masked/hidden column -> 422
        $this->actingAs($maya)->postJson('/lifecycle-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $rowKey1,
            'column_key' => 'masked_notes',
            'body' => 'Blocked col',
        ])->assertStatus(422)->assertJsonValidationErrors(['column_key']);

        $this->actingAs($maya)->postJson('/lifecycle-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $rowKey1,
            'column_key' => 'admin_only',
            'body' => 'Blocked admin col',
        ])->assertStatus(422)->assertJsonValidationErrors(['column_key']);

        // Cross-tenant mention_ids fails with opaque 422 and inserts 0 rows
        $this->actingAs($alex)->postJson('/lifecycle-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $rowKey1,
            'body' => 'Ping @bob from other tenant',
            'mention_ids' => ['99'],
        ])->assertStatus(422)->assertJsonValidationErrors(['mention_ids']);
        $this->assertSame(0, DB::table('tabula_comments')->count());

        // GET /comments/mentions returns only caller's tenant candidates
        $mentionSearch = $this->actingAs($alex)->getJson("/lifecycle-orders/comments/mentions?row_key={$rowKey1}&q=ma")->assertOk();
        $mentionSearch->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.id', '42')
            ->assertJsonPath('candidates.0.handle', 'maya');

        $now = CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);

        // Idempotent create_comment (with XSS payload & invalid avatar coerced to null)
        $createPayload = [
            'operation' => 'create_comment',
            'row_key' => $rowKey1,
            'column_key' => 'amount_cents',
            'body' => "<img src=x onerror=alert(1)> @maya check\x07",
            'mention_ids' => ['42'],
        ];
        $created = $this->actingAs($alex)
            ->postJson('/lifecycle-orders/set', $createPayload, ['Idempotency-Key' => 'idem-create-1'])
            ->assertCreated();

        $created->assertJsonPath('comment.body', '<img src=x onerror=alert(1)> @maya check')
            ->assertJsonPath('comment.author.avatar_url', null)
            ->assertJsonPath('row_summary.total', 1);
        $rootId = (string) $created->json('comment.id');

        // Replay with identical Idempotency-Key returns same 201 without creating second row
        $replay = $this->actingAs($alex)
            ->postJson('/lifecycle-orders/set', $createPayload, ['Idempotency-Key' => 'idem-create-1'])
            ->assertCreated();
        $this->assertSame($rootId, $replay->json('comment.id'));
        $this->assertSame(1, DB::table('tabula_comments')->count());

        Event::assertDispatched(TableCommentCreated::class, 1);
        Event::assertDispatched(TableCommentMentioned::class, 1);

        // Create hidden-column comment as Admin on ORD-LC-1, plus visible comments on ORD-LC-2 & ORD-LC-3
        $this->actingAs($alex)->postJson('/lifecycle-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $rowKey1,
            'column_key' => 'admin_only',
            'body' => 'Admin secret note',
        ])->assertCreated();

        $this->actingAs($alex)->postJson('/lifecycle-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $keys['ORD-LC-2'],
            'body' => 'Row note 2',
        ])->assertCreated();

        $this->actingAs($alex)->postJson('/lifecycle-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $keys['ORD-LC-3'],
            'body' => 'Row note 3',
        ])->assertCreated();

        // Maya fetches page -> strictly 1 batched query on tabula_comments, hidden admin_only comment NEVER leaked!
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = $this->actingAs($maya)->getJson('/lifecycle-orders')->assertOk();
        $pageQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $commentPageQueries = array_values(array_filter(
            $pageQueries,
            static fn (array $q): bool => str_contains($q['query'], 'tabula_comments'),
        ));
        $this->assertCount(1, $commentPageQueries);

        $pageRows = collect($page->json('data'))->keyBy('cells.order_number');
        $this->assertSame(1, $pageRows['ORD-LC-1']['_comments']['total']); // excludes admin_only!
        $this->assertTrue($pageRows['ORD-LC-1']['_comments']['unread']);
        $this->assertArrayNotHasKey('_comments', $pageRows['ORD-LC-4']);
        $this->assertArrayNotHasKey('_comments', $pageRows['ORD-LC-5']);

        // Maya fetches thread drawer with mark_read=1 -> clears unread, excludes admin_only, 422 on blocked col
        $this->actingAs($maya)->getJson("/lifecycle-orders/row/{$rowKey1}/comments?column_key=admin_only")->assertStatus(422);
        $threadsRes = $this->actingAs($maya)->getJson("/lifecycle-orders/row/{$rowKey1}/comments?mark_read=1")->assertOk();
        $threadsRes->assertJsonCount(1, 'threads')
            ->assertJsonPath('row_summary.unread', false);

        // Depth-1 reply succeeds; depth-2 reply -> 422
        $replyRes = $this->actingAs($maya)->postJson('/lifecycle-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $rowKey1,
            'parent_id' => $rootId,
            'body' => 'Depth-1 reply',
        ])->assertCreated();
        $replyId = (string) $replyRes->json('comment.id');

        $this->actingAs($maya)->postJson('/lifecycle-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $rowKey1,
            'parent_id' => $replyId,
            'body' => 'Depth-2 reply forbidden',
        ])->assertStatus(422)->assertJsonValidationErrors(['parent_id']);

        // Resolve reply -> 422; resolve/reopen root -> 200 & dispatches events
        $this->actingAs($alex)->postJson('/lifecycle-orders/set', [
            'operation' => 'resolve_comment',
            'row_key' => $rowKey1,
            'comment_id' => $replyId,
        ])->assertStatus(422);

        $this->actingAs($alex)->postJson('/lifecycle-orders/set', [
            'operation' => 'resolve_comment',
            'row_key' => $rowKey1,
            'comment_id' => $rootId,
        ])->assertOk()->assertJsonPath('comment.is_resolved', true);

        $this->actingAs($alex)->postJson('/lifecycle-orders/set', [
            'operation' => 'reopen_comment',
            'row_key' => $rowKey1,
            'comment_id' => $rootId,
        ])->assertOk()->assertJsonPath('comment.is_resolved', false);

        Event::assertDispatched(TableCommentResolved::class, 2);

        // Edit within window succeeds without re-firing mention for already-mentioned Maya; adds new mention only once
        $this->actingAs($alex)->postJson('/lifecycle-orders/set', [
            'operation' => 'update_comment',
            'row_key' => $rowKey1,
            'comment_id' => $rootId,
            'body' => 'Typo fix @maya',
            'mention_ids' => ['42'],
        ])->assertOk();
        Event::assertDispatched(TableCommentMentioned::class, 1);

        // Editing to add a NEW mention dispatches TableCommentMentioned ONLY for the newly added actor
        $this->actingAs($alex)->postJson('/lifecycle-orders/set', [
            'operation' => 'update_comment',
            'row_key' => $rowKey1,
            'comment_id' => $rootId,
            'body' => 'Typo fix @maya @alex',
            'mention_ids' => ['42', '10'],
        ])->assertOk();
        Event::assertDispatched(TableCommentMentioned::class, 2);
        Event::assertDispatched(TableCommentMentioned::class, static fn (TableCommentMentioned $ev): bool => $ev->mentionedActorIds === ['10']);

        // Non-owner Maya cannot edit Alex's comment -> 403
        $this->actingAs($maya)->postJson('/lifecycle-orders/set', [
            'operation' => 'update_comment',
            'row_key' => $rowKey1,
            'comment_id' => $rootId,
            'body' => 'Hijack',
        ])->assertStatus(403);

        // Advance time past edit_window_minutes(15) -> author gets 422 edit_window_expired
        CarbonImmutable::setTestNow($now->addMinutes(20));
        $this->actingAs($alex)->postJson('/lifecycle-orders/set', [
            'operation' => 'update_comment',
            'row_key' => $rowKey1,
            'comment_id' => $rootId,
            'body' => 'Too late',
        ])->assertStatus(422)->assertJsonValidationErrors(['comment_id']);
        CarbonImmutable::setTestNow();

        // Non-moderator Maya cannot delete Alex's root comment -> 403
        $this->actingAs($maya)->postJson('/lifecycle-orders/set', [
            'operation' => 'delete_comment',
            'row_key' => $rowKey1,
            'comment_id' => $rootId,
        ])->assertStatus(403);

        // Moderator Alex deletes root -> cascades to reply and fires TableCommentDeleted
        $this->actingAs($alex)->postJson('/lifecycle-orders/set', [
            'operation' => 'delete_comment',
            'row_key' => $rowKey1,
            'comment_id' => $rootId,
        ])->assertOk()->assertJsonPath('deleted_count', 2);

        Event::assertDispatched(TableCommentDeleted::class, 1);

        // Forged / out-of-scope row_key -> 403 / 404 without revealing comments
        $this->actingAs($alex)->getJson('/lifecycle-orders/row/tb1_forged_key/comments')->assertStatus(403);
        $this->actingAs($bobTenantB)->getJson("/lifecycle-orders/row/{$rowKey1}/comments")->assertStatus(403);

        $enc = $this->app->make(RowKeyEncoderManager::class);
        $lcTable = new FullLifecycleCommentsTable;
        $outScopeKey = $enc->encoder('encrypted')->encode($outOfScopeOrder->id, $enc->tableScope($lcTable), $enc->routeScope($lcTable));
        $this->actingAs($alex)->getJson("/lifecycle-orders/row/{$outScopeKey}/comments")->assertStatus(404);

        // Verify limit checks (maxCommentsPerRow & maxRepliesPerThread)
        Route::table('/limit-orders', LimitedCommentsTable::class)->name('limit.orders');
        $limitInit = $this->actingAs($alex)->getJson('/limit-orders')->assertOk();
        $limitKey = (string) $limitInit->json('data.0._key');
        $limitRoot = $this->actingAs($alex)->postJson('/limit-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $limitKey,
            'body' => 'Root 1',
        ])->assertCreated()->json('comment.id');
        $this->actingAs($alex)->postJson('/limit-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $limitKey,
            'parent_id' => $limitRoot,
            'body' => 'Reply 1',
        ])->assertCreated();
        // maxCommentsPerRow(2) reached
        $this->actingAs($alex)->postJson('/limit-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $limitKey,
            'body' => 'Over limit',
        ])->assertStatus(422);
    }

    public function test_laravel_policy_resolution_and_author_moderator_overrides(): void
    {
        config()->set('tabula.comments.driver', 'database');
        Order::create(['order_number' => 'ORD-POL-1', 'status' => 'pending', 'amount_cents' => 100]);

        Gate::policy(Order::class, OrderCommentsTestPolicy::class);
        Route::table('/policy-orders', PolicyBackedCommentsTable::class)->name('policy.orders');

        $allowed = new GenericUser(['id' => 1, 'name' => 'Allowed', 'can_view' => true, 'can_create' => true, 'can_resolve' => false, 'can_moderate' => false]);
        $denied = new GenericUser(['id' => 2, 'name' => 'Denied', 'can_view' => false, 'can_create' => false, 'can_resolve' => false, 'can_moderate' => false]);

        $deniedRes = $this->actingAs($denied)->getJson('/policy-orders')->assertOk();
        $deniedRes->assertJsonPath('schema.capabilities.comments', false)
            ->assertJsonPath('schema.comments', null);

        $allowedRes = $this->actingAs($allowed)->getJson('/policy-orders')->assertOk();
        $allowedRes->assertJsonPath('schema.capabilities.comments', true)
            ->assertJsonPath('schema.comments.can_create', true)
            ->assertJsonPath('schema.comments.can_resolve', false)
            ->assertJsonPath('schema.comments.can_moderate', false);

        $key = (string) $allowedRes->json('data.0._key');
        $cRes = $this->actingAs($allowed)->postJson('/policy-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $key,
            'body' => 'Policy comment',
        ])->assertCreated();
        $cId = (string) $cRes->json('comment.id');

        // resolveComment denied by policy -> 403
        $this->actingAs($allowed)->postJson('/policy-orders/set', [
            'operation' => 'resolve_comment',
            'row_key' => $key,
            'comment_id' => $cId,
        ])->assertStatus(403);

        // allowAuthorDelete(false) blocks author delete -> 403
        $this->actingAs($allowed)->postJson('/policy-orders/set', [
            'operation' => 'delete_comment',
            'row_key' => $key,
            'comment_id' => $cId,
        ])->assertStatus(403);
    }

    public function test_scoped_sub_table_comments_prune_doctor_and_octane_isolation(): void
    {
        config()->set('tabula.comments.driver', 'database');

        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $beta = Team::create(['name' => 'Beta', 'slug' => 'beta']);
        $order = Order::create(['team_id' => $acme->id, 'order_number' => 'ORD-SUB-1', 'amount_cents' => 100]);
        $item = OrderItem::create(['order_id' => $order->id, 'sku' => 'SKU-SUB-1', 'qty' => 2]);

        $userA = new GenericUser(['id' => 10, 'name' => 'User A', 'tenant' => 'alpha', 'is_admin' => false]);
        $userB = new GenericUser(['id' => 11, 'name' => 'User B', 'tenant' => 'alpha', 'is_admin' => true]);

        Route::table('/sub-orders', ParentWithCommentableSubTable::class)->name('sub.orders');

        $parentList = $this->actingAs($userA)->getJson('/sub-orders')->assertOk();
        $orderKey = (string) $parentList->json('data.0._key');
        $details = $this->actingAs($userA)->getJson("/sub-orders/row/{$orderKey}/details")->assertOk();

        $subCommentsTemplate = (string) $details->json('sub_tables.items.endpoints.comments');
        $subMentionsUrl = (string) $details->json('sub_tables.items.endpoints.comment_mentions');
        $subSetUrl = (string) $details->json('sub_tables.items.endpoints.set');
        $itemKey = (string) $details->json('sub_tables.items.data.0._key');

        $this->assertStringContainsString('/sub-orders/scoped/tb_sc_', $subCommentsTemplate);
        $this->assertStringContainsString('/comments/mentions', $subMentionsUrl);

        // Create comment on scoped sub-table item
        $this->actingAs($userA)->postJson($subSetUrl, [
            'operation' => 'create_comment',
            'row_key' => $itemKey,
            'column_key' => 'sku',
            'body' => 'Check SKU quantity',
        ])->assertCreated();

        $subThreadsUrl = str_replace('{rowKey}', $itemKey, $subCommentsTemplate);
        $this->actingAs($userA)->getJson($subThreadsUrl)
            ->assertOk()
            ->assertJsonCount(1, 'threads')
            ->assertJsonPath('threads.0.column_key', 'sku');

        $this->actingAs($userA)->getJson($subMentionsUrl."?row_key={$itemKey}&q=maya")
            ->assertOk()
            ->assertJsonPath('candidates.0.id', '42');

        // Publish group separation
        $corePublishes = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-migrations');
        $commentPublishes = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-comments-migrations');
        $this->assertCount(4, $corePublishes);
        $this->assertCount(3, $commentPublishes);

        // Doctor passes cleanly when DB tables exist, and fails when tabula_comments is dropped
        $healthyExit = Artisan::call('tabula:doctor', ['--path' => [__DIR__]]);
        $this->assertSame(0, $healthyExit);

        // PruneCommand removes old soft-deleted comments while keeping recent/active
        config()->set('tabula.comments.prune_deleted_after_days', 30);
        DB::table('tabula_comments')->insert([
            'id' => '01prune_old_ep_00000000001',
            'table_name' => 'scoped_comment_items',
            'subject_type' => OrderItem::class,
            'subject_id' => (string) $item->id,
            'tenant_scope' => 'alpha',
            'column_key' => null,
            'parent_id' => null,
            'author_id' => '10',
            'author_label' => 'User A',
            'body' => 'Aged',
            'is_resolved' => false,
            'deleted_at' => CarbonImmutable::now('UTC')->subDays(45)->format('Y-m-d H:i:s'),
            'created_at' => CarbonImmutable::now('UTC')->subDays(45)->format('Y-m-d H:i:s'),
            'updated_at' => CarbonImmutable::now('UTC')->subDays(45)->format('Y-m-d H:i:s'),
        ]);
        $this->artisan('tabula:prune')
            ->expectsOutputToContain('Comments: 1 soft-deleted comment(s).')
            ->assertSuccessful();
        $this->assertNull(DB::table('tabula_comments')->where('id', '01prune_old_ep_00000000001')->first());

        // Consecutive Octane-style requests under two users/column permissions stay strictly isolated
        Route::table('/octane-comments', FullLifecycleCommentsTable::class)->name('octane.comments');
        $this->actingAs($userA)->getJson('/octane-comments')->assertOk()
            ->assertJsonPath('schema.comments.commentable_columns', ['order_number', 'amount_cents']);
        $this->actingAs($userB)->getJson('/octane-comments')->assertOk()
            ->assertJsonPath('schema.comments.commentable_columns', ['order_number', 'amount_cents', 'admin_only']);

        // Missing DB table flagged by DoctorCommand
        Schema::drop('tabula_comments');
        DatabaseCommentStore::clearTableExistsCache();
        $exit = Artisan::call('tabula:doctor', ['--path' => [__DIR__]]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('tabula-comments-migrations', Artisan::output());

        unset($beta);
    }

    public function test_row_typed_policy_methods_allow_schema_gates_and_enforce_per_row_rules(): void
    {
        config()->set('tabula.comments.driver', 'database');

        $openOrder = Order::create(['order_number' => 'ORD-RP-OPEN', 'status' => 'open', 'amount_cents' => 1000]);
        $lowOrder = Order::create(['order_number' => 'ORD-RP-LOW', 'status' => 'open', 'amount_cents' => 100]);
        $lockedOrder = Order::create(['order_number' => 'ORD-RP-LOCKED', 'status' => 'locked_comments', 'amount_cents' => 1000]);
        $hiddenOrder = Order::create(['order_number' => 'ORD-RP-HIDDEN', 'status' => 'hidden_comments', 'amount_cents' => 1000]);
        $protectedOrder = Order::create(['order_number' => 'ORD-RP-PROTECTED', 'status' => 'protected', 'amount_cents' => 1000]);

        Gate::policy(Order::class, RowTypedOrderCommentsTestPolicy::class);
        Route::table('/row-policy-orders', RowTypedPolicyCommentsTable::class)->name('row.policy.orders');
        Route::table('/string-policy-orders', StringAbilityOverridePolicyCommentsTable::class)->name('string.policy.orders');

        $member = new GenericUser(['id' => 10, 'name' => 'Member', 'is_moderator' => false]);
        $moderator = new GenericUser(['id' => 20, 'name' => 'Moderator', 'is_moderator' => true]);
        $beforeDenied = new GenericUser(['id' => 30, 'name' => 'BeforeDenied', 'policy_before' => 'deny']);

        // 1. Guest with non-nullable User param on viewComments(GenericUser $user, Order $order) is denied at schema gate
        $guestRes = $this->getJson('/row-policy-orders')->assertOk();
        $guestRes->assertJsonPath('schema.capabilities.comments', false)
            ->assertJsonPath('schema.comments', null)
            ->assertJsonPath('endpoints.comments', null)
            ->assertJsonPath('endpoints.comment_mentions', null);

        // 2. Policy before() returning false still denies at schema gate
        $beforeRes = $this->actingAs($beforeDenied)->getJson('/row-policy-orders')->assertOk();
        $beforeRes->assertJsonPath('schema.capabilities.comments', false)
            ->assertJsonPath('schema.comments', null);

        // 3. Authenticated member gets enabled schema capabilities & mention endpoints despite row-typed (User, Order) methods
        $init = $this->actingAs($member)->getJson('/row-policy-orders')->assertOk();
        $init->assertJsonPath('schema.capabilities.comments', true)
            ->assertJsonPath('schema.comments.can_create', true)
            ->assertJsonPath('schema.comments.can_resolve', true)
            ->assertJsonPath('schema.comments.can_moderate', true);
        $this->assertNotNull($init->json('endpoints.comments'));
        $this->assertNotNull($init->json('endpoints.comment_mentions'));

        $keys = [];
        foreach ($init->json('data') as $row) {
            $keys[$row['cells']['order_number']] = $row['_key'];
        }

        // 4. Mentions endpoint succeeds on open row and enforces per-row createComment() on locked row
        $this->actingAs($member)->getJson('/row-policy-orders/comments/mentions?row_key='.$keys['ORD-RP-OPEN'].'&q=ma')
            ->assertOk()
            ->assertJsonPath('candidates.0.id', '42');
        $this->actingAs($member)->getJson('/row-policy-orders/comments/mentions?row_key='.$keys['ORD-RP-LOCKED'])
            ->assertStatus(403);

        // 5. Per-row viewComments() blocks hidden_comments row on GET and POST
        $this->actingAs($member)->getJson('/row-policy-orders/row/'.$keys['ORD-RP-HIDDEN'].'/comments')->assertStatus(403);
        $this->actingAs($member)->postJson('/row-policy-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $keys['ORD-RP-HIDDEN'],
            'body' => 'Should be denied',
        ])->assertStatus(403);

        // 6. Per-row createComment() blocks locked_comments row
        $this->actingAs($member)->postJson('/row-policy-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $keys['ORD-RP-LOCKED'],
            'body' => 'Locked row',
        ])->assertStatus(403);

        // 7. Create comments on open (amount=1000), low (amount=100), and protected rows; 3-arg resolveComment enforces amount >= 500
        $openCommentId = (string) $this->actingAs($member)->postJson('/row-policy-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $keys['ORD-RP-OPEN'],
            'body' => 'Open thread',
        ])->assertCreated()->json('comment.id');

        $lowCommentId = (string) $this->actingAs($member)->postJson('/row-policy-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $keys['ORD-RP-LOW'],
            'body' => 'Low amount thread',
        ])->assertCreated()->json('comment.id');

        $protectedCommentId = (string) $this->actingAs($member)->postJson('/row-policy-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $keys['ORD-RP-PROTECTED'],
            'body' => 'Protected thread',
        ])->assertCreated()->json('comment.id');

        // Thread serialization reflects per-row resolveComment(GenericUser, Order, CommentData)
        $this->actingAs($member)->getJson('/row-policy-orders/row/'.$keys['ORD-RP-OPEN'].'/comments')
            ->assertOk()
            ->assertJsonPath('threads.0.can_resolve', true);
        $this->actingAs($member)->getJson('/row-policy-orders/row/'.$keys['ORD-RP-LOW'].'/comments')
            ->assertOk()
            ->assertJsonPath('threads.0.can_resolve', false);

        $this->actingAs($member)->postJson('/row-policy-orders/set', [
            'operation' => 'resolve_comment',
            'row_key' => $keys['ORD-RP-LOW'],
            'comment_id' => $lowCommentId,
        ])->assertStatus(403);

        $this->actingAs($member)->postJson('/row-policy-orders/set', [
            'operation' => 'resolve_comment',
            'row_key' => $keys['ORD-RP-OPEN'],
            'comment_id' => $openCommentId,
        ])->assertOk()->assertJsonPath('comment.is_resolved', true);

        // 8. Per-row moderateComment() lets moderator delete another user's comment on open row, denies on protected row
        $this->actingAs($moderator)->postJson('/row-policy-orders/set', [
            'operation' => 'delete_comment',
            'row_key' => $keys['ORD-RP-PROTECTED'],
            'comment_id' => $protectedCommentId,
        ])->assertStatus(403);

        $this->actingAs($moderator)->postJson('/row-policy-orders/set', [
            'operation' => 'delete_comment',
            'row_key' => $keys['ORD-RP-OPEN'],
            'comment_id' => $openCommentId,
        ])->assertOk();

        // 9. String ability override on usePolicy() mirrors allowsSchemaLevel() at schema gate & enforces row checks
        $this->app['auth']->forgetGuards();
        $this->getJson('/string-policy-orders')->assertOk()
            ->assertJsonPath('schema.capabilities.comments', false)
            ->assertJsonPath('schema.comments', null);

        $strInit = $this->actingAs($member)->getJson('/string-policy-orders')->assertOk();
        $strInit->assertJsonPath('schema.capabilities.comments', true)
            ->assertJsonPath('schema.comments.can_create', true)
            ->assertJsonPath('schema.comments.can_resolve', true);

        $strKeys = [];
        foreach ($strInit->json('data') as $row) {
            $strKeys[$row['cells']['order_number']] = $row['_key'];
        }

        $this->actingAs($member)->getJson('/string-policy-orders/row/'.$strKeys['ORD-RP-HIDDEN'].'/comments')->assertStatus(403);
        $this->actingAs($member)->postJson('/string-policy-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $strKeys['ORD-RP-LOCKED'],
            'body' => 'Locked',
        ])->assertStatus(403);

        $strLowId = (string) $this->actingAs($member)->postJson('/string-policy-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $strKeys['ORD-RP-LOW'],
            'body' => 'Low',
        ])->assertCreated()->json('comment.id');

        $this->actingAs($member)->postJson('/string-policy-orders/set', [
            'operation' => 'resolve_comment',
            'row_key' => $strKeys['ORD-RP-LOW'],
            'comment_id' => $strLowId,
        ])->assertStatus(403);

        $strOpenId = (string) $this->actingAs($member)->postJson('/string-policy-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $strKeys['ORD-RP-OPEN'],
            'body' => 'Open',
        ])->assertCreated()->json('comment.id');

        $this->actingAs($member)->postJson('/string-policy-orders/set', [
            'operation' => 'resolve_comment',
            'row_key' => $strKeys['ORD-RP-OPEN'],
            'comment_id' => $strOpenId,
        ])->assertOk()->assertJsonPath('comment.is_resolved', true);

        // 10. Direct 3-arg resolveComment check with $comment = null does not throw ArgumentCountError or TypeError
        $tableObj = new RowTypedPolicyCommentsTable;
        $req = Request::create('/row-policy-orders');
        $req->setUserResolver(static fn (): GenericUser => $member);
        $this->assertFalse(PolicyResolver::authorizeResolveComment(
            $tableObj->resolveConfig()->getCommentsConfig(),
            $tableObj,
            $tableObj->resolveConfig(),
            $req,
            $openOrder,
            null,
        ));
        $this->assertTrue(PolicyResolver::authorizeResolveComment(
            $tableObj->resolveConfig()->getCommentsConfig(),
            $tableObj,
            $tableObj->resolveConfig(),
            $req,
            $openOrder,
            new CommentData(
                id: 'c1',
                tableName: 'orders',
                subjectType: Order::class,
                subjectId: (string) $openOrder->id,
                tenantScope: '__global__',
                columnKey: null,
                parentId: null,
                authorType: 'User',
                authorId: '10',
                authorLabel: 'Member',
                authorHandle: null,
                authorAvatarUrl: null,
                body: 'ok',
                mentions: [],
                isResolved: false,
                resolvedAt: null,
                resolvedById: null,
                resolvedByLabel: null,
                editedAt: null,
                createdAt: CarbonImmutable::now('UTC'),
                updatedAt: CarbonImmutable::now('UTC'),
            ),
        ));

        unset($lowOrder, $lockedOrder, $hiddenOrder, $protectedOrder);
    }

    public function test_authorize_many_blocks_comment_reads_mentions_and_writes_on_denied_rows_without_leaking(): void
    {
        config()->set('tabula.comments.driver', 'database');

        $allowedOrder = Order::create(['order_number' => 'ORD-AM-OK', 'amount_cents' => 200]);
        $deniedOrder = Order::create(['order_number' => 'ORD-AM-DENIED', 'amount_cents' => 900]);

        $admin = new GenericUser(['id' => 1, 'name' => 'Admin', 'can_see_denied' => true]);
        $restricted = new GenericUser(['id' => 2, 'name' => 'Restricted', 'can_see_denied' => false]);

        Route::table('/am-eloquent-orders', AuthorizeManyEloquentCommentsTable::class)->name('am.eloquent');
        Route::table('/am-ds-items', AuthorizeManyDataSourceCommentsTable::class)->name('am.ds');

        // Seed comment on denied row as admin
        $adminInit = $this->actingAs($admin)->getJson('/am-eloquent-orders')->assertOk();
        $adminKeys = [];
        foreach ($adminInit->json('data') as $row) {
            $adminKeys[$row['cells']['order_number']] = $row['_key'];
        }

        $deniedCommentId = (string) $this->actingAs($admin)->postJson('/am-eloquent-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $adminKeys['ORD-AM-DENIED'],
            'body' => 'Confidential row note',
        ])->assertCreated()->json('comment.id');

        $allowedCommentId = (string) $this->actingAs($admin)->postJson('/am-eloquent-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $adminKeys['ORD-AM-OK'],
            'body' => 'Public row note',
        ])->assertCreated()->json('comment.id');

        // Encode keys directly for restricted user (whose authorizeMany denies ORD-AM-DENIED)
        $enc = $this->app->make(RowKeyEncoderManager::class);
        $elTable = new AuthorizeManyEloquentCommentsTable;
        $deniedKey = $enc->encoder('encrypted')->encode($deniedOrder->id, $enc->tableScope($elTable), $enc->routeScope($elTable));
        $allowedKey = $enc->encoder('encrypted')->encode($allowedOrder->id, $enc->tableScope($elTable), $enc->routeScope($elTable));

        // Restricted user gets 404 on ALL comment endpoints for denied row (never leaks comments)
        $this->actingAs($restricted)->getJson("/am-eloquent-orders/row/{$deniedKey}/comments")->assertStatus(404);
        $this->actingAs($restricted)->getJson("/am-eloquent-orders/comments/mentions?row_key={$deniedKey}")->assertStatus(404);

        foreach ([
            ['operation' => 'create_comment', 'row_key' => $deniedKey, 'body' => 'Leak'],
            ['operation' => 'update_comment', 'row_key' => $deniedKey, 'comment_id' => $deniedCommentId, 'body' => 'Hijack'],
            ['operation' => 'delete_comment', 'row_key' => $deniedKey, 'comment_id' => $deniedCommentId],
            ['operation' => 'resolve_comment', 'row_key' => $deniedKey, 'comment_id' => $deniedCommentId],
            ['operation' => 'mark_comments_read', 'row_key' => $deniedKey],
        ] as $opPayload) {
            $this->actingAs($restricted)->postJson('/am-eloquent-orders/set', $opPayload)->assertStatus(404);
        }

        // Allowed row works normally for restricted user
        $this->actingAs($restricted)->getJson("/am-eloquent-orders/row/{$allowedKey}/comments")
            ->assertOk()
            ->assertJsonPath('threads.0.id', $allowedCommentId);
        $this->actingAs($restricted)->getJson("/am-eloquent-orders/comments/mentions?row_key={$allowedKey}")->assertOk();
        $this->actingAs($restricted)->postJson('/am-eloquent-orders/set', [
            'operation' => 'mark_comments_read',
            'row_key' => $allowedKey,
        ])->assertOk();

        // Custom DataSource path also enforces authorizeMany()
        $dsTable = new AuthorizeManyDataSourceCommentsTable;
        $dsDeniedKey = $enc->encoder('encrypted')->encode('ds-denied', $enc->tableScope($dsTable), $enc->routeScope($dsTable));
        $dsAllowedKey = $enc->encoder('encrypted')->encode('ds-ok', $enc->tableScope($dsTable), $enc->routeScope($dsTable));

        $this->actingAs($restricted)->getJson("/am-ds-items/row/{$dsDeniedKey}/comments")->assertStatus(404);
        $this->actingAs($restricted)->getJson("/am-ds-items/comments/mentions?row_key={$dsDeniedKey}")->assertStatus(404);
        $this->actingAs($restricted)->postJson('/am-ds-items/set', [
            'operation' => 'create_comment',
            'row_key' => $dsDeniedKey,
            'body' => 'DS denied',
        ])->assertStatus(404);

        $this->actingAs($restricted)->postJson('/am-ds-items/set', [
            'operation' => 'create_comment',
            'row_key' => $dsAllowedKey,
            'body' => 'DS allowed',
        ])->assertCreated();
        $this->actingAs($restricted)->getJson("/am-ds-items/row/{$dsAllowedKey}/comments")
            ->assertOk()
            ->assertJsonCount(1, 'threads');
    }

    public function test_concurrent_delete_during_reply_create_and_update_returns_404_with_zero_orphans_or_events(): void
    {
        config()->set('tabula.comments.driver', 'database');

        $order = Order::create(['order_number' => 'ORD-RACE-1', 'amount_cents' => 500]);
        $alex = new GenericUser(['id' => 10, 'name' => 'Alex Rivera', 'handle' => 'alex', 'role' => 'moderator']);

        Route::table('/race-orders', RaceSimulatingCommentsTable::class)->name('race.orders');

        $init = $this->actingAs($alex)->getJson('/race-orders')->assertOk();
        $rowKey = (string) $init->json('data.0._key');

        $rootRes = $this->actingAs($alex)->postJson('/race-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $rowKey,
            'body' => 'Root thread',
        ])->assertCreated();
        $rootId = (string) $rootRes->json('comment.id');

        // Configure race hook: delete $rootId mid-flight inside MentionCandidateResolver::resolveByIds()
        RaceConditionMentionResolver::$onResolveDelete = [
            'comment_id' => $rootId,
            'table_name' => (new RaceSimulatingCommentsTable)->name(),
            'subject_type' => Order::class,
            'subject_id' => (string) $order->id,
        ];

        Event::fake([
            TableCommentCreated::class,
            TableCommentMentioned::class,
            TableCommentResolved::class,
        ]);

        // 1. Concurrent reply creation while root is deleted mid-flight -> 404 (not 500), 0 active replies, 0 mentions, 0 events
        $this->actingAs($alex)->postJson('/race-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $rowKey,
            'parent_id' => $rootId,
            'body' => 'Concurrent reply @maya',
            'mention_ids' => ['42'],
        ])->assertStatus(404);

        $this->assertSame(0, DB::table('tabula_comments')->whereNull('deleted_at')->count());
        $this->assertSame(0, DB::table('tabula_comment_mentions')->count());
        Event::assertNotDispatched(TableCommentCreated::class);
        Event::assertNotDispatched(TableCommentMentioned::class);

        // 2. Recreate comment, then simulate concurrent delete mid-flight during update_comment -> 404, 0 mentions, 0 events
        RaceConditionMentionResolver::$onResolveDelete = null;
        $targetId = (string) $this->actingAs($alex)->postJson('/race-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $rowKey,
            'body' => 'Target comment',
        ])->assertCreated()->json('comment.id');

        RaceConditionMentionResolver::$onResolveDelete = [
            'comment_id' => $targetId,
            'table_name' => (new RaceSimulatingCommentsTable)->name(),
            'subject_type' => Order::class,
            'subject_id' => (string) $order->id,
        ];

        $this->actingAs($alex)->postJson('/race-orders/set', [
            'operation' => 'update_comment',
            'row_key' => $rowKey,
            'comment_id' => $targetId,
            'body' => 'Edited after concurrent delete @maya',
            'mention_ids' => ['42'],
        ])->assertStatus(404);

        $this->assertSame(0, DB::table('tabula_comments')->whereNull('deleted_at')->count());
        $this->assertSame(0, DB::table('tabula_comment_mentions')->count());
        Event::assertNotDispatched(TableCommentMentioned::class);

        RaceConditionMentionResolver::$onResolveDelete = null;
    }

    public function test_invalid_cursor_returns_422_after_auth_and_before_mark_read(): void
    {
        config()->set('tabula.comments.driver', 'database');

        $openOrder = Order::create(['order_number' => 'ORD-CUR-OPEN', 'status' => 'open', 'amount_cents' => 1000]);
        $hiddenOrder = Order::create(['order_number' => 'ORD-CUR-HIDDEN', 'status' => 'hidden_comments', 'amount_cents' => 1000]);
        $missingOrder = Order::create(['order_number' => 'ORD-CUR-GONE', 'status' => 'open', 'amount_cents' => 1000]);

        Gate::policy(Order::class, RowTypedOrderCommentsTestPolicy::class);
        Route::table('/cursor-policy-orders', RowTypedPolicyCommentsTable::class)->name('cursor.policy.orders');

        $author = new GenericUser(['id' => 10, 'name' => 'Author', 'is_moderator' => false]);
        $viewer = new GenericUser(['id' => 20, 'name' => 'Viewer', 'is_moderator' => false]);

        $init = $this->actingAs($author)->getJson('/cursor-policy-orders')->assertOk();
        $keys = [];

        foreach ($init->json('data') as $row) {
            $keys[$row['cells']['order_number']] = $row['_key'];
        }

        $this->actingAs($author)->postJson('/cursor-policy-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $keys['ORD-CUR-OPEN'],
            'body' => 'Unread thread for viewer',
        ])->assertCreated();

        $missingOrder->delete();

        $encodeCursor = static fn (array $payload): string => rtrim(
            strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'),
            '=',
        );

        $badCursors = [
            $encodeCursor(['t' => 'not-a-timestamp', 'id' => '1']),
            $encodeCursor(['t' => '2026-02-31 00:00:00', 'id' => '1']),
            '!!!invalid-base64!!!',
        ];

        // 404 on missing row and 403 on row-level denied row take precedence over 422 cursor validation
        $this->actingAs($viewer)
            ->getJson('/cursor-policy-orders/row/'.$keys['ORD-CUR-GONE'].'/comments?cursor='.$badCursors[0].'&mark_read=1')
            ->assertStatus(404);

        $this->actingAs($viewer)
            ->getJson('/cursor-policy-orders/row/'.$keys['ORD-CUR-HIDDEN'].'/comments?cursor='.$badCursors[0].'&mark_read=1')
            ->assertStatus(403);

        // Malformed / impossible cursors return 422 on 'cursor' and do NOT mark comments read
        foreach ($badCursors as $badCursor) {
            $this->actingAs($viewer)
                ->getJson('/cursor-policy-orders/row/'.$keys['ORD-CUR-OPEN'].'/comments?cursor='.urlencode($badCursor).'&mark_read=1')
                ->assertStatus(422)
                ->assertJsonValidationErrors(['cursor']);
        }

        $this->assertSame(0, DB::table('tabula_comment_reads')->where('actor_id', '20')->count());

        $unreadPage = $this->actingAs($viewer)->getJson('/cursor-policy-orders')->assertOk();
        $openSummary = collect($unreadPage->json('data'))->firstWhere('cells.order_number', 'ORD-CUR-OPEN')['_comments'] ?? null;
        $this->assertTrue($openSummary['unread'] ?? false);

        // Empty cursor is normalized cleanly, marks read, and returns 200 OK
        $this->actingAs($viewer)
            ->getJson('/cursor-policy-orders/row/'.$keys['ORD-CUR-OPEN'].'/comments?cursor=&mark_read=1')
            ->assertOk()
            ->assertJsonCount(1, 'threads')
            ->assertJsonPath('row_summary.unread', false);

        $this->assertSame(1, DB::table('tabula_comment_reads')->where('actor_id', '20')->count());

        // Valid cursor round-trip continues to paginate cleanly
        $this->actingAs($author)->postJson('/cursor-policy-orders/set', [
            'operation' => 'create_comment',
            'row_key' => $keys['ORD-CUR-OPEN'],
            'body' => 'Second thread for valid cursor',
        ])->assertCreated();

        $page1 = $this->actingAs($viewer)
            ->getJson('/cursor-policy-orders/row/'.$keys['ORD-CUR-OPEN'].'/comments?limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'threads')
            ->assertJsonPath('has_more', true);

        $nextCursor = (string) $page1->json('next_cursor');
        $this->assertNotSame('', $nextCursor);

        $this->actingAs($viewer)
            ->getJson('/cursor-policy-orders/row/'.$keys['ORD-CUR-OPEN'].'/comments?limit=1&cursor='.urlencode($nextCursor))
            ->assertOk()
            ->assertJsonCount(1, 'threads')
            ->assertJsonPath('has_more', false);

        unset($openOrder, $hiddenOrder);
    }

    public function test_policy_resolver_evaluates_distinct_array_and_scalar_rows_independently_on_same_request(): void
    {
        $user = new GenericUser(['id' => 10, 'name' => 'Alex']);
        $request = Request::create('/array-row-comments');
        $request->setUserResolver(static fn (): GenericUser => $user);

        $calls = [
            'view' => 0,
            'create' => 0,
            'moderate' => 0,
            'resolve' => 0,
            'scalar' => 0,
        ];

        $commentsConfig = CommentsConfig::make()
            ->authorizeView(static function (Request $req, mixed $row) use (&$calls): bool {
                $calls['view']++;

                return is_array($row) ? (bool) ($row['can_view'] ?? false) : false;
            })
            ->authorizeCreate(static function (Request $req, mixed $row) use (&$calls): bool {
                $calls['create']++;

                return is_array($row) ? (bool) ($row['can_create'] ?? false) : false;
            })
            ->authorizeModerate(static function (Request $req, mixed $row) use (&$calls): bool {
                $calls['moderate']++;

                return is_array($row) ? (bool) ($row['can_moderate'] ?? false) : false;
            })
            ->authorizeResolve(static function (Request $req, mixed $row, ?CommentData $comment) use (&$calls): bool {
                $calls['resolve']++;

                return is_array($row) && (bool) ($row['can_resolve'] ?? false) && $comment?->authorId !== '999';
            });

        $table = new ArrayRowPolicyCommentsTable;
        $config = $table->resolveConfig();

        $rowAllowed = ['id' => 'ds-1', 'can_view' => true, 'can_create' => true, 'can_moderate' => true, 'can_resolve' => true];
        $rowDenied = ['id' => 'ds-2', 'can_view' => false, 'can_create' => false, 'can_moderate' => false, 'can_resolve' => false];

        $comment = new CommentData(
            id: '01arr_cmt_000000000000001',
            tableName: 'array_row_policy_comments',
            subjectType: ArrayRowPolicyCommentsTable::class,
            subjectId: 'ds-1',
            tenantScope: '__global__',
            columnKey: null,
            parentId: null,
            authorType: 'User',
            authorId: '10',
            authorLabel: 'Alex',
            authorHandle: null,
            authorAvatarUrl: null,
            body: 'Array row note',
            mentions: [],
            isResolved: false,
            resolvedAt: null,
            resolvedById: null,
            resolvedByLabel: null,
            editedAt: null,
            createdAt: CarbonImmutable::now('UTC'),
            updatedAt: CarbonImmutable::now('UTC'),
        );

        // Identical array row hits WeakMap cache; distinct array row evaluates independently on the same Request
        $this->assertTrue(PolicyResolver::authorizeViewComments($commentsConfig, $table, $config, $request, $rowAllowed));
        $this->assertTrue(PolicyResolver::authorizeViewComments($commentsConfig, $table, $config, $request, $rowAllowed));
        $this->assertFalse(PolicyResolver::authorizeViewComments($commentsConfig, $table, $config, $request, $rowDenied));
        $this->assertSame(2, $calls['view']);

        $this->assertTrue(PolicyResolver::authorizeCreateComment($commentsConfig, $table, $config, $request, $rowAllowed));
        $this->assertTrue(PolicyResolver::authorizeCreateComment($commentsConfig, $table, $config, $request, $rowAllowed));
        $this->assertFalse(PolicyResolver::authorizeCreateComment($commentsConfig, $table, $config, $request, $rowDenied));
        $this->assertSame(2, $calls['create']);

        $this->assertTrue(PolicyResolver::authorizeModerateComment($commentsConfig, $table, $config, $request, $rowAllowed));
        $this->assertTrue(PolicyResolver::authorizeModerateComment($commentsConfig, $table, $config, $request, $rowAllowed));
        $this->assertFalse(PolicyResolver::authorizeModerateComment($commentsConfig, $table, $config, $request, $rowDenied));
        $this->assertSame(2, $calls['moderate']);

        $this->assertTrue(PolicyResolver::authorizeResolveComment($commentsConfig, $table, $config, $request, $rowAllowed, $comment));
        $this->assertTrue(PolicyResolver::authorizeResolveComment($commentsConfig, $table, $config, $request, $rowAllowed, $comment));
        $this->assertFalse(PolicyResolver::authorizeResolveComment($commentsConfig, $table, $config, $request, $rowDenied, $comment));
        $this->assertSame(2, $calls['resolve']);

        // Scalar rows (string, int, zero, empty string) also evaluate independently and remain memoized per value
        $scalarConfig = CommentsConfig::make()
            ->authorizeView(static function (Request $req, mixed $row) use (&$calls): bool {
                $calls['scalar']++;

                return in_array($row, ['alpha', 1, ''], true);
            });

        $this->assertTrue(PolicyResolver::authorizeViewComments($scalarConfig, $table, $config, $request, 'alpha'));
        $this->assertTrue(PolicyResolver::authorizeViewComments($scalarConfig, $table, $config, $request, 'alpha'));
        $this->assertFalse(PolicyResolver::authorizeViewComments($scalarConfig, $table, $config, $request, 'beta'));
        $this->assertTrue(PolicyResolver::authorizeViewComments($scalarConfig, $table, $config, $request, 1));
        $this->assertFalse(PolicyResolver::authorizeViewComments($scalarConfig, $table, $config, $request, 2));
        $this->assertTrue(PolicyResolver::authorizeViewComments($scalarConfig, $table, $config, $request, ''));
        $this->assertFalse(PolicyResolver::authorizeViewComments($scalarConfig, $table, $config, $request, 0));
        $this->assertSame(6, $calls['scalar']);

        // Policy-class-backed CollectionDataSource table evaluates array rows independently on the same Request
        ArrayRowCommentsTestPolicy::$counts = ['view' => 0, 'create' => 0, 'moderate' => 0, 'resolve' => 0];
        $policyCommentsConfig = $config->getCommentsConfig();
        $this->assertNotNull($policyCommentsConfig);

        $this->assertTrue(PolicyResolver::authorizeViewComments($policyCommentsConfig, $table, $config, $request, $rowAllowed));
        $this->assertFalse(PolicyResolver::authorizeViewComments($policyCommentsConfig, $table, $config, $request, $rowDenied));
        $this->assertTrue(PolicyResolver::authorizeViewComments($policyCommentsConfig, $table, $config, $request, $rowAllowed));
        $this->assertSame(2, ArrayRowCommentsTestPolicy::$counts['view']);

        $this->assertTrue(PolicyResolver::authorizeCreateComment($policyCommentsConfig, $table, $config, $request, $rowAllowed));
        $this->assertFalse(PolicyResolver::authorizeCreateComment($policyCommentsConfig, $table, $config, $request, $rowDenied));
        $this->assertSame(2, ArrayRowCommentsTestPolicy::$counts['create']);

        $this->assertTrue(PolicyResolver::authorizeModerateComment($policyCommentsConfig, $table, $config, $request, $rowAllowed));
        $this->assertFalse(PolicyResolver::authorizeModerateComment($policyCommentsConfig, $table, $config, $request, $rowDenied));
        $this->assertSame(2, ArrayRowCommentsTestPolicy::$counts['moderate']);

        $this->assertTrue(PolicyResolver::authorizeResolveComment($policyCommentsConfig, $table, $config, $request, $rowAllowed, $comment));
        $this->assertFalse(PolicyResolver::authorizeResolveComment($policyCommentsConfig, $table, $config, $request, $rowDenied, $comment));
        $this->assertSame(2, ArrayRowCommentsTestPolicy::$counts['resolve']);
    }
}

final class EndpointMentionResolver implements MentionCandidateResolver
{
    public function search(string $query, MentionContext $context, int $limit = 10): array
    {
        $tenant = $context->tenantScope ?? 'alpha';
        $all = [
            'alpha' => [
                new MentionCandidate('10', 'Alex Rivera', 'alex', subtitle: 'Ops'),
                new MentionCandidate('42', 'Maya Lin', 'maya', 'https://cdn.example.test/42.png', 'Finance'),
            ],
            'beta' => [
                new MentionCandidate('99', 'Bob Beta', 'bob', subtitle: 'Beta'),
            ],
        ];

        $matches = [];

        foreach ($all[$tenant] ?? [] as $c) {
            if ($query === '' || str_contains(strtolower($c->label.$c->handle), strtolower($query))) {
                $matches[] = $c;
            }
        }

        return array_slice($matches, 0, $limit);
    }

    public function resolveByIds(array $actorIds, MentionContext $context): array
    {
        $tenant = $context->tenantScope ?? 'alpha';
        $byTenant = [
            'alpha' => [
                '10' => new MentionCandidate('10', 'Alex Rivera', 'alex'),
                '42' => new MentionCandidate('42', 'Maya Lin', 'maya', 'https://cdn.example.test/42.png', 'Finance'),
            ],
            'beta' => [
                '99' => new MentionCandidate('99', 'Bob Beta', 'bob'),
            ],
        ];

        $scoped = $byTenant[$tenant] ?? [];
        $out = [];

        foreach ($actorIds as $id) {
            if (isset($scoped[$id])) {
                $out[$id] = $scoped[$id];
            }
        }

        return $out;
    }
}

final class PlainNoCommentsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents'),
        ];
    }
}

final class CommentEnabledOrdersTable extends AbstractTable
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
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->comments(
                CommentsConfig::make()
                    ->mentions(EndpointMentionResolver::class)
                    ->authorizeView(true)
                    ->authorizeCreate(static fn (Request $r): bool => $r->user() !== null),
            );
    }
}

final class FullLifecycleCommentsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null && (($request->user()->tenant ?? 'alpha') === 'alpha');
    }

    public function query(): Builder
    {
        $alphaId = Team::query()->where('slug', 'alpha')->value('id');

        return Order::query()->when($alphaId !== null, static fn (Builder $q): Builder => $q->where('team_id', $alphaId))->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents'),
            TextColumn::make('masked_notes')->attribute('notes')->component(MaskedTextCell::make()),
            TextColumn::make('internal_secret')->sensitive(),
            TextColumn::make('excluded_status')->attribute('status'),
            TextColumn::make('admin_only')
                ->attribute('currency')
                ->visible(static fn (Request $req): bool => (bool) ($req->user()?->is_admin ?? false)),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->comments(
            CommentsConfig::make()
                ->scopeResolver(static fn (Request $req): string => (string) ($req->user()?->tenant ?? 'alpha'))
                ->excludeColumns(['excluded_status'])
                ->allowEditWindowMinutes(15)
                ->allowModeratorEdit(false)
                ->actorProfileResolver(static fn (mixed $user): array => [
                    'label' => $user->name,
                    'handle' => $user->handle,
                    'avatar_url' => 'javascript:alert(1)',
                ])
                ->mentions(EndpointMentionResolver::class)
                ->authorizeView(true)
                ->authorizeCreate(static fn (Request $req): bool => $req->user() !== null)
                ->authorizeResolve(static fn (Request $req): bool => $req->user() !== null)
                ->authorizeModerate(static fn (Request $req): bool => ($req->user()?->role ?? null) === 'moderator'),
        );
    }
}

final class LimitedCommentsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->comments(
            CommentsConfig::make()
                ->maxCommentsPerRow(2)
                ->maxRepliesPerThread(1)
                ->authorizeView(true)
                ->authorizeCreate(static fn (Request $req): bool => $req->user() !== null),
        );
    }
}

final class OrderCommentsTestPolicy
{
    public function viewAny(mixed $user): bool
    {
        return true;
    }

    public function viewComments(mixed $user): bool
    {
        return (bool) ($user->can_view ?? false);
    }

    public function createComment(mixed $user): bool
    {
        return (bool) ($user->can_create ?? false);
    }

    public function resolveComment(mixed $user): bool
    {
        return (bool) ($user->can_resolve ?? false);
    }

    public function moderateComment(mixed $user): bool
    {
        return (bool) ($user->can_moderate ?? false);
    }
}

final class PolicyBackedCommentsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy()
            ->comments(
                CommentsConfig::make()
                    ->allowAuthorDelete(false),
            );
    }
}

final class ScopedCommentItemsSubTable extends AbstractTable
{
    public function query(): Builder
    {
        $parent = $this->context()->parent('order');
        $orderId = $parent instanceof Order ? $parent->id : $parent;

        return OrderItem::query()->when($orderId !== null, static fn (Builder $q): Builder => $q->where('order_id', $orderId));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            TextColumn::make('qty'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->comments(
            CommentsConfig::make()
                ->scopeResolver(static fn (Request $req): string => (string) ($req->user()?->tenant ?? 'alpha'))
                ->mentions(EndpointMentionResolver::class)
                ->authorizeView(true)
                ->authorizeCreate(static fn (Request $req): bool => $req->user() !== null),
        );
    }
}

final class ParentWithCommentableSubTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->comments(
            CommentsConfig::make()
                ->scopeResolver(static fn (Request $req): string => (string) ($req->user()?->tenant ?? 'alpha'))
                ->authorizeView(true),
        );
    }

    public function rowComponent(): RowComponent
    {
        return ExpandableRow::make()
            ->detail(static function (RowDetail $detail, Order $order): void {
                $detail
                    ->heading($order->order_number)
                    ->subTable('items', ScopedCommentItemsSubTable::class);
            });
    }
}

final class RowTypedOrderCommentsTestPolicy
{
    public function before(?GenericUser $user, string $ability): ?bool
    {
        if ($ability !== 'viewAny' && ($user?->policy_before ?? null) === 'deny') {
            return false;
        }

        return null;
    }

    public function viewAny(?GenericUser $user = null): bool
    {
        return true;
    }

    public function viewComments(GenericUser $user, Order $order): bool
    {
        return $order->status !== 'hidden_comments';
    }

    public function createComment(GenericUser $user, Order $order): bool
    {
        return $order->status !== 'locked_comments';
    }

    public function resolveComment(GenericUser $user, Order $order, CommentData $comment): bool
    {
        return $order->amount_cents >= 500 && $comment->authorId !== '999';
    }

    public function moderateComment(GenericUser $user, Order $order): bool
    {
        return (bool) ($user->is_moderator ?? false) && $order->status !== 'protected';
    }

    public function resolveOrderComments(GenericUser $user, Order $order): bool
    {
        return $order->amount_cents >= 500;
    }
}

final class RowTypedPolicyCommentsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy()
            ->comments(
                CommentsConfig::make()
                    ->mentions(EndpointMentionResolver::class),
            );
    }
}

final class StringAbilityOverridePolicyCommentsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy()
            ->comments(
                CommentsConfig::make()
                    ->authorizeView('viewComments')
                    ->authorizeCreate('createComment')
                    ->authorizeResolve('resolveOrderComments'),
            );
    }
}

final class AuthorizeManyEloquentCommentsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function authorizeMany(Collection $pageModels, Request $request): void
    {
        if ($request->user()?->can_see_denied ?? false) {
            return;
        }

        foreach ($pageModels as $model) {
            if ($model instanceof Order && $model->order_number === 'ORD-AM-DENIED') {
                throw new AuthorizationException('Row is denied.');
            }
        }
    }

    public function configure(TableConfig $config): void
    {
        $config->comments(
            CommentsConfig::make()
                ->mentions(EndpointMentionResolver::class)
                ->authorizeView(true)
                ->authorizeCreate(true)
                ->authorizeResolve(true)
                ->authorizeModerate(true),
        );
    }
}

final class AuthorizeManyDataSourceCommentsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function dataSource(): CollectionDataSource
    {
        return CollectionDataSource::make([
            ['id' => 'ds-ok', 'label' => 'Allowed Item'],
            ['id' => 'ds-denied', 'label' => 'Denied Item'],
        ]);
    }

    public function columns(): array
    {
        return [TextColumn::make('label')];
    }

    public function authorizeMany(Collection $pageModels, Request $request): void
    {
        if ($request->user()?->can_see_denied ?? false) {
            return;
        }

        foreach ($pageModels as $row) {
            if (is_array($row) && ($row['id'] ?? null) === 'ds-denied') {
                throw new AuthorizationException('DataSource row is denied.');
            }
        }
    }

    public function configure(TableConfig $config): void
    {
        $config->comments(
            CommentsConfig::make()
                ->mentions(EndpointMentionResolver::class)
                ->authorizeView(true)
                ->authorizeCreate(true),
        );
    }
}

final class RaceConditionMentionResolver implements MentionCandidateResolver
{
    /** @var array{comment_id: string, table_name: string, subject_type: string, subject_id: string}|null */
    public static ?array $onResolveDelete = null;

    public function search(string $query, MentionContext $context, int $limit = 10): array
    {
        return [
            new MentionCandidate('42', 'Maya Lin', 'maya'),
        ];
    }

    public function resolveByIds(array $actorIds, MentionContext $context): array
    {
        if (self::$onResolveDelete !== null) {
            $hook = self::$onResolveDelete;
            self::$onResolveDelete = null;
            /** @var CommentStore $store */
            $store = app(CommentManager::class)->driver('database');
            $store->delete(
                $hook['comment_id'],
                $hook['table_name'],
                $hook['subject_type'],
                $hook['subject_id'],
                $context->tenantScope,
            );
        }

        $out = [];

        foreach ($actorIds as $id) {
            if ($id === '42') {
                $out['42'] = new MentionCandidate('42', 'Maya Lin', 'maya');
            }
        }

        return $out;
    }
}

final class RaceSimulatingCommentsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->comments(
            CommentsConfig::make()
                ->mentions(RaceConditionMentionResolver::class)
                ->authorizeView(true)
                ->authorizeCreate(true)
                ->authorizeResolve(true)
                ->authorizeModerate(true),
        );
    }
}

final class ArrayRowCommentsTestPolicy
{
    /** @var array{view: int, create: int, moderate: int, resolve: int} */
    public static array $counts = ['view' => 0, 'create' => 0, 'moderate' => 0, 'resolve' => 0];

    public function viewAny(?GenericUser $user = null): bool
    {
        return true;
    }

    /** @param array<string, mixed> $row */
    public function viewComments(GenericUser $user, array $row): bool
    {
        self::$counts['view']++;

        return (bool) ($row['can_view'] ?? false);
    }

    /** @param array<string, mixed> $row */
    public function createComment(GenericUser $user, array $row): bool
    {
        self::$counts['create']++;

        return (bool) ($row['can_create'] ?? false);
    }

    /** @param array<string, mixed> $row */
    public function moderateComment(GenericUser $user, array $row): bool
    {
        self::$counts['moderate']++;

        return (bool) ($row['can_moderate'] ?? false);
    }

    /** @param array<string, mixed> $row */
    public function resolveComment(GenericUser $user, array $row, ?CommentData $comment = null): bool
    {
        self::$counts['resolve']++;

        return (bool) ($row['can_resolve'] ?? false) && $comment?->authorId !== '999';
    }
}

final class ArrayRowPolicyCommentsTable extends AbstractTable
{
    public function dataSource(): CollectionDataSource
    {
        return CollectionDataSource::make([
            ['id' => 'ds-1', 'can_view' => true, 'can_create' => true, 'can_moderate' => true, 'can_resolve' => true],
            ['id' => 'ds-2', 'can_view' => false, 'can_create' => false, 'can_moderate' => false, 'can_resolve' => false],
        ]);
    }

    public function columns(): array
    {
        return [TextColumn::make('id')];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(ArrayRowCommentsTestPolicy::class)
            ->comments(CommentsConfig::make());
    }
}
