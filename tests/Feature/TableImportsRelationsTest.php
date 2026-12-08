<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use stdClass;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Enums\ExecutionMode;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Imports\ImportRelationResolver;
use Tabula\Imports\ImportRelationSpec;
use Tabula\Jobs\ImportTableRowsJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;
use Tabula\Tests\TestCase;

final class TableImportsRelationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->migrateRelationTables();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Relation::morphMap([], false);
        DB::flushQueryLog();
        DB::disableQueryLog();

        parent::tearDown();
    }

    public function test_import_column_and_spec_eager_validation_and_unchanged_schema(): void
    {
        $col = ImportColumn::make('customer_email', 'Customer')
            ->required()
            ->default('default@example.com')
            ->belongsTo(ImpRelCustomer::class, 'email', 'customer_id');

        $this->assertTrue($col->hasRelationSpec());
        $this->assertSame(ImportRelationSpec::KIND_BELONGS_TO, $col->getRelationSpec()?->kind);

        // toSchema() must stay strictly {key, label, required, default}.
        $this->assertSame([
            'key' => 'customer_email',
            'label' => 'Customer',
            'required' => true,
            'default' => 'default@example.com',
        ], $col->toSchema());

        $plainCol = ImportColumn::make('order_number');
        $this->assertFalse($plainCol->hasRelationSpec());
        $this->assertNull($plainCol->getRelationSpec());

        // morphToMany and morphedByMany map to KIND_BELONGS_TO_MANY.
        $morphManyCol = ImportColumn::make('labels')->morphToMany('labels', ImpRelLabel::class, 'slug');
        $this->assertSame(ImportRelationSpec::KIND_BELONGS_TO_MANY, $morphManyCol->getRelationSpec()?->kind);

        $morphedByCol = ImportColumn::make('orders')->morphedByMany('orders', ImpRelOrder::class, 'order_number');
        $this->assertSame(ImportRelationSpec::KIND_BELONGS_TO_MANY, $morphedByCol->getRelationSpec()?->kind);

        // Space separator and delimiter are valid non-empty strings.
        $spaceHasMany = ImportColumn::make('items')->hasMany('items', 'sku', separator: ' ', mode: 'append');
        $this->assertSame(' ', $spaceHasMany->getRelationSpec()?->separator);
        $this->assertSame('append', $spaceHasMany->getRelationSpec()?->mode);

        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->belongsTo(stdClass::class));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->belongsTo(ImpRelAbstractModel::class));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->belongsTo('NonExistent\\Model'));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->belongsTo(ImpRelCustomer::class, '   '));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->belongsTo(ImpRelCustomer::class, 'email', ''));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->hasOne('', 'bio'));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->morphOne('image', ''));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->belongsToMany('tags', stdClass::class));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->belongsToMany('tags', ImpRelTag::class, 'slug', ''));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->hasMany('items', 'sku', ',', 'upsert'));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->morphMany('notes', 'body', '', 'replace'));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->morphTo('commentable', []));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->morphTo('commentable', ['' => ImpRelPost::class]));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->morphTo('commentable', [0 => ImpRelPost::class]));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->morphTo('commentable', ['post' => ImpRelAbstractModel::class]));
        $this->assertThrowsInvalidArg(static fn () => ImportColumn::make('c')->morphTo('commentable', ['post' => ImpRelPost::class], 'id', ''));
        $this->assertThrowsInvalidArg(static fn () => new ImportRelationSpec(kind: 'unknown_kind'));
    }

    public function test_belongs_to_preview_batches_queries_enforces_scope_zero_writes_and_upsert_and_fill_scope(): void
    {
        $teamA = ImpRelTeam::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = ImpRelTeam::create(['name' => 'Beta', 'slug' => 'beta']);

        $custAlphaOnly = ImpRelCustomer::create([
            'team_id' => $teamA->id,
            'email' => 'alpha-only@example.com',
            'code' => '0',
            'name' => 'Alpha Only',
        ]);
        $custAlphaShared = ImpRelCustomer::create([
            'team_id' => $teamA->id,
            'email' => 'shared@example.com',
            'code' => 'SHARED',
            'name' => 'Alpha Shared',
        ]);
        $custBetaShared = ImpRelCustomer::create([
            'team_id' => $teamB->id,
            'email' => 'shared@example.com',
            'code' => 'SHARED',
            'name' => 'Beta Shared',
        ]);
        $custBetaZero = ImpRelCustomer::create([
            'team_id' => $teamB->id,
            'email' => 'zero@example.com',
            'code' => '0',
            'name' => 'Beta Zero',
        ]);

        // Existing order for Beta to test upsertBy(['customer_id', 'order_number']).
        $existingBetaOrder = ImpRelOrder::create([
            'team_id' => $teamB->id,
            'customer_id' => $custBetaShared->id,
            'order_number' => 'ORD-100',
            'total' => 100,
        ]);

        Route::model('team', ImpRelTeam::class);
        Route::table('/rel-teams/{team}/orders-bt', ImpRelBelongsToOrdersTable::class)
            ->name('rel_teams.orders_bt')
            ->scopeBindings();
        Route::table('/rel-teams/{team}/orders-bt-create', ImpRelBelongsToCreateOrdersTable::class)
            ->name('rel_teams.orders_bt_create')
            ->scopeBindings();

        $user = $this->makeUser(10);

        // 1. Dry-run preview with createIfMissing: false batches lookup in ONE whereIn query and rejects cross-tenant & missing records.
        $csvStrict = UploadedFile::fake()->createWithContent(
            'bt_strict.csv',
            implode("\n", [
                'order_number,customer_email,customer_code,total,team_id',
                'ORD-100,shared@example.com,0,250,999',
                'ORD-101,shared@example.com,0,300,999',
                'ORD-102,alpha-only@example.com,0,150,999',
                'ORD-103,missing@example.com,0,175,999',
            ]),
        );

        DB::flushQueryLog();
        DB::enableQueryLog();

        $strictPreview = $this->actingAs($user)->postJson('/rel-teams/beta/orders-bt/import/preview', [
            'file' => $csvStrict,
        ])->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Expect 1 batched query for customer_email and 1 batched query for customer_code (plus 1 route model binding query for team).
        $customerSelects = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_contains((string) $q['query'], 'rel_customers') && str_starts_with(strtolower(trim((string) $q['query'])), 'select'),
        ));
        $this->assertCount(2, $customerSelects);

        $writeQueries = array_values(array_filter(
            $queries,
            static fn (array $q): bool => preg_match('/^\s*(insert|update|delete)\b/i', (string) $q['query']) === 1,
        ));
        $this->assertCount(0, $writeQueries);

        $strictPreview
            ->assertJsonPath('total_rows', 4)
            ->assertJsonPath('valid_rows', 2)
            ->assertJsonPath('invalid_rows', 2)
            ->assertJsonPath('errors.0.row', 3)
            ->assertJsonPath('errors.0.field', 'customer_email')
            ->assertJsonPath('errors.0.message', "No matching Customer Email found for 'alpha-only@example.com'.")
            ->assertJsonPath('errors.1.row', 4)
            ->assertJsonPath('errors.1.field', 'customer_email')
            ->assertJsonPath('errors.1.message', "No matching Customer Email found for 'missing@example.com'.");

        // Ensure valid_rows returned by evaluateRows() are strictly JSON-serializable (zero Model/Closure instances).
        $previewService = $this->app->make(ImportPreviewService::class);
        $rawEval = $previewService->evaluateRows(
            (new ImpRelBelongsToOrdersTable)->withRouteParams(['team' => $teamB])->import(),
            ['order_number', 'customer_email', 'customer_code', 'total', 'team_id'],
            [
                ['order_number' => 'ORD-100', 'customer_email' => 'shared@example.com', 'customer_code' => '0', 'total' => '250', 'team_id' => '999'],
            ],
            ['order_number' => 'order_number', 'customer_email' => 'customer_email', 'customer_code' => 'customer_code', 'total' => 'total', 'team_id' => 'team_id'],
            Request::create('/rel-teams/beta/orders-bt/import/preview', 'POST', [], [], [], [], null),
        );
        $this->assertSame(1, $rawEval['valid_count']);
        $this->assertNotFalse(json_encode($rawEval['valid_rows'], JSON_THROW_ON_ERROR));
        $this->assertIsScalar($rawEval['valid_rows'][0]['customer_email']);

        // Commit strict import with skip_invalid_rows = true:
        // - ORD-100 updates existing Beta order via upsertBy(['customer_id', 'order_number'])
        // - fillScope overrides CSV team_id=999 with Beta's team_id!
        // - Alpha's shared customer and orders remain untouched.
        $this->actingAs($user)->postJson('/rel-teams/beta/orders-bt/import', [
            'import_token' => $strictPreview->json('import_token'),
            'mapping' => $strictPreview->json('detected_mapping'),
            'skip_invalid_rows' => true,
        ])->assertOk()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('skipped', 2);

        $existingBetaOrder->refresh();
        $this->assertSame(250, $existingBetaOrder->total);
        $this->assertSame($teamB->id, $existingBetaOrder->team_id);
        $this->assertSame($custBetaShared->id, $existingBetaOrder->customer_id);

        $ord101 = ImpRelOrder::query()->where('order_number', 'ORD-101')->first();
        $this->assertNotNull($ord101);
        $this->assertSame($teamB->id, $ord101->team_id);
        $this->assertSame($custBetaShared->id, $ord101->customer_id);
        $this->assertSame($custBetaZero->id, $ord101->secondary_customer_id);

        // 2. Dry-run preview with createIfMissing: true MUST perform ZERO DB writes!
        $customerCountBefore = ImpRelCustomer::query()->count();
        $csvCreate = UploadedFile::fake()->createWithContent(
            'bt_create.csv',
            implode("\n", [
                'order_number,customer,total,team_id',
                'ORD-200,new-buyer@example.com,500,1',
                'ORD-201,new-buyer@example.com,600,1',
            ]),
        );

        DB::flushQueryLog();
        DB::enableQueryLog();

        $createPreview = $this->actingAs($user)->postJson('/rel-teams/beta/orders-bt-create/import/preview', [
            'file' => $csvCreate,
        ])->assertOk()
            ->assertJsonPath('valid_rows', 2)
            ->assertJsonPath('invalid_rows', 0);

        $createPreviewQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame($customerCountBefore, ImpRelCustomer::query()->count());
        $this->assertCount(0, array_filter(
            $createPreviewQueries,
            static fn (array $q): bool => preg_match('/^\s*(insert|update|delete)\b/i', (string) $q['query']) === 1,
        ));

        // Commit creates missing customer ONCE (deduplicated across rows in chunk) with createDefaults & tenant scope, and fillScope cannot be spoofed.
        $this->actingAs($user)->postJson('/rel-teams/beta/orders-bt-create/import', [
            'import_token' => $createPreview->json('import_token'),
            'mapping' => $createPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()
            ->assertJsonPath('imported', 2)
            ->assertJsonPath('updated', 0);

        $newBuyers = ImpRelCustomer::query()
            ->where('team_id', $teamB->id)
            ->where('email', 'new-buyer@example.com')
            ->get();
        $this->assertCount(1, $newBuyers);
        $this->assertSame('Auto Created', $newBuyers->first()->name);

        $ord200 = ImpRelOrder::query()->where('order_number', 'ORD-200')->firstOrFail();
        $ord201 = ImpRelOrder::query()->where('order_number', 'ORD-201')->firstOrFail();
        $this->assertSame($teamB->id, $ord200->team_id);
        $this->assertSame($newBuyers->first()->id, $ord200->customer_id);
        $this->assertSame($newBuyers->first()->id, $ord201->customer_id);
        $this->assertNotSame($custAlphaOnly->id, $ord200->customer_id);
        $this->assertNotSame($custAlphaShared->id, $ord200->customer_id);
    }

    public function test_has_one_and_morph_one_group_multiple_columns_into_single_child_create_and_update(): void
    {
        $team = ImpRelTeam::create(['name' => 'SingleChild', 'slug' => 'single-child']);
        Route::model('team', ImpRelTeam::class);
        Route::table('/rel-teams/{team}/customers-one', ImpRelCustomersSingleChildTable::class)
            ->name('rel_teams.customers_one')
            ->scopeBindings();

        $user = $this->makeUser(11);

        // Initial import: 1 customer with 2 hasOne profile columns + 2 morphOne image columns + 1 customer with all-null child columns.
        $csvCreate = UploadedFile::fake()->createWithContent(
            'single_child_create.csv',
            implode("\n", [
                'email,name,profile_bio,profile_website,avatar_url,avatar_alt',
                'alice@example.com,Alice,Bio A,https://a.test,https://cdn.test/a.png,Alice Avatar',
                'blank@example.com,Blank,,,,',
            ]),
        );

        $preview = $this->actingAs($user)->postJson('/rel-teams/single-child/customers-one/import/preview', [
            'file' => $csvCreate,
        ])->assertOk()->assertJsonPath('valid_rows', 2);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($user)->postJson('/rel-teams/single-child/customers-one/import', [
            'import_token' => $preview->json('import_token'),
            'mapping' => $preview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 2);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Grouped multi-column writes must insert exactly 1 profile row and 1 image row for Alice (not 2 per column).
        $profileInserts = array_filter(
            $queries,
            static fn (array $q): bool => str_contains((string) $q['query'], 'rel_customer_profiles') && str_starts_with(strtolower(trim((string) $q['query'])), 'insert'),
        );
        $imageInserts = array_filter(
            $queries,
            static fn (array $q): bool => str_contains((string) $q['query'], 'rel_images') && str_starts_with(strtolower(trim((string) $q['query'])), 'insert'),
        );
        $this->assertCount(1, $profileInserts);
        $this->assertCount(1, $imageInserts);

        $alice = ImpRelCustomer::query()->where('email', 'alice@example.com')->firstOrFail();
        $this->assertSame('Bio A', $alice->profile?->bio);
        $this->assertSame('https://a.test', $alice->profile?->website);
        $this->assertSame('en', $alice->profile?->locale);

        $this->assertSame('https://cdn.test/a.png', $alice->avatar?->url);
        $this->assertSame('Alice Avatar', $alice->avatar?->alt);
        $this->assertSame(ImpRelCustomer::class, $alice->avatar?->imageable_type);
        $this->assertSame($alice->id, $alice->avatar?->imageable_id);

        // Blank child columns skipped completely.
        $blank = ImpRelCustomer::query()->where('email', 'blank@example.com')->firstOrFail();
        $this->assertNull($blank->profile);
        $this->assertNull($blank->avatar);

        // Upsert update modifies existing single children (still 1 profile, 1 image) and creates missing child when blank becomes non-null.
        $csvUpdate = UploadedFile::fake()->createWithContent(
            'single_child_update.csv',
            implode("\n", [
                'email,name,profile_bio,profile_website,avatar_url,avatar_alt',
                'alice@example.com,Alice Updated,Bio B,https://b.test,https://cdn.test/b.png,Updated Avatar',
                'blank@example.com,Blank Updated,Now Has Bio,,,',
            ]),
        );

        $preview2 = $this->actingAs($user)->postJson('/rel-teams/single-child/customers-one/import/preview', [
            'file' => $csvUpdate,
        ])->assertOk();

        $this->actingAs($user)->postJson('/rel-teams/single-child/customers-one/import', [
            'import_token' => $preview2->json('import_token'),
            'mapping' => $preview2->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 2);

        $this->assertSame(2, ImpRelCustomerProfile::query()->count());
        $this->assertSame(1, ImpRelImage::query()->count());

        $alice->refresh();
        $this->assertSame('Bio B', $alice->profile?->bio);
        $this->assertSame('https://b.test', $alice->profile?->website);
        $this->assertSame('https://cdn.test/b.png', $alice->avatar?->url);
        $this->assertSame('Updated Avatar', $alice->avatar?->alt);

        $blank->refresh();
        $this->assertSame('Now Has Bio', $blank->profile?->bio);
        $this->assertSame('en', $blank->profile?->locale);
    }

    public function test_belongs_to_many_batches_preview_enforces_scope_creates_missing_and_respects_detach(): void
    {
        $teamA = ImpRelTeam::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = ImpRelTeam::create(['name' => 'Beta', 'slug' => 'beta']);

        $alphaTag = ImpRelTag::create(['team_id' => $teamA->id, 'slug' => 'alpha-secret', 'name' => 'Alpha Secret']);
        $phpTag = ImpRelTag::create(['team_id' => $teamB->id, 'slug' => 'php', 'name' => 'PHP']);
        $laravelTag = ImpRelTag::create(['team_id' => $teamB->id, 'slug' => 'laravel', 'name' => 'Laravel']);
        $vueTag = ImpRelTag::create(['team_id' => $teamB->id, 'slug' => 'vue', 'name' => 'Vue']);

        $existingOrder = ImpRelOrder::create([
            'team_id' => $teamB->id,
            'order_number' => 'ORD-T1',
            'total' => 50,
        ]);
        $existingOrder->tags()->sync([$phpTag->id, $laravelTag->id]);

        Route::model('team', ImpRelTeam::class);
        Route::table('/rel-teams/{team}/orders-btm-strict', ImpRelBelongsToManyStrictOrdersTable::class)
            ->name('rel_teams.orders_btm_strict')
            ->scopeBindings();
        Route::table('/rel-teams/{team}/orders-btm-append', ImpRelBelongsToManyAppendOrdersTable::class)
            ->name('rel_teams.orders_btm_append')
            ->scopeBindings();

        $user = $this->makeUser(12);

        // 1. Preview strict: batches lookup into 1 whereIn query, trims/deduplicates tokens, and rejects missing/cross-tenant tokens.
        $csvStrict = UploadedFile::fake()->createWithContent(
            'btm_strict.csv',
            implode("\n", [
                'order_number,tags,total',
                'ORD-T1," laravel , vue , laravel ",100',
                'ORD-T2,"alpha-secret, nope, alpha-secret, ghost",200',
            ]),
        );

        DB::flushQueryLog();
        DB::enableQueryLog();

        $strictPreview = $this->actingAs($user)->postJson('/rel-teams/beta/orders-btm-strict/import/preview', [
            'file' => $csvStrict,
        ])->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $tagSelects = array_filter(
            $queries,
            static fn (array $q): bool => str_contains((string) $q['query'], 'rel_tags') && str_starts_with(strtolower(trim((string) $q['query'])), 'select'),
        );
        $this->assertCount(1, $tagSelects);

        $strictPreview
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 1)
            ->assertJsonPath('errors.0.row', 2)
            ->assertJsonPath('errors.0.field', 'tags')
            ->assertJsonPath('errors.0.message', 'Unknown Tags: alpha-secret, nope, ghost.');

        // Commit with detach: true replaces [php, laravel] with [laravel, vue].
        $this->actingAs($user)->postJson('/rel-teams/beta/orders-btm-strict/import', [
            'import_token' => $strictPreview->json('import_token'),
            'mapping' => $strictPreview->json('detected_mapping'),
            'skip_invalid_rows' => true,
        ])->assertOk()->assertJsonPath('updated', 1);

        $this->assertSame(['laravel', 'vue'], $existingOrder->tags()->orderBy('slug')->pluck('slug')->all());
        $this->assertFalse($existingOrder->tags()->whereKey($alphaTag->id)->exists());

        // 2. Preview with createIfMissing: true must write ZERO tags, then commit creates missing tags and detach: false preserves existing.
        $tagCountBefore = ImpRelTag::query()->count();
        $csvAppend = UploadedFile::fake()->createWithContent(
            'btm_append.csv',
            implode("\n", [
                'order_number,tags,total',
                'ORD-T1,"fresh-one | fresh-two",125',
                'ORD-T3,"fresh-two | fresh-three",225',
                'ORD-T4,,300',
            ]),
        );

        $appendPreview = $this->actingAs($user)->postJson('/rel-teams/beta/orders-btm-append/import/preview', [
            'file' => $csvAppend,
        ])->assertOk()->assertJsonPath('valid_rows', 3);

        $this->assertSame($tagCountBefore, ImpRelTag::query()->count());

        $this->actingAs($user)->postJson('/rel-teams/beta/orders-btm-append/import', [
            'import_token' => $appendPreview->json('import_token'),
            'mapping' => $appendPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()
            ->assertJsonPath('imported', 2)
            ->assertJsonPath('updated', 1);

        // Existing [laravel, vue] preserved and [fresh-one, fresh-two] added because detach: false.
        $this->assertSame(
            ['fresh-one', 'fresh-two', 'laravel', 'vue'],
            $existingOrder->tags()->orderBy('slug')->pluck('slug')->all(),
        );
        // fresh-two was created once and shared between ORD-T1 and ORD-T3.
        $this->assertSame(1, ImpRelTag::query()->where('team_id', $teamB->id)->where('slug', 'fresh-two')->count());
        $this->assertSame('Auto Tag', ImpRelTag::query()->where('slug', 'fresh-one')->firstOrFail()->name);
    }

    public function test_morph_to_many_morphed_by_many_and_queued_job_execution(): void
    {
        $team = ImpRelTeam::create(['name' => 'MorphManyTeam', 'slug' => 'morph-many-team']);
        $urgent = ImpRelLabel::create(['slug' => 'urgent', 'name' => 'Urgent']);

        Route::model('team', ImpRelTeam::class);
        Route::table('/rel-teams/{team}/orders-queued-morph', ImpRelQueuedMorphOrdersTable::class)
            ->name('rel_teams.orders_queued_morph')
            ->scopeBindings();
        Route::table('/rel-teams/{team}/labels-morphed-by', ImpRelMorphedByLabelsTable::class)
            ->name('rel_teams.labels_morphed_by')
            ->scopeBindings();

        $user = $this->makeUser(13);

        $csvOrders = UploadedFile::fake()->createWithContent(
            'queued_morph.csv',
            implode("\n", [
                'order_number,labels,items,total',
                'QM-1,"urgent,vip",SKU-A|SKU-B,150',
                'QM-2,"vip,bulk",SKU-C,250',
            ]),
        );

        $preview = $this->actingAs($user)->postJson('/rel-teams/morph-many-team/orders-queued-morph/import/preview', [
            'file' => $csvOrders,
        ])->assertOk()->assertJsonPath('valid_rows', 2);

        Queue::fake();

        $commitRes = $this->actingAs($user)->postJson('/rel-teams/morph-many-team/orders-queued-morph/import', [
            'import_token' => $preview->json('import_token'),
            'mapping' => $preview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertStatus(202)
            ->assertJsonPath('mode', 'queued');

        $token = (string) $preview->json('import_token');
        Queue::assertPushed(ImportTableRowsJob::class, static fn (ImportTableRowsJob $job): bool => $job->importId === $token);

        // Verify stored companion -rows.json payload is strictly JSON-serializable and metadata stays lightweight without inline valid_rows_payload.
        $previewService = $this->app->make(ImportPreviewService::class);
        $meta = $previewService->readMetadata($token);
        $this->assertTrue($meta['rows_payload_file'] ?? false);
        $this->assertArrayNotHasKey('valid_rows_payload', $meta);
        $payloadRows = $previewService->readRowsPayload($token);
        $this->assertIsArray($payloadRows);
        $this->assertCount(2, $payloadRows);
        $this->assertSame('urgent,vip', $payloadRows[0]['labels']);

        // Execute queued ImportTableRowsJob synchronously.
        $tableInstance = (new ImpRelQueuedMorphOrdersTable)->withRouteParams(['team' => $team]);
        $req = Request::create('/rel-teams/morph-many-team/orders-queued-morph', 'POST');
        $req->setUserResolver(static fn () => $user);

        $job = new ImportTableRowsJob(
            importId: $token,
            executionContext: TableExecutionContext::capture(
                $tableInstance,
                $tableInstance->resolveConfig(),
                new TableQueryState,
                $req,
                'user:13',
            ),
            mapping: $preview->json('detected_mapping'),
            skipInvalidRows: false,
            chunkSize: 1,
        );

        $this->app->call([$job, 'handle']);

        $this->actingAs($user)->getJson((string) $commitRes->json('status_url'))
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('imported', 2);

        $qm1 = ImpRelOrder::query()->where('order_number', 'QM-1')->firstOrFail();
        $qm2 = ImpRelOrder::query()->where('order_number', 'QM-2')->firstOrFail();

        $this->assertSame(['urgent', 'vip'], $qm1->labels()->orderBy('slug')->pluck('slug')->all());
        $this->assertSame(['bulk', 'vip'], $qm2->labels()->orderBy('slug')->pluck('slug')->all());
        $this->assertSame(['SKU-A', 'SKU-B'], $qm1->items()->orderBy('sku')->pluck('sku')->all());
        $this->assertSame(['SKU-C'], $qm2->items()->orderBy('sku')->pluck('sku')->all());
        $this->assertSame($urgent->id, ImpRelLabel::query()->where('slug', 'urgent')->firstOrFail()->id);

        // Now test morphedByMany inverse on ImpRelLabel -> orders!
        $csvLabels = UploadedFile::fake()->createWithContent(
            'morphed_by.csv',
            "slug,name,orders\npriority,Priority,\"QM-1,QM-2\"\n",
        );

        $labelPreview = $this->actingAs($user)->postJson('/rel-teams/morph-many-team/labels-morphed-by/import/preview', [
            'file' => $csvLabels,
        ])->assertOk()->assertJsonPath('valid_rows', 1);

        $this->actingAs($user)->postJson('/rel-teams/morph-many-team/labels-morphed-by/import', [
            'import_token' => $labelPreview->json('import_token'),
            'mapping' => $labelPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $priorityLabel = ImpRelLabel::query()->where('slug', 'priority')->firstOrFail();
        $this->assertSame(['QM-1', 'QM-2'], $priorityLabel->orders()->orderBy('order_number')->pluck('order_number')->all());
    }

    public function test_has_many_and_morph_many_replace_vs_append_modes_and_custom_separator(): void
    {
        $team = ImpRelTeam::create(['name' => 'ManyChildren', 'slug' => 'many-children']);
        $post = ImpRelPost::create(['team_id' => $team->id, 'slug' => 'unrelated-post', 'title' => 'Keep My Notes']);
        $post->notes()->create(['body' => 'Post Note Must Survive']);

        Route::model('team', ImpRelTeam::class);
        Route::table('/rel-teams/{team}/orders-many-replace', ImpRelManyReplaceOrdersTable::class)
            ->name('rel_teams.orders_many_replace')
            ->scopeBindings();
        Route::table('/rel-teams/{team}/orders-many-append', ImpRelManyAppendOrdersTable::class)
            ->name('rel_teams.orders_many_append')
            ->scopeBindings();

        $user = $this->makeUser(14);

        // 1. Initial create populates hasMany items (|) and morphMany notes (;).
        $csvCreate = UploadedFile::fake()->createWithContent(
            'many_create.csv',
            "order_number,items,notes,total\nHM-1,\"SKU-1|SKU-2\",\"First note;Second note\",100\n",
        );

        $preview1 = $this->actingAs($user)->postJson('/rel-teams/many-children/orders-many-replace/import/preview', [
            'file' => $csvCreate,
        ])->assertOk();

        $this->actingAs($user)->postJson('/rel-teams/many-children/orders-many-replace/import', [
            'import_token' => $preview1->json('import_token'),
            'mapping' => $preview1->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $order = ImpRelOrder::query()->where('order_number', 'HM-1')->firstOrFail();
        $this->assertSame(['SKU-1', 'SKU-2'], $order->items()->orderBy('sku')->pluck('sku')->all());
        $this->assertSame(['qty' => 2, 'qty2' => 2], ['qty' => $order->items()->where('qty', 2)->count(), 'qty2' => 2]);
        $this->assertSame(['First note', 'Second note'], $order->notes()->orderBy('body')->pluck('body')->all());

        // 2. Upsert with mode: 'replace' replaces children ONLY for this parent order, leaving Post's morphMany notes untouched.
        $csvReplace = UploadedFile::fake()->createWithContent(
            'many_replace.csv',
            "order_number,items,notes,total\nHM-1,\"SKU-3\",\"Replaced note\",200\n",
        );

        $preview2 = $this->actingAs($user)->postJson('/rel-teams/many-children/orders-many-replace/import/preview', [
            'file' => $csvReplace,
        ])->assertOk();

        $this->actingAs($user)->postJson('/rel-teams/many-children/orders-many-replace/import', [
            'import_token' => $preview2->json('import_token'),
            'mapping' => $preview2->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $this->assertSame(['SKU-3'], $order->items()->pluck('sku')->all());
        $this->assertSame(['Replaced note'], $order->notes()->pluck('body')->all());
        $this->assertSame(['Post Note Must Survive'], $post->notes()->pluck('body')->all());

        // 3. Upsert with mode: 'append' appends without deleting existing children; null skips deleting.
        $csvAppend = UploadedFile::fake()->createWithContent(
            'many_append.csv',
            "order_number,items,notes,total\nHM-1,\"SKU-4\",,300\n",
        );

        $preview3 = $this->actingAs($user)->postJson('/rel-teams/many-children/orders-many-append/import/preview', [
            'file' => $csvAppend,
        ])->assertOk();

        $this->actingAs($user)->postJson('/rel-teams/many-children/orders-many-append/import', [
            'import_token' => $preview3->json('import_token'),
            'mapping' => $preview3->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('updated', 1);

        $this->assertSame(['SKU-3', 'SKU-4'], $order->items()->orderBy('sku')->pluck('sku')->all());
        $this->assertSame(['Replaced note'], $order->notes()->pluck('body')->all());
    }

    public function test_morph_to_allowlist_batch_prefetch_scope_morph_map_and_column_inference(): void
    {
        $teamA = ImpRelTeam::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = ImpRelTeam::create(['name' => 'Beta', 'slug' => 'beta']);

        $alphaPost = ImpRelPost::create(['team_id' => $teamA->id, 'slug' => 'alpha-post', 'title' => 'Alpha Post']);
        $betaPost = ImpRelPost::create(['team_id' => $teamB->id, 'slug' => 'hello-world', 'title' => 'Hello World']);
        $betaVideo = ImpRelVideo::create(['team_id' => $teamB->id, 'slug' => 'intro-clip', 'title' => 'Intro Clip']);
        $secret = ImpRelSecretModel::create(['code' => 'TOP-SECRET']);

        Route::model('team', ImpRelTeam::class);
        Route::table('/rel-teams/{team}/comments-mt', ImpRelMorphToCommentsTable::class)
            ->name('rel_teams.comments_mt')
            ->scopeBindings();

        $user = $this->makeUser(15);

        $csv = UploadedFile::fake()->createWithContent(
            'morph_to.csv',
            implode("\n", [
                'body,target',
                'Nice post,post:hello-world',
                'Nice video,video:intro-clip',
                'Bad format,no-delimiter',
                'Empty val,post:',
                'Unknown alias,invoice:1',
                'Class injection,'.addslashes(ImpRelSecretModel::class).':TOP-SECRET',
                'Cross tenant,post:alpha-post',
                'Missing video,video:nope',
            ]),
        );

        DB::flushQueryLog();
        DB::enableQueryLog();

        $preview = $this->actingAs($user)->postJson('/rel-teams/beta/comments-mt/import/preview', [
            'file' => $csv,
        ])->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Must execute 1 whereIn query for 'post' and 1 whereIn query for 'video', and NEVER query ImpRelSecretModel!
        $secretQueries = array_filter($queries, static fn (array $q): bool => str_contains((string) $q['query'], 'rel_secrets'));
        $postQueries = array_filter($queries, static fn (array $q): bool => str_contains((string) $q['query'], 'rel_posts'));
        $videoQueries = array_filter($queries, static fn (array $q): bool => str_contains((string) $q['query'], 'rel_videos'));
        $this->assertCount(0, $secretQueries);
        $this->assertCount(1, $postQueries);
        $this->assertCount(1, $videoQueries);

        $preview
            ->assertJsonPath('total_rows', 8)
            ->assertJsonPath('valid_rows', 2)
            ->assertJsonPath('invalid_rows', 6)
            ->assertJsonPath('errors.0.message', "Invalid Target format. Expected 'type:value'.")
            ->assertJsonPath('errors.1.message', "Invalid Target format. Expected 'type:value'.")
            ->assertJsonPath('errors.2.message', "Unknown Target type 'invoice'.")
            ->assertJsonPath('errors.3.message', 'Unknown Target type \''.addslashes(ImpRelSecretModel::class)."'.")
            ->assertJsonPath('errors.4.message', "No matching post found for 'alpha-post'.")
            ->assertJsonPath('errors.5.message', "No matching video found for 'nope'.");

        // Commit valid rows WITHOUT Relation::morphMap -> stores FQCN and infers custom owner_kind/owner_ref from MorphTo relation!
        $this->actingAs($user)->postJson('/rel-teams/beta/comments-mt/import', [
            'import_token' => $preview->json('import_token'),
            'mapping' => $preview->json('detected_mapping'),
            'skip_invalid_rows' => true,
        ])->assertOk()
            ->assertJsonPath('imported', 2)
            ->assertJsonPath('skipped', 6);

        $c1 = ImpRelComment::query()->where('body', 'Nice post')->firstOrFail();
        $c2 = ImpRelComment::query()->where('body', 'Nice video')->firstOrFail();
        $this->assertSame(ImpRelPost::class, $c1->owner_kind);
        $this->assertSame($betaPost->id, $c1->owner_ref);
        $this->assertTrue($c1->target->is($betaPost));
        $this->assertSame(ImpRelVideo::class, $c2->owner_kind);
        $this->assertSame($betaVideo->id, $c2->owner_ref);
        $this->assertTrue($c2->target->is($betaVideo));

        // Now register Relation::morphMap and verify Relation::getMorphAlias() resolves mapped morph alias!
        Relation::morphMap([
            'posts_alias' => ImpRelPost::class,
            'videos_alias' => ImpRelVideo::class,
        ]);

        $csvMapped = UploadedFile::fake()->createWithContent(
            'morph_to_mapped.csv',
            "body,target\nMapped post,post:hello-world\n",
        );

        $previewMapped = $this->actingAs($user)->postJson('/rel-teams/beta/comments-mt/import/preview', [
            'file' => $csvMapped,
        ])->assertOk()->assertJsonPath('valid_rows', 1);

        $this->actingAs($user)->postJson('/rel-teams/beta/comments-mt/import', [
            'import_token' => $previewMapped->json('import_token'),
            'mapping' => $previewMapped->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $cMapped = ImpRelComment::query()->where('body', 'Mapped post')->firstOrFail();
        $this->assertSame('posts_alias', $cMapped->owner_kind);
        $this->assertSame($betaPost->id, $cMapped->owner_ref);
        $this->assertTrue($cMapped->target->is($betaPost));

        // Execution-time guard also rejects direct unknown/arbitrary class injection even if preview is bypassed.
        $executor = $this->app->make(ImportExecutor::class);
        $table = (new ImpRelMorphToCommentsTable)->withRouteParams(['team' => $teamB]);
        $req = Request::create('/rel-teams/beta/comments-mt', 'POST');

        try {
            $executor->persistRow($table, $table->import(), [
                'body' => 'Sneaky',
                'target' => ImpRelSecretModel::class.':'.$secret->code,
            ], $req);
            $this->fail('Expected ValidationException for unmapped class injection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('target', $e->errors());
        }

        // Cross-tenant record rejected at execution time too.
        try {
            $executor->persistRow($table, $table->import(), [
                'body' => 'Cross',
                'target' => 'post:'.$alphaPost->slug,
            ], $req);
            $this->fail('Expected ValidationException for cross-tenant morphTo lookup.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('target', $e->errors());
        }
    }

    public function test_handle_row_callback_supports_through_relations_and_post_save_hooks(): void
    {
        $team = ImpRelTeam::create(['name' => 'ThroughTeam', 'slug' => 'through-team']);
        $country = ImpRelCountry::create(['code' => 'US', 'name' => 'United States']);

        Route::model('team', ImpRelTeam::class);
        Route::table('/rel-teams/{team}/shipments-through', ImpRelThroughShipmentsTable::class)
            ->name('rel_teams.shipments_through')
            ->scopeBindings();

        $user = $this->makeUser(16);

        $csv = UploadedFile::fake()->createWithContent(
            'shipments.csv',
            "tracking_code,hub_code,country_code,tags\nTRK-1,HUB-LAX,US,\"fragile,express\"\n",
        );

        $preview = $this->actingAs($user)->postJson('/rel-teams/through-team/shipments-through/import/preview', [
            'file' => $csv,
        ])->assertOk()->assertJsonPath('valid_rows', 1);

        $this->actingAs($user)->postJson('/rel-teams/through-team/shipments-through/import', [
            'import_token' => $preview->json('import_token'),
            'mapping' => $preview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $shipment = ImpRelShipment::query()->where('tracking_code', 'TRK-1')->firstOrFail();
        // Through-relation resolves Hub -> Country via HasOneThrough!
        $this->assertTrue($shipment->country->is($country));
        $this->assertSame('HUB-LAX', $shipment->hub->code);
        // Post-save belongsToMany also ran on the Model returned by handleRow()!
        $this->assertSame(['express', 'fragile'], $shipment->tags()->orderBy('slug')->pluck('slug')->all());
        // Hub's HasManyThrough resolves shipments!
        $this->assertSame(['TRK-1'], $country->shipments()->pluck('tracking_code')->all());
    }

    public function test_apply_post_save_rejects_unsafe_relation_method(): void
    {
        $team = ImpRelTeam::create(['name' => 'UnsafeTeam', 'slug' => 'unsafe-team']);
        $order = ImpRelOrder::create(['team_id' => $team->id, 'order_number' => 'ORD-UNSAFE', 'total' => 10]);

        $resolver = new ImportRelationResolver;
        $col = ImportColumn::make('bad')->hasOne('delete', 'sku');

        $this->expectException(InvalidArgumentException::class);
        $resolver->applyPostSave(
            $order,
            [['column' => $col, 'value' => 'evil']],
            false,
            [],
            Request::create('/', 'POST'),
        );
    }

    public function test_belongs_to_same_column_key_as_fk_backed_enum_rule_precedence_and_chunk_rollback(): void
    {
        $team = ImpRelTeam::create(['name' => 'EdgeTeam', 'slug' => 'edge-team']);
        $customer = ImpRelCustomer::create([
            'team_id' => $team->id,
            'email' => 'vip@example.com',
            'code' => 'gold',
            'name' => 'VIP',
        ]);

        // 1. Validation rule error ('email') skips redundant lookup error; BackedEnum lookup unwraps cleanly.
        $previewService = $this->app->make(ImportPreviewService::class);
        $enumConfig = ImportConfig::make()
            ->columns([
                ImportColumn::make('customer_id', 'Customer')
                    ->rules(['email'])
                    ->belongsTo(ImpRelCustomer::class, lookupColumn: 'email'),
                ImportColumn::make('secondary_customer_id', 'Secondary')
                    ->belongsTo(ImpRelEnumCustomer::class, lookupColumn: 'code'),
            ]);

        $eval = $previewService->evaluateRows(
            $enumConfig,
            ['customer_id', 'secondary_customer_id'],
            [
                ['customer_id' => 'not-an-email', 'secondary_customer_id' => 'gold'],
                ['customer_id' => 'vip@example.com', 'secondary_customer_id' => 'silver'],
            ],
            ['customer_id' => 'customer_id', 'secondary_customer_id' => 'secondary_customer_id'],
            Request::create('/', 'POST'),
        );

        $this->assertSame(0, $eval['valid_count']);
        $this->assertSame(2, $eval['invalid_count']);
        // Row 1 fails Laravel's 'email' rule without appending "No matching Customer found".
        $this->assertCount(2, $eval['errors']);
        $this->assertSame('customer_id', $eval['errors'][0]['field']);
        $this->assertStringNotContainsString('No matching Customer', $eval['errors'][0]['message']);
        // Row 2 matched 'vip@example.com' and failed BackedEnum 'silver'.
        $this->assertSame('secondary_customer_id', $eval['errors'][1]['field']);
        $this->assertSame("No matching Secondary found for 'silver'.", $eval['errors'][1]['message']);

        // 2. Column key === foreignKey ('customer_id') resolves email -> customer->id directly.
        $executor = $this->app->make(ImportExecutor::class);
        $table = (new ImpRelBelongsToOrdersTable)->withRouteParams(['team' => $team]);
        $sameKeyConfig = ImportConfig::make()
            ->fillScope(['team_id' => $team->id])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('customer_id')->belongsTo(ImpRelCustomer::class, lookupColumn: 'email'),
            ]);

        $this->assertSame('imported', $executor->persistRow($table, $sameKeyConfig, [
            'order_number' => 'ORD-SAME-KEY',
            'customer_id' => 'vip@example.com',
        ], Request::create('/', 'POST')));

        $savedOrder = ImpRelOrder::query()->where('order_number', 'ORD-SAME-KEY')->firstOrFail();
        $this->assertSame($customer->id, $savedOrder->customer_id);

        // 3. Direct persistRow with createIfMissing: false throws ValidationException on unknown lookup.
        $this->expectException(ValidationException::class);
        $executor->persistRow($table, $sameKeyConfig, [
            'order_number' => 'ORD-FAIL-EXEC',
            'customer_id' => 'missing@example.com',
        ], Request::create('/', 'POST'));
    }

    public function test_morph_to_scope_signatures_custom_delimiter_and_explicit_columns(): void
    {
        $teamA = ImpRelTeam::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = ImpRelTeam::create(['name' => 'Beta', 'slug' => 'beta']);

        $postBeta = ImpRelPost::create(['team_id' => $teamB->id, 'slug' => 'foo:bar', 'title' => 'Colon Slug']);
        ImpRelPost::create(['team_id' => $teamA->id, 'slug' => 'foo:bar', 'title' => 'Alpha Colon']);

        $previewService = $this->app->make(ImportPreviewService::class);
        $executor = $this->app->make(ImportExecutor::class);
        $table = (new ImpRelMorphToCommentsTable)->withRouteParams(['team' => $teamB]);
        $req = Request::create('/?team_id='.$teamB->id, 'POST');

        $scopes = [
            static fn (Builder $q) => $q->where('team_id', $teamB->id),
            static fn (Builder $q, Request $r) => $q->where('team_id', (int) $r->query('team_id')),
            static fn (Builder $q, string $alias) => $q->where('team_id', $alias === 'post' ? $teamB->id : -1),
            static fn (Builder $q, string $alias, Request $r) => $q->where('team_id', $alias === 'post' ? (int) $r->query('team_id') : -1),
            static fn (Builder $q, Request $r, string $alias) => $q->where('team_id', $alias === 'post' ? (int) $r->query('team_id') : -1),
        ];

        foreach ($scopes as $i => $scope) {
            $config = ImportConfig::make()
                ->fillScope(['team_id' => $teamB->id])
                ->columns([
                    ImportColumn::make('body')->required(),
                    ImportColumn::make('subject', 'Subject')
                        ->morphTo(
                            relation: 'subject',
                            morphMap: ['post' => ImpRelPost::class],
                            lookupColumn: 'slug',
                            delimiter: '/',
                            typeColumn: 'owner_kind',
                            idColumn: 'owner_ref',
                            scope: $scope,
                        ),
                ]);

            $eval = $previewService->evaluateRows(
                $config,
                ['body', 'subject'],
                [['body' => "Body {$i}", 'subject' => 'post/foo:bar']],
                ['body' => 'body', 'subject' => 'subject'],
                $req,
            );
            $this->assertSame(1, $eval['valid_count']);

            $executor->persistRow($table, $config, $eval['valid_rows'][0], $req);
        }

        $this->assertSame(5, ImpRelComment::query()->where('owner_ref', $postBeta->id)->count());
    }

    public function test_handle_row_void_on_upsert_runs_post_save_create_defaults_variants_and_wrong_relation_type_throws(): void
    {
        $team = ImpRelTeam::create(['name' => 'VoidUpsert', 'slug' => 'void-upsert']);
        $existing = ImpRelOrder::create([
            'team_id' => $team->id,
            'order_number' => 'ORD-VOID-1',
            'total' => 10,
        ]);
        $existing->items()->create(['sku' => 'OLD-SKU', 'qty' => 1]);

        $executor = $this->app->make(ImportExecutor::class);
        $table = (new ImpRelManyReplaceOrdersTable)->withRouteParams(['team' => $team]);
        $req = Request::create('/?default_qty=7', 'POST');

        // handleRow returns void on upsert update -> post_save runs on $existing with $wasUpdated = true (mode replace deletes OLD-SKU).
        $config = ImportConfig::make()
            ->fillScope(['team_id' => $team->id])
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('total')->rules(['integer']),
                ImportColumn::make('items')->hasMany(
                    'items',
                    'sku',
                    separator: ',',
                    mode: 'replace',
                    createDefaults: static fn (Request $r): array => ['qty' => (int) $r->query('default_qty')],
                ),
            ])
            ->handleRow(static function (array $attrs, Request $r, ?Model $found): void {
                $found?->forceFill($attrs)->save();
            });

        $this->assertSame('updated', $executor->persistRow($table, $config, [
            'order_number' => 'ORD-VOID-1',
            'total' => 99,
            'items' => 'NEW-SKU-1,NEW-SKU-2',
        ], $req));

        $this->assertSame(99, $existing->fresh()->total);
        $this->assertSame(['NEW-SKU-1', 'NEW-SKU-2'], $existing->items()->orderBy('sku')->pluck('sku')->all());
        $this->assertSame(2, $existing->items()->where('qty', 7)->count());

        // Test remaining createDefaults signatures: fn (), fn (array $row), fn ($val, Request $r)
        $resolver = new ImportRelationResolver;
        $resolver->applyPostSave(
            $existing,
            [
                ['column' => ImportColumn::make('c1')->hasMany('items', 'sku', ',', 'append', static fn (): array => ['qty' => 11]), 'value' => 'SIG-0'],
                ['column' => ImportColumn::make('c2')->hasMany('items', 'sku', ',', 'append', static fn (array $row): array => ['qty' => (int) ($row['total'] ?? 12)]), 'value' => 'SIG-ROW'],
                ['column' => ImportColumn::make('c3')->hasMany('items', 'sku', ',', 'append', static fn (mixed $v, Request $r): array => ['qty' => (int) $r->query('default_qty') + 1]), 'value' => 'SIG-VAL-REQ'],
            ],
            true,
            ['total' => 15],
            $req,
        );

        $this->assertSame(11, $existing->items()->where('sku', 'SIG-0')->firstOrFail()->qty);
        $this->assertSame(15, $existing->items()->where('sku', 'SIG-ROW')->firstOrFail()->qty);
        $this->assertSame(8, $existing->items()->where('sku', 'SIG-VAL-REQ')->firstOrFail()->qty);

        // Wrong relation type (hasOne pointing to HasMany 'items') throws InvalidArgumentException.
        $this->expectException(InvalidArgumentException::class);
        $resolver->applyPostSave(
            $existing,
            [['column' => ImportColumn::make('bad')->hasOne('items', 'sku'), 'value' => 'oops']],
            true,
            [],
            $req,
        );
    }

    private function assertThrowsInvalidArg(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    private function makeUser(int $id): GenericUser
    {
        return new GenericUser(['id' => $id]);
    }

    private function migrateRelationTables(): void
    {
        Schema::create('rel_teams', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('rel_customers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id');
            $table->string('email');
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('rel_customer_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id');
            $table->string('bio')->nullable();
            $table->string('website')->nullable();
            $table->string('locale')->nullable();
            $table->timestamps();
        });

        Schema::create('rel_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id');
            $table->foreignId('customer_id')->nullable();
            $table->foreignId('secondary_customer_id')->nullable();
            $table->string('order_number');
            $table->integer('total')->default(0);
            $table->timestamps();
        });

        Schema::create('rel_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->string('sku');
            $table->integer('qty')->default(1);
            $table->timestamps();
        });

        Schema::create('rel_tags', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id');
            $table->string('slug');
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('rel_order_tag', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->foreignId('tag_id');
        });

        Schema::create('rel_labels', function (Blueprint $table): void {
            $table->id();
            $table->string('slug');
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('rel_labelables', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('label_id');
            $table->string('labelable_type');
            $table->unsignedBigInteger('labelable_id');
        });

        Schema::create('rel_images', function (Blueprint $table): void {
            $table->id();
            $table->string('imageable_type');
            $table->unsignedBigInteger('imageable_id');
            $table->string('url')->nullable();
            $table->string('alt')->nullable();
            $table->timestamps();
        });

        Schema::create('rel_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('notable_type');
            $table->unsignedBigInteger('notable_id');
            $table->string('body');
            $table->timestamps();
        });

        Schema::create('rel_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id');
            $table->string('slug');
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('rel_videos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id');
            $table->string('slug');
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('rel_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id');
            $table->string('body');
            $table->string('owner_kind')->nullable();
            $table->unsignedBigInteger('owner_ref')->nullable();
            $table->timestamps();
        });

        Schema::create('rel_secrets', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->timestamps();
        });

        Schema::create('rel_countries', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('rel_hubs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('country_id');
            $table->string('code');
            $table->timestamps();
        });

        Schema::create('rel_shipments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id');
            $table->foreignId('hub_id');
            $table->string('tracking_code');
            $table->timestamps();
        });

        Schema::create('rel_shipment_tag', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipment_id');
            $table->foreignId('tag_id');
        });
    }
}

abstract class ImpRelAbstractModel extends Model {}

final class ImpRelTeam extends Model
{
    protected $table = 'rel_teams';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}

final class ImpRelCustomer extends Model
{
    protected $table = 'rel_customers';

    protected $guarded = [];

    public function profile(): HasOne
    {
        return $this->hasOne(ImpRelCustomerProfile::class, 'customer_id');
    }

    public function avatar(): MorphOne
    {
        return $this->morphOne(ImpRelImage::class, 'imageable');
    }
}

enum ImpRelCustomerTier: string
{
    case Gold = 'gold';
    case Silver = 'silver';
}

final class ImpRelEnumCustomer extends Model
{
    protected $table = 'rel_customers';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'code' => ImpRelCustomerTier::class,
        ];
    }
}

final class ImpRelCustomerProfile extends Model
{
    protected $table = 'rel_customer_profiles';

    protected $guarded = [];
}

final class ImpRelOrder extends Model
{
    protected $table = 'rel_orders';

    protected $guarded = [];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(ImpRelCustomer::class, 'customer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ImpRelOrderItem::class, 'order_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ImpRelTag::class, 'rel_order_tag', 'order_id', 'tag_id');
    }

    public function labels(): MorphToMany
    {
        return $this->morphToMany(ImpRelLabel::class, 'labelable', 'rel_labelables', 'labelable_id', 'label_id');
    }

    public function notes(): MorphMany
    {
        return $this->morphMany(ImpRelNote::class, 'notable');
    }
}

final class ImpRelOrderItem extends Model
{
    protected $table = 'rel_order_items';

    protected $guarded = [];
}

final class ImpRelTag extends Model
{
    protected $table = 'rel_tags';

    protected $guarded = [];
}

final class ImpRelLabel extends Model
{
    protected $table = 'rel_labels';

    protected $guarded = [];

    public function orders(): MorphToMany
    {
        return $this->morphedByMany(ImpRelOrder::class, 'labelable', 'rel_labelables', 'label_id', 'labelable_id');
    }
}

final class ImpRelImage extends Model
{
    protected $table = 'rel_images';

    protected $guarded = [];
}

final class ImpRelNote extends Model
{
    protected $table = 'rel_notes';

    protected $guarded = [];
}

final class ImpRelPost extends Model
{
    protected $table = 'rel_posts';

    protected $guarded = [];

    public function notes(): MorphMany
    {
        return $this->morphMany(ImpRelNote::class, 'notable');
    }
}

final class ImpRelVideo extends Model
{
    protected $table = 'rel_videos';

    protected $guarded = [];
}

final class ImpRelComment extends Model
{
    protected $table = 'rel_comments';

    protected $guarded = [];

    public function target(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'owner_kind', 'owner_ref');
    }
}

final class ImpRelSecretModel extends Model
{
    protected $table = 'rel_secrets';

    protected $guarded = [];
}

final class ImpRelCountry extends Model
{
    protected $table = 'rel_countries';

    protected $guarded = [];

    public function shipments(): HasManyThrough
    {
        return $this->hasManyThrough(ImpRelShipment::class, ImpRelHub::class, 'country_id', 'hub_id');
    }
}

final class ImpRelHub extends Model
{
    protected $table = 'rel_hubs';

    protected $guarded = [];
}

final class ImpRelShipment extends Model
{
    protected $table = 'rel_shipments';

    protected $guarded = [];

    public function hub(): BelongsTo
    {
        return $this->belongsTo(ImpRelHub::class, 'hub_id');
    }

    public function country(): HasOneThrough
    {
        return $this->hasOneThrough(ImpRelCountry::class, ImpRelHub::class, 'id', 'id', 'hub_id', 'country_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ImpRelTag::class, 'rel_shipment_tag', 'shipment_id', 'tag_id');
    }
}

final class ImpRelBelongsToOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return ImpRelOrder::query()->where('team_id', $team instanceof ImpRelTeam ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof ImpRelTeam ? $team->id : null;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->upsertBy(['customer_id', 'order_number'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('customer_email', 'Customer Email')
                    ->required()
                    ->belongsTo(
                        ImpRelCustomer::class,
                        lookupColumn: 'email',
                        foreignKey: 'customer_id',
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                    ),
                ImportColumn::make('customer_code', 'Customer Code')
                    ->belongsTo(
                        ImpRelCustomer::class,
                        lookupColumn: 'code',
                        foreignKey: 'secondary_customer_id',
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                    ),
                ImportColumn::make('total')->rules(['integer']),
                ImportColumn::make('team_id')->rules(['nullable', 'integer']),
            ]);
    }
}

final class ImpRelBelongsToCreateOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return ImpRelOrder::query()->where('team_id', $team instanceof ImpRelTeam ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof ImpRelTeam ? $team->id : null;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('customer')
                    ->required()
                    ->belongsTo(
                        ImpRelCustomer::class,
                        lookupColumn: 'email',
                        createIfMissing: true,
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                        createDefaults: static fn (mixed $value, array $row, Request $req): array => [
                            'team_id' => $teamId,
                            'name' => 'Auto Created',
                        ],
                    ),
                ImportColumn::make('total')->rules(['integer']),
                ImportColumn::make('team_id')->rules(['nullable', 'integer']),
            ]);
    }
}

final class ImpRelCustomersSingleChildTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return ImpRelCustomer::query()->where('team_id', $team instanceof ImpRelTeam ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('email')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof ImpRelTeam ? $team->id : null;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->upsertBy(['email'])
            ->columns([
                ImportColumn::make('email')->required(),
                ImportColumn::make('name')->required(),
                ImportColumn::make('profile_bio')->hasOne('profile', 'bio', ['locale' => 'en']),
                ImportColumn::make('profile_website')->hasOne('profile', 'website'),
                ImportColumn::make('avatar_url')->morphOne('avatar', 'url'),
                ImportColumn::make('avatar_alt')->morphOne('avatar', 'alt'),
            ]);
    }
}

final class ImpRelBelongsToManyStrictOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return ImpRelOrder::query()->where('team_id', $team instanceof ImpRelTeam ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof ImpRelTeam ? $team->id : null;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('tags', 'Tags')
                    ->belongsToMany(
                        relation: 'tags',
                        modelClass: ImpRelTag::class,
                        lookupColumn: 'slug',
                        separator: ',',
                        createIfMissing: false,
                        detach: true,
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                    ),
                ImportColumn::make('total')->rules(['integer']),
            ]);
    }
}

final class ImpRelBelongsToManyAppendOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return ImpRelOrder::query()->where('team_id', $team instanceof ImpRelTeam ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof ImpRelTeam ? $team->id : null;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('tags', 'Tags')
                    ->belongsToMany(
                        relation: 'tags',
                        modelClass: ImpRelTag::class,
                        lookupColumn: 'slug',
                        separator: '|',
                        createIfMissing: true,
                        detach: false,
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                        createDefaults: ['team_id' => $teamId, 'name' => 'Auto Tag'],
                    ),
                ImportColumn::make('total')->rules(['integer']),
            ]);
    }
}

final class ImpRelQueuedMorphOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return ImpRelOrder::query()->where('team_id', $team instanceof ImpRelTeam ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof ImpRelTeam ? $team->id : null;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->chunkSize(1)
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('labels')
                    ->morphToMany(
                        relation: 'labels',
                        modelClass: ImpRelLabel::class,
                        lookupColumn: 'slug',
                        separator: ',',
                        createIfMissing: true,
                        detach: true,
                        createDefaults: static fn (string $token): array => ['name' => ucfirst($token)],
                    ),
                ImportColumn::make('items')->hasMany('items', 'sku', separator: '|', mode: 'replace'),
                ImportColumn::make('total')->rules(['integer']),
            ]);
    }
}

final class ImpRelMorphedByLabelsTable extends AbstractTable
{
    public function query(): Builder
    {
        return ImpRelLabel::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('slug')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof ImpRelTeam ? $team->id : null;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->columns([
                ImportColumn::make('slug')->required(),
                ImportColumn::make('name')->required(),
                ImportColumn::make('orders')
                    ->morphedByMany(
                        relation: 'orders',
                        modelClass: ImpRelOrder::class,
                        lookupColumn: 'order_number',
                        separator: ',',
                        createIfMissing: false,
                        detach: true,
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                    ),
            ]);
    }
}

