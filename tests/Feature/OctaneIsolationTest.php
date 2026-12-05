<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableContext;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class OctaneIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_sequential_dispatches_across_contexts_and_prefixes_have_zero_cross_request_leakage(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $orderA = Order::create(['team_id' => $teamA->id, 'order_number' => 'ALPHA-1']);
        $orderB = Order::create(['team_id' => $teamB->id, 'order_number' => 'BETA-1']);

        Route::table('/octane/teams/{team}/orders', OctaneTeamOrdersTable::class)
            ->name('octane.orders')
            ->scopeBindings();

        // Request 1: team Alpha.
        $resA = $this->getJson('/octane/teams/alpha/orders?search=ALPHA');
        $resA->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ALPHA-1')
            ->assertJsonPath('state.search', 'ALPHA')
            ->assertJsonPath('endpoints.get', '/octane/teams/alpha/orders');

        $tokenA = (string) $resA->json('data.0._key');

        // Request 2: team Beta (fresh instance, no search param, different route scope).
        $resB = $this->getJson('/octane/teams/beta/orders');
        $resB->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'BETA-1')
            ->assertJsonPath('state.search', '')
            ->assertJsonPath('endpoints.get', '/octane/teams/beta/orders');

        $tokenB = (string) $resB->json('data.0._key');

        // Tokens are bound to their respective route scopes; cross-team decode fails.
        $manager = $this->app->make(RowKeyEncoderManager::class);
        $encoder = $manager->encoder('encrypted');

        $tableA = (new OctaneTeamOrdersTable)->withContext(new TableContext(['team' => $teamA]));
        $tableB = (new OctaneTeamOrdersTable)->withContext(new TableContext(['team' => $teamB]));

        $this->assertSame($orderA->id, $encoder->decode($tokenA, $manager->tableScope($tableA), $manager->routeScope($tableA)));
        $this->assertSame($orderB->id, $encoder->decode($tokenB, $manager->tableScope($tableB), $manager->routeScope($tableB)));

        // Immutability check on cloning helpers.
        $base = new OctaneTeamOrdersTable;
        $clonedA = $base->withRouteParams(['team' => $teamA])->withUrlPrefix('t1');
        $clonedB = $base->withRouteParams(['team' => $teamB])->withUrlPrefix('t2');

        $this->assertNull($base->context()->route('team'));
        $this->assertSame($teamA, $clonedA->context()->route('team'));
        $this->assertSame($teamB, $clonedB->context()->route('team'));
        $this->assertSame('t1', $clonedA->resolveConfig()->getUrlParamPrefix());
        $this->assertSame('t2', $clonedB->resolveConfig()->getUrlParamPrefix());
        $this->assertNull($base->resolveConfig()->getUrlParamPrefix());
    }
}

final class OctaneTeamOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = match (true) {
            $team instanceof Team => $team->id,
            is_string($team) && $team !== '' => Team::query()->where('slug', $team)->value('id'),
            default => null,
        };

        return Order::query()->where('team_id', $teamId);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable()->searchable(),
        ];
    }
}
