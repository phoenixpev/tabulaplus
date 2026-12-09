<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\Prompts\AiPromptLibraryManager;
use Tabula\Ai\Prompts\AiPromptLibraryService;
use Tabula\Ai\Prompts\AiPromptParameter;
use Tabula\Ai\Prompts\AiPromptTemplate;
use Tabula\Ai\Prompts\Stores\DatabaseAiPromptLibraryStore;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\RowDetail;
use Tabula\Events\TableAiPromptLibraryChanged;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiPromptLibraryEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        DatabaseAiPromptLibraryStore::flushRequestCache();
        Cache::flush();
    }

    public function test_disabled_by_default_zero_overhead_and_returns_404(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'paid', 'amount_cents' => 1000]);

        Route::table('/orders-ai-default', DefaultPromptDisabledTable::class)->name('orders.ai_default');

        $res = $this->getJson('/orders-ai-default')->assertOk();
        $res->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_prompt_library', false)
            ->assertJsonPath('endpoints.ai_prompts', null)
            ->assertJsonPath('endpoints.ai_prompt_item', null)
            ->assertJsonMissingPath('schema.ai.prompt_library');

        $this->assertFalse($this->app->resolved(AiPromptLibraryManager::class));
        $this->assertFalse($this->app->resolved(AiPromptLibraryService::class));

        $this->getJson('/orders-ai-default/ai/prompts')
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        $this->postJson('/orders-ai-default/ai/prompts', ['title' => 'X'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        $this->patchJson('/orders-ai-default/ai/prompts/abc', ['title' => 'Y'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        $this->deleteJson('/orders-ai-default/ai/prompts/abc')
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
    }

    public function test_explicit_kill_switch_route_exclusions_and_embed_stripping(): void
    {
        Order::create(['order_number' => 'ORD-K1', 'status' => 'paid', 'amount_cents' => 2000]);

        Route::table('/orders-killed', KilledPromptLibraryTable::class)->name('orders.killed');
        Route::table('/orders-no-ai', CodeOnlyPromptLibraryTable::class)->name('orders.no_ai')->withoutAi();
        Route::table('/orders-no-prompts', CodeOnlyPromptLibraryTable::class)->name('orders.no_prompts')->except(['ai.prompts']);
        Route::table('/orders-embed-prompts', CodeOnlyPromptLibraryTable::class)->name('orders.embed_prompts');

        $this->assertFalse(Route::has('orders.no_ai.ai.prompts.index'));
        $this->assertFalse(Route::has('orders.no_ai.scoped.ai.prompts.index'));
        $this->assertFalse(Route::has('orders.no_prompts.ai.prompts.index'));
        $this->assertFalse(Route::has('orders.no_prompts.scoped.ai.prompts.index'));
        $this->assertTrue(Route::has('orders.no_prompts.ai.query'));

        $killed = $this->getJson('/orders-killed')->assertOk();
        $killed->assertJsonPath('schema.capabilities.ai_prompt_library', false)
            ->assertJsonPath('endpoints.ai_prompts', null)
            ->assertJsonPath('endpoints.ai_prompt_item', null)
            ->assertJsonMissingPath('schema.ai.prompt_library');
        $this->getJson('/orders-killed/ai/prompts')->assertStatus(404);

        // Public embed strips capabilities.ai_prompt_library, schema.ai, and endpoints.ai_prompts*.
        $signedUrl = CodeOnlyPromptLibraryTable::signedEmbedUrl(routePrefix: 'orders.embed_prompts');
        $embed = $this->getJson($signedUrl)->assertOk();
        $embed->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_prompt_library', false)
            ->assertJsonPath('endpoints.ai_prompts', null)
            ->assertJsonPath('endpoints.ai_prompt_item', null);

        // Contract mismatch on prompts endpoint returns 409.
        $this->getJson('/orders-embed-prompts/ai/prompts', ['X-Tabula-Contract' => '999'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');
    }

    public function test_code_only_mode_works_with_zero_migrations_and_enforces_filter_privacy(): void
    {
        Order::create(['order_number' => 'ORD-C1', 'status' => 'paid', 'amount_cents' => 5000]);

        Route::table('/orders-code-prompts', CodeOnlyPromptLibraryTable::class)->name('orders.code_prompts');

        $admin = new GenericUser(['id' => 1, 'name' => 'Admin', 'role' => 'admin']);
        $viewer = new GenericUser(['id' => 2, 'name' => 'Viewer', 'role' => 'viewer']);

        // Schema advertises prompt library with can_save: false, can_share: false.
        $payload = $this->actingAs($admin)->getJson('/orders-code-prompts')->assertOk();
        $payload->assertJsonPath('schema.capabilities.ai_prompt_library', true)
            ->assertJsonPath('schema.ai.prompt_library.enabled', true)
            ->assertJsonPath('schema.ai.prompt_library.can_save', false)
            ->assertJsonPath('schema.ai.prompt_library.can_share', false)
            ->assertJsonPath('schema.ai.prompt_library.code_prompt_count', 6)
            ->assertJsonPath('endpoints.ai_prompts', '/orders-code-prompts/ai/prompts')
            ->assertJsonPath('endpoints.ai_prompt_item', '/orders-code-prompts/ai/prompts/{promptId}');

        // Admin sees pinned code prompts first, then alphabetical; admin-only & visible filters hydrated, excluded/sensitive/async omitted.
        $adminList = $this->actingAs($admin)->getJson('/orders-code-prompts/ai/prompts')->assertOk();
        $adminList->assertJsonPath('can_save', false)
            ->assertJsonPath('can_share', false)
            ->assertJsonPath('owned_count', 0);

        $ids = array_column((array) $adminList->json('prompts'), 'id');
        $this->assertSame([
            'code:orders_by_status_customer',
            'code:admin_only_tier_filter',
            'code:optional_hidden_filter',
            'code:summarize_region',
        ], $ids);

        // Verify hydrated filter options on status parameter and admin-only filter parameter.
        $first = $adminList->json('prompts.0');
        $this->assertFalse($first['can_edit']);
        $this->assertFalse($first['can_delete']);
        $this->assertSame([
            ['value' => 'paid', 'label' => 'Paid'],
            ['value' => 'unpaid', 'label' => 'Unpaid'],
        ], $first['parameters'][0]['options']);

        $adminTierPrompt = $adminList->json('prompts.1');
        $this->assertSame([
            ['value' => 'vip', 'label' => 'VIP'],
        ], $adminTierPrompt['parameters'][0]['options']);

        // Optional parameter referencing an excluded/async filter has [] options and leaks nothing.
        $optionalPrompt = $adminList->json('prompts.2');
        $this->assertSame([], $optionalPrompt['parameters'][0]['options']);

        // Viewer cannot see admin-only SelectFilter template AND cannot submit it (404).
        $viewerList = $this->actingAs($viewer)->getJson('/orders-code-prompts/ai/prompts')->assertOk();
        $viewerIds = array_column((array) $viewerList->json('prompts'), 'id');
        $this->assertSame([
            'code:orders_by_status_customer',
            'code:optional_hidden_filter',
            'code:summarize_region',
        ], $viewerIds);

        Tabula::fakeAi()->respondWithQuery(['filters' => ['status' => 'paid']]);
        $this->actingAs($viewer)->postJson('/orders-code-prompts/ai/query', [
            'template_id' => 'code:admin_only_tier_filter',
            'template_params' => ['admin_tier' => 'vip'],
            'state' => [],
        ])->assertStatus(404);

        // Admin CAN execute admin_only_tier_filter.
        $this->actingAs($admin)->postJson('/orders-code-prompts/ai/query', [
            'template_id' => 'code:admin_only_tier_filter',
            'template_params' => ['admin_tier' => 'vip'],
            'state' => [],
        ])->assertOk();
        $this->actingAs($admin)->postJson('/orders-code-prompts/ai/prompts', [
            'title' => 'Mine',
            'target' => 'query',
            'template' => 'Show paid',
            'parameters' => [],
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        $this->actingAs($admin)->patchJson('/orders-code-prompts/ai/prompts/code:orders_by_status_customer', [
            'title' => 'Hacked',
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        $this->actingAs($admin)->deleteJson('/orders-code-prompts/ai/prompts/code:orders_by_status_customer')
            ->assertStatus(403)->assertJsonPath('code', 'unauthorized');
    }

    public function test_executing_code_templates_for_query_and_summarize_enforces_interpolation_security_and_events(): void
    {
        Event::fake([TableAiQueryExecuted::class]);
        Order::create(['order_number' => 'ORD-E1', 'status' => 'paid', 'amount_cents' => 5000, 'internal_secret' => 'TOP-SECRET']);

        Route::table('/orders-exec-prompts', CodeOnlyPromptLibraryTable::class)->name('orders.exec_prompts');
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(static fn (AiQueryRequest $req): AiQueryDriverResponse => new AiQueryDriverResponse(
            proposedState: [
                'filters' => ['status' => 'unpaid', 'internal_secret' => 'TOP-SECRET'],
                'search' => 'Acme',
            ],
            explanation: "Evaluated: {$req->prompt}",
        ));
        $fake->respondWithSummary(static fn (AiSummaryRequest $req): AiSummaryDriverResponse => new AiSummaryDriverResponse(
            headline: "Summary: {$req->prompt}",
            bullets: ['Revenue steady'],
        ));

        $admin = new GenericUser(['id' => 10, 'name' => 'Admin', 'role' => 'admin']);

        // 1. Single-pass non-recursive interpolation + prompt-injection stripping via AiQueryProposalValidator.
        $queryRes = $this->actingAs($admin)->postJson('/orders-exec-prompts/ai/query', [
            'template_id' => 'code:orders_by_status_customer',
            'template_params' => [
                'status' => 'unpaid',
                'customer' => "Ac\x00me\r\n{status}\tCorp",
                'amount' => '1000.00',
            ],
            'state' => [],
        ])->assertOk();

        $queryRes->assertJsonPath('validated_state.filters.status', 'unpaid')
            ->assertJsonPath('validated_state.search', 'Acme');
        $this->assertContains('filters.internal_secret', $queryRes->json('dropped_fields'));
        $this->assertSame(
            'Show Unpaid orders for Acme {status} Corp over 1000',
            $fake->recordedQueries()[0]->prompt,
        );
        $this->assertSame('replace', $fake->recordedQueries()[0]->mergeMode);

        // 2. Summarize template via /ai/summarize.
        $sumRes = $this->actingAs($admin)->postJson('/orders-exec-prompts/ai/summarize', [
            'template_id' => 'code:summarize_region',
            'template_params' => [
                'region' => 'na',
                'since' => '2026-01-15',
            ],
            'state' => [],
        ])->assertOk();
        $sumRes->assertJsonPath('headline', 'Summary: Summarize North America since 2026-01-15');

        // 3. Cross-target mismatch -> 404.
        $this->actingAs($admin)->postJson('/orders-exec-prompts/ai/query', [
            'template_id' => 'code:summarize_region',
            'template_params' => ['region' => 'na', 'since' => '2026-01-15'],
            'state' => [],
        ])->assertStatus(404);

        $this->actingAs($admin)->postJson('/orders-exec-prompts/ai/summarize', [
            'template_id' => 'code:orders_by_status_customer',
            'template_params' => ['status' => 'paid', 'customer' => 'Acme', 'amount' => 100],
            'state' => [],
        ])->assertStatus(404);

        // 4. Optional excluded filter cannot match fabricated values -> 422.
        $this->actingAs($admin)->postJson('/orders-exec-prompts/ai/query', [
            'template_id' => 'code:optional_hidden_filter',
            'template_params' => ['secret_enum' => 'anything'],
            'state' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['template_params.secret_enum']);

        // 5. Prototype pollution in template_params -> 422 before calling driver.
        $this->actingAs($admin)->postJson('/orders-exec-prompts/ai/query', [
            'template_id' => 'code:orders_by_status_customer',
            'template_params' => [
                'status' => 'paid',
                'customer' => 'Acme',
                'amount' => 100,
                '__proto__' => ['polluted' => true],
            ],
            'state' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['template_params']);

        // 6. Rendered prompt exceeding maxPromptLength (120) -> 422 without invoking driver!
        $beforeCount = count($fake->recordedQueries());
        $this->actingAs($admin)->postJson('/orders-exec-prompts/ai/query', [
            'template_id' => 'code:orders_by_status_customer',
            'template_params' => [
                'status' => 'paid',
                'customer' => str_repeat('X', 80),
                'amount' => '123456789012345',
            ],
            'state' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['prompt']);
        $this->assertCount($beforeCount, $fake->recordedQueries());

        // Audit events carry promptTemplateId.
        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'query' && $e->promptTemplateId === 'code:orders_by_status_customer',
        );
        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'summarize' && $e->promptTemplateId === 'code:summarize_region',
        );
    }

    public function test_full_saved_library_crud_quotas_tenancy_sharing_and_database_guest_guard(): void
    {
        Event::fake([TableAiPromptLibraryChanged::class]);
        $migration = require __DIR__.'/../../../database/migrations/create_tabula_ai_prompt_templates_table.php.stub';
        $migration->up();

        config()->set('tabula.ai.prompt_library.driver', 'database');
        config()->set('tabula.ai.prompt_library.max_shared_prompts_per_table', 2);
        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (Request $req): ?string => $req->headers->get('X-Tenant'));

        Route::table('/orders-saved-prompts', DatabaseSavedPromptLibraryTable::class)->name('orders.saved_prompts');
        Tabula::fakeAi()->respondWithQuery(['filters' => ['status' => 'paid']]);

        $alice = new GenericUser(['id' => 101, 'name' => 'Alice', 'role' => 'lead', 'team_id' => 5]);
        $bob = new GenericUser(['id' => 102, 'name' => 'Bob', 'role' => 'member', 'team_id' => 5]);
        $manager = new GenericUser(['id' => 103, 'name' => 'Manager', 'role' => 'manager', 'team_id' => 9]);

        // Guest on database store gets can_save=false, [] stored templates, and 403 on mutations.
        $this->getJson('/orders-saved-prompts', ['X-Tenant' => 't1'])
            ->assertOk()
            ->assertJsonPath('schema.ai.prompt_library.can_save', false);
        $this->getJson('/orders-saved-prompts/ai/prompts', ['X-Tenant' => 't1'])
            ->assertOk()
            ->assertJsonPath('can_save', false)
            ->assertJsonCount(0, 'prompts');
        $this->postJson('/orders-saved-prompts/ai/prompts', [
            'title' => 'Guest Try',
            'target' => 'query',
            'template' => 'Show paid',
            'parameters' => [],
        ], ['X-Tenant' => 't1'])->assertStatus(403);

        // Initial authenticated GET /orders-saved-prompts executes ZERO queries on tabula_ai_prompt_templates!
        DB::enableQueryLog();
        DB::flushQueryLog();
        $schemaRes = $this->actingAs($alice)->getJson('/orders-saved-prompts', ['X-Tenant' => 't1'])->assertOk();
        $queries = array_map(static fn (array $q): string => $q['query'], DB::getQueryLog());
        DB::disableQueryLog();

        foreach ($queries as $sql) {
            $this->assertStringNotContainsString('tabula_ai_prompt_templates', $sql);
        }

        $schemaRes->assertJsonPath('schema.capabilities.ai_prompt_library', true)
            ->assertJsonPath('schema.ai.prompt_library.can_save', true)
            ->assertJsonPath('schema.ai.prompt_library.can_share', true)
            ->assertJsonPath('schema.ai.prompt_library.max_saved_prompts', 2);

        // Rejects invalid filter_key (excluded, sensitive, async) and prototype pollution on create.
        $this->actingAs($alice)->postJson('/orders-saved-prompts/ai/prompts', [
            'title' => 'Bad Filter Source',
            'target' => 'query',
            'template' => 'Show {async_user}',
            'parameters' => [
                ['key' => 'async_user', 'type' => 'enum', 'options_source' => ['type' => 'filter', 'filter_key' => 'async_user']],
            ],
        ], ['X-Tenant' => 't1'])->assertStatus(422)->assertJsonValidationErrors(['parameters.0.options_source.filter_key']);

        $this->actingAs($alice)->postJson('/orders-saved-prompts/ai/prompts', [
            'title' => 'Bad Proto',
            'target' => 'query',
            'template' => 'Show paid',
            'parameters' => [],
            '__proto__' => ['polluted' => true],
        ], ['X-Tenant' => 't1'])->assertStatus(422);

        // Create team prompt with filter-backed enum & int team ID coerced to string.
        $createTeam = $this->actingAs($alice)->postJson('/orders-saved-prompts/ai/prompts', [
            'title' => 'Team Paid Orders',
            'target' => 'query',
            'template' => 'Show {status} orders for {customer}',
            'merge_mode' => 'replace',
            'scope' => 'team',
            'is_pinned' => true,
            'shared_with_teams' => [5],
            'parameters' => [
                ['key' => 'status', 'type' => 'enum', 'options_source' => ['type' => 'filter', 'filter_key' => 'status']],
                ['key' => 'customer', 'type' => 'string', 'max_length' => 40],
            ],
        ], ['X-Tenant' => 't1'])->assertStatus(201);

        $teamId = (string) $createTeam->json('prompt.id');
        $createTeam->assertJsonPath('ok', true)
            ->assertJsonPath('prompt.scope', 'team')
            ->assertJsonPath('prompt.shared_with_teams.0', '5')
            ->assertJsonPath('prompt.can_edit', true)
            ->assertJsonPath('prompt.parameters.0.options.0.value', 'paid');

        // Bob (team 5) sees Team Paid Orders with targeting arrays redacted (can_edit: false), cannot PATCH/DELETE (403).
        $bobList = $this->actingAs($bob)->getJson('/orders-saved-prompts/ai/prompts', ['X-Tenant' => 't1'])->assertOk();
        $bobList->assertJsonCount(1, 'prompts')
            ->assertJsonPath('prompts.0.id', $teamId)
            ->assertJsonPath('prompts.0.can_edit', false)
            ->assertJsonPath('prompts.0.can_delete', false)
            ->assertJsonPath('prompts.0.shared_with_teams', null)
            ->assertJsonPath('prompts.0.owner_name', 'Alice');

        $this->actingAs($bob)->patchJson("/orders-saved-prompts/ai/prompts/{$teamId}", [
            'title' => 'Bob Tamper',
        ], ['X-Tenant' => 't1'])->assertStatus(403);

        $this->actingAs($bob)->deleteJson("/orders-saved-prompts/ai/prompts/{$teamId}", [], ['X-Tenant' => 't1'])
            ->assertStatus(403);

        // Tenant t2 cannot see or update teamId -> 404.
        $this->actingAs($alice)->getJson('/orders-saved-prompts/ai/prompts', ['X-Tenant' => 't2'])
            ->assertOk()
            ->assertJsonCount(0, 'prompts');
        $this->actingAs($alice)->patchJson("/orders-saved-prompts/ai/prompts/{$teamId}", [
            'title' => 'Cross Tenant',
        ], ['X-Tenant' => 't2'])->assertStatus(404);

        // Alice creates personal summarize prompt (merge_mode forced null).
        $createPersonal = $this->actingAs($alice)->postJson('/orders-saved-prompts/ai/prompts', [
            'title' => 'Alice Summary',
            'target' => 'summarize',
            'merge_mode' => 'replace',
            'template' => 'Summarize orders',
            'parameters' => [],
            'scope' => 'personal',
        ], ['X-Tenant' => 't1'])->assertStatus(201);
        $personalId = (string) $createPersonal->json('prompt.id');
        $createPersonal->assertJsonPath('prompt.merge_mode', null);

        // Alice hits maxSavedPrompts (2) -> 422 on 3rd create.
        $this->actingAs($alice)->postJson('/orders-saved-prompts/ai/prompts', [
            'title' => 'Over Quota',
            'target' => 'query',
            'template' => 'Show all',
            'parameters' => [],
        ], ['X-Tenant' => 't1'])->assertStatus(422)->assertJsonValidationErrors(['title']);

        // Manager (manageSharedPrompts allows 'manager') CAN edit Alice's team prompt, even when not owner,
        // and cannot edit Alice's personal prompt (404 because invisible).
        $this->actingAs($manager)->patchJson("/orders-saved-prompts/ai/prompts/{$personalId}", [
            'title' => 'Nope',
        ], ['X-Tenant' => 't1'])->assertStatus(404);

        // Manager cannot see Alice's team-5 prompt unless targeting allows manager -> wait: Alice targeted team 5, manager is team 9!
        // Let's also test Alice updating targeting to include manager, then manager updating title.
        $this->actingAs($alice)->patchJson("/orders-saved-prompts/ai/prompts/{$teamId}", [
            'shared_with_teams' => [5, 9],
        ], ['X-Tenant' => 't1'])->assertOk();

        $this->actingAs($manager)->patchJson("/orders-saved-prompts/ai/prompts/{$teamId}", [
            'title' => 'Manager Approved Paid Orders',
        ], ['X-Tenant' => 't1'])
            ->assertOk()
            ->assertJsonPath('prompt.title', 'Manager Approved Paid Orders')
            ->assertJsonPath('prompt.owner_name', 'Alice');

        // Alice deletes her personal prompt -> 200.
        $this->actingAs($alice)->deleteJson("/orders-saved-prompts/ai/prompts/{$personalId}", [], ['X-Tenant' => 't1'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('deleted_id', $personalId);

        // Bob creates a 2nd team prompt (hits max_shared_prompts_per_table = 2), 3rd team prompt returns 422 on 'scope'.
        $this->actingAs($bob)->postJson('/orders-saved-prompts/ai/prompts', [
            'title' => 'Bob Team Prompt 2',
            'target' => 'query',
            'template' => 'Show paid orders',
            'parameters' => [],
            'scope' => 'team',
        ], ['X-Tenant' => 't1'])->assertStatus(201);

        $this->actingAs($bob)->postJson('/orders-saved-prompts/ai/prompts', [
            'title' => 'Bob Team Prompt 3 Over Shared Quota',
            'target' => 'query',
            'template' => 'Show unpaid orders',
            'parameters' => [],
            'scope' => 'team',
        ], ['X-Tenant' => 't1'])->assertStatus(422)->assertJsonValidationErrors(['scope']);

        // Cross-table isolation: teamId created on DatabaseSavedPromptLibraryTable ('orders') returns 404 on a different table ('other_orders').
        Route::table('/other-saved-prompts', OtherTableSavedPromptsTable::class)->name('other.saved_prompts');
        $this->actingAs($alice)->getJson('/other-saved-prompts/ai/prompts', ['X-Tenant' => 't1'])
            ->assertOk()
            ->assertJsonCount(0, 'prompts');
        $this->actingAs($alice)->patchJson("/other-saved-prompts/ai/prompts/{$teamId}", [
            'title' => 'Cross Table',
        ], ['X-Tenant' => 't1'])->assertStatus(404);
        $this->actingAs($alice)->deleteJson("/other-saved-prompts/ai/prompts/{$teamId}", [], ['X-Tenant' => 't1'])
            ->assertStatus(404);
        $this->actingAs($alice)->postJson('/other-saved-prompts/ai/query', [
            'template_id' => $teamId,
            'template_params' => ['status' => 'paid', 'customer' => 'Acme'],
            'state' => [],
        ], ['X-Tenant' => 't1'])->assertStatus(404);

        Event::assertDispatched(TableAiPromptLibraryChanged::class, static fn (TableAiPromptLibraryChanged $e): bool => $e->action === 'created');
        Event::assertDispatched(TableAiPromptLibraryChanged::class, static fn (TableAiPromptLibraryChanged $e): bool => $e->action === 'updated');
        Event::assertDispatched(TableAiPromptLibraryChanged::class, static fn (TableAiPromptLibraryChanged $e): bool => $e->action === 'deleted');
    }

    public function test_explicit_callbacks_summarize_only_visibility_and_deterministic_sorting(): void
    {
        Route::table('/orders-callback-prompts', CallbackAndSortPromptTable::class)->name('orders.callback_prompts');
        Route::table('/orders-summary-only-prompts', SummarizeOnlyPromptTable::class)->name('orders.summary_only_prompts');

        $guestBlocked = new GenericUser(['id' => 1, 'role' => 'blocked']);
        $viewer = new GenericUser(['id' => 2, 'role' => 'reader']);
        $creator = new GenericUser(['id' => 3, 'role' => 'creator']);
        $admin = new GenericUser(['id' => 4, 'role' => 'admin']);

        // Explicit authorizePromptLibrary denies 'blocked' -> 403.
        $this->actingAs($guestBlocked)->getJson('/orders-callback-prompts/ai/prompts')->assertStatus(403);

        // 'reader' can list, cannot create (403); cannot see admin-only code template nor execute it (404).
        $readerList = $this->actingAs($viewer)->getJson('/orders-callback-prompts/ai/prompts')->assertOk();
        $readerList->assertJsonPath('can_save', false)
            ->assertJsonPath('can_share', false);
        $this->assertSame(['code:zebra_code'], array_column((array) $readerList->json('prompts'), 'id'));

        $this->actingAs($viewer)->postJson('/orders-callback-prompts/ai/prompts', [
            'title' => 'Nope',
            'target' => 'query',
            'template' => 'Show paid',
            'parameters' => [],
        ])->assertStatus(403);

        $this->actingAs($viewer)->postJson('/orders-callback-prompts/ai/query', [
            'template_id' => 'code:admin_visible_only',
            'state' => [],
        ])->assertStatus(404);

        // 'creator' can create personal, cannot share team (authorizeSharePrompts returns false).
        $this->actingAs($creator)->postJson('/orders-callback-prompts/ai/prompts', [
            'title' => 'Alpha Personal',
            'target' => 'query',
            'template' => 'Show paid',
            'parameters' => [],
            'scope' => 'personal',
        ])->assertStatus(201);

        $this->actingAs($creator)->postJson('/orders-callback-prompts/ai/prompts', [
            'title' => 'Blocked Team',
            'target' => 'query',
            'template' => 'Show paid',
            'parameters' => [],
            'scope' => 'team',
        ])->assertStatus(403);

        // 'admin' creates unpinned team + pinned personal + sees admin_visible_only code template -> verify deterministic sorting:
        // pinned (code:admin_visible_only, pinned personal) -> unpinned code (code:zebra_code) -> unpinned team -> unpinned personal (alpha)
        $this->actingAs($admin)->postJson('/orders-callback-prompts/ai/prompts', [
            'title' => 'Beta Team',
            'target' => 'query',
            'template' => 'Show paid',
            'parameters' => [],
            'scope' => 'team',
        ])->assertStatus(201);

        $this->actingAs($admin)->postJson('/orders-callback-prompts/ai/prompts', [
            'title' => 'Pinned Personal',
            'target' => 'query',
            'template' => 'Show paid',
            'parameters' => [],
            'scope' => 'personal',
            'is_pinned' => true,
        ])->assertStatus(201);

        $this->actingAs($admin)->postJson('/orders-callback-prompts/ai/prompts', [
            'title' => 'Gamma Personal',
            'target' => 'query',
            'template' => 'Show paid',
            'parameters' => [],
            'scope' => 'personal',
        ])->assertStatus(201);

        $sorted = $this->actingAs($admin)->getJson('/orders-callback-prompts/ai/prompts')->assertOk();
        $this->assertSame([
            'Admin Visible Only', // pinned + code
            'Pinned Personal',    // pinned + personal
            'Zebra Code',         // unpinned + code
            'Beta Team',          // unpinned + team
            'Gamma Personal',     // unpinned + personal
        ], array_column((array) $sorted->json('prompts'), 'title'));

        // Summarize-only table with query(false)->summarize(true)->promptLibrary(true) activates cleanly.
        $sumSchema = $this->actingAs($admin)->getJson('/orders-summary-only-prompts')->assertOk();
        $sumSchema->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_summarize', true)
            ->assertJsonPath('schema.capabilities.ai_prompt_library', true)
            ->assertJsonPath('schema.ai.prompt_library.enabled', true)
            ->assertJsonPath('endpoints.ai_prompts', '/orders-summary-only-prompts/ai/prompts');
    }

    public function test_policy_resolver_abilities_cache_driver_and_scoped_sub_tables(): void
    {
        $order = Order::create(['order_number' => 'ORD-SUB-1', 'status' => 'paid', 'amount_cents' => 3000]);
        $order->items()->create(['sku' => 'SKU-1', 'qty' => 2]);

        Route::table('/orders-policy-prompts', PolicyPromptLibraryTable::class)->name('orders.policy_prompts');
        Route::table('/parent-prompt-orders', ParentWithPromptSubTable::class)->name('parent.prompt_orders');

        $viewer = new GenericUser(['id' => 1, 'role' => 'viewer']);
        $editor = new GenericUser(['id' => 2, 'role' => 'editor']);
        $sharer = new GenericUser(['id' => 3, 'role' => 'sharer']);

        // Viewer denied aiPromptLibraryView -> 403.
        $this->actingAs($viewer)->getJson('/orders-policy-prompts')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_prompt_library', false)
            ->assertJsonPath('endpoints.ai_prompts', null);
        $this->actingAs($viewer)->getJson('/orders-policy-prompts/ai/prompts')->assertStatus(403);

        // Editor allowed view + manage, denied share.
        $this->actingAs($editor)->getJson('/orders-policy-prompts')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_prompt_library', true)
            ->assertJsonPath('schema.ai.prompt_library.can_save', true)
            ->assertJsonPath('schema.ai.prompt_library.can_share', false);

        $this->actingAs($editor)->postJson('/orders-policy-prompts/ai/prompts', [
            'title' => 'Editor Personal',
            'target' => 'query',
            'template' => 'Show paid',
            'parameters' => [],
            'scope' => 'personal',
        ])->assertStatus(201);

        $this->actingAs($editor)->postJson('/orders-policy-prompts/ai/prompts', [
            'title' => 'Editor Team Attempt',
            'target' => 'query',
            'template' => 'Show paid',
            'parameters' => [],
            'scope' => 'team',
        ])->assertStatus(403);

        // Sharer allowed view + manage + share via Policy.
        $this->actingAs($sharer)->postJson('/orders-policy-prompts/ai/prompts', [
            'title' => 'Sharer Team Prompt',
            'target' => 'query',
            'template' => 'Show paid',
            'parameters' => [],
            'scope' => 'team',
        ])->assertStatus(201);

        // Scoped sub-table uses fakeAiPromptLibrary() + fakeAi() cleanly and blocks invalid scope token.
        Tabula::fakeAi()->respondWithQuery(['search' => 'SKU-1']);
        Tabula::fakeAiPromptLibrary();

        $parentRes = $this->actingAs($sharer)->getJson('/parent-prompt-orders')->assertOk();
        $rowKey = (string) $parentRes->json('data.0._key');
        $detail = $this->actingAs($sharer)->getJson("/parent-prompt-orders/row/{$rowKey}/details")->assertOk();

        $subPromptsUrl = (string) $detail->json('sub_tables.items.endpoints.ai_prompts');
        $subQueryUrl = (string) $detail->json('sub_tables.items.endpoints.ai_query');
        $this->assertStringContainsString('/scoped/', $subPromptsUrl);
        $this->assertStringContainsString('/ai/prompts', $subPromptsUrl);

        $createdSub = $this->actingAs($sharer)->postJson($subPromptsUrl, [
            'title' => 'Find SKU',
            'target' => 'query',
            'template' => 'Find {sku}',
            'parameters' => [
                ['key' => 'sku', 'type' => 'string', 'max_length' => 30],
            ],
        ])->assertStatus(201);
        $subTplId = (string) $createdSub->json('prompt.id');

        $this->actingAs($sharer)->getJson($subPromptsUrl)
            ->assertOk()
            ->assertJsonCount(1, 'prompts');

        $this->actingAs($sharer)->postJson($subQueryUrl, [
            'template_id' => $subTplId,
            'template_params' => ['sku' => 'SKU-1'],
            'state' => [],
        ])->assertOk()->assertJsonPath('validated_state.search', 'SKU-1');

        $this->actingAs($sharer)->getJson('/parent-prompt-orders/scoped/invalid_token/ai/prompts')
            ->assertStatus(403)
            ->assertJsonPath('code', 'invalid_scope_token');
    }

    public function test_prompt_template_execution_respects_token_budget_and_dispatches_budget_exceeded_with_template_id(): void
    {
        Event::fake([TableAiQueryExecuted::class]);
        Order::create(['order_number' => 'ORD-B1', 'status' => 'paid', 'amount_cents' => 2500]);

        Route::table('/orders-budget-prompts', BudgetPromptLibraryTable::class)->name('orders.budget_prompts');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'explanation' => 'Paid orders.',
            'usage' => ['input_tokens' => 400, 'output_tokens' => 100, 'total_tokens' => 500],
        ])->respondWithSummary([
            'headline' => 'Summary',
            'bullets' => ['Paid orders total $25.00.'],
            'usage' => ['input_tokens' => 200, 'output_tokens' => 50, 'total_tokens' => 250],
        ]);
        Tabula::fakeAiTokenBudgetStore();

        config()->set('tabula.ai.token_budgets.enabled', true);
        config()->set('tabula.ai.token_budgets.limits.user_daily', 500);
        config()->set('tabula.ai.token_budgets.min_reserve_tokens', 50);

        $user = new GenericUser(['id' => 77, 'name' => 'BudgetUser', 'role' => 'admin']);

        // First prompt template query succeeds and consumes the 500-token daily budget.
        $this->actingAs($user)->postJson('/orders-budget-prompts/ai/query', [
            'template_id' => 'code:orders_by_status_customer',
            'template_params' => ['status' => 'paid', 'customer' => 'Acme', 'amount' => 10],
            'state' => [],
        ])->assertOk();

        // Second prompt template query is rejected with 429 and dispatches budget_exceeded with promptTemplateId.
        $this->actingAs($user)->postJson('/orders-budget-prompts/ai/query', [
            'template_id' => 'code:orders_by_status_customer',
            'template_params' => ['status' => 'unpaid', 'customer' => 'Beta', 'amount' => 20],
            'state' => [],
        ])->assertStatus(429)
            ->assertJsonPath('code', 'ai_token_budget_exceeded')
            ->assertJsonPath('scope', 'user_daily');

        // Summarize prompt template hits ensureNotExhausted() when response cache is disabled, returns 429, and preserves promptTemplateId.
        $this->actingAs($user)->postJson('/orders-budget-prompts/ai/summarize', [
            'template_id' => 'code:summarize_region',
            'template_params' => ['region' => 'na', 'since' => '2026-01-15'],
            'state' => [],
        ])->assertStatus(429)
            ->assertJsonPath('code', 'ai_token_budget_exceeded')
            ->assertJsonPath('scope', 'user_daily');

        $this->assertCount(1, $fake->recordedQueries());
        $this->assertCount(0, $fake->recordedSummaries());

        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'query'
                && $e->status === 'budget_exceeded'
                && $e->promptTemplateId === 'code:orders_by_status_customer',
        );
        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'summarize'
                && $e->status === 'budget_exceeded'
                && $e->promptTemplateId === 'code:summarize_region',
        );
    }
}

final class DefaultPromptDisabledTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class KilledPromptLibraryTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->prompts([AiPromptTemplate::make('p1', 'P1')->template('Show paid')])
                ->promptLibrary(false),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class CodeOnlyPromptLibraryTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed()
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->summarize(true)
                    ->maxPromptLength(120)
                    ->excludeFilters(['excluded_status'])
                    ->prompts([
                        AiPromptTemplate::make('summarize_region', 'Summarize Region')
                            ->target('summarize')
                            ->template('Summarize {region} since {since}')
                            ->parameters([
                                AiPromptParameter::enum('region', 'Region', ['na' => 'North America']),
                                AiPromptParameter::date('since', 'Since'),
                            ]),
                        AiPromptTemplate::make('orders_by_status_customer', 'Orders by Status & Customer')
                            ->pinned(true)
                            ->mergeMode('replace')
                            ->template('Show {status} orders for {customer} over {amount}')
                            ->parameters([
                                AiPromptParameter::fromFilter('status', 'Status')->default('paid'),
                                AiPromptParameter::string('customer', 'Customer')->maxLength(80),
                                AiPromptParameter::number('amount', 'Amount')->min(0),
                            ]),
                        AiPromptTemplate::make('admin_only_tier_filter', 'Admin Tier Filter')
                            ->template('Show {admin_tier} orders')
                            ->parameters([
                                AiPromptParameter::fromFilter('admin_tier', 'Admin Tier'),
                            ]),
                        AiPromptTemplate::make('admin_only_secret_filter', 'Admin Secret')
                            ->template('Show {excluded_status} orders')
                            ->parameters([
                                AiPromptParameter::fromFilter('excluded_status', 'Excluded'),
                            ]),
                        AiPromptTemplate::make('masked_filter_template', 'Masked')
                            ->template('Show {internal_secret}')
                            ->parameters([
                                AiPromptParameter::fromFilter('internal_secret', 'Secret'),
                            ]),
                        AiPromptTemplate::make('optional_hidden_filter', 'Optional Hidden Filter')
                            ->template('Show {secret_enum} orders')
                            ->parameters([
                                AiPromptParameter::fromFilter('async_user', 'Async', 'secret_enum')->optional(),
                            ]),
                    ]),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'unpaid' => 'Unpaid']),
            SelectFilter::make('admin_tier')
                ->options(['vip' => 'VIP'])
                ->visible(static fn (Request $req): bool => ($req->user()?->role ?? null) === 'admin'),
            SelectFilter::make('excluded_status')->options(['secret' => 'Secret']),
            SelectFilter::make('internal_secret')->options(['x' => 'X']),
            SelectFilter::make('async_user')->asyncOptions(static fn (): Builder => Order::query()),
        ];
    }
}

final class DatabaseSavedPromptLibraryTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->summarize(true)
                ->promptLibrary(true)
                ->allowSharedPrompts(true)
                ->maxSavedPrompts(2)
                ->manageSharedPrompts(static fn (?GenericUser $user): bool => ($user?->role ?? null) === 'manager'),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'unpaid' => 'Unpaid']),
            SelectFilter::make('async_user')->asyncOptions(static fn (): Builder => Order::query()),
        ];
    }
}

