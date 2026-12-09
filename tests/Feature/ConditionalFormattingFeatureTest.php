<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\Column;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\FormattingMergeStrategy;
use Tabula\Enums\FormattingPrecedence;
use Tabula\Formatting\ConditionalFormattingRule;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\PresetView;
use Tabula\Views\SavedViewData;

final class ConditionalFormattingFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CfDriftOrdersTable::$version = 1;
        TestSchema::migrate();

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_user_states_table.php.stub',
            'create_tabula_shareable_snapshots_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }
    }

    protected function tearDown(): void
    {
        CfDriftOrdersTable::$version = 1;

        parent::tearDown();
    }

    public function test_disabled_by_default_zero_schema_bloat_and_rejects_writes_with_403(): void
    {
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);

        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 1000]);

        Route::table('/cf-disabled', CfDisabledOrdersTable::class)->name('cf.disabled');

        $user = $this->makeUser(1);
        $res = $this->actingAs($user)->getJson('/cf-disabled')->assertOk();

        $res->assertJsonPath('schema.capabilities.conditional_formatting', false)
            ->assertJsonPath('schema.conditional_formatting', null);
        $this->assertArrayNotHasKey('formatting_rules', $res->json('dynamic.preferences'));

        $rule = ConditionalFormattingRule::row('r1', 'High')
            ->when('amount_cents', '>', 500)
            ->tone('danger')
            ->toArray();

        $this->actingAs($user)->postJson('/cf-disabled/set', [
            'operation' => 'save_preferences',
            'columns' => ['visible' => ['order_number'], 'order' => ['order_number']],
            'formatting_rules' => [$rule],
        ])->assertStatus(403);

        $this->actingAs($user)->postJson('/cf-disabled/set', [
            'operation' => 'save_view',
            'name' => 'Test View',
            'state' => [
                'formatting_rules' => [$rule],
            ],
        ])->assertStatus(403);

        // SavedViewData::sanitizeState strips formatting_rules when disabled
        $config = TableConfig::make();
        $sanitized = SavedViewData::sanitizeState(
            ['search' => 'ORD', 'formatting_rules' => [$rule]],
            $config,
            [TextColumn::make('order_number')],
            [],
        );
        $this->assertSame(['search' => 'ORD'], $sanitized);
    }

    public function test_zero_extra_sql_queries_when_enabled_with_ten_active_rules(): void
    {
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);

        Order::create(['order_number' => 'ORD-10', 'status' => 'pending', 'amount_cents' => 15000]);
        Order::create(['order_number' => 'ORD-20', 'status' => 'completed', 'amount_cents' => 5000]);

        Route::table('/cf-enabled', CfEnabledOrdersTable::class)->name('cf.enabled');
        $admin = $this->makeUser(10, role: 'admin', canFormat: true);

        // Measure query count with 0 rules
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->getJson('/cf-enabled')->assertOk();
        $baselineQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Save 10 active formatting rules into preferences
        $rules = [];

        for ($i = 0; $i < 10; $i++) {
            $rules[] = ConditionalFormattingRule::row("r_{$i}", "Rule {$i}")
                ->when('amount_cents', '>', $i * 10)
                ->tone('warning')
                ->priority($i)
                ->toArray();
        }

        $this->actingAs($admin)->postJson('/cf-enabled/set', [
            'operation' => 'save_preferences',
            'columns' => ['visible' => ['order_number', 'status', 'amount_cents'], 'order' => ['order_number', 'status', 'amount_cents']],
            'formatting_rules' => $rules,
        ])->assertOk()->assertJsonCount(10, 'formatting_rules');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $hydrated = $this->actingAs($admin)->getJson('/cf-enabled')->assertOk();
        $withRulesQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $hydrated->assertJsonCount(10, 'dynamic.preferences.formatting_rules');
        $this->assertSame($baselineQueries, $withRulesQueries);
    }

    public function test_masked_column_oracle_attack_defense_across_endpoints_and_tampered_storage(): void
    {
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);

        Order::create([
            'order_number' => 'ORD-SEC',
            'status' => 'pending',
            'amount_cents' => 1000,
            'internal_secret' => '4111-1111-1111',
        ]);

        Route::table('/cf-enabled', CfEnabledOrdersTable::class)->name('cf.enabled.sec');
        $admin = $this->makeUser(20, role: 'admin', canFormat: true);

        $schemaRes = $this->actingAs($admin)->getJson('/cf-enabled')->assertOk();
        $fieldKeys = array_column($schemaRes->json('schema.conditional_formatting.fields'), 'key');
        $this->assertContains('order_number', $fieldKeys);
        $this->assertNotContains('ssn', $fieldKeys);
        $this->assertNotContains('secret_alias', $fieldKeys);

        $oraclePayloads = [
            'target_column' => [
                ConditionalFormattingRule::cell('o1', 'Target SSN', 'ssn')
                    ->when('status', '=', 'pending')
                    ->tone('danger')
                    ->toArray(),
            ],
            'condition.field' => [
                ConditionalFormattingRule::row('o2', 'Field SSN')
                    ->when('ssn', 'starts_with', '4111')
                    ->tone('danger')
                    ->toArray(),
            ],
            'condition.compare_column' => [
                ConditionalFormattingRule::row('o3', 'Compare SSN')
                    ->whenColumn('order_number', '=', 'ssn')
                    ->tone('danger')
                    ->toArray(),
            ],
            'aliased_masked_attribute' => [
                ConditionalFormattingRule::row('o4', 'Alias SSN')
                    ->when('secret_alias', 'contains', '4111')
                    ->tone('danger')
                    ->toArray(),
            ],
        ];

        // Create an editable view first for update_view checks
        $viewRes = $this->actingAs($admin)->postJson('/cf-enabled/set', [
            'operation' => 'save_view',
            'name' => 'Base View',
            'state' => ['search' => ''],
        ])->assertStatus(201);
        $viewId = (string) $viewRes->json('view.id');

        foreach ($oraclePayloads as $case => $rules) {
            $this->actingAs($admin)->postJson('/cf-enabled/set', [
                'operation' => 'save_preferences',
                'columns' => ['visible' => ['order_number'], 'order' => ['order_number']],
                'formatting_rules' => $rules,
            ])->assertStatus(422);

            $this->actingAs($admin)->postJson('/cf-enabled/set', [
                'operation' => 'save_view',
                'name' => "Oracle {$case}",
                'state' => ['formatting_rules' => $rules],
            ])->assertStatus(422);

            $this->actingAs($admin)->postJson('/cf-enabled/set', [
                'operation' => 'update_view',
                'view_id' => $viewId,
                'state' => ['formatting_rules' => $rules],
            ])->assertStatus(422);

            $this->actingAs($admin)->postJson('/cf-enabled/set', [
                'operation' => 'create_snapshot',
                'state' => ['formatting_rules' => $rules],
            ])->assertStatus(422);
        }

        // Tampered DB JSON containing MaskedTextCell rule is pruned silently on read.
        $safeRule = ConditionalFormattingRule::row('safe_r', 'Safe Rule')
            ->when('status', '=', 'pending')
            ->tone('info')
            ->toArray();

        DB::table('tabula_user_preferences')->insert([
            'id' => (string) Str::ulid(),
            'table_name' => 'cf_enabled_orders',
            'owner_type' => GenericUser::class,
            'owner_id' => '20',
            'tenant_scope' => null,
            'schema_version' => 1,
            'preferences' => json_encode([
                'visible' => ['order_number', 'status'],
                'order' => ['order_number', 'status'],
                'pinned' => ['left' => [], 'right' => []],
                'widths' => [],
                'formatting_rules' => [$oraclePayloads['condition.field'][0], $safeRule],
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('tabula_saved_views')->where('id', $viewId)->update([
            'state' => json_encode([
                'formatting_rules' => [$oraclePayloads['condition.compare_column'][0], $safeRule],
            ], JSON_THROW_ON_ERROR),
        ]);

        $readBack = $this->actingAs($admin)->getJson('/cf-enabled')->assertOk();
        $prefRules = $readBack->json('dynamic.preferences.formatting_rules');
        $this->assertCount(1, $prefRules);
        $this->assertSame('safe_r', $prefRules[0]['id']);

        $views = $readBack->json('dynamic.views');
        $savedView = collect($views)->firstWhere('id', $viewId);
        $this->assertCount(1, $savedView['state']['formatting_rules']);
        $this->assertSame('safe_r', $savedView['state']['formatting_rules'][0]['id']);
    }

    public function test_css_injection_prototype_pollution_and_partial_save_reset_preferences(): void
    {
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);

        Route::table('/cf-enabled', CfEnabledOrdersTable::class)->name('cf.enabled.sec2');
        $admin = $this->makeUser(25, role: 'admin', canFormat: true);

        // CSS injection attempts fail 422
        $badRule = ConditionalFormattingRule::row('css_bad', 'Bad')
            ->when('status', '=', 'pending')
            ->tone('danger')
            ->toArray();
        $badRule['style']['tone'] = 'danger; background:url(javascript:alert(1))';

        $this->actingAs($admin)->postJson('/cf-enabled/set', [
            'operation' => 'save_preferences',
            'columns' => ['visible' => ['order_number'], 'order' => ['order_number']],
            'formatting_rules' => [$badRule],
        ])->assertStatus(422)->assertJsonValidationErrors(['formatting_rules.0.style.tone']);

        // Raw JSON prototype pollution fails 422
        $rawProto = json_encode([
            'operation' => 'save_preferences',
            'columns' => ['visible' => ['order_number'], 'order' => ['order_number']],
            'formatting_rules' => [
                array_merge(
                    ConditionalFormattingRule::row('proto', 'Proto')->when('status', '=', 'pending')->tone('danger')->toArray(),
                    ['__proto__' => ['polluted' => true]],
                ),
            ],
        ], JSON_THROW_ON_ERROR);

        $this->actingAs($admin)->call(
            'POST',
            '/cf-enabled/set',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            $rawProto,
        )->assertStatus(422);

        // Save valid rule, then partial save_preferences without formatting_rules preserves stored rules!
        $validRule = ConditionalFormattingRule::row('keep_me', 'Keep')
            ->when('status', '=', 'pending')
            ->tone('warning')
            ->toArray();

        $this->actingAs($admin)->postJson('/cf-enabled/set', [
            'operation' => 'save_preferences',
            'columns' => ['visible' => ['order_number'], 'order' => ['order_number']],
            'formatting_rules' => [$validRule],
        ])->assertOk()->assertJsonCount(1, 'formatting_rules');

        $partialRes = $this->actingAs($admin)->postJson('/cf-enabled/set', [
            'operation' => 'save_preferences',
            'columns' => ['visible' => ['order_number', 'status'], 'order' => ['order_number', 'status']],
            'density' => 'compact',
        ])->assertOk();
        $partialRes->assertJsonCount(1, 'formatting_rules')
            ->assertJsonPath('formatting_rules.0.id', 'keep_me');

        // reset_preferences clears formatting_rules to []
        $this->actingAs($admin)->postJson('/cf-enabled/set', [
            'operation' => 'reset_preferences',
        ])->assertOk()->assertJsonPath('formatting_rules', []);
    }

    public function test_schema_drift_column_visibility_and_migration_upgrade_rules(): void
    {
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);
        config()->set('tabula.preferences.allow_shared_views', true);

        Order::create([
            'order_number' => 'DRIFT-1',
            'status' => 'pending',
            'amount_cents' => 2500,
            'metadata' => ['legacy_code' => 'LEG', 'tier' => 'gold'],
        ]);

        Route::table('/cf-drift', CfDriftOrdersTable::class)->name('cf.drift');
        $admin = $this->makeUser(30, role: 'admin', canFormat: true);
        $viewer = $this->makeUser(31, role: 'viewer', canFormat: false);

        // Under v1, save preferences referencing legacy_code -> remapped to new_code on v2
        // AND create shared view containing rule on legacy_code (remapped) + admin_margin (hidden for non-admin) + deleted_col (pruned)
        $remapRule = ConditionalFormattingRule::cell('r_remap', 'Legacy Cell', 'legacy_code')
            ->when('legacy_code', '=', 'LEG')
            ->andWhenColumn('legacy_code', '!=', 'order_number')
            ->tone('info')
            ->toArray();

        $adminOnlyRule = ConditionalFormattingRule::row('r_admin_col', 'Admin Margin')
            ->when('admin_margin', '>', 10)
            ->tone('success')
            ->toArray();

        $deletedRule = ConditionalFormattingRule::row('r_deleted', 'Soon Gone')
            ->when('soon_deleted', '=', 'x')
            ->tone('danger')
            ->toArray();

        $this->actingAs($admin)->postJson('/cf-drift/set', [
            'operation' => 'save_preferences',
            'columns' => ['visible' => ['order_number', 'legacy_code'], 'order' => ['order_number', 'legacy_code']],
            'formatting_rules' => [$remapRule],
        ])->assertOk();

        $viewRes = $this->actingAs($admin)->postJson('/cf-drift/set', [
            'operation' => 'save_view',
            'name' => 'Shared Drift View',
            'is_shared' => true,
            'state' => [
                'formatting_rules' => [$remapRule, $adminOnlyRule, $deletedRule],
            ],
        ])->assertStatus(201);
        $viewId = (string) $viewRes->json('view.id');

        // Bump schemaVersion 1 -> 2 (legacy_code -> new_code; soon_deleted removed)
        CfDriftOrdersTable::$version = 2;

        $adminRead = $this->actingAs($admin)->getJson('/cf-drift')->assertOk();
        $prefRules = $adminRead->json('dynamic.preferences.formatting_rules');
        $this->assertCount(1, $prefRules);
        $this->assertSame('new_code', $prefRules[0]['target_column']);
        $this->assertSame('new_code', $prefRules[0]['condition']['rules'][0]['field']);
        $this->assertSame('new_code', $prefRules[0]['condition']['rules'][1]['field']);

        $adminView = collect($adminRead->json('dynamic.views'))->firstWhere('id', $viewId);
        $adminRuleIds = array_column($adminView['state']['formatting_rules'], 'id');
        $this->assertSame(['r_remap', 'r_admin_col'], $adminRuleIds);

        // Non-admin viewer sees same shared view: admin_margin rule is pruned automatically!
        $viewerRead = $this->actingAs($viewer)->getJson('/cf-drift')->assertOk();
        $viewerView = collect($viewerRead->json('dynamic.views'))->firstWhere('id', $viewId);
        $viewerRuleIds = array_column($viewerView['state']['formatting_rules'], 'id');
        $this->assertSame(['r_remap'], $viewerRuleIds);
    }

    public function test_locked_view_preset_view_authorization_tenancy_and_public_embed(): void
    {
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);
        config()->set('tabula.preferences.allow_shared_views', true);

        $tenant = 'tenant_a';
        config()->set('tabula.preferences.drivers.database.scope_resolver', static function () use (&$tenant): string {
            return $tenant;
        });

        Order::create(['order_number' => 'ORD-L1', 'status' => 'pending', 'amount_cents' => 20000]);

        Route::table('/cf-enabled', CfEnabledOrdersTable::class)->name('cf.enabled.auth');

        $admin = $this->makeUser(40, role: 'admin', canFormat: true);
        $editor = $this->makeUser(41, role: 'editor', canFormat: true);
        $readonlyUser = $this->makeUser(42, role: 'viewer', canFormat: false);

        // Schema cache varies by canManageConditionalFormatting
        $adminData = $this->actingAs($admin)->getJson('/cf-enabled')->assertOk();
        $adminData->assertJsonPath('schema.conditional_formatting.can_manage', true);

        $roData = $this->actingAs($readonlyUser)->getJson('/cf-enabled')->assertOk();
        $roData->assertJsonPath('schema.conditional_formatting.can_manage', false);

        // PresetView formatting rules are exposed in dynamic.views and immutable (403 on update)
        $presetView = collect($roData->json('dynamic.views'))->firstWhere('id', 'preset:high_value');
        $this->assertNotNull($presetView);
        $this->assertCount(1, $presetView['state']['formatting_rules']);
        $this->assertSame('preset_rule_1', $presetView['state']['formatting_rules'][0]['id']);

        $this->actingAs($admin)->postJson('/cf-enabled/set', [
            'operation' => 'update_view',
            'view_id' => 'preset:high_value',
            'state' => ['formatting_rules' => []],
        ])->assertStatus(403);

        // Unauthorized user (can_manage = false) gets 403 on rule writes, and duplicate_view strips formatting_rules
        $this->actingAs($readonlyUser)->postJson('/cf-enabled/set', [
            'operation' => 'save_preferences',
            'columns' => ['visible' => ['order_number'], 'order' => ['order_number']],
            'formatting_rules' => [],
        ])->assertStatus(403);

        $roDup = $this->actingAs($readonlyUser)->postJson('/cf-enabled/set', [
            'operation' => 'duplicate_view',
            'view_id' => 'preset:high_value',
            'name' => 'RO Copy',
        ])->assertStatus(201);
        $this->assertArrayNotHasKey('formatting_rules', $roDup->json('view.state'));

        // Authorized user duplicating PresetView copies sanitized formatting_rules
        $editorDup = $this->actingAs($editor)->postJson('/cf-enabled/set', [
            'operation' => 'duplicate_view',
            'view_id' => 'preset:high_value',
            'name' => 'Editor Copy',
        ])->assertStatus(201);
        $this->assertCount(1, $editorDup->json('view.state.formatting_rules'));

        // Admin creates a locked team view with formatting rules
        $lockedRes = $this->actingAs($admin)->postJson('/cf-enabled/set', [
            'operation' => 'save_view',
            'name' => 'Locked Formatting View',
            'is_shared' => true,
            'is_locked' => true,
            'state' => [
                'formatting_rules' => [
                    ConditionalFormattingRule::row('locked_r', 'Locked')->when('status', '=', 'pending')->tone('danger')->toArray(),
                ],
            ],
        ])->assertStatus(201);
        $lockedId = (string) $lockedRes->json('view.id');

        // Non-owner cannot update locked view (403)
        $this->actingAs($editor)->postJson('/cf-enabled/set', [
            'operation' => 'update_view',
            'view_id' => $lockedId,
            'state' => ['formatting_rules' => []],
        ])->assertStatus(403);

        // Unauthorized user updating their OWN view cannot modify formatting_rules (403), but CAN update search while preserving existing rules
        $ownByEditor = $this->actingAs($readonlyUser)->postJson('/cf-enabled/set', [
            'operation' => 'save_view',
            'name' => 'RO Personal',
            'state' => ['search' => 'initial'],
        ])->assertStatus(201);
        $roViewId = (string) $ownByEditor->json('view.id');

        $this->actingAs($readonlyUser)->postJson('/cf-enabled/set', [
            'operation' => 'update_view',
            'view_id' => $roViewId,
            'state' => [
                'search' => 'updated',
                'formatting_rules' => [
                    ConditionalFormattingRule::row('sneak', 'Sneak')->when('status', '=', 'pending')->tone('danger')->toArray(),
                ],
            ],
        ])->assertStatus(403);

        $this->actingAs($readonlyUser)->postJson('/cf-enabled/set', [
            'operation' => 'update_view',
            'view_id' => $roViewId,
            'state' => [
                'search' => 'updated',
                'formatting_rules' => [],
            ],
        ])->assertOk();

        // Cross-tenant isolation: tenant_b cannot see tenant_a's views or preferences
        $tenant = 'tenant_b';
        $tenantBData = $this->actingAs($admin)->getJson('/cf-enabled')->assertOk();
        $tenantBViewIds = array_column($tenantBData->json('dynamic.views'), 'id');
        $this->assertNotContains($lockedId, $tenantBViewIds);

        // Public embed strips conditional_formatting schema, capability, and preferences.formatting_rules
        $signedEmbedUrl = URL::signedRoute('cf.enabled.auth.embed');
        $embedRes = $this->getJson($signedEmbedUrl)->assertOk();
        $embedRes->assertJsonPath('schema.capabilities.conditional_formatting', false)
            ->assertJsonPath('schema.conditional_formatting', null);
        $this->assertArrayNotHasKey('formatting_rules', $embedRes->json('dynamic.preferences'));
    }

    public function test_session_driver_and_shareable_snapshot_preserve_valid_formatting_rules(): void
    {
        config()->set('tabula.preferences.driver', 'session');
        config()->set('tabula.snapshots.driver', 'database');

        Order::create(['order_number' => 'ORD-S1', 'status' => 'pending', 'amount_cents' => 8000]);

        Route::table('/cf-session', CfEnabledOrdersTable::class)->name('cf.session');
        $admin = $this->makeUser(50, role: 'admin', canFormat: true);

        $sessionRule = ConditionalFormattingRule::row('sess_1', 'Session Rule')
            ->when('status', '=', 'pending')
            ->palette('sky')
            ->emphasis('tinted')
            ->toArray();

        $this->actingAs($admin)->postJson('/cf-session/set', [
            'operation' => 'save_preferences',
            'columns' => ['visible' => ['order_number', 'status'], 'order' => ['order_number', 'status']],
            'formatting_rules' => [$sessionRule],
        ])->assertOk()->assertJsonPath('formatting_rules.0.id', 'sess_1');

        $readSession = $this->actingAs($admin)->getJson('/cf-session')->assertOk();
        $readSession->assertJsonCount(1, 'dynamic.preferences.formatting_rules')
            ->assertJsonPath('dynamic.preferences.formatting_rules.0.id', 'sess_1');

        // Valid snapshot retains sanitized formatting_rules in database store
        $snapRes = $this->actingAs($admin)->postJson('/cf-session/set', [
            'operation' => 'create_snapshot',
            'state' => [
                'search' => 'ORD-S1',
                'formatting_rules' => [$sessionRule],
            ],
        ])->assertStatus(201);

        $snapshotId = (string) $snapRes->json('snapshot_id');
        $snapshotRow = DB::table('tabula_shareable_snapshots')->where('id', $snapshotId)->first();
        $this->assertNotNull($snapshotRow);
        $decodedState = json_decode((string) $snapshotRow->state, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $decodedState['formatting_rules']);
        $this->assertSame('sess_1', $decodedState['formatting_rules'][0]['id']);

        // Resolving snapshot via ?snapshot= succeeds cleanly
        $this->actingAs($admin)->getJson("/cf-session?snapshot={$snapshotId}")
            ->assertOk()
            ->assertJsonPath('state.search', 'ORD-S1');

        $this->actingAs($admin)->postJson('/cf-session/set', [
            'operation' => 'reset_preferences',
        ])->assertOk()->assertJsonPath('formatting_rules', []);
    }

    private function makeUser(int $id, string $role = 'viewer', bool $canFormat = false): GenericUser
    {
        return new GenericUser([
            'id' => $id,
            'name' => "User {$id}",
            'role' => $role,
            'can_format' => $canFormat,
        ]);
    }
}