final class ImpRelManyReplaceOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return ImpRelOrder::query()->where('team_id', $team instanceof ImpRelTeam ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof ImpRelTeam ? $team->id : null;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('items')->hasMany('items', 'sku', separator: '|', mode: 'replace', createDefaults: static fn (): array => ['qty' => 2]),
                ImportColumn::make('notes')->morphMany('notes', 'body', separator: ';', mode: 'replace'),
                ImportColumn::make('total')->rules(['integer']),
            ]);
    }
}

final class ImpRelManyAppendOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return ImpRelOrder::query()->where('team_id', $team instanceof ImpRelTeam ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof ImpRelTeam ? $team->id : null;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('items')->hasMany('items', 'sku', separator: '|', mode: 'append'),
                ImportColumn::make('notes')->morphMany('notes', 'body', separator: ';', mode: 'append'),
                ImportColumn::make('total')->rules(['integer']),
            ]);
    }
}

final class ImpRelMorphToCommentsTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return ImpRelComment::query()->where('team_id', $team instanceof ImpRelTeam ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('body')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof ImpRelTeam ? $team->id : null;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->columns([
                ImportColumn::make('body')->required(),
                ImportColumn::make('target', 'Target')
                    ->required()
                    ->morphTo(
                        relation: 'target',
                        morphMap: [
                            'post' => ImpRelPost::class,
                            'video' => ImpRelVideo::class,
                        ],
                        lookupColumn: 'slug',
                        delimiter: ':',
                        scope: static fn (Builder $q, string $alias, Request $req) => $q->where('team_id', $teamId),
                    ),
            ]);
    }
}

final class ImpRelThroughShipmentsTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return ImpRelShipment::query()->where('team_id', $team instanceof ImpRelTeam ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('tracking_code')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof ImpRelTeam ? $team->id : null;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->columns([
                ImportColumn::make('tracking_code')->required(),
                ImportColumn::make('hub_code')->required(),
                ImportColumn::make('country_code')->required(),
                ImportColumn::make('tags')->belongsToMany(
                    relation: 'tags',
                    modelClass: ImpRelTag::class,
                    lookupColumn: 'slug',
                    createIfMissing: true,
                    createDefaults: ['team_id' => $teamId, 'name' => 'Shipment Tag'],
                ),
            ])
            ->handleRow(static function (array $attrs, Request $req, ?Model $existing): ImpRelShipment {
                $country = ImpRelCountry::query()->where('code', $attrs['country_code'])->firstOrFail();
                $hub = ImpRelHub::query()->firstOrCreate(
                    ['code' => $attrs['hub_code']],
                    ['country_id' => $country->id],
                );

                $shipment = $existing instanceof ImpRelShipment ? $existing : new ImpRelShipment;
                $shipment->forceFill(array_merge(
                    Arr::except($attrs, ['hub_code', 'country_code']),
                    ['hub_id' => $hub->id],
                ))->save();

                return $shipment;
            });
    }
}
