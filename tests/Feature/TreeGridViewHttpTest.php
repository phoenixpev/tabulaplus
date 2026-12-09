<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Enums\Aggregate;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\TreeSearchBehavior;
use Tabula\Events\TableRowReparented;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Search\SearchConfig;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Tree\TreeRollup;
use Tabula\Views\Modes\TableView;
use Tabula\Views\Modes\TreeGridView;

final class TreeGridViewHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        Schema::dropIfExists('tree_accounts');
        Schema::create('tree_accounts', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('path')->nullable();
            $table->unsignedInteger('_lft')->default(0);
            $table->unsignedInteger('_rgt')->default(0);
            $table->string('name');
            $table->string('category')->default('ops');
            $table->integer('budget')->default(0);
            $table->integer('sort_order')->default(0);
            $table->string('secret_token')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
    }

    /**
     * @return array<string, TreeAccount>
     */
    private function seedSampleHierarchy(int $tenantId = 1): array
    {
        // 4 levels + multiple roots + nested set coordinates (1..12) + materialized paths
        // 1: Root Alpha (1, 10), path='/1', budget=10
        //   2: Div Beta (2, 7), path='/1/2', budget=20, sort=1
        //     4: Dept Gamma (3, 6), path='/1/2/4', budget=30, sort=1
        //       5: Team Delta (4, 5), path='/1/2/4/5', budget=40, sort=1
        //   3: Div Epsilon (8, 9), path='/1/3', budget=50, sort=2
        // 6: Root Zeta (11, 12), path='/6', budget=60, sort=2
        $a = TreeAccount::forceCreate(['tenant_id' => $tenantId, 'parent_id' => null, 'path' => '/1', '_lft' => 1, '_rgt' => 10, 'name' => 'Root Alpha', 'category' => 'hq', 'budget' => 10, 'sort_order' => 1, 'secret_token' => 'S-1']);
        $b = TreeAccount::forceCreate(['tenant_id' => $tenantId, 'parent_id' => $a->id, 'path' => '/1/2', '_lft' => 2, '_rgt' => 7, 'name' => 'Div Beta', 'category' => 'eng', 'budget' => 20, 'sort_order' => 1, 'secret_token' => 'S-2']);
        $c = TreeAccount::forceCreate(['tenant_id' => $tenantId, 'parent_id' => $a->id, 'path' => '/1/3', '_lft' => 8, '_rgt' => 9, 'name' => 'Div Epsilon', 'category' => 'ops', 'budget' => 50, 'sort_order' => 2, 'secret_token' => 'S-3']);
        $d = TreeAccount::forceCreate(['tenant_id' => $tenantId, 'parent_id' => $b->id, 'path' => '/1/2/4', '_lft' => 3, '_rgt' => 6, 'name' => 'Dept Gamma', 'category' => 'eng', 'budget' => 30, 'sort_order' => 1, 'secret_token' => 'S-4']);
        $e = TreeAccount::forceCreate(['tenant_id' => $tenantId, 'parent_id' => $d->id, 'path' => '/1/2/4/5', '_lft' => 4, '_rgt' => 5, 'name' => 'Team Delta', 'category' => 'eng', 'budget' => 40, 'sort_order' => 1, 'secret_token' => 'S-5']);
        $f = TreeAccount::forceCreate(['tenant_id' => $tenantId, 'parent_id' => null, 'path' => '/6', '_lft' => 11, '_rgt' => 12, 'name' => 'Root Zeta', 'category' => 'ops', 'budget' => 60, 'sort_order' => 2, 'secret_token' => 'S-6']);

        // Re-sync exact path strings using actual IDs cleanly
        $a->update(['path' => "/{$a->id}"]);
        $b->update(['path' => "/{$a->id}/{$b->id}"]);
        $c->update(['path' => "/{$a->id}/{$c->id}"]);
        $d->update(['path' => "/{$a->id}/{$b->id}/{$d->id}"]);
        $e->update(['path' => "/{$a->id}/{$b->id}/{$d->id}/{$e->id}"]);
        $f->update(['path' => "/{$f->id}"]);

        return compact('a', 'b', 'c', 'd', 'e', 'f');
    }

    public function test_zero_overhead_and_backwards_compatibility_on_flat_tables(): void
    {
        $nodes = $this->seedSampleHierarchy();
        Route::table('/flat-accounts', HttpFlatAccountsTable::class)->name('flat.accounts');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = $this->getJson('/flat-accounts')->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Zero CTEs, zero _tree keys, null tree_children endpoint
        foreach ($queries as $q) {
            $this->assertStringNotContainsString('WITH RECURSIVE', strtoupper($q['query']));
        }

        $res->assertJsonPath('endpoints.tree_children', null);
        $res->assertJsonMissingPath('meta.tree');

        foreach ($res->json('data') as $row) {
            $this->assertArrayNotHasKey('_tree', $row);
        }

        // Calling tree children or reparent_row on a flat table returns 404
        $firstKey = (string) $res->json('data.0._key');
        $this->getJson("/flat-accounts/tree/{$firstKey}/children", ['X-Tabula-Contract' => '1'])->assertNotFound();

        $this->postJson('/flat-accounts/set', [
            'operation' => 'reparent_row',
            'row_key' => $firstKey,
            'target_parent_key' => null,
        ], ['X-Tabula-Contract' => '1'])->assertNotFound();
        unset($nodes);
    }

    public function test_coexistence_with_expandable_row_and_row_group_suppression(): void
    {
        $this->seedSampleHierarchy();
        Route::table('/combo-tree', HttpComboTreeExpandableTable::class)->name('combo.tree');

        // In 'tree' mode (default), group_by is suppressed while ExpandableRow remains active
        $treeRes = $this->getJson('/combo-tree?mode=tree&group_by=category')->assertOk();
        $treeRes->assertJsonPath('endpoints.tree_children', '/combo-tree/tree/{rowKey}/children');
        $treeRes->assertJsonPath('groups', []);
        $this->assertTrue($treeRes->json('data.0._expandable'));
        $this->assertArrayHasKey('_tree', $treeRes->json('data.0'));

        $rootKey = (string) $treeRes->json('data.0._key');

        // Both /tree/{key}/children AND /row/{key}/details work independently on the same row key
        $this->getJson("/combo-tree/tree/{$rootKey}/children", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonPath('parent_key', $rootKey)
            ->assertJsonPath('depth', 1);

        $this->getJson("/combo-tree/row/{$rootKey}/details", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonPath('row_key', $rootKey)
            ->assertJsonPath('heading', 'Detail: Root Alpha');

        // Switching back to flat 'table' mode restores RowGroup and omits _tree
        $flatRes = $this->getJson('/combo-tree?mode=table&group_by=category')->assertOk();
        $this->assertNotEmpty($flatRes->json('groups'));
        $this->assertArrayNotHasKey('_tree', $flatRes->json('data.0'));
    }

    public function test_lazy_server_expansion_with_and_without_children_relation_pagination_and_unfiltered(): void
    {
        $nodes = $this->seedSampleHierarchy();
        // Add wide children under Root Zeta to verify child pagination
        TreeAccount::create(['tenant_id' => 1, 'parent_id' => $nodes['f']->id, 'name' => 'Z-Child-1', 'sort_order' => 1]);
        TreeAccount::create(['tenant_id' => 1, 'parent_id' => $nodes['f']->id, 'name' => 'Z-Child-2', 'sort_order' => 2]);
        TreeAccount::create(['tenant_id' => 1, 'parent_id' => $nodes['f']->id, 'name' => 'Z-Child-3', 'sort_order' => 3]);

        Route::table('/lazy-grouped', HttpLazyBatchedTreeTable::class)->name('lazy.grouped');
        Route::table('/lazy-rel', HttpLazyRelationTreeTable::class)->name('lazy.rel');

        // 1. Batched GROUP BY without childrenRelation: fixed queries (count + roots + child_counts) -> 0 N+1
        DB::flushQueryLog();
        DB::enableQueryLog();
        $groupedRes = $this->getJson('/lazy-grouped')->assertOk();
        $groupedQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(4, count($groupedQueries));
        $groupedRes->assertJsonCount(2, 'data'); // Root Alpha, Root Zeta
        $groupedRes->assertJsonPath('data.0.cells.name', 'Root Alpha');
        $groupedRes->assertJsonPath('data.0._tree.depth', 0);
        $groupedRes->assertJsonPath('data.0._tree.has_children', true);
        $groupedRes->assertJsonPath('data.0._tree.children_count', 2);
        $groupedRes->assertJsonPath('data.0._tree.parent_key', null);

        $zetaKey = (string) $groupedRes->json('data.1._key');

        // 2. withCount('children') skips the extra GROUP BY query
        DB::flushQueryLog();
        DB::enableQueryLog();
        $relRes = $this->getJson('/lazy-rel')->assertOk();
        $relQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(2, count($relQueries)); // total count + roots w/ withCount
        $relRes->assertJsonPath('data.0._tree.children_count', 2);

        // 3. Lazy child pagination & ordering
        $page1 = $this->getJson("/lazy-grouped/tree/{$zetaKey}/children?page=1&per_page=2", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonPath('parent_key', $zetaKey)
            ->assertJsonPath('depth', 1)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.has_more', true);
        $this->assertSame(['Z-Child-1', 'Z-Child-2'], array_column(array_column($page1->json('data'), 'cells'), 'name'));
        $this->assertSame([$zetaKey], $page1->json('data.0._tree.ancestor_keys'));

        $this->getJson("/lazy-grouped/tree/{$zetaKey}/children?page=2&per_page=2", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.name', 'Z-Child-3');

        // 4. Filtered vs ?unfiltered=1 on child endpoint
        $this->getJson("/lazy-grouped/tree/{$zetaKey}/children?search=Child-2", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.name', 'Z-Child-2');

        $this->getJson("/lazy-grouped/tree/{$zetaKey}/children?search=Child-2&unfiltered=1", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_scoped_sub_table_tree_children_endpoint(): void
    {
        $nodes = $this->seedSampleHierarchy();
        $order = Order::create(['order_number' => 'ORD-TREE-1', 'team_id' => 1, 'amount_cents' => 100]);

        Route::table('/parent-orders', HttpOrderWithScopedTreeTable::class)->name('parent.orders');

        $parentRes = $this->getJson('/parent-orders')->assertOk();
        $orderKey = (string) $parentRes->json('data.0._key');

        $detailRes = $this->getJson("/parent-orders/row/{$orderKey}/details", ['X-Tabula-Contract' => '1'])->assertOk();
        $subEndpointGet = (string) $detailRes->json('sub_tables.accounts.endpoints.get');
        $subTreeChildrenTemplate = (string) $detailRes->json('sub_tables.accounts.endpoints.tree_children');

        $this->assertStringContainsString('/scoped/', $subEndpointGet);
        $this->assertStringContainsString('/tree/{rowKey}/children', $subTreeChildrenTemplate);

        $subRes = $this->getJson($subEndpointGet)->assertOk();
        $rootAccountKey = (string) $subRes->json('data.0._key');

        $childrenUrl = str_replace('{rowKey}', $rootAccountKey, $subTreeChildrenTemplate);
        $this->getJson($childrenUrl, ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonPath('parent_key', $rootAccountKey)
            ->assertJsonPath('depth', 1)
            ->assertJsonCount(2, 'data');

        unset($nodes, $order);
    }

    public function test_eager_storages_parity_truncation_and_ancestor_retaining_search(): void
    {
        $this->seedSampleHierarchy();

        Route::table('/eager-adj', HttpEagerAdjacencyTable::class)->name('eager.adj');
        Route::table('/eager-path', HttpEagerMaterializedPathTable::class)->name('eager.path');
        Route::table('/eager-ns', HttpEagerNestedSetTable::class)->name('eager.ns');
        Route::table('/lazy-search', HttpLazyBatchedTreeTable::class)->name('lazy.search');
        Route::table('/flat-match', HttpEagerFlatMatchTable::class)->name('flat.match');

        // 1. All 3 storage backends produce identical DFS order & tree depths
        $expectedOrder = ['Root Alpha', 'Div Beta', 'Dept Gamma', 'Team Delta', 'Div Epsilon', 'Root Zeta'];
        $expectedDepths = [0, 1, 2, 3, 1, 0];

        foreach (['/eager-adj', '/eager-path', '/eager-ns'] as $uri) {
            $res = $this->getJson($uri)->assertOk();
            $names = array_column(array_column($res->json('data'), 'cells'), 'name');
            $depths = array_map(static fn (array $r): int => $r['_tree']['depth'], $res->json('data'));
            $this->assertSame($expectedOrder, $names, "Failed DFS order for {$uri}");
            $this->assertSame($expectedDepths, $depths, "Failed depths for {$uri}");
        }

        // 2. Ancestor-retaining search for deep leaf "Delta" across all 3 eager storages + lazy retain_ancestors
        foreach (['/eager-adj', '/eager-path', '/eager-ns', '/lazy-search'] as $uri) {
            $searchRes = $this->getJson("{$uri}?search=Delta")->assertOk();
            $rows = $searchRes->json('data');
            $names = array_column(array_column($rows, 'cells'), 'name');

            $this->assertSame(['Root Alpha', 'Div Beta', 'Dept Gamma', 'Team Delta'], $names, "Ancestor search failed on {$uri}");
            $this->assertFalse($rows[0]['_tree']['matched']);
            $this->assertTrue($rows[0]['_tree']['is_ancestor_context']);
            $this->assertTrue($rows[0]['_tree']['expanded']);

            $this->assertTrue($rows[3]['_tree']['matched']);
            $this->assertFalse($rows[3]['_tree']['is_ancestor_context']);
            $this->assertSame(1, $searchRes->json('meta.tree.matched_count'));
        }

        // 3. Combined search + select filter + tab
        $tabFilterRes = $this->getJson('/eager-adj?tab=eng_and_hq&filters[category]=eng&search=Delta')->assertOk();
        // Inside eng_and_hq tab, Beta, Gamma, Delta are eng and Alpha is hq so whole chain remains; filter[category]=eng matches Delta!
        $this->assertSame(['Root Alpha', 'Div Beta', 'Dept Gamma', 'Team Delta'], array_column(array_column($tabFilterRes->json('data'), 'cells'), 'name'));

        // 4. FlatMatches behavior returns match directly at depth 0
        $flatRes = $this->getJson('/flat-match?search=Delta')->assertOk();
        $this->assertCount(1, $flatRes->json('data'));
        $this->assertSame('Team Delta', $flatRes->json('data.0.cells.name'));
        $this->assertSame(0, $flatRes->json('data.0._tree.depth'));
        $this->assertFalse($flatRes->json('data.0._tree.has_children'));

        // 5. Eager maxEagerNodes truncation sets meta.tree.truncated = true
        Route::table('/eager-capped', HttpEagerTruncatedTable::class)->name('eager.capped');
        $capRes = $this->getJson('/eager-capped')->assertOk();
        $this->assertCount(3, $capRes->json('data'));
        $this->assertTrue($capRes->json('meta.tree.truncated'));
    }

    public function test_parent_node_rollup_aggregations_lazy_eager_all_storages_and_custom_callback(): void
    {
        $this->seedSampleHierarchy();

        Route::table('/rollups-lazy', HttpRollupsLazyTable::class)->name('rollups.lazy');
        Route::table('/rollups-eager', HttpRollupsEagerTable::class)->name('rollups.eager');
        Route::table('/rollups-path', HttpRollupsMaterializedPathTable::class)->name('rollups.path');
        Route::table('/rollups-ns', HttpRollupsNestedSetTable::class)->name('rollups.ns');

        // Root Alpha: own=10, descendants=[20, 30, 40, 50] =>
        // self+desc Sum=150, desc Sum=140, desc Count=4, desc Min=20, desc Max=50, desc Avg=35
        foreach (['/rollups-lazy', '/rollups-eager', '/rollups-path', '/rollups-ns'] as $uri) {
            $res = $this->getJson($uri)->assertOk();
            $root = $res->json('data.0');
            $this->assertSame('Root Alpha', $root['cells']['name']);
            $this->assertSame(10, $root['cells']['budget']); // own editable cell unchanged
            $this->assertSame(150, $root['_tree']['rollups']['budget']['value'], "Failed budget rollup on {$uri}");
            $this->assertSame(140, $root['_tree']['rollups']['desc_sum']['value'], "Failed desc_sum on {$uri}");
            $this->assertSame(4, $root['_tree']['rollups']['desc_count']['value'], "Failed desc_count on {$uri}");
            $this->assertSame(20, $root['_tree']['rollups']['desc_min']['value'], "Failed desc_min on {$uri}");
            $this->assertSame(50, $root['_tree']['rollups']['desc_max']['value'], "Failed desc_max on {$uri}");
            $this->assertEqualsWithDelta(35, $root['_tree']['rollups']['desc_avg']['value'], 0.001, "Failed desc_avg on {$uri}");

            // Leaf row Root Zeta (has_children=false) omits default rollups while getting custom/includeInLeaves if configured
            $lastIdx = count($res->json('data')) - 1;
            $leafZeta = $res->json("data.{$lastIdx}");
            $this->assertSame('Root Zeta', $leafZeta['cells']['name']);
            $this->assertArrayNotHasKey('desc_sum', $leafZeta['_tree']['rollups'] ?? []);
            $this->assertSame(9999, $leafZeta['_tree']['rollups']['custom_metric']['value']);
        }
    }

    public function test_reparent_row_across_storages_sibling_ordering_affected_rows_inline_sidechannel_and_undo(): void
    {
        Event::fake([TableRowReparented::class]);
        $nodes = $this->seedSampleHierarchy();
        $actor = new GenericUser(['id' => 1, 'name' => 'Tree Admin']);

        Route::table('/reparent-adj', HttpReparentableAdjacencyTable::class)->name('reparent.adj');
        Route::table('/reparent-path', HttpReparentableMaterializedPathTable::class)->name('reparent.path');
        Route::table('/reparent-ns', HttpReparentableNestedSetTable::class)->name('reparent.ns');

        // 1. Adjacency List: move Div Beta (b, subtree budget=20+30+40=90) inside Root Zeta (f, own=60)
        $adjPayload = $this->actingAs($actor)->getJson('/reparent-adj')->assertOk()->json();
        $rowsByName = [];

        foreach ($adjPayload['data'] as $r) {
            $rowsByName[$r['cells']['name']] = $r;
        }

        $alphaKey = $rowsByName['Root Alpha']['_key'];
        $betaKey = $rowsByName['Div Beta']['_key'];
        $zetaKey = $rowsByName['Root Zeta']['_key'];

        $moveRes = $this->actingAs($actor)->postJson('/reparent-adj/set', [
            'operation' => 'reparent_row',
            'row_key' => $betaKey,
            'target_parent_key' => $zetaKey,
            'position' => 'inside',
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $moveRes->assertJsonPath('ok', true);
        $moveRes->assertJsonPath('row._key', $betaKey);
        $moveRes->assertJsonPath('row._tree.parent_key', $zetaKey);
        $moveRes->assertJsonPath('row._tree.depth', 1);
        $moveRes->assertJsonPath('row._tree.ancestor_keys.0', $zetaKey);

        // Check affected_rows refreshed both Root Alpha (150 - 90 = 60) and Root Zeta (60 + 90 = 150)
        $affectedByName = [];

        foreach ($moveRes->json('affected_rows') as $ar) {
            $affectedByName[$ar['cells']['name']] = $ar;
        }

        $this->assertSame(60, $affectedByName['Root Alpha']['_tree']['rollups']['budget']['value']);
        $this->assertSame(1, $affectedByName['Root Alpha']['_tree']['children_count']);
        $this->assertSame(150, $affectedByName['Root Zeta']['_tree']['rollups']['budget']['value']);
        $this->assertSame(1, $affectedByName['Root Zeta']['_tree']['children_count']);

        Event::assertDispatched(TableRowReparented::class, fn (TableRowReparented $e): bool => $e->rowKey === $betaKey && $e->targetParentKey === $zetaKey);

        // 2. Sibling 'before' reparenting persists sort_order cleanly
        $epsilonKey = $rowsByName['Div Epsilon']['_key'];
        $this->actingAs($actor)->postJson('/reparent-adj/set', [
            'operation' => 'reparent_row',
            'row_key' => $betaKey,
            'target_parent_key' => $alphaKey,
            'position' => 'before',
            'sibling_key' => $epsilonKey,
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $this->assertTrue($nodes['b']->fresh()->sort_order < $nodes['c']->fresh()->sort_order);

        // Move back inside Root Zeta to test Undo cleanly
        $moveAgain = $this->actingAs($actor)->postJson('/reparent-adj/set', [
            'operation' => 'reparent_row',
            'row_key' => $betaKey,
            'target_parent_key' => $zetaKey,
            'position' => 'inside',
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $undoToken = (string) $moveAgain->json('undo.token');
        $this->assertNotSame('', $undoToken);

        // Other actor cannot consume another user's undo token
        $this->actingAs(new GenericUser(['id' => 999]))->postJson('/reparent-adj/action', [
            'scope' => 'undo',
            'token' => $undoToken,
        ], ['X-Tabula-Contract' => '1'])->assertForbidden();

        $undoRes = $this->actingAs($actor)->postJson('/reparent-adj/action', [
            'scope' => 'undo',
            'token' => $undoToken,
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $undoRes->assertJsonPath('ok', true);
        $undoRes->assertJsonPath('row._tree.parent_key', $alphaKey);
        $this->assertSame($nodes['a']->id, $nodes['b']->fresh()->parent_id);

        // 3. Inline component_interaction side-channel: editing Team Delta budget=140 recomputes ancestor rollups in affected_rows
        $deltaKey = $rowsByName['Team Delta']['_key'];
        $inlineEdit = $this->actingAs($actor)->postJson('/reparent-adj/set', [
            'operation' => 'component_interaction',
            'row_key' => $deltaKey,
            'column' => 'budget',
            'interaction' => 'update',
            'payload' => ['value' => '140'],
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $inlineEdit->assertJsonPath('row._tree.depth', 3);
        $inlineAffected = [];

        foreach ($inlineEdit->json('affected_rows') as $ar) {
            $inlineAffected[$ar['cells']['name']] = $ar;
        }
        // Alpha: 10+20+50+30+140 = 250
        $this->assertSame(250, $inlineAffected['Root Alpha']['_tree']['rollups']['budget']['value']);
        $this->assertSame(190, $inlineAffected['Div Beta']['_tree']['rollups']['budget']['value']);

        // Batch component_interaction preserves _tree and returns affected_rows
        $batchEdit = $this->actingAs($actor)->postJson('/reparent-adj/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $deltaKey,
                    'column' => 'budget',
                    'interaction' => 'update',
                    'payload' => ['value' => '40'],
                ],
            ],
        ], ['X-Tabula-Contract' => '1'])->assertOk();
        $batchEdit->assertJsonPath('updated_rows.0._tree.depth', 3);
        $this->assertCount(3, $batchEdit->json('affected_rows')); // Dept Gamma, Div Beta, Root Alpha

        // 4. MaterializedPath reparent updates self & all descendants' paths
        $pathRows = [];

        foreach ($this->actingAs($actor)->getJson('/reparent-path')->assertOk()->json('data') as $r) {
            $pathRows[$r['cells']['name']] = $r;
        }

        $this->actingAs($actor)->postJson('/reparent-path/set', [
            'operation' => 'reparent_row',
            'row_key' => $pathRows['Div Beta']['_key'],
            'target_parent_key' => $pathRows['Root Zeta']['_key'],
            'position' => 'inside',
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $fId = $nodes['f']->id;
        $bId = $nodes['b']->id;
        $dId = $nodes['d']->id;
        $eId = $nodes['e']->id;
        $this->assertSame("/{$fId}/{$bId}", $nodes['b']->fresh()->path);
        $this->assertSame("/{$fId}/{$bId}/{$dId}", $nodes['d']->fresh()->path);
        $this->assertSame("/{$fId}/{$bId}/{$dId}/{$eId}", $nodes['e']->fresh()->path);

        // 5. NestedSet reparent maintains valid contiguous positive (_lft, _rgt)
        $nodes['a']->forceFill(['_lft' => 1, '_rgt' => 10, 'parent_id' => null])->save();
        $nodes['b']->forceFill(['_lft' => 2, '_rgt' => 7, 'parent_id' => $nodes['a']->id])->save();
        $nodes['d']->forceFill(['_lft' => 3, '_rgt' => 6, 'parent_id' => $nodes['b']->id])->save();
        $nodes['e']->forceFill(['_lft' => 4, '_rgt' => 5, 'parent_id' => $nodes['d']->id])->save();
        $nodes['c']->forceFill(['_lft' => 8, '_rgt' => 9, 'parent_id' => $nodes['a']->id])->save();
        $nodes['f']->forceFill(['_lft' => 11, '_rgt' => 12, 'parent_id' => null])->save();

        $nsRows = [];

        foreach ($this->actingAs($actor)->getJson('/reparent-ns')->assertOk()->json('data') as $r) {
            $nsRows[$r['cells']['name']] = $r;
        }

        $this->actingAs($actor)->postJson('/reparent-ns/set', [
            'operation' => 'reparent_row',
            'row_key' => $nsRows['Div Beta']['_key'],
            'target_parent_key' => $nsRows['Root Zeta']['_key'],
            'position' => 'inside',
        ], ['X-Tabula-Contract' => '1'])->assertOk();

        $allAfterNs = TreeAccount::query()->orderBy('_lft')->get();
        $usedBounds = [];

        foreach ($allAfterNs as $item) {
            $this->assertGreaterThan(0, $item->_lft);
            $this->assertGreaterThan($item->_lft, $item->_rgt);
            $usedBounds[] = $item->_lft;
            $usedBounds[] = $item->_rgt;
        }
        sort($usedBounds);
        $this->assertSame(range(1, 12), $usedBounds);
        $this->assertTrue($nodes['b']->fresh()->_lft > $nodes['f']->fresh()->_lft && $nodes['b']->fresh()->_rgt < $nodes['f']->fresh()->_rgt);
        $this->assertTrue($nodes['e']->fresh()->_lft > $nodes['b']->fresh()->_lft && $nodes['e']->fresh()->_rgt < $nodes['b']->fresh()->_rgt);
    }

    public function test_pure_nested_set_and_materialized_path_tables_without_parent_id_column(): void
    {
        Schema::dropIfExists('pure_ns_nodes');
        Schema::create('pure_ns_nodes', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->unsignedInteger('_lft');
            $table->unsignedInteger('_rgt');
            $table->string('name');
            $table->integer('budget')->default(0);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::dropIfExists('pure_mp_nodes');
        Schema::create('pure_mp_nodes', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->string('path');
            $table->string('name');
            $table->integer('budget')->default(0);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        // Seed pure NestedSet (with a Tenant 2 outer interval wrapping Tenant 1 to verify tenant-scoped NOT EXISTS roots)
        $nsRoot1 = PureNsNode::forceCreate(['tenant_id' => 1, '_lft' => 2, '_rgt' => 7, 'name' => 'NS Root 1', 'budget' => 10, 'sort_order' => 1]);
        $nsChild = PureNsNode::forceCreate(['tenant_id' => 1, '_lft' => 3, '_rgt' => 6, 'name' => 'NS Child', 'budget' => 20, 'sort_order' => 1]);
        PureNsNode::forceCreate(['tenant_id' => 1, '_lft' => 4, '_rgt' => 5, 'name' => 'NS Grand', 'budget' => 30, 'sort_order' => 1]);
        $nsRoot2 = PureNsNode::forceCreate(['tenant_id' => 1, '_lft' => 8, '_rgt' => 9, 'name' => 'NS Root 2', 'budget' => 40, 'sort_order' => 2]);
        PureNsNode::forceCreate(['tenant_id' => 2, '_lft' => 1, '_rgt' => 20, 'name' => 'Tenant 2 Wrapper', 'budget' => 9999, 'sort_order' => 1]);

        // Seed pure MaterializedPath without parent_id column
        $mpRoot1 = PureMpNode::forceCreate(['tenant_id' => 1, 'path' => '/1', 'name' => 'MP Root 1', 'budget' => 10, 'sort_order' => 1]);
        $mpChild = PureMpNode::forceCreate(['tenant_id' => 1, 'path' => "/{$mpRoot1->id}/2", 'name' => 'MP Child', 'budget' => 20, 'sort_order' => 1]);
        $mpGrand = PureMpNode::forceCreate(['tenant_id' => 1, 'path' => "/{$mpRoot1->id}/2/3", 'name' => 'MP Grand', 'budget' => 30, 'sort_order' => 1]);
        $mpRoot2 = PureMpNode::forceCreate(['tenant_id' => 1, 'path' => '/4', 'name' => 'MP Root 2', 'budget' => 40, 'sort_order' => 2]);
        $mpChild->update(['path' => "/{$mpRoot1->id}/{$mpChild->id}"]);
        $mpGrand->update(['path' => "/{$mpRoot1->id}/{$mpChild->id}/{$mpGrand->id}"]);
        $mpRoot2->update(['path' => "/{$mpRoot2->id}"]);
        PureMpNode::forceCreate(['tenant_id' => 2, 'path' => '/1', 'name' => 'MP Tenant 2', 'budget' => 9999, 'sort_order' => 1]);

        Route::table('/pure-ns-eager', HttpPureNestedSetEagerTable::class)->name('pure.ns.eager');
        Route::table('/pure-ns-lazy', HttpPureNestedSetLazyTable::class)->name('pure.ns.lazy');
        Route::table('/pure-mp-eager', HttpPureMaterializedPathEagerTable::class)->name('pure.mp.eager');
        Route::table('/pure-mp-lazy', HttpPureMaterializedPathLazyTable::class)->name('pure.mp.lazy');

        $actor = new GenericUser(['id' => 1, 'name' => 'Pure Tree Admin']);

        // 1. Eager NestedSet with explicit select() and rollups works without parent_id column
        $nsEager = $this->actingAs($actor)->getJson('/pure-ns-eager')->assertOk();
        $this->assertSame(['NS Root 1', 'NS Child', 'NS Grand', 'NS Root 2'], array_column(array_column($nsEager->json('data'), 'cells'), 'name'));
        $this->assertSame(60, $nsEager->json('data.0._tree.rollups.budget.value'));

        // 1b. Eager and Lazy ancestor-retaining search work on pure NestedSet & MaterializedPath without parent_id
        $nsSearch = $this->actingAs($actor)->getJson('/pure-ns-lazy?search=Grand')->assertOk();
        $this->assertSame(['NS Root 1', 'NS Child', 'NS Grand'], array_column(array_column($nsSearch->json('data'), 'cells'), 'name'));
        $this->assertTrue($nsSearch->json('data.0._tree.is_ancestor_context'));
        $this->assertTrue($nsSearch->json('data.2._tree.matched'));

        $mpSearch = $this->actingAs($actor)->getJson('/pure-mp-lazy?search=Grand')->assertOk();
        $this->assertSame(['MP Root 1', 'MP Child', 'MP Grand'], array_column(array_column($mpSearch->json('data'), 'cells'), 'name'));
        $this->assertTrue($mpSearch->json('data.0._tree.is_ancestor_context'));
        $this->assertTrue($mpSearch->json('data.2._tree.matched'));

        // 2. Lazy NestedSet roots (via NOT EXISTS), child fetch, rollups, reparent + undo work without parent_id
        $nsLazy = $this->actingAs($actor)->getJson('/pure-ns-lazy')->assertOk();
        $this->assertCount(2, $nsLazy->json('data'));
        $this->assertSame(['NS Root 1', 'NS Root 2'], array_column(array_column($nsLazy->json('data'), 'cells'), 'name'));
        $this->assertSame(1, $nsLazy->json('data.0._tree.children_count'));
        $this->assertSame(60, $nsLazy->json('data.0._tree.rollups.budget.value'));
        $this->assertFalse($nsLazy->json('data.1._tree.has_children'));

        $nsRoot1Key = (string) $nsLazy->json('data.0._key');
        $nsRoot2Key = (string) $nsLazy->json('data.1._key');
        $nsChildren = $this->actingAs($actor)->getJson("/pure-ns-lazy/tree/{$nsRoot1Key}/children", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $nsChildren->assertJsonPath('data.0.cells.name', 'NS Child');
        $nsChildren->assertJsonPath('data.0._tree.rollups.budget.value', 50);

        $nsChildKey = (string) $nsChildren->json('data.0._key');
        $nsMove = $this->actingAs($actor)->postJson('/pure-ns-lazy/set', [
            'operation' => 'reparent_row',
            'row_key' => $nsChildKey,
            'target_parent_key' => $nsRoot2Key,
        ], ['X-Tabula-Contract' => '1'])->assertOk();
        $nsMove->assertJsonPath('row._tree.parent_key', $nsRoot2Key);

        $this->actingAs($actor)->postJson('/pure-ns-lazy/action', [
            'scope' => 'undo',
            'token' => (string) $nsMove->json('undo.token'),
        ], ['X-Tabula-Contract' => '1'])->assertOk();
        $this->assertTrue($nsChild->fresh()->_lft > $nsRoot1->fresh()->_lft && $nsChild->fresh()->_rgt < $nsRoot1->fresh()->_rgt);

        // 3. Eager MaterializedPath with explicit select() and rollups works without parent_id column
        $mpEager = $this->actingAs($actor)->getJson('/pure-mp-eager')->assertOk();
        $this->assertSame(['MP Root 1', 'MP Child', 'MP Grand', 'MP Root 2'], array_column(array_column($mpEager->json('data'), 'cells'), 'name'));
        $this->assertSame(60, $mpEager->json('data.0._tree.rollups.budget.value'));

        // 4. Lazy MaterializedPath roots, child fetch, rollups, reparent + undo work without parent_id
        $mpLazy = $this->actingAs($actor)->getJson('/pure-mp-lazy')->assertOk();
        $this->assertCount(2, $mpLazy->json('data'));
        $this->assertSame(['MP Root 1', 'MP Root 2'], array_column(array_column($mpLazy->json('data'), 'cells'), 'name'));
        $this->assertSame(1, $mpLazy->json('data.0._tree.children_count'));
        $this->assertSame(60, $mpLazy->json('data.0._tree.rollups.budget.value'));
        $this->assertFalse($mpLazy->json('data.1._tree.has_children'));

        $mpRoot1Key = (string) $mpLazy->json('data.0._key');
        $mpRoot2Key = (string) $mpLazy->json('data.1._key');
        $mpChildren = $this->actingAs($actor)->getJson("/pure-mp-lazy/tree/{$mpRoot1Key}/children", ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $mpChildren->assertJsonPath('data.0.cells.name', 'MP Child');
        $mpChildren->assertJsonPath('data.0._tree.rollups.budget.value', 50);

        $mpChildKey = (string) $mpChildren->json('data.0._key');
        $mpMove = $this->actingAs($actor)->postJson('/pure-mp-lazy/set', [
            'operation' => 'reparent_row',
            'row_key' => $mpChildKey,
            'target_parent_key' => $mpRoot2Key,
        ], ['X-Tabula-Contract' => '1'])->assertOk();
        $this->assertSame("/{$mpRoot2->id}/{$mpChild->id}", $mpChild->fresh()->path);
        $this->assertSame("/{$mpRoot2->id}/{$mpChild->id}/{$mpGrand->id}", $mpGrand->fresh()->path);

        $this->actingAs($actor)->postJson('/pure-mp-lazy/action', [
            'scope' => 'undo',
            'token' => (string) $mpMove->json('undo.token'),
        ], ['X-Tabula-Contract' => '1'])->assertOk();
        $this->assertSame("/{$mpRoot1->id}/{$mpChild->id}", $mpChild->fresh()->path);
        $this->assertSame("/{$mpRoot1->id}/{$mpChild->id}/{$mpGrand->id}", $mpGrand->fresh()->path);
    }

    public function test_count_strategy_cached_isolates_lazy_tree_roots_and_flat_table_view_modes(): void
    {
        Cache::flush();
        $nodes = $this->seedSampleHierarchy();
        $actor = new GenericUser(['id' => 1, 'name' => 'Cache Tester']);

        Route::table('/cached-dual', HttpCachedDualModeTreeTable::class)->name('cached.dual');
        Route::table('/cached-virtual-dual', HttpCachedVirtualizedDualModeTreeTable::class)->name('cached.virtual.dual');

        // 1. Offset pagination: mode=tree caches 2 roots in 'tree_roots'; mode=table caches 6 rows in 'rows'
        $treeRes1 = $this->actingAs($actor)->getJson('/cached-dual?mode=tree')->assertOk();
        $treeRes1->assertJsonPath('meta.total', 2);
        $treeRes1->assertJsonPath('dynamic.tab_counts.eng', 3);

        $tableRes1 = $this->actingAs($actor)->getJson('/cached-dual?mode=table')->assertOk();
        $tableRes1->assertJsonPath('meta.total', 6);
        $tableRes1->assertJsonPath('dynamic.tab_counts.eng', 3);

        // Switching back to mode=tree serves cached root total (2) with zero COUNT(*) queries
        DB::flushQueryLog();
        DB::enableQueryLog();
        $treeRes2 = $this->actingAs($actor)->getJson('/cached-dual?mode=tree')->assertOk();
        $treeQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $treeRes2->assertJsonPath('meta.total', 2);
        $treeRes2->assertJsonPath('dynamic.tab_counts.eng', 3);

        foreach ($treeQueries as $q) {
            $this->assertStringNotContainsString('count(*)', strtolower($q['query']));
        }

        // Switching back to mode=table serves cached flat total (6) with zero COUNT(*) queries
        DB::flushQueryLog();
        DB::enableQueryLog();
        $tableRes2 = $this->actingAs($actor)->getJson('/cached-dual?mode=table')->assertOk();
        $tableQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $tableRes2->assertJsonPath('meta.total', 6);

        foreach ($tableQueries as $q) {
            $this->assertStringNotContainsString('count(*)', strtolower($q['query']));
        }

        // Filtered lazy tree uses 'rows' segment and returns matching count (1)
        $this->actingAs($actor)->getJson('/cached-dual?mode=tree&search=Delta')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        // 2. Mutations invalidate both 'tree_roots' and 'rows' cache entries cleanly
        $rootAlphaKey = (string) $treeRes1->json('data.0._key');
        $alphaChildren = $this->actingAs($actor)
            ->getJson("/cached-dual/tree/{$rootAlphaKey}/children", ['X-Tabula-Contract' => '1'])
            ->assertOk();
        $betaKey = (string) $alphaChildren->json('data.0._key');

        // Reparent Div Beta to root -> root count 2 -> 3, flat total stays 6
        $this->actingAs($actor)->postJson('/cached-dual/set', [
            'operation' => 'reparent_row',
            'row_key' => $betaKey,
            'target_parent_key' => null,
        ], ['X-Tabula-Contract' => '1'])->assertOk();
        $this->flushSession();

        $this->actingAs($actor)->getJson('/cached-dual?mode=tree')->assertOk()->assertJsonPath('meta.total', 3);
        $this->actingAs($actor)->getJson('/cached-dual?mode=table')->assertOk()->assertJsonPath('meta.total', 6);

        // Quick-create new root node -> root count 3 -> 4, flat total 6 -> 7, tab eng 3 -> 4
        $this->actingAs($actor)->postJson('/cached-dual/set', [
            'operation' => 'create_row',
            'values' => ['name' => 'Root Omega'],
        ], ['X-Tabula-Contract' => '1'])->assertStatus(201);
        $this->flushSession();

        $this->actingAs($actor)->getJson('/cached-dual?mode=tree')
            ->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('dynamic.tab_counts.eng', 4);
        $this->actingAs($actor)->getJson('/cached-dual?mode=table')
            ->assertOk()
            ->assertJsonPath('meta.total', 7)
            ->assertJsonPath('dynamic.tab_counts.eng', 4);

        // 3. Virtualized pagination also isolates mode=tree roots (4) vs mode=table rows (7)
        $this->actingAs($actor)->getJson('/cached-virtual-dual?mode=tree')->assertOk()->assertJsonPath('meta.total', 4);
        $this->actingAs($actor)->getJson('/cached-virtual-dual?mode=table')->assertOk()->assertJsonPath('meta.total', 7);
        $this->actingAs($actor)->getJson('/cached-virtual-dual?mode=tree')->assertOk()->assertJsonPath('meta.total', 4);

        unset($nodes);
    }
}

/** @internal */
final class TreeAccount extends Model
{
    protected $table = 'tree_accounts';

    protected $guarded = [];

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}

/** @internal */
abstract class BaseHttpTreeTable extends AbstractTable
{
    public function query(): Builder
    {
        return TreeAccount::query()->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Account')->sortable()->searchable(),
            TextColumn::make('category', 'Category')->sortable(),
            NumberColumn::make('budget', 'Budget')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('category', 'Category')->options([
                'hq' => 'HQ',
                'eng' => 'Engineering',
                'ops' => 'Operations',
            ]),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All'),
            TableTab::make('eng_and_hq', 'Eng + HQ')->query(static fn (Builder $q) => $q->whereIn('category', ['hq', 'eng'])),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['name']);
    }
}

/** @internal */
final class HttpFlatAccountsTable extends AbstractTable
{
    public function query(): Builder
    {
        return TreeAccount::query()->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [TextColumn::make('name', 'Account')->sortable()];
    }
}

/** @internal */
final class HttpComboTreeExpandableTable extends BaseHttpTreeTable
{
    public function groupByOptions(): array
    {
        return [RowGroup::make('category', 'Category')];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()
            ->mode(ExpandMode::Lazy)
            ->presentation(DetailPresentation::Inline)
            ->detail(static function (RowDetail $detail, TreeAccount $row): void {
                $detail->heading("Detail: {$row->name}");
            });
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->orderColumn('sort_order'),
            TableView::make(),
        ];
    }
}

/** @internal */
final class HttpLazyBatchedTreeTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->lazy()->orderColumn('sort_order'),
        ];
    }
}

/** @internal */
final class HttpLazyRelationTreeTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->lazy()->childrenRelation('children')->orderColumn('sort_order'),
        ];
    }
}

/** @internal */
final class HttpOrderWithScopedTreeTable extends AbstractTable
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
                $detail->subTable('accounts', HttpLazyBatchedTreeTable::class, static fn (AbstractTable $sub) => $sub);
            });
    }
}

/** @internal */
final class HttpEagerAdjacencyTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->eager(2000, 1)->orderColumn('sort_order'),
        ];
    }
}

/** @internal */
final class HttpEagerMaterializedPathTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->materializedPath('path', '/')->eager(2000, 1)->orderColumn('sort_order'),
        ];
    }
}

/** @internal */
final class HttpEagerNestedSetTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->nestedSet('_lft', '_rgt')->eager(2000, 1),
        ];
    }
}

