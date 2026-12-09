<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Tabula\AbstractTable;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Details\RowDetail;
use Tabula\Enums\Aggregate;
use Tabula\Exceptions\TableQueryTimeoutException;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Search\SearchConfig;
use Tabula\Security\TableGuardrails;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Tree\TreeReparentService;
use Tabula\Tree\TreeRollup;
use Tabula\Views\Modes\TreeGridView;

final class TreeGridSecurityAndIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Schema::dropIfExists('sec_tree_nodes');
        Schema::create('sec_tree_nodes', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('path')->nullable();
            $table->unsignedInteger('_lft')->default(0);
            $table->unsignedInteger('_rgt')->default(0);
            $table->string('name');
            $table->integer('budget')->default(0);
            $table->string('secret_note')->nullable();
            $table->boolean('archived')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
    }

    public function test_cycle_detection_and_corrupted_db_cycle_dos_protection(): void
    {
        $a = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'A', 'budget' => 10]);
        $b = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $a->id, 'name' => 'B', 'budget' => 20]);
        $c = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $b->id, 'name' => 'C', 'budget' => 30]);

        Route::table('/sec-tree', SecReparentTreeTable::class)->name('sec.tree');
        $payload = $this->getJson('/sec-tree')->assertOk()->json();
        $keys = [];

        foreach ($payload['data'] as $r) {
            $keys[$r['cells']['name']] = $r['_key'];
        }

        // 1. Self-parenting attack -> 422 tree_cycle_detected
        $this->postJson('/sec-tree/set', [
            'operation' => 'reparent_row',
            'row_key' => $keys['A'],
            'target_parent_key' => $keys['A'],
        ], ['X-Tabula-Contract' => '1'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'tree_cycle_detected');

        // 2. Deep cycle attack: move A under its grandchild C -> 422 tree_cycle_detected
        $this->postJson('/sec-tree/set', [
            'operation' => 'reparent_row',
            'row_key' => $keys['A'],
            'target_parent_key' => $keys['C'],
        ], ['X-Tabula-Contract' => '1'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'tree_cycle_detected');

        $this->assertNull($a->fresh()->parent_id);

        // 3. Corrupted DB cycle DoS test: insert X <-> Y in DB and verify eager + lazy + rooted queries & rollup CTEs terminate cleanly within maxDepth
        $x = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'CycleX', 'budget' => 5]);
        $y = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $x->id, 'name' => 'CycleY', 'budget' => 7]);
        $x->update(['parent_id' => $y->id]);

        // Disconnected cycle is cleanly skipped by root-anchored Adjacency CTE without looping
        $res = $this->getJson('/sec-tree')->assertOk();
        $this->assertNotEmpty($res->json('data'));

        // Root-query anchored directly on CycleX exercises downward cycle-breaking + rollup CTE termination within maxDepth
        Route::table('/sec-rooted-cycle', SecRootedCycleTable::class)->name('sec.rooted.cycle');
        $rootedRes = $this->getJson('/sec-rooted-cycle')->assertOk();
        $rootedNames = array_column(array_column($rootedRes->json('data'), 'cells'), 'name');
        $this->assertContains('CycleX', $rootedNames);
        $this->assertContains('CycleY', $rootedNames);

        // Upward search CTE + lazy rollups must also terminate without infinite loop
        Route::table('/sec-lazy', SecLazyTreeTable::class)->name('sec.lazy');
        $lazyCycle = $this->getJson('/sec-lazy?search=CycleX')->assertOk();
        $lazyNames = array_column(array_column($lazyCycle->json('data'), 'cells'), 'name');
        $this->assertSame(['CycleX', 'CycleY'], $lazyNames);
    }

    public function test_depth_cap_on_child_expansion_and_reparenting_subtree_plus_disallowed_targets(): void
    {
        // Build depth 0..5 under A, maxDepth = 5
        $root = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'D0']);
        $d1 = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $root->id, 'name' => 'D1']);
        $d2 = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $d1->id, 'name' => 'D2']);
        $d3 = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $d2->id, 'name' => 'D3']);
        $d4 = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $d3->id, 'name' => 'D4']);
        $d5 = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $d4->id, 'name' => 'D5']);
        SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $d5->id, 'name' => 'D6_Illegal']);

        // Height-2 subtree: SubRoot (0) -> SubChild (1) -> SubLeaf (2)
        $subRoot = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'SubRoot']);
        $subChild = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $subRoot->id, 'name' => 'SubChild']);
        SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $subChild->id, 'name' => 'SubLeaf']);

        $archivedNode = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'Archived', 'archived' => true]);

        Route::table('/sec-depth', SecReparentTreeTable::class)->name('sec.depth');
        $rows = [];

        foreach ($this->getJson('/sec-depth')->assertOk()->json('data') as $r) {
            $rows[$r['cells']['name']] = $r;
        }

        // Depth 5 node is capped cleanly in serialized output & expansion rejects with 422 tree_max_depth_exceeded
        $this->assertTrue($rows['D5']['_tree']['depth_capped']);
        $this->assertFalse($rows['D5']['_tree']['has_children']);
        $this->assertFalse($rows['D5']['_tree']['can_accept_children']);

        $d5Key = $rows['D5']['_key'];
        $this->getJson("/sec-depth/tree/{$d5Key}/children", ['X-Tabula-Contract' => '1'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'tree_max_depth_exceeded');

        // Subtree height-2 moved under depth-4 (4 + 1 + 2 = 7 > 5) -> 422 tree_max_depth_exceeded
        $this->postJson('/sec-depth/set', [
            'operation' => 'reparent_row',
            'row_key' => $rows['SubRoot']['_key'],
            'target_parent_key' => $rows['D4']['_key'],
        ], ['X-Tabula-Contract' => '1'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'tree_max_depth_exceeded');

        // Archived target where canAcceptChildren returns false -> 422 tree_invalid_target
        $this->postJson('/sec-depth/set', [
            'operation' => 'reparent_row',
            'row_key' => $rows['SubRoot']['_key'],
            'target_parent_key' => $rows['Archived']['_key'],
        ], ['X-Tabula-Contract' => '1'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'tree_invalid_target');

        // Sibling mismatch ('before' sibling under wrong parent) -> 422 tree_invalid_target
        $this->postJson('/sec-depth/set', [
            'operation' => 'reparent_row',
            'row_key' => $rows['SubRoot']['_key'],
            'target_parent_key' => $rows['D1']['_key'],
            'position' => 'before',
            'sibling_key' => $rows['Archived']['_key'],
        ], ['X-Tabula-Contract' => '1'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'tree_invalid_target');

        // allowRootDrop(false) rejects target_parent_key = null
        Route::table('/sec-noroot', SecNoRootDropTable::class)->name('sec.noroot');
        $nrRows = $this->getJson('/sec-noroot')->assertOk()->json('data');
        $childRow = array_values(array_filter($nrRows, static fn (array $r): bool => $r['cells']['name'] === 'D1'))[0];
        $this->postJson('/sec-noroot/set', [
            'operation' => 'reparent_row',
            'row_key' => $childRow['_key'],
            'target_parent_key' => null,
        ], ['X-Tabula-Contract' => '1'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'tree_invalid_target');

        // Non-Eloquent DataSource without onReparent handler -> 422 tree_invalid_target
        Route::table('/sec-col', SecCollectionNoReparentHandlerTable::class)->name('sec.col');
        $colKey = (string) $this->getJson('/sec-col')->assertOk()->json('data.0._key');
        $this->postJson('/sec-col/set', [
            'operation' => 'reparent_row',
            'row_key' => $colKey,
            'target_parent_key' => null,
        ], ['X-Tabula-Contract' => '1'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'tree_invalid_target');

        unset($archivedNode);
    }

    public function test_tenant_isolation_and_cross_route_key_binding(): void
    {
        $t1Root = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'Tenant1 Root', 'budget' => 100]);
        $t1Child = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $t1Root->id, 'name' => 'Tenant1 Child', 'budget' => 50]);
        $t1LeafWithSpoofedChild = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'Tenant1 Leaf', 'budget' => 75]);
        $t2Root = SecTreeNode::create(['tenant_id' => 2, 'parent_id' => null, 'name' => 'Tenant2 Root', 'budget' => 500]);
        $t2ChildWithCrossTenantParent = SecTreeNode::create(['tenant_id' => 2, 'parent_id' => $t1Root->id, 'name' => 'Tenant2 Spoofed Child', 'budget' => 9000]);
        $t2ChildUnderT1Leaf = SecTreeNode::create(['tenant_id' => 2, 'parent_id' => $t1LeafWithSpoofedChild->id, 'name' => 'Tenant2 Spoofed Leaf Child', 'budget' => 8000]);

        Route::table('/t1-lazy', SecTenant1LazyTable::class)->name('t1.lazy');
        Route::table('/t2-lazy', SecTenant2LazyTable::class)->name('t2.lazy');

        $t1Payload = $this->getJson('/t1-lazy')->assertOk();
        $t1RootKey = (string) $t1Payload->json('data.0._key');

        // Tenant 1 MUST see only Tenant1 Child (children_count=1, rollup=150), completely excluding Tenant 2's 9000
        $t1Payload->assertJsonPath('data.0._tree.has_children', true);
        $t1Payload->assertJsonPath('data.0._tree.children_count', 1);
        $t1Payload->assertJsonPath('data.0._tree.rollups.budget.value', 150);

        // Tenant1 Leaf (only has Tenant 2 spoofed child) MUST look like a pure leaf (0 children, no branch rollup)
        $t1Payload->assertJsonPath('data.1._tree.has_children', false);
        $t1Payload->assertJsonPath('data.1._tree.children_count', 0);
        $t1Payload->assertJsonMissingPath('data.1._tree.rollups.budget');

        // Tenant 1 fetching children of t1Root returns only Tenant1 Child (excludes Tenant 2 row)
        $this->getJson("/t1-lazy/tree/{$t1RootKey}/children", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.name', 'Tenant1 Child');

        $t1LeafKey = (string) $t1Payload->json('data.1._key');
        $this->getJson("/t1-lazy/tree/{$t1LeafKey}/children", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Swapping route keys or tampered tb1_ keys MUST fail 403
        $t2Payload = $this->getJson('/t2-lazy')->assertOk();
        $t2Key = (string) $t2Payload->json('data.0._key');

        $this->getJson("/t1-lazy/tree/{$t2Key}/children", ['X-Tabula-Contract' => '1'])->assertForbidden();
        $this->getJson('/t1-lazy/tree/tb1_forged_key/children', ['X-Tabula-Contract' => '1'])->assertForbidden();

        // Cross-tenant reparent target -> 403
        $this->postJson('/t1-lazy/set', [
            'operation' => 'reparent_row',
            'row_key' => $t1RootKey,
            'target_parent_key' => $t2Key,
        ], ['X-Tabula-Contract' => '1'])->assertForbidden();

        // Contract version mismatch -> 409
        $this->getJson("/t1-lazy/tree/{$t1RootKey}/children", ['X-Tabula-Contract' => '999'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        unset($t1Child, $t2Root, $t2ChildWithCrossTenantParent, $t2ChildUnderT1Leaf);
    }

    public function test_authorization_before_version_row_lock_precognition_and_idempotency(): void
    {
        Gate::policy(SecTreeNode::class, SecTreeNodePolicy::class);

        $n1 = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'AllowedNode', 'version' => 5]);
        $n2 = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'DeniedNode', 'version' => 5]);

        $user = new GenericUser(['id' => 7, 'name' => 'Editor User', 'can_update_target' => false]);
        Route::table('/sec-policy', SecPolicyReparentTable::class)->name('sec.policy');

        $list = $this->actingAs($user)->getJson('/sec-policy')->assertOk()->json('data');
        $allowedRow = $list[0]['cells']['name'] === 'AllowedNode' ? $list[0] : $list[1];
        $deniedRow = $list[0]['cells']['name'] === 'DeniedNode' ? $list[0] : $list[1];

        // 1. Authorization fails FIRST -> 403 even when wrong _version is supplied
        $this->actingAs($user)->postJson('/sec-policy/set', [
            'operation' => 'reparent_row',
            'row_key' => $deniedRow['_key'],
            'target_parent_key' => $allowedRow['_key'],
            'version' => '999', // intentionally stale!
        ], ['X-Tabula-Contract' => '1'])->assertForbidden();

        // 2. Policy requireTargetUpdatePolicy(true) fails when user can view target but cannot update target
        $userCannotUpdateTarget = new GenericUser(['id' => 7, 'name' => 'Editor', 'can_update_target' => false]);
        Route::table('/sec-target-policy', SecTargetUpdatePolicyTable::class)->name('sec.target.policy');
        $tRows = $this->actingAs($userCannotUpdateTarget)->getJson('/sec-target-policy')->assertOk()->json('data');
        $this->actingAs($userCannotUpdateTarget)->postJson('/sec-target-policy/set', [
            'operation' => 'reparent_row',
            'row_key' => $tRows[0]['_key'],
            'target_parent_key' => $tRows[1]['_key'],
        ], ['X-Tabula-Contract' => '1'])->assertForbidden();

        // 3. Stale _version on authorized node -> 409 version_conflict with fresh _tree row
        $this->actingAs($user)->postJson('/sec-policy/set', [
            'operation' => 'reparent_row',
            'row_key' => $allowedRow['_key'],
            'target_parent_key' => $deniedRow['_key'],
            'version' => '1', // stale; DB has 5
        ], ['X-Tabula-Contract' => '1'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict')
            ->assertJsonPath('row._version', '5');

        // 4. RowLockManager lock held by other user -> 409 row_locked
        $otherUser = new GenericUser(['id' => 88, 'name' => 'Lock Holder']);
        $this->actingAs($otherUser)->postJson('/sec-policy/set', [
            'operation' => 'acquire_lock',
            'row_key' => $allowedRow['_key'],
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $this->actingAs($user)->postJson('/sec-policy/set', [
            'operation' => 'reparent_row',
            'row_key' => $allowedRow['_key'],
            'target_parent_key' => $deniedRow['_key'],
            'version' => '5',
        ], ['X-Tabula-Contract' => '1'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'row_locked');

        $this->actingAs($otherUser)->postJson('/sec-policy/set', [
            'operation' => 'release_lock',
            'row_key' => $allowedRow['_key'],
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        // 5. Precognition validates without mutating DB -> 204 or 422
        $this->actingAs($user)->postJson('/sec-policy/set', [
            'operation' => 'reparent_row',
            'row_key' => $allowedRow['_key'],
            'target_parent_key' => $deniedRow['_key'],
        ], ['X-Tabula-Contract' => '1', 'Precognition' => 'true'])
            ->assertStatus(204)
            ->assertHeader('Precognition-Success', 'true');
        $this->assertNull($n1->fresh()->parent_id); // DB untouched!

        $this->actingAs($user)->postJson('/sec-policy/set', [
            'operation' => 'reparent_row',
            'row_key' => $allowedRow['_key'],
            'target_parent_key' => $allowedRow['_key'],
        ], ['X-Tabula-Contract' => '1', 'Precognition' => 'true'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'tree_cycle_detected');

        // 6. Idempotency-Key replays cached response without executing custom onReparent twice
        SecCountingReparentTable::$calls = 0;
        Route::table('/sec-idem', SecCountingReparentTable::class)->name('sec.idem');
        $idemRowKey = (string) $this->getJson('/sec-idem')->assertOk()->json('data.0._key');
        $idemTargetKey = (string) $this->getJson('/sec-idem')->assertOk()->json('data.1._key');

        $headers = ['X-Tabula-Contract' => '1', 'Idempotency-Key' => 'tree-reparent-idem-1'];
        $this->postJson('/sec-idem/set', [
            'operation' => 'reparent_row',
            'row_key' => $idemRowKey,
            'target_parent_key' => $idemTargetKey,
        ], $headers)->assertOk();
        $this->postJson('/sec-idem/set', [
            'operation' => 'reparent_row',
            'row_key' => $idemRowKey,
            'target_parent_key' => $idemTargetKey,
        ], $headers)->assertOk();

        $this->assertSame(1, SecCountingReparentTable::$calls);
        unset($n2);
    }

    public function test_public_embed_stripping_and_octane_sequential_isolation(): void
    {
        $t1Root = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'Emb1 Root', 'budget' => 100, 'secret_note' => 'TOP-SECRET']);
        SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $t1Root->id, 'name' => 'Emb1 Child', 'budget' => 25, 'secret_note' => 'SECRET-2']);
        $t2Root = SecTreeNode::create(['tenant_id' => 2, 'parent_id' => null, 'name' => 'Emb2 Root', 'budget' => 500]);

        Route::table('/sec-embed', SecEmbedTreeTable::class)->name('sec.embed');
        $signedUrl = SecEmbedTreeTable::signedEmbedUrl();

        $embedRes = $this->getJson($signedUrl)->assertOk();
        $embedRes->assertJsonPath('endpoints.tree_children', null);
        $treeModeSchema = array_values(array_filter(
            $embedRes->json('schema.view_modes'),
            static fn (array $m): bool => $m['key'] === 'tree',
        ))[0];
        $this->assertFalse($treeModeSchema['props']['can_reparent']);

        $rootRow = $embedRes->json('data.0');
        $this->assertFalse($rootRow['_tree']['can_reparent']);
        $this->assertSame(125, $rootRow['_tree']['rollups']['budget']['value']);
        // Sensitive MaskedTextCell rollup stripped cleanly
        $this->assertArrayNotHasKey('secret_note', $rootRow['_tree']['rollups'] ?? []);

        // Octane sequential isolation against singletons
        app()->make(TableQueryEngine::class);
        app()->make(TableRouteRegistry::class);

        $r1 = $this->getJson('/sec-embed?filters[tenant_filter]=1');
        // Test dedicated isolated tenant routes back-to-back using singleton services
        Route::table('/oct-t1', SecTenant1LazyTable::class)->name('oct.t1');
        Route::table('/oct-t2', SecTenant2LazyTable::class)->name('oct.t2');

        $o1 = $this->getJson('/oct-t1')->assertOk();
        $o2 = $this->getJson('/oct-t2')->assertOk();

        $this->assertCount(1, $o1->json('data'));
        $this->assertSame('Emb1 Root', $o1->json('data.0.cells.name'));
        $this->assertSame(125, $o1->json('data.0._tree.rollups.budget.value'));

        $this->assertCount(1, $o2->json('data'));
        $this->assertSame('Emb2 Root', $o2->json('data.0.cells.name'));
        $this->assertFalse($o2->json('data.0._tree.has_children'));
        $o2->assertJsonMissingPath('data.0._tree.rollups.budget');
        unset($r1, $t2Root);
    }

    public function test_rollups_enforce_column_visibility_and_masked_text_cell_redaction_across_all_modes_and_embeds(): void
    {
        $root = SecTreeNode::create([
            'tenant_id' => 1,
            'parent_id' => null,
            'name' => 'HQ',
            'budget' => 100,
            'version' => 5000, // acts as hidden compensation metric
            'secret_note' => 'SECRET-1',
        ]);
        $child = SecTreeNode::create([
            'tenant_id' => 1,
            'parent_id' => $root->id,
            'name' => 'Branch',
            'budget' => 50,
            'version' => 3000,
            'secret_note' => 'SECRET-2',
        ]);
        SecTreeNode::create([
            'tenant_id' => 1,
            'parent_id' => $child->id,
            'name' => 'Leaf',
            'budget' => 25,
            'version' => 2000,
            'secret_note' => 'SECRET-3',
        ]);

        Route::table('/sec-rollup-auth-lazy', SecRollupAuthLazyTable::class)->name('sec.rollup.lazy');
        Route::table('/sec-rollup-auth-eager', SecRollupAuthEagerTable::class)->name('sec.rollup.eager');
        Route::table('/sec-rollup-auth-col', SecRollupAuthCollectionTable::class)->name('sec.rollup.col');

        // 1. Non-admin: hidden column (version / salary alias), revealable MaskedTextCell (secret_note), and non-unmasked MaskedTextCell MUST be omitted
        foreach (['/sec-rollup-auth-lazy', '/sec-rollup-auth-eager', '/sec-rollup-auth-col'] as $uri) {
            $res = $this->getJson("{$uri}?is_admin=0")->assertOk();
            $treeMode = array_values(array_filter(
                $res->json('schema.view_modes'),
                static fn (array $m): bool => $m['key'] === 'tree',
            ))[0];

            $schemaRollups = $treeMode['props']['rollups'];
            $this->assertArrayHasKey('budget', $schemaRollups);
            $this->assertArrayHasKey('open_secret', $schemaRollups);
            $this->assertArrayNotHasKey('comp', $schemaRollups);
            $this->assertArrayNotHasKey('desc_comp', $schemaRollups);
            $this->assertArrayNotHasKey('secret_note', $schemaRollups);

            $rootRollups = $res->json('data.0._tree.rollups');
            $this->assertSame(175, $rootRollups['budget']['value']);
            $this->assertSame(3, $rootRollups['open_secret']['value']);
            $this->assertSame(42, $rootRollups['custom_public']['value']);
            $this->assertArrayNotHasKey('comp', $rootRollups);
            $this->assertArrayNotHasKey('desc_comp', $rootRollups);
            $this->assertArrayNotHasKey('secret_note', $rootRollups);
            $this->assertArrayNotHasKey('version', $rootRollups);
        }

        // Lazy children endpoint also enforces column visibility & MaskedTextCell redaction
        $lazyRootKey = (string) $this->getJson('/sec-rollup-auth-lazy?is_admin=0')->assertOk()->json('data.0._key');
        $childRes = $this->getJson("/sec-rollup-auth-lazy/tree/{$lazyRootKey}/children?is_admin=0", ['X-Tabula-Contract' => '1'])->assertOk();
        $childRollups = $childRes->json('data.0._tree.rollups');
        $this->assertSame(75, $childRollups['budget']['value']);
        $this->assertSame(2, $childRollups['open_secret']['value']);
        $this->assertArrayNotHasKey('comp', $childRollups);
        $this->assertArrayNotHasKey('desc_comp', $childRollups);
        $this->assertArrayNotHasKey('secret_note', $childRollups);

        // 2. Admin (?is_admin=1): hidden column rollups become available, while revealable MaskedTextCell without exportUnmasked stays blocked!
        $adminRes = $this->getJson('/sec-rollup-auth-eager?is_admin=1')->assertOk();
        $adminSchemaRollups = array_values(array_filter(
            $adminRes->json('schema.view_modes'),
            static fn (array $m): bool => $m['key'] === 'tree',
        ))[0]['props']['rollups'];
        $this->assertArrayHasKey('comp', $adminSchemaRollups);
        $this->assertArrayHasKey('desc_comp', $adminSchemaRollups);
        $this->assertArrayNotHasKey('secret_note', $adminSchemaRollups);
        $this->assertSame(10000, $adminRes->json('data.0._tree.rollups.comp.value'));
        $this->assertSame(5000, $adminRes->json('data.0._tree.rollups.desc_comp.value'));
        $this->assertArrayNotHasKey('secret_note', $adminRes->json('data.0._tree.rollups'));

        // 3. Public Embed endpoint AND direct stripPayloadForEmbed(): strip BOTH !isVisible AND ALL MaskedTextCell (even exportUnmasked=true) from schema & rows
        $signedUrl = SecRollupAuthEagerTable::signedEmbedUrl();
        $embedRes = $this->getJson($signedUrl)->assertOk();
        $embedSchemaRollups = array_values(array_filter(
            $embedRes->json('schema.view_modes'),
            static fn (array $m): bool => $m['key'] === 'tree',
        ))[0]['props']['rollups'];
        $this->assertArrayHasKey('budget', $embedSchemaRollups);
        $this->assertArrayNotHasKey('comp', $embedSchemaRollups);
        $this->assertArrayNotHasKey('desc_comp', $embedSchemaRollups);
        $this->assertArrayNotHasKey('secret_note', $embedSchemaRollups);
        $this->assertArrayNotHasKey('open_secret', $embedSchemaRollups);

        $embedRowRollups = $embedRes->json('data.0._tree.rollups');
        $this->assertSame(175, $embedRowRollups['budget']['value']);
        $this->assertArrayNotHasKey('comp', $embedRowRollups);
        $this->assertArrayNotHasKey('desc_comp', $embedRowRollups);
        $this->assertArrayNotHasKey('secret_note', $embedRowRollups);
        $this->assertArrayNotHasKey('open_secret', $embedRowRollups);

        // Also test stripPayloadForEmbed() directly on an already-built admin payload
        $adminTable = new SecRollupAuthEagerTable;
        $adminReq = Request::create('/sec-rollup-auth-eager?is_admin=1', 'GET');
        $adminState = app(TableRequestValidator::class)->validate($adminTable, $adminTable->resolveConfig(), $adminReq);
        $adminExec = app(TableQueryEngine::class)->execute($adminTable, $adminTable->resolveConfig(), $adminState, $adminReq);
        $rawAdminPayload = app(TablePayloadSerializer::class)->serialize($adminTable, $adminTable->resolveConfig(), $adminState, $adminExec, $adminReq);

        $anonReq = Request::create('/sec-rollup-auth-eager/embed', 'GET');
        $strippedPayload = app(TablePayloadSerializer::class)->stripPayloadForEmbed($rawAdminPayload, $adminTable, $adminTable->resolveConfig(), $anonReq);
        $strippedSchemaRollups = array_values(array_filter(
            $strippedPayload['schema']['view_modes'],
            static fn (array $m): bool => $m['key'] === 'tree',
        ))[0]['props']['rollups'];
        $this->assertArrayNotHasKey('comp', $strippedSchemaRollups);
        $this->assertArrayNotHasKey('desc_comp', $strippedSchemaRollups);
        $this->assertArrayNotHasKey('open_secret', $strippedSchemaRollups);
        $this->assertArrayNotHasKey('comp', $strippedPayload['data'][0]['_tree']['rollups']);
        $this->assertArrayNotHasKey('desc_comp', $strippedPayload['data'][0]['_tree']['rollups']);
        $this->assertArrayNotHasKey('open_secret', $strippedPayload['data'][0]['_tree']['rollups']);
        $this->assertSame(175, $strippedPayload['data'][0]['_tree']['rollups']['budget']['value']);
    }

    public function test_reparent_and_undo_acquire_deterministic_full_row_set_locks_across_storages(): void
    {
        // Build 4-node graph across two branches: C(5)->D(15) and A(10)->B(20), plus MP and NS coordinates
        $c = SecTreeNode::forceCreate(['id' => 5, 'tenant_id' => 1, 'parent_id' => null, 'path' => '/5', '_lft' => 1, '_rgt' => 4, 'name' => 'C']);
        $a = SecTreeNode::forceCreate(['id' => 10, 'tenant_id' => 1, 'parent_id' => null, 'path' => '/10', '_lft' => 5, '_rgt' => 8, 'name' => 'A']);
        $d = SecTreeNode::forceCreate(['id' => 15, 'tenant_id' => 1, 'parent_id' => $c->id, 'path' => '/5/15', '_lft' => 2, '_rgt' => 3, 'name' => 'D']);
        $b = SecTreeNode::forceCreate(['id' => 20, 'tenant_id' => 1, 'parent_id' => $a->id, 'path' => '/10/20', '_lft' => 6, '_rgt' => 7, 'name' => 'B']);

        $reparentService = app(TreeReparentService::class);
        $baseQuery = SecTreeNode::query()->where('tenant_id', 1);

        // 1. AdjacencyList moving B(20) under D(15) locks source (20) + source ancestor (10) + target (15) + target ancestor (5) in ASC PK order
        $adjLocks = $reparentService->resolveLockTargetIds(
            clone $baseQuery,
            TreeGridView::make(),
            'id',
            $b->id,
            $d->id,
        );
        $this->assertSame([5, 10, 15, 20], $adjLocks);

        // 2. MaterializedPath moving A(10) under D(15) locks source subtree (10, 20) + target (15) + target ancestor (5) in ASC PK order
        $mpLocks = $reparentService->resolveLockTargetIds(
            clone $baseQuery,
            TreeGridView::make()->materializedPath('path', '/'),
            'id',
            $a->id,
            $d->id,
        );
        $this->assertSame([5, 10, 15, 20], $mpLocks);

        // 3. NestedSet moving B(20) under D(15) locks ALL scoped rows in ASC PK order
        $nsLocks = $reparentService->resolveLockTargetIds(
            clone $baseQuery,
            TreeGridView::make()->nestedSet('_lft', '_rgt'),
            'id',
            $b->id,
            $d->id,
        );
        $this->assertSame([5, 10, 15, 20], $nsLocks);

        // 4. Execute reparent AND undo through a proxy SQLite connection impersonating pgsql and verify FOR UPDATE + ORDER BY id ASC
        $pgStatements = [];
        $baseSqlite = DB::connection();
        $baseSqlite->getPdo()->sqliteCreateFunction(
            'strpos',
            static fn (?string $haystack, ?string $needle): int => ($haystack !== null && $needle !== null && ($pos = strpos($haystack, $needle)) !== false) ? $pos + 1 : 0,
            2,
        );
        $baseSqlite->getPdo()->sqliteCreateFunction(
            'char_length',
            static fn (?string $value): int => $value !== null ? mb_strlen($value, 'UTF-8') : 0,
            1,
        );
        $proxyConn = new class($baseSqlite->getPdo(), $baseSqlite->getDatabaseName(), $baseSqlite->getTablePrefix(), $baseSqlite->getConfig(), $pgStatements) extends SQLiteConnection
        {
            /** @param list<string> $log */
            public function __construct(mixed $pdo, string $database, string $prefix, array $config, private array &$log)
            {
                parent::__construct($pdo, $database, $prefix, $config);
                $this->setQueryGrammar(new PostgresGrammar($this));
            }

            public function getDriverName(): string
            {
                return 'pgsql';
            }

            public function transactionLevel(): int
            {
                return $this->getPdo()->inTransaction() ? max(1, parent::transactionLevel()) : parent::transactionLevel();
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                $sql = (string) $query;

                if (stripos($sql, 'for update') !== false) {
                    $this->log[] = $sql;
                    $sql = (string) preg_replace('/\s+for\s+update\b/i', '', $sql);
                }

                return parent::select($sql, $bindings, $useReadPdo, $fetchUsing);
            }
        };

        $actor = new GenericUser(['id' => 1, 'name' => 'PG Tester']);
        SecPgProxyTreeNode::$proxyConn = $proxyConn;
        Route::table('/sec-pg-ns', SecPgNestedSetTable::class)->name('sec.pg.ns');
        Route::table('/sec-pg-mp', SecPgMaterializedPathTable::class)->name('sec.pg.mp');
        Route::table('/sec-pg-adj', SecPgAdjacencyTable::class)->name('sec.pg.adj');

        // Test NestedSet reparent + undo locks ALL scoped rows ordered by id ASC
        $nsPayload = $this->actingAs($actor)->getJson('/sec-pg-ns')->assertOk()->json('data');
        $nsByName = [];

        foreach ($nsPayload as $r) {
            $nsByName[$r['cells']['name']] = $r['_key'];
        }

        $pgStatements = [];
        $moveRes = $this->actingAs($actor)->postJson('/sec-pg-ns/set', [
            'operation' => 'reparent_row',
            'row_key' => $nsByName['B'],
            'target_parent_key' => $nsByName['D'],
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $this->assertNotEmpty($pgStatements);
        $this->assertStringContainsString('order by "sec_tree_nodes"."id" asc for update', strtolower($pgStatements[0]));
        $this->assertStringNotContainsString('where "sec_tree_nodes"."id" in', strtolower($pgStatements[0]));

        $undoToken = (string) $moveRes->json('undo.token');
        $pgStatements = [];
        $this->actingAs($actor)->postJson('/sec-pg-ns/action', [
            'scope' => 'undo',
            'token' => $undoToken,
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $this->assertNotEmpty($pgStatements);
        $this->assertStringContainsString('order by "sec_tree_nodes"."id" asc for update', strtolower($pgStatements[0]));

        // Test AdjacencyList reparent + undo locks full 4-node ancestor chains ordered by id ASC
        $adjPayload = $this->actingAs($actor)->getJson('/sec-pg-adj')->assertOk()->json('data');
        $adjByName = [];

        foreach ($adjPayload as $r) {
            $adjByName[$r['cells']['name']] = $r['_key'];
        }

        $pgStatements = [];
        $adjMoveRes = $this->actingAs($actor)->postJson('/sec-pg-adj/set', [
            'operation' => 'reparent_row',
            'row_key' => $adjByName['B'],
            'target_parent_key' => $adjByName['D'],
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $this->assertNotEmpty($pgStatements);
        $this->assertStringContainsString('order by "sec_tree_nodes"."id" asc for update', strtolower($pgStatements[0]));

        $pgStatements = [];
        $this->actingAs($actor)->postJson('/sec-pg-adj/action', [
            'scope' => 'undo',
            'token' => (string) $adjMoveRes->json('undo.token'),
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $this->assertNotEmpty($pgStatements);
        $this->assertStringContainsString('order by "sec_tree_nodes"."id" asc for update', strtolower($pgStatements[0]));

        // Test MaterializedPath reparent + undo locks source subtree + target ancestor chain ordered by id ASC
        $mpPayload = $this->actingAs($actor)->getJson('/sec-pg-mp')->assertOk()->json('data');
        $mpByName = [];

        foreach ($mpPayload as $r) {
            $mpByName[$r['cells']['name']] = $r['_key'];
        }

        $pgStatements = [];
        $mpMoveRes = $this->actingAs($actor)->postJson('/sec-pg-mp/set', [
            'operation' => 'reparent_row',
            'row_key' => $mpByName['A'],
            'target_parent_key' => $mpByName['D'],
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $this->assertNotEmpty($pgStatements);
        $this->assertStringContainsString('order by "sec_tree_nodes"."id" asc for update', strtolower($pgStatements[0]));

        $pgStatements = [];
        $this->actingAs($actor)->postJson('/sec-pg-mp/action', [
            'scope' => 'undo',
            'token' => (string) $mpMoveRes->json('undo.token'),
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $this->assertNotEmpty($pgStatements);
        $this->assertStringContainsString('order by "sec_tree_nodes"."id" asc for update', strtolower($pgStatements[0]));

        SecPgProxyTreeNode::$proxyConn = null;
    }

    public function test_tree_children_and_scoped_tree_children_enforce_guardrails_max_execution_ms(): void
    {
        $root = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'GuardRoot']);
        SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $root->id, 'name' => 'GuardChild']);
        $order = Order::create(['order_number' => 'ORD-GUARD-1', 'team_id' => 1, 'amount_cents' => 100]);

        $pgStatements = [];
        $throwTimeout = false;
        $baseSqlite = DB::connection();
        $baseSqlite->getPdo()->sqliteCreateFunction(
            'strpos',
            static fn (?string $haystack, ?string $needle): int => ($haystack !== null && $needle !== null && ($pos = strpos($haystack, $needle)) !== false) ? $pos + 1 : 0,
            2,
        );
        $proxyConn = new class($baseSqlite->getPdo(), $baseSqlite->getDatabaseName(), $baseSqlite->getTablePrefix(), $baseSqlite->getConfig(), $pgStatements, $throwTimeout) extends SQLiteConnection
        {
            /** @param list<string> $log */
            public function __construct(
                mixed $pdo,
                string $database,
                string $prefix,
                array $config,
                private array &$log,
                private bool &$shouldTimeout,
            ) {
                parent::__construct($pdo, $database, $prefix, $config);
            }

            public function getDriverName(): string
            {
                return 'pgsql';
            }

            public function statement($query, $bindings = []): bool
            {
                $sql = (string) $query;
                $this->log[] = $sql;

                if (str_starts_with($sql, 'SET TRANSACTION READ ONLY') || str_starts_with($sql, 'SET LOCAL statement_timeout')) {
                    return true;
                }

                return parent::statement($query, $bindings);
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                if ($this->shouldTimeout) {
                    $pdoEx = new PDOException('canceling statement due to statement timeout');
                    $pdoEx->errorInfo = ['57014', 0, 'canceling statement due to statement timeout'];
                    throw new QueryException('pgsql', (string) $query, $bindings, $pdoEx);
                }

                return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
            }
        };

        SecPgProxyTreeNode::$proxyConn = $proxyConn;
        Route::table('/sec-guard-tree', SecGuardrailedLazyTreeTable::class)->name('sec.guard.tree');
        Route::table('/sec-guard-orders', SecGuardrailedOrderParentTable::class)->name('sec.guard.orders');

        // 1. Direct tree.children enforces maxExecutionMs timeout guardrail
        $rootRes = $this->getJson('/sec-guard-tree')->assertOk();
        $rootKey = (string) $rootRes->json('data.0._key');

        $pgStatements = [];
        $this->getJson("/sec-guard-tree/tree/{$rootKey}/children", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertContains('SET TRANSACTION READ ONLY', $pgStatements);
        $this->assertContains('SET LOCAL statement_timeout = 1500', $pgStatements);

        // 2. Scoped sub-table scoped.tree.children enforces maxExecutionMs timeout guardrail
        $orderKey = (string) $this->getJson('/sec-guard-orders')->assertOk()->json('data.0._key');
        $detailRes = $this->getJson("/sec-guard-orders/row/{$orderKey}/details", ['X-Tabula-Contract' => '1'])->assertOk();
        $subGet = (string) $detailRes->json('sub_tables.nodes.endpoints.get');
        $subTreeTemplate = (string) $detailRes->json('sub_tables.nodes.endpoints.tree_children');
        $subRootKey = (string) $this->getJson($subGet)->assertOk()->json('data.0._key');

        $pgStatements = [];
        $this->getJson(str_replace('{rowKey}', $subRootKey, $subTreeTemplate), ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertContains('SET TRANSACTION READ ONLY', $pgStatements);
        $this->assertContains('SET LOCAL statement_timeout = 1500', $pgStatements);

        // 3. Simulated PG 57014 statement timeout maps cleanly to 504 TableQueryTimeoutException
        $throwTimeout = true;
        $this->getJson("/sec-guard-tree/tree/{$rootKey}/children", ['X-Tabula-Contract' => '1'])
            ->assertStatus(504)
            ->assertJsonPath('code', 'query_timeout');

        SecPgProxyTreeNode::$proxyConn = null;
        unset($order);
    }

    public function test_lazy_children_relation_isolates_cross_tenant_and_out_of_scope_descendants(): void
    {
        $t1Root = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'T1 Root', 'archived' => false]);
        $t1ChildActive = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $t1Root->id, 'name' => 'T1 Child Active', 'archived' => false]);
        $t1ChildSpoofedLeaf = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $t1Root->id, 'name' => 'T1 Child Spoofed Leaf', 'archived' => false]);
        $t1RootLeaf = SecTreeNode::create(['tenant_id' => 1, 'parent_id' => null, 'name' => 'T1 Root Leaf', 'archived' => false]);

        // In-scope grandchild under T1 Child Active
        SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $t1ChildActive->id, 'name' => 'T1 Grand Active', 'archived' => false]);

        // Out-of-scope children via active tab (archived=true) and beforeQuery() (BeforeHidden*)
        SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $t1Root->id, 'name' => 'T1 Child Archived', 'archived' => true]);
        SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $t1Root->id, 'name' => 'BeforeHidden Root Child', 'archived' => false]);
        SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $t1ChildActive->id, 'name' => 'T1 Grand Archived', 'archived' => true]);
        SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $t1ChildSpoofedLeaf->id, 'name' => 'T1 Spoofed Leaf Archived', 'archived' => true]);
        SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $t1ChildSpoofedLeaf->id, 'name' => 'BeforeHidden Spoofed Leaf', 'archived' => false]);
        SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $t1RootLeaf->id, 'name' => 'T1 Root Leaf Archived', 'archived' => true]);
        SecTreeNode::create(['tenant_id' => 1, 'parent_id' => $t1RootLeaf->id, 'name' => 'BeforeHidden Root Leaf', 'archived' => false]);

        // Cross-tenant (tenant_id=2) spoofed children pointing at Tenant 1 rows
        SecTreeNode::create(['tenant_id' => 2, 'parent_id' => $t1Root->id, 'name' => 'T2 Spoofed Root Child', 'archived' => false]);
        SecTreeNode::create(['tenant_id' => 2, 'parent_id' => $t1ChildActive->id, 'name' => 'T2 Spoofed Grandchild Active', 'archived' => false]);
        SecTreeNode::create(['tenant_id' => 2, 'parent_id' => $t1ChildSpoofedLeaf->id, 'name' => 'T2 Spoofed Grandchild Leaf', 'archived' => false]);
        SecTreeNode::create(['tenant_id' => 2, 'parent_id' => $t1RootLeaf->id, 'name' => 'T2 Spoofed Root Leaf Child', 'archived' => false]);

        Route::table('/sec-rel-count', SecLazyRelationCountTable::class)->name('sec.rel.count');
        Route::table('/sec-rel-exists', SecLazyRelationExistsTable::class)->name('sec.rel.exists');

        // 1. showChildCounts(true) -> withCount constrained to scoped nodes + query budget <= 2
        DB::flushQueryLog();
        DB::enableQueryLog();
        $countRootRes = $this->getJson('/sec-rel-count?tab=active')->assertOk();
        $countRootQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(2, count($countRootQueries));
        $countRootRes->assertJsonCount(2, 'data');
        $countRootRes->assertJsonPath('data.0.cells.name', 'T1 Root');
        $countRootRes->assertJsonPath('data.0._tree.children_count', 2);
        $countRootRes->assertJsonPath('data.0._tree.has_children', true);
        $countRootRes->assertJsonPath('data.0._tree.is_leaf', false);

        $countRootRes->assertJsonPath('data.1.cells.name', 'T1 Root Leaf');
        $countRootRes->assertJsonPath('data.1._tree.children_count', 0);
        $countRootRes->assertJsonPath('data.1._tree.has_children', false);
        $countRootRes->assertJsonPath('data.1._tree.is_leaf', true);

        $countRootKey = (string) $countRootRes->json('data.0._key');
        $countChildrenRes = $this->getJson("/sec-rel-count/tree/{$countRootKey}/children?tab=active", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $countChildrenRes->assertJsonPath('data.0.cells.name', 'T1 Child Active');
        $countChildrenRes->assertJsonPath('data.0._tree.children_count', 1);
        $countChildrenRes->assertJsonPath('data.0._tree.has_children', true);
        $countChildrenRes->assertJsonPath('data.0._tree.is_leaf', false);

        $countChildrenRes->assertJsonPath('data.1.cells.name', 'T1 Child Spoofed Leaf');
        $countChildrenRes->assertJsonPath('data.1._tree.children_count', 0);
        $countChildrenRes->assertJsonPath('data.1._tree.has_children', false);
        $countChildrenRes->assertJsonPath('data.1._tree.is_leaf', true);

        // 2. showChildCounts(false) -> withExists constrained to scoped nodes + query budget <= 2
        DB::flushQueryLog();
        DB::enableQueryLog();
        $existsRootRes = $this->getJson('/sec-rel-exists?tab=active')->assertOk();
        $existsRootQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(2, count($existsRootQueries));
        $existsRootRes->assertJsonCount(2, 'data');
        $existsRootRes->assertJsonPath('data.0.cells.name', 'T1 Root');
        $existsRootRes->assertJsonPath('data.0._tree.children_count', null);
        $existsRootRes->assertJsonPath('data.0._tree.has_children', true);
        $existsRootRes->assertJsonPath('data.0._tree.is_leaf', false);

        $existsRootRes->assertJsonPath('data.1.cells.name', 'T1 Root Leaf');
        $existsRootRes->assertJsonPath('data.1._tree.children_count', null);
        $existsRootRes->assertJsonPath('data.1._tree.has_children', false);
        $existsRootRes->assertJsonPath('data.1._tree.is_leaf', true);

        $existsRootKey = (string) $existsRootRes->json('data.0._key');
        $existsChildrenRes = $this->getJson("/sec-rel-exists/tree/{$existsRootKey}/children?tab=active", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $existsChildrenRes->assertJsonPath('data.0.cells.name', 'T1 Child Active');
        $existsChildrenRes->assertJsonPath('data.0._tree.children_count', null);
        $existsChildrenRes->assertJsonPath('data.0._tree.has_children', true);
        $existsChildrenRes->assertJsonPath('data.0._tree.is_leaf', false);

        $existsChildrenRes->assertJsonPath('data.1.cells.name', 'T1 Child Spoofed Leaf');
        $existsChildrenRes->assertJsonPath('data.1._tree.children_count', null);
        $existsChildrenRes->assertJsonPath('data.1._tree.has_children', false);
        $existsChildrenRes->assertJsonPath('data.1._tree.is_leaf', true);
    }
}

