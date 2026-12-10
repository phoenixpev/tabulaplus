<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Security;

use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;
use Tabula\Security\PolicyResolver;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class PolicyResolverBreakGlassTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_fails_closed_when_neither_explicit_authorize_nor_use_policy_nor_gate_permits(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('internal_secret')->component(MaskedTextCell::make()->breakGlassReveal())];
            }
        };

        $req = Request::create('/orders');
        $req->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1]));
        $order = Order::create(['order_number' => 'ORD-1', 'internal_secret' => 'SECRET']);
        $col = TextColumn::make('internal_secret');
        $bg = BreakGlassRevealConfig::make();

        $this->assertFalse(PolicyResolver::authorizeBreakGlassRevealForSchema($bg, $table, $table->resolveConfig(), $req, $col));
        $this->assertFalse(PolicyResolver::authorizeBreakGlassReveal($bg, $table, $table->resolveConfig(), $req, $order, $col));

        // Even with usePolicy() enabled, missing revealMaskedValue method and missing Gate ability fails closed!
        $policyTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('internal_secret')->component(MaskedTextCell::make()->breakGlassReveal())];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(BreakGlassEmptyPolicy::class);
            }
        };

        $this->assertFalse(PolicyResolver::authorizeBreakGlassRevealForSchema($bg, $policyTable, $policyTable->resolveConfig(), $req, $col));
        $this->assertFalse(PolicyResolver::authorizeBreakGlassReveal($bg, $policyTable, $policyTable->resolveConfig(), $req, $order, $col));
    }

    public function test_supports_three_arg_policy_methods_two_arg_methods_before_hook_and_weakmap_memoization_by_column(): void
    {
        BreakGlassThreeParamPolicy::$calls = 0;

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('internal_secret')->component(MaskedTextCell::make()->breakGlassReveal())];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(BreakGlassThreeParamPolicy::class);
            }
        };

        $config = $table->resolveConfig();
        $bg = BreakGlassRevealConfig::make();
        $ssnCol = TextColumn::make('ssn');
        $tokenCol = TextColumn::make('api_token');
        $orderAllowed = Order::create(['order_number' => 'ORD-ALLOW', 'status' => 'open']);
        $orderBlocked = Order::create(['order_number' => 'ORD-DENY', 'status' => 'locked']);

        $req = Request::create('/orders');
        $req->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 10, 'super' => false, 'blocked' => false]));

        $this->assertTrue(PolicyResolver::authorizeBreakGlassRevealForSchema($bg, $table, $config, $req, $ssnCol));
        $this->assertTrue(PolicyResolver::authorizeBreakGlassReveal($bg, $table, $config, $req, $orderAllowed, $ssnCol));
        $this->assertSame(1, BreakGlassThreeParamPolicy::$calls);

        // Repeated check for SAME (req, orderAllowed, ssn) hits WeakMap memoization.
        $this->assertTrue(PolicyResolver::authorizeBreakGlassReveal($bg, $table, $config, $req, $orderAllowed, $ssnCol));
        $this->assertSame(1, BreakGlassThreeParamPolicy::$calls);

        // Different column key on SAME (req, orderAllowed) does NOT collide in memoization!
        $this->assertFalse(PolicyResolver::authorizeBreakGlassReveal($bg, $table, $config, $req, $orderAllowed, $tokenCol));
        $this->assertSame(2, BreakGlassThreeParamPolicy::$calls);

        // Locked row denied.
        $this->assertFalse(PolicyResolver::authorizeBreakGlassReveal($bg, $table, $config, $req, $orderBlocked, $ssnCol));
        $this->assertSame(3, BreakGlassThreeParamPolicy::$calls);

        // Policy::before() grants super admin and denies blocked users.
        $superReq = Request::create('/orders');
        $superReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 99, 'super' => true, 'blocked' => false]));
        $this->assertTrue(PolicyResolver::authorizeBreakGlassRevealForSchema($bg, $table, $config, $superReq, $tokenCol));
        $this->assertTrue(PolicyResolver::authorizeBreakGlassReveal($bg, $table, $config, $superReq, $orderBlocked, $tokenCol));

        $blockedReq = Request::create('/orders');
        $blockedReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 88, 'super' => false, 'blocked' => true]));
        $this->assertFalse(PolicyResolver::authorizeBreakGlassRevealForSchema($bg, $table, $config, $blockedReq, $ssnCol));
        $this->assertFalse(PolicyResolver::authorizeBreakGlassReveal($bg, $table, $config, $blockedReq, $orderAllowed, $ssnCol));

        // 2-param policy method ($user, $record)
        $twoParamTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(BreakGlassTwoParamPolicy::class);
            }
        };
        $this->assertTrue(PolicyResolver::authorizeBreakGlassReveal($bg, $twoParamTable, $twoParamTable->resolveConfig(), $req, $orderAllowed, $ssnCol));
        $this->assertFalse(PolicyResolver::authorizeBreakGlassReveal($bg, $twoParamTable, $twoParamTable->resolveConfig(), $req, $orderBlocked, $ssnCol));
    }

    public function test_supports_gate_abilities_with_use_policy(): void
    {
        Gate::define('revealMaskedValue', static function (?GenericUser $user, Order $record, string $columnKey): bool {
            return $user !== null && $record->status === 'open' && $columnKey === 'ssn';
        });

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy();
            }
        };

        $config = $table->resolveConfig();
        $bg = BreakGlassRevealConfig::make();
        $req = Request::create('/orders');
        $req->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 7]));

        $openOrder = Order::create(['order_number' => 'ORD-GATE-1', 'status' => 'open']);
        $closedOrder = Order::create(['order_number' => 'ORD-GATE-2', 'status' => 'closed']);

        $this->assertTrue(PolicyResolver::authorizeBreakGlassRevealForSchema($bg, $table, $config, $req, TextColumn::make('ssn')));
        $this->assertTrue(PolicyResolver::authorizeBreakGlassReveal($bg, $table, $config, $req, $openOrder, TextColumn::make('ssn')));
        $this->assertFalse(PolicyResolver::authorizeBreakGlassReveal($bg, $table, $config, $req, $openOrder, TextColumn::make('tax_id')));
        $this->assertFalse(PolicyResolver::authorizeBreakGlassReveal($bg, $table, $config, $req, $closedOrder, TextColumn::make('ssn')));
    }

    public function test_policy_before_does_not_bypass_missing_reveal_masked_value_method_and_falls_through_to_gate(): void
    {
        config()->set('tabula.security.break_glass.audit_store', 'array');
        config()->set('tabula.security.break_glass.rate_limit.driver', 'array');

        BreakGlassBeforeBoolWithoutMethodPolicy::$beforeAbilities = [];
        BreakGlassBeforeResponseWithoutMethodPolicy::$beforeAbilities = [];

        $boolTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('ssn')
                        ->attribute('internal_secret')
                        ->component(MaskedTextCell::make()->breakGlassReveal()),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(BreakGlassBeforeBoolWithoutMethodPolicy::class);
            }
        };

        $responseTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('ssn')
                        ->attribute('internal_secret')
                        ->component(MaskedTextCell::make()->breakGlassReveal()),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(BreakGlassBeforeResponseWithoutMethodPolicy::class);
            }
        };

        $order = Order::create([
            'order_number' => 'ORD-BEFORE-1',
            'status' => 'open',
            'internal_secret' => 'SECRET-BEFORE-9999',
        ]);
        $deniedOrder = Order::create([
            'order_number' => 'ORD-BEFORE-2',
            'status' => 'locked',
            'internal_secret' => 'SECRET-LOCKED-0000',
        ]);

        $user = new GenericUser(['id' => 501]);
        $req = Request::create('/orders');
        $req->setUserResolver(static fn (): GenericUser => $user);
        $col = TextColumn::make('ssn');
        $bg = BreakGlassRevealConfig::make();

        // 1. Unit: Policy::before() returning true or AccessResponse::allow() MUST NOT run when revealMaskedValue() is absent; fails closed.
        $this->assertFalse(PolicyResolver::authorizeBreakGlassRevealForSchema($bg, $boolTable, $boolTable->resolveConfig(), $req, $col));
        $this->assertFalse(PolicyResolver::authorizeBreakGlassReveal($bg, $boolTable, $boolTable->resolveConfig(), $req, $order, $col));
        $this->assertSame([], BreakGlassBeforeBoolWithoutMethodPolicy::$beforeAbilities);

        $this->assertFalse(PolicyResolver::authorizeBreakGlassRevealForSchema($bg, $responseTable, $responseTable->resolveConfig(), $req, $col));
        $this->assertFalse(PolicyResolver::authorizeBreakGlassReveal($bg, $responseTable, $responseTable->resolveConfig(), $req, $order, $col));
        $this->assertSame([], BreakGlassBeforeResponseWithoutMethodPolicy::$beforeAbilities);

        // 2. HTTP: GET schema capability is false, endpoints.reveal is null, POST /reveal is 403 unauthorized, and before() never runs for revealMaskedValue.
        Route::table('/bg-before-missing', $boolTable::class)->name('bg.before.missing');

        $indexRes = $this->actingAs($user)->getJson('/bg-before-missing');
        $indexRes->assertOk()
            ->assertJsonPath('schema.capabilities.break_glass_reveal', false)
            ->assertJsonPath('endpoints.reveal', null);

        $rowKey = $indexRes->json('data.0._key');
        $this->actingAs($user)->postJson('/bg-before-missing/reveal', [
            'row_key' => $rowKey,
            'column' => 'ssn',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Policy before() must not grant missing revealMaskedValue.',
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        $this->assertNotContains('revealMaskedValue', BreakGlassBeforeBoolWithoutMethodPolicy::$beforeAbilities);

        // 3. With Gate::define('revealMaskedValue', ...) registered, before() is still skipped and Gate decides access.
        BreakGlassBeforeBoolWithoutMethodPolicy::$beforeAbilities = [];
        Gate::define('revealMaskedValue', static function (?GenericUser $authUser, Order $record, string $columnKey): bool {
            return $authUser !== null && $record->status === 'open' && $columnKey === 'ssn';
        });

        $unitGateReq = Request::create('/orders');
        $unitGateReq->setUserResolver(static fn (): GenericUser => $user);

        $this->assertTrue(PolicyResolver::authorizeBreakGlassRevealForSchema($bg, $boolTable, $boolTable->resolveConfig(), $unitGateReq, $col));
        $this->assertTrue(PolicyResolver::authorizeBreakGlassReveal($bg, $boolTable, $boolTable->resolveConfig(), $unitGateReq, $order, $col));
        $this->assertFalse(PolicyResolver::authorizeBreakGlassReveal($bg, $boolTable, $boolTable->resolveConfig(), $unitGateReq, $deniedOrder, $col));
        $this->assertFalse(PolicyResolver::authorizeBreakGlassReveal($bg, $boolTable, $boolTable->resolveConfig(), $unitGateReq, $order, TextColumn::make('other')));
        $this->assertSame([], BreakGlassBeforeBoolWithoutMethodPolicy::$beforeAbilities);

        $gateIndexRes = $this->actingAs($user)->getJson('/bg-before-missing');
        $gateIndexRes->assertOk()
            ->assertJsonPath('schema.capabilities.break_glass_reveal', true)
            ->assertJsonPath('endpoints.reveal', '/bg-before-missing/reveal');

        $rows = $gateIndexRes->json('data');
        $openKey = $rows[0]['cells']['order_number'] === 'ORD-BEFORE-1' ? $rows[0]['_key'] : $rows[1]['_key'];
        $lockedKey = $rows[0]['cells']['order_number'] === 'ORD-BEFORE-2' ? $rows[0]['_key'] : $rows[1]['_key'];

        $this->actingAs($user)->postJson('/bg-before-missing/reveal', [
            'row_key' => $openKey,
            'column' => 'ssn',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Gate grants open row when policy omits revealMaskedValue.',
        ])->assertOk()->assertJsonPath('value', 'SECRET-BEFORE-9999');

        $this->actingAs($user)->postJson('/bg-before-missing/reveal', [
            'row_key' => $lockedKey,
            'column' => 'ssn',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Gate denies locked row despite policy before() returning true.',
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        $this->assertNotContains('revealMaskedValue', BreakGlassBeforeBoolWithoutMethodPolicy::$beforeAbilities);
    }
}

final class BreakGlassEmptyPolicy
{
    public function viewAny(): bool
    {
        return true;
    }
}

final class BreakGlassThreeParamPolicy
{
    public static int $calls = 0;

    public function viewAny(): bool
    {
        return true;
    }

    public function before(GenericUser $user, string $ability): ?bool
    {
        if (($user->super ?? false) === true) {
            return true;
        }

        if (($user->blocked ?? false) === true) {
            return false;
        }

        return null;
    }

    public function revealMaskedValue(GenericUser $user, Order $order, string $columnKey): AccessResponse|bool
    {
        self::$calls++;

        if ($order->status === 'locked') {
            return AccessResponse::deny('Locked row');
        }

        return $columnKey === 'ssn';
    }
}

final class BreakGlassTwoParamPolicy
{
    public function viewAny(): bool
    {
        return true;
    }

    public function revealMaskedValue(GenericUser $user, Order $order): bool
    {
        return $order->status === 'open';
    }
}

final class BreakGlassBeforeBoolWithoutMethodPolicy
{
    /** @var list<string> */
    public static array $beforeAbilities = [];

    public function before(GenericUser $user, string $ability): bool
    {
        self::$beforeAbilities[] = $ability;

        return true;
    }
}

final class BreakGlassBeforeResponseWithoutMethodPolicy
{
    /** @var list<string> */
    public static array $beforeAbilities = [];

    public function before(GenericUser $user, string $ability): AccessResponse
    {
        self::$beforeAbilities[] = $ability;

        return AccessResponse::allow();
    }
}