/** @internal */
final class HttpEagerFlatMatchTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->eager()->searchBehavior(TreeSearchBehavior::FlatMatches),
        ];
    }
}

/** @internal */
final class HttpEagerTruncatedTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->eager(maxNodes: 3)->orderColumn('sort_order'),
        ];
    }
}

/** @internal */
final class HttpRollupsLazyTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->lazy()
                ->orderColumn('sort_order')
                ->rollups([
                    'budget' => TreeRollup::fromSummarizer(Sum::make('Total Budget'))->selfAndDescendants(),
                    'desc_sum' => TreeRollup::make(Aggregate::Sum)->sourceColumn('budget')->descendantsOnly(),
                    'desc_count' => TreeRollup::fromSummarizer(Count::make('Sub Count'))->descendantsOnly(),
                    'desc_min' => TreeRollup::fromSummarizer(Min::make())->sourceColumn('budget')->descendantsOnly(),
                    'desc_max' => TreeRollup::fromSummarizer(Max::make())->sourceColumn('budget')->descendantsOnly(),
                    'desc_avg' => TreeRollup::fromSummarizer(Average::make())->sourceColumn('budget')->descendantsOnly(),
                ])
                ->rollupUsing(static fn ($nodes): array => collect($nodes)->mapWithKeys(static fn ($n): array => [
                    $n->id => ['custom_metric' => ['value' => 9999, 'formatted' => '#9999']],
                ])->all()),
        ];
    }
}