/** @internal */
final class SecTreeNode extends Model
{
    protected $table = 'sec_tree_nodes';

    protected $guarded = [];

    protected $casts = ['archived' => 'boolean'];

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}

/** @internal */
final class SecTreeNodePolicy
{
    public function viewAny(mixed $user): bool
    {
        return $user !== null;
    }

    public function view(mixed $user, SecTreeNode $node): bool
    {
        return true;
    }

    public function update(mixed $user, SecTreeNode $node): bool
    {
        if (property_exists($user, 'can_update_target') && $user->can_update_target === false && $node->name === 'DeniedNode') {
            return false;
        }

        return $node->name !== 'DeniedNode';
    }
}

/** @internal */
final class SecReparentTreeTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name'),
            NumberColumn::make('budget', 'Budget'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->eager()
                ->maxDepth(5)
                ->canAcceptChildren(static fn (SecTreeNode $target): bool => ! $target->archived)
                ->reparentable(true),
        ];
    }
}

/** @internal */
final class SecRootedCycleTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name'),
            NumberColumn::make('budget', 'Budget'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->eager()
                ->maxDepth(3)
                ->rootQuery(static fn (Builder $q) => $q->where('name', 'CycleX'))
                ->rollups([
                    'budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                ]),
        ];
    }
}