final class PromptLibraryPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function aiPromptLibraryView(?GenericUser $user): bool
    {
        return in_array($user?->role ?? null, ['editor', 'sharer'], true);
    }

    public function aiPromptLibraryManage(?GenericUser $user): bool
    {
        return in_array($user?->role ?? null, ['editor', 'sharer'], true);
    }

    public function aiPromptLibraryShare(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'sharer';
    }
}

final class PolicyPromptLibraryTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(PromptLibraryPolicy::class)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->promptLibrary(true)
                    ->allowSharedPrompts(true)
                    ->promptLibraryStore('cache'),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class SubOrderItemsPromptTable extends AbstractTable
{
    public function query(): Builder
    {
        $order = $this->context()->parent('order');

        return $order instanceof Order
            ? $order->items()->getQuery()
            : OrderItem::query()->whereRaw('1 = 0');
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['sku']);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->promptLibrary(true),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku')->searchable(),
            TextColumn::make('qty'),
        ];
    }
}

final class ParentWithPromptSubTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('items', SubOrderItemsPromptTable::class);
        });
    }
}

final class OtherTableSavedPromptsTable extends AbstractTable
{
    public function name(): string
    {
        return 'other_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->promptLibrary(true)
                ->allowSharedPrompts(true),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class CallbackAndSortPromptTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->promptLibrary(true)
                ->allowSharedPrompts(true)
                ->promptLibraryStore('array')
                ->authorizePromptLibrary(static fn (?GenericUser $user): bool => ($user?->role ?? null) !== 'blocked')
                ->authorizeManagePrompts(static fn (?GenericUser $user): bool => in_array($user?->role ?? null, ['creator', 'admin'], true))
                ->authorizeSharePrompts(static fn (?GenericUser $user): bool => ($user?->role ?? null) === 'admin')
                ->prompts([
                    AiPromptTemplate::make('zebra_code', 'Zebra Code')->template('Show paid orders'),
                    AiPromptTemplate::make('admin_visible_only', 'Admin Visible Only')
                        ->pinned(true)
                        ->template('Show all orders')
                        ->visible(static fn (?GenericUser $user): bool => ($user?->role ?? null) === 'admin'),
                ]),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class SummarizeOnlyPromptTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(false)
                ->summarize(true)
                ->promptLibrary(true),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class BudgetPromptLibraryTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->summarize(true)
                ->promptLibrary(true)
                ->cacheTtlSeconds(0)
                ->summaryCacheTtlSeconds(0)
                ->prompts([
                    AiPromptTemplate::make('orders_by_status_customer', 'Orders by Status & Customer')
                        ->template('Show {status} orders for {customer} over {amount}')
                        ->parameters([
                            AiPromptParameter::fromFilter('status', 'Status')->default('paid'),
                            AiPromptParameter::string('customer', 'Customer')->maxLength(80),
                            AiPromptParameter::number('amount', 'Amount')->min(0),
                        ]),
                    AiPromptTemplate::make('summarize_region', 'Summarize Region')
                        ->target('summarize')
                        ->template('Summarize {region} since {since}')
                        ->parameters([
                            AiPromptParameter::enum('region', 'Region', ['na' => 'North America']),
                            AiPromptParameter::date('since', 'Since'),
                        ]),
                ]),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'unpaid' => 'Unpaid']),
        ];
    }
}