/** @internal */
final class HttpRollupsEagerTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->eager()
                ->orderColumn('sort_order')
                ->rollups([
                    'budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                    'desc_sum' => TreeRollup::make(Aggregate::Sum)->sourceColumn('budget')->descendantsOnly(),
                    'desc_count' => TreeRollup::make(Aggregate::Count)->descendantsOnly(),
                    'desc_min' => TreeRollup::make(Aggregate::Min)->sourceColumn('budget')->descendantsOnly(),
                    'desc_max' => TreeRollup::make(Aggregate::Max)->sourceColumn('budget')->descendantsOnly(),
                    'desc_avg' => TreeRollup::make(Aggregate::Avg)->sourceColumn('budget')->descendantsOnly(),
                ])
                ->rollupUsing(static fn ($nodes): array => collect($nodes)->mapWithKeys(static fn ($n): array => [
                    $n->id => ['custom_metric' => ['value' => 9999]],
                ])->all()),
        ];
    }
}

/** @internal */
final class HttpRollupsMaterializedPathTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->materializedPath('path', '/')
                ->eager()
                ->orderColumn('sort_order')
                ->rollups([
                    'budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                    'desc_sum' => TreeRollup::make(Aggregate::Sum)->sourceColumn('budget')->descendantsOnly(),
                    'desc_count' => TreeRollup::make(Aggregate::Count)->descendantsOnly(),
                    'desc_min' => TreeRollup::make(Aggregate::Min)->sourceColumn('budget')->descendantsOnly(),
                    'desc_max' => TreeRollup::make(Aggregate::Max)->sourceColumn('budget')->descendantsOnly(),
                    'desc_avg' => TreeRollup::make(Aggregate::Avg)->sourceColumn('budget')->descendantsOnly(),
                ])
                ->rollupUsing(static fn ($nodes): array => collect($nodes)->mapWithKeys(static fn ($n): array => [
                    $n->id => ['custom_metric' => ['value' => 9999]],
                ])->all()),
        ];
    }
}