/** @internal */
final class SecLazyTreeTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name')->searchable(),
            NumberColumn::make('budget', 'Budget'),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['name']);
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->lazy()->maxDepth(5)->rollups([
                'budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
            ]),
        ];
    }
}

/** @internal */
final class SecNoRootDropTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [TextColumn::make('name', 'Name')];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->eager()->reparentable(true)->allowRootDrop(false),
        ];
    }
}

/** @internal */
final class SecCollectionNoReparentHandlerTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecTreeNode::query();
    }

    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make([['id' => 1, 'parent_id' => null, 'name' => 'Col']]);
    }

    public function columns(): array
    {
        return [TextColumn::make('name', 'Name')];
    }

    public function viewModes(): array
    {
        return [TreeGridView::make()->default()->reparentable(true)];
    }
}

/** @internal */
final class SecTenant1LazyTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name'),
            NumberColumn::make('budget', 'Budget'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->lazy()->reparentable(true)->rollups([
                'budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
            ]),
        ];
    }
}

/** @internal */
final class SecTenant2LazyTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 2);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name'),
            NumberColumn::make('budget', 'Budget'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->lazy()->reparentable(true)->rollups([
                'budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
            ]),
        ];
    }
}

/** @internal */
final class SecPolicyReparentTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy()
            ->versionColumn('version')
            ->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: true);
    }

    public function columns(): array
    {
        return [TextColumn::make('name', 'Name')];
    }

    public function viewModes(): array
    {
        return [TreeGridView::make()->default()->eager()->reparentable(true)];
    }
}