final class CfDisabledOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'cf_disabled_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            BadgeColumn::make('status'),
            MoneyColumn::make('amount_cents'),
        ];
    }
}

final class CfEnabledOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'cf_enabled_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            BadgeColumn::make('status')->colors(['pending' => 'warning', 'completed' => 'success']),
            MoneyColumn::make('amount_cents')->currency('USD'),
            Column::make('ssn')->attribute('internal_secret')->component(MaskedTextCell::make()),
            TextColumn::make('secret_alias')->attribute('internal_secret'),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('high_value', 'High Value')
                ->formattingRules([
                    ConditionalFormattingRule::row('preset_rule_1', 'Over $100')
                        ->when('amount_cents', '>=', 100)
                        ->tone('warning'),
                ]),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowSavedViews(true, allowShared: true)
            ->shareableSnapshots(true)
            ->publicEmbed(true)
            ->manageLockedViews(static fn (Request $req): bool => ($req->user()?->role ?? null) === 'admin')
            ->allowConditionalFormatting(
                enabled: true,
                maxRules: 20,
                precedence: FormattingPrecedence::PhpWins,
                mergeStrategy: FormattingMergeStrategy::FirstMatch,
                authorize: static fn (Request $req): bool => (bool) ($req->user()?->can_format ?? false),
            );
    }
}