/** @internal */
final class HttpRollupsNestedSetTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->nestedSet('_lft', '_rgt')
                ->eager()
                ->rollups([
                    'budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                    'desc_sum' => TreeRollup::make(Aggregate::Sum)->sourceColumn('budget')->descendantsOnly(),
                    'desc_count' => TreeRollup::make(Aggregate::Count)->descendantsOnly(),
                    'desc_min' => TreeRollup::make(Aggregate::Min)->sourceColumn('budget')->descendantsOnly(),
                    'desc_max' => TreeRollup::make(Aggregate::Max)->sourceColumn('budget')->descendantsOnly(),
                    'desc_avg' => TreeRollup::make(Aggregate::Avg)->sourceColumn('budget')->descendantsOnly(),
                ])
                ->rollupUsing(static fn ($nodes): array => collect($nodes)->mapWithKeys(static fn ($n): array => [
                    $n->id => ['custom_metric' => ['value' => 9999]],
                ])->all()),
        ];
    }
}

/** @internal */
final class HttpReparentableAdjacencyTable extends BaseHttpTreeTable
{
    public function configure(TableConfig $config): void
    {
        $config->allowBatchCellEditing(true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Account')->sortable()->searchable(),
            NumberColumn::make('budget', 'Budget')
                ->sortable()
                ->component(
                    EditableTextCell::make()->rules(['required', 'integer'])->saveUsing(function (TreeAccount $acc, mixed $val): ComponentInteractionResult {
                        $acc->forceFill(['budget' => (int) $val])->save();

                        return ComponentInteractionResult::updated($acc->fresh());
                    }),
                ),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->eager()
                ->orderColumn('sort_order')
                ->reparentable(true)
                ->allowUndo(true, 60, 'Undo account move')
                ->rollups([
                    'budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                ]),
        ];
    }
}

/** @internal */
final class HttpReparentableMaterializedPathTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->materializedPath('path', '/')
                ->eager()
                ->reparentable(true),
        ];
    }
}