/** @internal */
final class SecTargetUpdatePolicyTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy();
    }

    public function columns(): array
    {
        return [TextColumn::make('name', 'Name')];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->eager()->reparentable(true)->requireTargetUpdatePolicy(true),
        ];
    }
}

/** @internal */
final class SecCountingReparentTable extends AbstractTable
{
    public static int $calls = 0;

    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [TextColumn::make('name', 'Name')];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->eager()->reparentable(static function (SecTreeNode $node, ?SecTreeNode $target): ComponentInteractionResult {
                self::$calls++;
                $node->forceFill(['parent_id' => $target?->id])->save();

                return ComponentInteractionResult::updated($node->fresh());
            }),
        ];
    }
}

/** @internal */
final class SecEmbedTreeTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(enabled: true, stripSensitiveColumns: true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name'),
            NumberColumn::make('budget', 'Budget'),
            TextColumn::make('secret_note', 'Secret')->component(MaskedTextCell::make()),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->eager()
                ->reparentable(true)
                ->rollups([
                    'budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                    'secret_note' => TreeRollup::make(Aggregate::Count)->sourceColumn('secret_note'),
                ]),
        ];
    }
}

/** @internal */
final class SecPgProxyTreeNode extends Model
{
    public static ?ConnectionInterface $proxyConn = null;

