<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Security\BreakGlass\BreakGlassReasonCode;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class BreakGlassRevealConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_masked_text_cell_preserves_full_backward_compatibility_when_break_glass_is_unused(): void
    {
        $request = Request::create('/orders');

        $plain = MaskedTextCell::make();
        $this->assertFalse($plain->isBreakGlassEnabled());
        $this->assertNull($plain->getBreakGlassConfig());
        $this->assertSame([], $plain->interactions());

        $plainProps = $plain->schemaProps($request);
        $this->assertArrayNotHasKey('break_glass', $plainProps);
        $this->assertSame([
            'monospace' => false,
            'copyable' => false,
            'empty_text' => '—',
            'revealable' => false,
            'auto_hide_seconds' => 15,
        ], $plainProps);

        $legacy = MaskedTextCell::make()->copyable()->revealable(true, 25);
        $this->assertFalse($legacy->isBreakGlassEnabled());
        $this->assertCount(1, $legacy->interactions());
        $this->assertSame('reveal', $legacy->interactions()[0]->getName());
        $legacyProps = $legacy->schemaProps($request);
        $this->assertArrayNotHasKey('break_glass', $legacyProps);
        $this->assertTrue($legacyProps['revealable']);
        $this->assertTrue($legacyProps['copyable']);
        $this->assertSame(25, $legacyProps['auto_hide_seconds']);
    }

    public function test_break_glass_suppresses_legacy_reveal_interaction_and_forces_safe_schema_props(): void
    {
        $request = Request::create('/orders');

        $cell = MaskedTextCell::make()
            ->copyable(true)
            ->revealable(true, 20)
            ->maskUsing(static fn (string $raw): string => '•••-'.substr($raw, -4))
            ->breakGlassReveal(static fn (BreakGlassRevealConfig $config): BreakGlassRevealConfig => $config
                ->authorize(static fn (Request $req): bool => $req->query('ok') === '1')
                ->ttlSeconds(999)
                ->reasonMinLength(15)
                ->reasonMaxLength(200)
                ->reasonCodes([
                    'audit' => ['label' => 'Compliance audit', 'requires_note' => true],
                    'support' => 'Support check',
                ])
                ->allowCustomNote(false)
                ->allowCopy(true, true)
                ->requireRecentAuth(true)
                ->rateLimit(5, 600, 'user')
                ->blurOnWindowLoseFocus(false)
                ->remaskOnPrint(false));

        $this->assertTrue($cell->isBreakGlassEnabled());
        $this->assertSame([], $cell->interactions());
        $this->assertSame('•••-6789', $cell->serializeValue('123-45-6789', ['internal_secret' => '123-45-6789']));
        $this->assertSame('123-45-6789', $cell->resolveUnmaskedValue('123-45-6789', ['internal_secret' => '123-45-6789']));

        $props = $cell->schemaProps($request);
        $this->assertFalse($props['revealable']);
        $this->assertFalse($props['copyable']);
        $this->assertArrayHasKey('break_glass', $props);

        $bg = $props['break_glass'];
        $this->assertSame(300, $bg['ttl_seconds']);
        $this->assertTrue($bg['reason_required']);
        $this->assertSame(15, $bg['reason_min_length']);
        $this->assertSame(200, $bg['reason_max_length']);
        $this->assertFalse($bg['allow_custom_note']);
        $this->assertTrue($bg['allow_copy']);
        $this->assertTrue($bg['audit_copy']);
        $this->assertTrue($bg['require_recent_auth']);
        $this->assertFalse($bg['blur_on_window_lose_focus']);
        $this->assertFalse($bg['remask_on_print']);
        $this->assertSame([
            'max' => 5,
            'decay_seconds' => 600,
            'scope' => 'user',
        ], $bg['rate_limit']);
        $this->assertSame([
            ['code' => 'audit', 'label' => 'Compliance audit', 'requires_note' => false],
            ['code' => 'support', 'label' => 'Support check', 'requires_note' => false],
        ], $bg['reason_codes']);
    }

    public function test_break_glass_config_clamps_ttl_normalizes_reason_codes_and_evaluates_all_closure_signatures(): void
    {
        config()->set('tabula.security.break_glass.max_ttl_seconds', 120);

        $config = BreakGlassRevealConfig::make()
            ->ttlSeconds(0)
            ->reasonCodes([
                BreakGlassReasonCode::make('inc', 'Incident', true),
                'billing_check',
            ]);

        $this->assertSame(1, $config->getTtlSeconds());
        $config->ttlSeconds(500);
        $this->assertSame(120, $config->getTtlSeconds());

        $rules = $config->resolveReasonRules();
        $this->assertCount(2, $rules['reason_codes']);
        $this->assertSame('inc', $rules['reason_codes'][0]->code);
        $this->assertTrue($rules['reason_codes'][0]->requiresNote);
        $this->assertSame('billing_check', $rules['reason_codes'][1]->code);
        $this->assertSame('Billing Check', $rules['reason_codes'][1]->label);
        $this->assertFalse($rules['reason_codes'][1]->requiresNote);

        // Fail-closed by default when no authorize / authorizeMany configured.
        $req = Request::create('/orders?allow=1');
        $order = Order::create(['order_number' => 'ORD-BG-1', 'internal_secret' => 'SECRET-1']);
        $column = TextColumn::make('internal_secret');

        $defaultConfig = BreakGlassRevealConfig::make();
        $this->assertFalse($defaultConfig->hasExplicitAuthorize());
        $this->assertFalse($defaultConfig->isAuthorizedForSchema($req, $column));
        $this->assertFalse($defaultConfig->isAuthorized($req, $order, $column));

        // 1. ($request)
        $c1 = BreakGlassRevealConfig::make()->authorize(static fn (Request $r): bool => $r->query('allow') === '1');
        $this->assertTrue($c1->isAuthorizedForSchema($req, $column));
        $this->assertTrue($c1->isAuthorized($req, $order, $column));
        $this->assertFalse($c1->isAuthorized(Request::create('/orders'), $order, $column));

        // 2. ($request, $model)
        $c2 = BreakGlassRevealConfig::make()->authorize(static fn (Request $r, Order $m): bool => $m->order_number === 'ORD-BG-1' && $r->query('allow') === '1');
        $this->assertTrue($c2->isAuthorizedForSchema($req, $column));
        $this->assertTrue($c2->isAuthorized($req, $order, $column));
        $this->assertFalse($c2->isAuthorized(Request::create('/orders'), $order, $column));

        // 3. ($request, $model, $column)
        $c3 = BreakGlassRevealConfig::make()->authorize(
            static fn (Request $r, Order $m, Column $col): bool => $col->getKey() === 'internal_secret' && $m->exists,
        );
        $this->assertTrue($c3->isAuthorized($req, $order, $column));
        $this->assertFalse($c3->isAuthorized($req, $order, TextColumn::make('other')));

        // 4. ($model, $request)
        $c4 = BreakGlassRevealConfig::make()->authorize(static fn (Order $m, Request $r): bool => $m->order_number === 'ORD-BG-1' && $r->query('allow') === '1');
        $this->assertTrue($c4->isAuthorizedForSchema($req, $column));
        $this->assertTrue($c4->isAuthorized($req, $order, $column));

        // 5. authorizeMany() fallback for single row
        $c5 = BreakGlassRevealConfig::make()->authorizeMany(
            static fn (Request $r, Collection $rows): array => $rows->mapWithKeys(
                static fn (Order $row): array => [$row->getKey() => $row->order_number === 'ORD-BG-1'],
            )->all(),
        );
        $this->assertTrue($c5->hasExplicitAuthorize());
        $this->assertTrue($c5->hasAuthorizeMany());
        $this->assertTrue($c5->isAuthorizedForSchema($req, $column));
        $this->assertTrue($c5->isAuthorized($req, $order, $column));

        // 6. Untyped 1-param row closure ($row) MUST defer at schema level and evaluate with $row per row.
        $deniedOrder = Order::create(['order_number' => 'ORD-BG-OTHER', 'internal_secret' => 'SECRET-2']);
        $c6 = BreakGlassRevealConfig::make()->authorize(static fn ($row): bool => $row->order_number === 'ORD-BG-1');
        $this->assertTrue($c6->isAuthorizedForSchema($req, $column));
        $this->assertTrue($c6->isAuthorized($req, $order, $column));
        $this->assertFalse($c6->isAuthorized($req, $deniedOrder, $column));

        // 7. Untyped 1-param request closure ($request) defers at schema level (since untyped 1-arg may be $row) and evaluates $request at row level.
        $c7 = BreakGlassRevealConfig::make()->authorize(static fn ($request): bool => $request->query('allow') === '1');
        $this->assertTrue($c7->isAuthorizedForSchema($req, $column));
        $this->assertTrue($c7->isAuthorized($req, $order, $column));
        $this->assertFalse($c7->isAuthorized(Request::create('/orders'), $order, $column));

        // 8. 0-param authorizeMany() does not throw when evaluated.
        $c8 = BreakGlassRevealConfig::make()->authorizeMany(static fn (): array => [$order->getKey() => true]);
        $this->assertSame([$order->getKey() => true], $c8->evaluateAuthorizeMany($req, new Collection([$order])));

        // 9. 2-param (Request, Column) evaluates at schema level.
        $c9 = BreakGlassRevealConfig::make()->authorize(
            static fn (Request $r, Column $col): bool => $r->query('allow') === '1' && $col->getKey() === 'internal_secret',
        );
        $this->assertTrue($c9->isAuthorizedForSchema($req, $column));
        $this->assertFalse($c9->isAuthorizedForSchema($req, TextColumn::make('other')));
    }

    public function test_allow_custom_note_false_normalizes_preset_requires_note_non_destructively(): void
    {
        $request = Request::create('/orders');

        $defaultConfig = BreakGlassRevealConfig::make()->allowCustomNote(false);
        $defaultRules = $defaultConfig->resolveReasonRules();

        $this->assertFalse($defaultRules['allow_custom_note']);
        $this->assertCount(4, $defaultRules['reason_codes']);

        foreach ($defaultRules['reason_codes'] as $code) {
            $this->assertFalse($code->requiresNote);
        }

        $defaultSchema = $defaultConfig->toSchema($request);
        $this->assertFalse($defaultSchema['allow_custom_note']);
        $this->assertSame(
            ['support_ticket', 'fraud_review', 'billing_dispute', 'other'],
            array_column($defaultSchema['reason_codes'], 'code'),
        );

        foreach ($defaultSchema['reason_codes'] as $schemaCode) {
            $this->assertFalse($schemaCode['requires_note']);
        }

        // Re-enabling allowCustomNote(true) preserves original config/custom requires_note flags.
        $reEnabledRules = $defaultConfig->allowCustomNote(true)->resolveReasonRules();
        $this->assertTrue($reEnabledRules['allow_custom_note']);

        foreach ($reEnabledRules['reason_codes'] as $code) {
            $this->assertTrue($code->requiresNote);
        }

        $customConfig = BreakGlassRevealConfig::make()
            ->reasonCodes([
                'audit' => ['label' => 'Compliance audit', 'requires_note' => true],
                'support' => 'Support check',
            ])
            ->allowCustomNote(false);

        $customDisabled = $customConfig->resolveReasonRules();
        $this->assertFalse($customDisabled['reason_codes'][0]->requiresNote);
        $this->assertFalse($customDisabled['reason_codes'][1]->requiresNote);

        $customReEnabled = $customConfig->allowCustomNote(true)->resolveReasonRules();
        $this->assertTrue($customReEnabled['reason_codes'][0]->requiresNote);
        $this->assertFalse($customReEnabled['reason_codes'][1]->requiresNote);
    }
}