/** @internal */
final class HttpReparentableNestedSetTable extends BaseHttpTreeTable
{
    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->nestedSet('_lft', '_rgt')
                ->eager()
                ->reparentable(true),
        ];
    }
}

/** @internal */
final class PureNsNode extends Model
{
    protected $table = 'pure_ns_nodes';

    protected $guarded = [];
}

/** @internal */
final class PureMpNode extends Model
{
    protected $table = 'pure_mp_nodes';

    protected $guarded = [];
}

/** @internal */
final class HttpPureNestedSetEagerTable extends AbstractTable
{
    public function query(): Builder
    {
        return PureNsNode::query()->select(['id', 'name', 'budget'])->where('tenant_id', 1);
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
                ->nestedSet('_lft', '_rgt')
                ->eager()
                ->rollups(['budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants()]),
        ];
    }
}

/** @internal */
final class HttpPureNestedSetLazyTable extends AbstractTable
{
    public function query(): Builder
    {
        return PureNsNode::query()->select(['id', 'name', 'budget'])->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name')->searchable(),
            NumberColumn::make('budget', 'Budget'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->nestedSet('_lft', '_rgt')
                ->lazy()
                ->orderColumn('sort_order')
                ->reparentable(true)
                ->rollups(['budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants()]),
        ];
    }
}

/** @internal */
final class HttpPureMaterializedPathEagerTable extends AbstractTable
{
    public function query(): Builder
    {
        return PureMpNode::query()->select(['id', 'name', 'budget'])->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name')->searchable(),
            NumberColumn::make('budget', 'Budget'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->materializedPath('path', '/')
                ->eager()
                ->rollups(['budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants()]),
        ];
    }
}

/** @internal */
final class HttpPureMaterializedPathLazyTable extends AbstractTable
{
    public function query(): Builder
    {
        return PureMpNode::query()->select(['id', 'name', 'budget'])->where('tenant_id', 1);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Name')->searchable(),
            NumberColumn::make('budget', 'Budget'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->materializedPath('path', '/')
                ->lazy()
                ->orderColumn('sort_order')
                ->reparentable(true)
                ->rollups(['budget' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants()]),
        ];
    }
}

/** @internal */
final class HttpCachedDualModeTreeTable extends BaseHttpTreeTable
{
    public function configure(TableConfig $config): void
    {
        $config->countStrategy(CountStrategy::Cached, cacheTtl: 60);
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All'),
            TableTab::make('eng', 'Engineering')->matchesValue('category', 'eng')->withCounts()->cacheCountsSeconds(60),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()
            ->authorize(true)
            ->fields([
                QuickCreateField::text('name')->required(),
            ])
            ->createUsing(static fn (array $data): TreeAccount => TreeAccount::create([
                'tenant_id' => 1,
                'parent_id' => null,
                'name' => (string) $data['name'],
                'category' => 'eng',
                'budget' => 15,
                'sort_order' => 99,
            ]));
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->lazy()->orderColumn('sort_order')->reparentable(true),
            TableView::make(),
        ];
    }
}

/** @internal */
final class HttpCachedVirtualizedDualModeTreeTable extends BaseHttpTreeTable
{
    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 10)->countStrategy(CountStrategy::Cached, cacheTtl: 60);
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()->default()->lazy()->orderColumn('sort_order'),
            TableView::make(),
        ];
    }
}