    protected $table = 'sec_tree_nodes';

    protected $guarded = [];

    public function getConnection(): ConnectionInterface
    {
        return self::$proxyConn ?? parent::getConnection();
    }
}

/** @internal */
final class SecRollupAuthLazyTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name'),
            NumberColumn::make('budget', 'Budget'),
            NumberColumn::make('comp', 'Comp')->attribute('version')->visible(static fn (Request $r): bool => $r->boolean('is_admin')),
            TextColumn::make('secret_note', 'Secret')->component(MaskedTextCell::make()->revealable(true)),
            TextColumn::make('open_secret', 'Open Secret')->attribute('name')->component(MaskedTextCell::make()->exportUnmasked(true)),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->lazy()
                ->rollups([
                    'budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                    'comp' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                    'desc_comp' => TreeRollup::make(Aggregate::Sum)->sourceColumn('version')->descendantsOnly(),
                    'secret_note' => TreeRollup::make(Aggregate::Count)->sourceColumn('secret_note'),
                    'open_secret' => TreeRollup::make(Aggregate::Count)->sourceColumn('name'),
                ])
                ->rollupUsing(static fn ($nodes): array => collect($nodes)->mapWithKeys(static fn ($n): array => [
                    $n->id => [
                        'custom_public' => 42,
                        'version' => 99999,
                        'secret_note' => 'LEAK',
                    ],
                ])->all()),
        ];
    }
}

