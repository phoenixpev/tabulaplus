<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Enums\Aggregate;
use Tabula\Enums\TreeLoadStrategy;
use Tabula\Enums\TreeSearchBehavior;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Search\SearchConfig;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;
use Tabula\Tree\TreeAssembler;
use Tabula\Tree\TreeCollectionResolver;
use Tabula\Tree\TreeQueryCompiler;
use Tabula\Tree\TreeRollup;
use Tabula\Views\Modes\TreeGridView;

final class TreeCollectionAndAssemblerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('unit_tree_items');
        Schema::create('unit_tree_items', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('path')->nullable();
            $table->unsignedInteger('_lft')->default(0);
            $table->unsignedInteger('_rgt')->default(0);
            $table->string('name');
            $table->integer('budget')->default(0);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function test_config_clamping_identifier_validation_and_table_config_precedence(): void
    {
        config()->set('tabula.tree.max_depth_limit', 12);
        config()->set('tabula.tree.max_eager_nodes_limit', 500);
        config()->set('tabula.tree.max_children_per_page', 100);

        $view = TreeGridView::make()
            ->maxDepth(99)
            ->maxEagerNodes(9999)
            ->childrenPerPage(999);

        $this->assertSame(12, $view->getEffectiveMaxDepth());
        $this->assertSame(500, $view->getEffectiveMaxEagerNodes());
        $this->assertSame(100, $view->getEffectiveChildrenPerPage());

        // Invalid identifiers must fail fast at definition time
        $invalidCases = [
            fn () => TreeGridView::make()->parentColumn('parent_id; DROP TABLE users'),
            fn () => TreeGridView::make()->materializedPath('1bad', '/'),
            fn () => TreeGridView::make()->nestedSet('lft-bad', '_rgt'),
            fn () => TreeGridView::make()->orderColumn('a b'),
            fn () => TreeGridView::make()->childrenRelation('children()'),
            fn () => TreeRollup::make(Aggregate::Sum)->sourceColumn('amount; --'),
        ];

        foreach ($invalidCases as $fn) {
            try {
                $fn();
                $this->fail('Expected InvalidArgumentException for unsafe identifier.');
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }

        // Empty materializedPath separator rejected
        $this->expectException(InvalidArgumentException::class);
        TreeGridView::make()->materializedPath('path', '');
    }

    public function test_table_config_tree_shorthand_and_explicit_view_modes_precedence(): void
    {
        $request = Request::create('/unit-tree', 'GET');

        // 1. Config-only TableConfig::tree() auto-registers as default 'tree' mode
        $configOnlyTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return UnitTreeItem::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->tree(static fn (TreeGridView $t) => $t->parentColumn('parent_id')->eager(500, 1));
            }

            public function columns(): array
            {
                return [TextColumn::make('name', 'Name')];
            }
        };

        $resolved = TableBuilder::resolve($configOnlyTable, $configOnlyTable->resolveConfig(), $request);
        $modes = $resolved->viewModes();
        $this->assertCount(1, $modes);
        $this->assertInstanceOf(TreeGridView::class, $modes[0]);
        $this->assertTrue($modes[0]->isDefault());
        $this->assertSame(TreeLoadStrategy::Eager, $modes[0]->getStrategy());

        // 2. Explicit TreeGridView in viewModes() overrides TableConfig::tree()
        $explicitWinsTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return UnitTreeItem::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->tree(TreeGridView::make()->maxDepth(2));
            }

            public function columns(): array
            {
                return [TextColumn::make('name', 'Name')];
            }

            public function viewModes(): array
            {
                return [TreeGridView::make()->default()->maxDepth(7)];
            }
        };

        $resolvedExplicit = TableBuilder::resolve($explicitWinsTable, $explicitWinsTable->resolveConfig(), $request);
        $this->assertCount(1, $resolvedExplicit->viewModes());
        /** @var TreeGridView $winner */
        $winner = $resolvedExplicit->viewModes()[0];
        $this->assertSame(7, $winner->getMaxDepth());
    }

    public function test_assembler_handles_all_three_storages_cycles_depth_caps_and_exact_post_order_rollups(): void
    {
        // Build 4-level tree + a corrupted cycle
        // Root 1 (own=10) -> Child 2 (own=20) -> Grand 3 (own=30) -> GreatGrand 4 (own=40)
        // Root 1 -> Child 5 (own=50)
        // Corrupted cycle: 100 <-> 101, self-cycle 102 -> 102
        $rows = collect([
            ['id' => 1, 'parent_id' => 0, 'path' => '/1/', '_lft' => 1, '_rgt' => 10, 'name' => 'Root A', 'budget' => 10],
            ['id' => 2, 'parent_id' => 1, 'path' => '/1/2/', '_lft' => 2, '_rgt' => 7, 'name' => 'Branch B', 'budget' => 20],
            ['id' => 3, 'parent_id' => 2, 'path' => '/1/2/3/', '_lft' => 3, '_rgt' => 6, 'name' => 'Sub C', 'budget' => 30],
            ['id' => 4, 'parent_id' => 3, 'path' => '/1/2/3/4/', '_lft' => 4, '_rgt' => 5, 'name' => 'Leaf D', 'budget' => 40],
            ['id' => 5, 'parent_id' => 1, 'path' => '/1/5/', '_lft' => 8, '_rgt' => 9, 'name' => 'Leaf E', 'budget' => 50],
            ['id' => 100, 'parent_id' => 101, 'path' => '/100/', '_lft' => 11, '_rgt' => 12, 'name' => 'Cycle X', 'budget' => 5],
            ['id' => 101, 'parent_id' => 100, 'path' => '/101/', '_lft' => 13, '_rgt' => 14, 'name' => 'Cycle Y', 'budget' => 5],
            ['id' => 102, 'parent_id' => 102, 'path' => '/102/', '_lft' => 15, '_rgt' => 16, 'name' => 'Self Loop', 'budget' => 5],
        ]);

        $dummyTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return UnitTreeItem::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('name', 'Name'),
                    NumberColumn::make('budget', 'Budget'),
                ];
            }
        };

        $context = new TableQueryContext(
            table: $dummyTable,
            config: $dummyTable->resolveConfig(),
            state: new TableQueryState(mode: 'tree'),
            request: Request::create('/unit', 'GET'),
            visibleColumns: $dummyTable->columns(),
            visibleFilters: [],
        );

        $rollups = [
            'budget' => TreeRollup::fromSummarizer(Sum::make('Sum Self'))->selfAndDescendants(),
            'desc_budget' => TreeRollup::make(Aggregate::Sum)->sourceColumn('budget')->descendantsOnly(),
            'desc_avg' => TreeRollup::fromSummarizer(Average::make('Avg Desc'))->sourceColumn('budget')->descendantsOnly(),
            'desc_count' => TreeRollup::fromSummarizer(Count::make('Desc Count'))->descendantsOnly(),
            'desc_min' => TreeRollup::fromSummarizer(Min::make('Min Desc'))->sourceColumn('budget')->descendantsOnly(),
            'desc_max' => TreeRollup::fromSummarizer(Max::make('Max Desc'))->sourceColumn('budget')->descendantsOnly(),
        ];

        $assembler = new TreeAssembler;

        // Adjacency List with rootValue(0), maxDepth(2), defaultExpandedDepth(1)
        $adjView = TreeGridView::make()
            ->parentColumn('parent_id')
            ->rootValue(0)
            ->maxDepth(2)
            ->defaultExpandedDepth(1)
            ->rollups($rollups);

        $adjRes = $assembler->assembleForest($rows, $adjView, $context, 'id', TreeLoadStrategy::Eager);
        $state = $adjRes['state'];

        // GreatGrand (id=4) is depth 3 > maxDepth(2), so excluded; Sub C (id=3) is depth 2 -> depth_capped=true!
        $orderedIds = $adjRes['rows']->pluck('id')->all();
        $this->assertSame([1, 2, 3, 5, 100, 101, 102], $orderedIds);

        $n1 = $state->getNode(1);
        $this->assertSame(0, $n1['depth']);
        $this->assertTrue($n1['expanded']); // 0 < defaultExpandedDepth(1)
        $this->assertTrue($n1['has_children']);
        $this->assertSame(2, $n1['children_count']);
        $this->assertNull($n1['parent_id']); // rootValue(0) normalized to null

        // Descendants of 1 visible inside maxDepth(2): id=2(20), id=3(30), id=5(50) => desc sum = 100, self+desc = 110
        $this->assertSame(110, $n1['rollups']['budget']['value']);
        $this->assertSame(100, $n1['rollups']['desc_budget']['value']);
        $this->assertEqualsWithDelta(33.333333, $n1['rollups']['desc_avg']['value'], 0.0001);
        $this->assertSame(3, $n1['rollups']['desc_count']['value']);
        $this->assertSame(20, $n1['rollups']['desc_min']['value']);
        $this->assertSame(50, $n1['rollups']['desc_max']['value']);

        $n3 = $state->getNode(3);
        $this->assertTrue($n3['depth_capped']);
        $this->assertFalse($n3['has_children']);
        $this->assertSame([], $n3['rollups']); // leaves omit rollups by default

        // MaterializedPath with full depth=5 and padded codes
        $cleanTree = $rows->take(5);
        $pathView = TreeGridView::make()->materializedPath('path', '/')->maxDepth(5)->rollups($rollups);
        $pathRes = $assembler->assembleForest($cleanTree, $pathView, $context, 'id', TreeLoadStrategy::Eager);
        $this->assertSame([1, 2, 3, 4, 5], $pathRes['rows']->pluck('id')->all());
        $this->assertSame(150, $pathRes['state']->getNode(1)['rollups']['budget']['value']);
        $this->assertSame(140, $pathRes['state']->getNode(1)['rollups']['desc_budget']['value']);
        $this->assertEqualsWithDelta(35, $pathRes['state']->getNode(1)['rollups']['desc_avg']['value'], 0.0001);

        // NestedSet
        $nestedView = TreeGridView::make()->nestedSet('_lft', '_rgt')->maxDepth(5)->rollups($rollups);
        $nestedRes = $assembler->assembleForest($cleanTree, $nestedView, $context, 'id', TreeLoadStrategy::Eager);
        $this->assertSame([1, 2, 3, 4, 5], $nestedRes['rows']->pluck('id')->all());
        $this->assertSame(150, $nestedRes['state']->getNode(1)['rollups']['budget']['value']);
        $this->assertSame(90, $nestedRes['state']->getNode(2)['rollups']['budget']['value']); // 20 + 30 + 40
    }

    public function test_collection_data_source_full_tree_parity_lazy_eager_search_rollups_and_children(): void
    {
        $items = [
            ['id' => 1, 'parent_id' => null, 'name' => 'Engineering', 'budget' => 100, 'sort_order' => 1],
            ['id' => 2, 'parent_id' => 1, 'name' => 'Platform', 'budget' => 200, 'sort_order' => 2],
            ['id' => 3, 'parent_id' => 1, 'name' => 'Product', 'budget' => 150, 'sort_order' => 1],
            ['id' => 4, 'parent_id' => 2, 'name' => 'Core Infra', 'budget' => 300, 'sort_order' => 1],
            ['id' => 5, 'parent_id' => null, 'name' => 'Finance', 'budget' => 80, 'sort_order' => 2],
            ['id' => 6, 'parent_id' => 5, 'name' => 'Payroll', 'budget' => 40, 'sort_order' => 1],
        ];

        $dataSource = CollectionDataSource::make($items);

        $makeTable = static fn (TreeGridView $tree): AbstractTable => new class($dataSource, $tree) extends AbstractTable
        {
            public function __construct(
                private readonly CollectionDataSource $ds,
                private readonly TreeGridView $treeView,
            ) {}

            public function query(): Builder
            {
                return UnitTreeItem::query();
            }

            public function dataSource(): ?DataSource
            {
                return $this->ds;
            }

            public function configure(TableConfig $config): void
            {
                $config->perPageOptions([1, 10])->defaultPerPage(1);
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['name']);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('name', 'Name')->sortable(),
                    NumberColumn::make('budget', 'Budget')->sortable(),
                ];
            }

            public function viewModes(): array
            {
                return [$this->treeView];
            }
        };

        $engine = new TableQueryEngine;
        $validator = app(TableRequestValidator::class);

        // 1. Lazy roots pagination + rollups across unloaded children
        $lazyTree = TreeGridView::make()
            ->default()
            ->lazy(childrenPerPage: 1)
            ->orderColumn('sort_order')
            ->rollups(['budget' => TreeRollup::fromSummarizer(Sum::make('Total Budget'))->selfAndDescendants()]);

        $tableLazy = $makeTable($lazyTree);
        $req1 = Request::create('/col-tree?page=1&per_page=1', 'GET');
        $state1 = $validator->validate($tableLazy, $tableLazy->resolveConfig(), $req1);
        $exec1 = $engine->execute($tableLazy, $tableLazy->resolveConfig(), $state1, $req1);

        $this->assertSame(1, $exec1->result->rows->count());
        $this->assertSame(2, $exec1->result->total); // 2 roots: Engineering, Finance
        $this->assertTrue($exec1->result->hasMore);
        $engNode = $exec1->treeState?->getNode(1);
        $this->assertSame(2, $engNode['children_count']);
        $this->assertSame(750, $engNode['rollups']['budget']['value']); // 100+200+150+300

        // Lazy childrenForParent ordered by sort_order ASC (Product before Platform) & paginated
        $context1 = $exec1->context;
        $collections = $dataSource->resolveTreeCollections($context1);
        $childrenRes = (new TreeCollectionResolver)->childrenForParent(
            tabScopedRows: $collections['tabScoped'],
            filteredRows: $collections['filtered'],
            parentId: 1,
            view: $lazyTree,
            context: $context1,
            rowKey: 'id',
            page: 1,
            perPage: 1,
            unfiltered: false,
            sortUsing: fn ($r, $c) => $dataSource->sortTreeCollection($r, $c),
        );
        $this->assertSame([3], $childrenRes['rows']->pluck('id')->all()); // Product (sort_order=1)
        $this->assertTrue($childrenRes['has_more']);
        $this->assertSame(1, $childrenRes['depth']);

        // 2. Eager RetainAncestors search for "Infra"
        $eagerTree = TreeGridView::make()
            ->default()
            ->eager(maxNodes: 3, defaultExpandedDepth: 0)
            ->orderColumn('sort_order')
            ->includeAncestorsOnMatch(true)
            ->rollupUsing(fn (Collection $nodes): array => [
                1 => ['budget' => ['value' => 999, 'formatted' => '$999']],
            ]);

        $tableEager = $makeTable($eagerTree);
        $reqSearch = Request::create('/col-tree?search=Infra', 'GET');
        $stateSearch = $validator->validate($tableEager, $tableEager->resolveConfig(), $reqSearch);
        $execSearch = $engine->execute($tableEager, $tableEager->resolveConfig(), $stateSearch, $reqSearch);

        $this->assertSame([1, 2, 4], $execSearch->result->rows->pluck('id')->all());
        $this->assertTrue($execSearch->treeState?->getNode(1)['is_ancestor_context']);
        $this->assertTrue($execSearch->treeState?->getNode(1)['expanded']);
        $this->assertSame(999, $execSearch->treeState?->getNode(1)['rollups']['budget']['value']);
        $this->assertTrue($execSearch->treeState?->getNode(4)['matched']);

        // 3. Eager BFS truncation when maxNodes=3 on 6-node tree
        $reqAll = Request::create('/col-tree', 'GET');
        $stateAll = $validator->validate($tableEager, $tableEager->resolveConfig(), $reqAll);
        $execAll = $engine->execute($tableEager, $tableEager->resolveConfig(), $stateAll, $reqAll);
        $this->assertCount(3, $execAll->result->rows);
        $this->assertTrue($execAll->treeState?->truncated);

        // 4. FlatMatches behavior on search
        $flatTree = TreeGridView::make()->default()->eager()->searchBehavior(TreeSearchBehavior::FlatMatches);
        $tableFlat = $makeTable($flatTree);
        $stateFlat = $validator->validate($tableFlat, $tableFlat->resolveConfig(), $reqSearch);
        $execFlat = $engine->execute($tableFlat, $tableFlat->resolveConfig(), $stateFlat, $reqSearch);
        $this->assertSame([4], $execFlat->result->rows->pluck('id')->all());
        $this->assertSame(0, $execFlat->treeState?->getNode(4)['depth']);
        $this->assertFalse($execFlat->treeState?->getNode(4)['has_children']);
    }

    public function test_tree_query_compiler_generates_dialect_safe_parameterized_sql_across_all_four_drivers(): void
    {
        $compiler = new TreeQueryCompiler;
        $grammar = DB::connection()->getQueryGrammar();

        // Driver-specific visited path anchor / append / cycle check predicates
        $this->assertSame("',' || CAST(s.\"id\" AS TEXT) || ','", $compiler->compileVisitedPathAnchor('sqlite', 's."id"'));
        $this->assertSame("INSTR(t.visited_path, ',' || CAST(c.\"id\" AS TEXT) || ',') = 0", $compiler->compileNotVisitedPredicate('sqlite', 't.visited_path', 'c."id"'));

        $this->assertSame("CAST(CONCAT(',', s.`id`, ',') AS CHAR(4000))", $compiler->compileVisitedPathAnchor('mysql', 's.`id`'));
        $this->assertSame("LOCATE(CONCAT(',', c.`id`, ','), t.visited_path) = 0", $compiler->compileNotVisitedPredicate('mysql', 't.visited_path', 'c.`id`'));

        $this->assertSame("CAST(CONCAT(',', s.`id`, ',') AS CHAR(4000))", $compiler->compileVisitedPathAnchor('mariadb', 's.`id`'));
        $this->assertSame("LOCATE(CONCAT(',', c.`id`, ','), t.visited_path) = 0", $compiler->compileNotVisitedPredicate('mariadb', 't.visited_path', 'c.`id`'));

        $this->assertSame("',' || CAST(s.\"id\" AS TEXT) || ','", $compiler->compileVisitedPathAnchor('pgsql', 's."id"'));
        $this->assertSame("STRPOS(t.visited_path, ',' || CAST(c.\"id\" AS TEXT) || ',') = 0", $compiler->compileNotVisitedPredicate('pgsql', 't.visited_path', 'c."id"'));

        // Verify parameterized SQL + binding counts on scoped CTE with JOIN & WHERE bindings
        $joined = UnitTreeItem::query()
            ->join('unit_tree_items as parents', 'parents.id', '=', 'unit_tree_items.parent_id')
            ->where('unit_tree_items.name', '=', 'Match')
            ->orderBy('unit_tree_items.sort_order', 'desc')
            ->limit(5);

        $scoped = $compiler->compileScopedNodesSubquery($joined, ['id', 'parent_id', 'budget']);
        $this->assertStringNotContainsString('ORDER BY', strtoupper($scoped['sql']));
        $this->assertStringNotContainsString('LIMIT', strtoupper($scoped['sql']));
        $this->assertSame(['Match'], $scoped['bindings']);

        foreach (['sqlite', 'mysql', 'mariadb', 'pgsql'] as $driver) {
            $upSql = $compiler->compileUpwardCteSql($driver, $grammar, $scoped['sql'], 'id', 'parent_id', 's."id" IN (?, ?)', 5);
            $this->assertStringContainsString('WITH RECURSIVE scoped_nodes AS', $upSql);
            // 1 binding from scoped + 2 in IN + 1 hops limit = 4 placeholders total
            $this->assertSame(4, substr_count($upSql, '?'));

            $rollupSql = $compiler->compileDownwardRollupCteSql($driver, $grammar, $scoped['sql'], 'id', 'parent_id', ['SUM(s."budget") AS "r0"'], 3, 5);
            $this->assertSame(5, substr_count($rollupSql, '?')); // 1 scoped + 3 root_ids + 1 depth bound
        }

        // Verify MaterializedPath ancestor prefix extraction across styles
        $this->assertSame(['/1', '/1/14'], $compiler->extractMaterializedPathAncestorPrefixes('/1/14/89', '/'));
        $this->assertSame(['/1', '/1/', '/1/14', '/1/14/'], $compiler->extractMaterializedPathAncestorPrefixes('/1/14/89/', '/'));
        $this->assertSame(['001', '001.014'], $compiler->extractMaterializedPathAncestorPrefixes('001.014.089', '.'));
    }
}

/**
 * @internal
 */
final class UnitTreeItem extends Model
{
    protected $table = 'unit_tree_items';

    protected $guarded = [];
}