final class CfDriftOrdersTable extends AbstractTable
{
    public static int $version = 1;

    public function name(): string
    {
        return 'cf_drift_orders';
    }

    public function schemaVersion(): int
    {
        return self::$version;
    }

    public function migrateSavedState(array $state, int $fromVersion): array
    {
        if ($fromVersion < 2 && isset($state['formatting_rules']) && is_array($state['formatting_rules'])) {
            foreach ($state['formatting_rules'] as &$rule) {
                if (! is_array($rule)) {
                    continue;
                }

                if (($rule['target_column'] ?? null) === 'legacy_code') {
                    $rule['target_column'] = 'new_code';
                }

                if (isset($rule['condition']['rules']) && is_array($rule['condition']['rules'])) {
                    foreach ($rule['condition']['rules'] as &$leaf) {
                        if (! is_array($leaf)) {
                            continue;
                        }

                        if (($leaf['field'] ?? null) === 'legacy_code') {
                            $leaf['field'] = 'new_code';
                        }

                        if (($leaf['compare_column'] ?? null) === 'legacy_code') {
                            $leaf['compare_column'] = 'new_code';
                        }
                    }
                    unset($leaf);
                }
            }
            unset($rule);
        }

        return $state;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        if (self::$version === 1) {
            return [
                TextColumn::make('order_number'),
                TextColumn::make('legacy_code')->jsonPath('metadata.legacy_code'),
                TextColumn::make('soon_deleted')->value(static fn (): string => 'x'),
                MoneyColumn::make('admin_margin')
                    ->value(static fn (Order $o): int => $o->amount_cents)
                    ->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
            ];
        }

        return [
            TextColumn::make('order_number'),
            TextColumn::make('new_code')->jsonPath('metadata.legacy_code'),
            MoneyColumn::make('admin_margin')
                ->value(static fn (Order $o): int => $o->amount_cents)
                ->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowSavedViews(true, allowShared: true)
            ->allowConditionalFormatting(enabled: true);
    }
}