/** @internal */
final class SecRollupAuthEagerTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(enabled: true, stripSensitiveColumns: true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name'),
            NumberColumn::make('budget', 'Budget'),
            NumberColumn::make('comp', 'Comp')->attribute('version')->visible(static fn (Request $r): bool => $r->boolean('is_admin')),
            TextColumn::make('secret_note', 'Secret')->component(MaskedTextCell::make()->revealable(true)),
            TextColumn::make('open_secret', 'Open Secret')->attribute('name')->component(MaskedTextCell::make()->exportUnmasked(true)),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->eager()
                ->rollups([
                    'budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                    'comp' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                    'desc_comp' => TreeRollup::make(Aggregate::Sum)->sourceColumn('version')->descendantsOnly(),
                    'secret_note' => TreeRollup::make(Aggregate::Count)->sourceColumn('secret_note'),
                    'open_secret' => TreeRollup::make(Aggregate::Count)->sourceColumn('name'),
                ])
                ->rollupUsing(static fn ($nodes): array => collect($nodes)->mapWithKeys(static fn ($n): array => [
                    $n->id => [
                        'custom_public' => 42,
                        'version' => 99999,
                        'secret_note' => 'LEAK',
                    ],
                ])->all()),
        ];
    }
}

/** @internal */
final class SecRollupAuthCollectionTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecTreeNode::query();
    }

    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make([
            ['id' => 1, 'parent_id' => null, 'name' => 'HQ', 'budget' => 100, 'version' => 5000, 'secret_note' => 'SECRET-1'],
            ['id' => 2, 'parent_id' => 1, 'name' => 'Branch', 'budget' => 50, 'version' => 3000, 'secret_note' => 'SECRET-2'],
            ['id' => 3, 'parent_id' => 2, 'name' => 'Leaf', 'budget' => 25, 'version' => 2000, 'secret_note' => 'SECRET-3'],
        ]);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name'),
            NumberColumn::make('budget', 'Budget'),
            NumberColumn::make('comp', 'Comp')->attribute('version')->visible(static fn (Request $r): bool => $r->boolean('is_admin')),
            TextColumn::make('secret_note', 'Secret')->component(MaskedTextCell::make()->revealable(true)),
            TextColumn::make('open_secret', 'Open Secret')->attribute('name')->component(MaskedTextCell::make()->exportUnmasked(true)),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->lazy()
                ->rollups([
                    'budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                    'comp' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                    'desc_comp' => TreeRollup::make(Aggregate::Sum)->sourceColumn('version')->descendantsOnly(),
                    'secret_note' => TreeRollup::make(Aggregate::Count)->sourceColumn('secret_note'),
                    'open_secret' => TreeRollup::make(Aggregate::Count)->sourceColumn('name'),
                ])
                ->rollupUsing(static fn ($nodes): array => collect($nodes)->mapWithKeys(static fn ($n): array => [
                    $n['id'] => [
                        'custom_public' => 42,
                        'version' => 99999,
                        'secret_note' => 'LEAK',
                    ],
                ])->all()),
        ];
    }
}

/** @internal */
final class SecPgNestedSetTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecPgProxyTreeNode::query()->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [TextColumn::make('name', 'Name')];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->nestedSet('_lft', '_rgt')->eager()->reparentable(true),
        ];
    }
}

/** @internal */
final class SecPgMaterializedPathTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecPgProxyTreeNode::query()->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [TextColumn::make('name', 'Name')];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->materializedPath('path', '/')->eager()->reparentable(true),
        ];
    }
}

/** @internal */
final class SecPgAdjacencyTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecPgProxyTreeNode::query()->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [TextColumn::make('name', 'Name')];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->eager()->reparentable(true),
        ];
    }
}

/** @internal */
final class SecGuardrailedLazyTreeTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecPgProxyTreeNode::query()->where('tenant_id', 1);
    }

    public function configure(TableConfig $config): void
    {
        $config->guardrails(static fn (TableGuardrails $g) => $g->maxExecutionMs(1500));
    }

    public function columns(): array
    {
        return [TextColumn::make('name', 'Name')];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->lazy(),
        ];
    }
}

/** @internal */
final class SecGuardrailedOrderParentTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number', 'Order')];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()
            ->detail(static function (RowDetail $detail): void {
                $detail->subTable('nodes', SecGuardrailedLazyTreeTable::class, static fn (AbstractTable $sub) => $sub);
            });
    }
}

/** @internal */
final class SecLazyRelationCountTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        $query->where('name', 'not like', 'BeforeHidden%');
    }

    public function columns(): array
    {
        return [TextColumn::make('name', 'Name')];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All'),
            TableTab::make('active', 'Active')->query(static fn (Builder $q) => $q->where('archived', false)),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->lazy()
                ->childrenRelation('children')
                ->showChildCounts(true)
                ->orderColumn('id'),
        ];
    }
}

/** @internal */
final class SecLazyRelationExistsTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecTreeNode::query()->where('tenant_id', 1);
    }

    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        $query->where('name', 'not like', 'BeforeHidden%');
    }

    public function columns(): array
    {
        return [TextColumn::make('name', 'Name')];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All'),
            TableTab::make('active', 'Active')->query(static fn (Builder $q) => $q->where('archived', false)),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->lazy()
                ->childrenRelation('children')
                ->showChildCounts(false)
                ->orderColumn('id'),
        ];
    }
}
