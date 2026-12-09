<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiTokenBudgetConfig;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\TokenBudgets\AiTokenBudgetEnforcer;
use Tabula\Ai\TokenBudgets\AiTokenBudgetManager;
use Tabula\Ai\TokenBudgets\AiTokenBudgetScope;
use Tabula\Ai\TokenBudgets\AiTokenEstimator;
use Tabula\Tabula;
use Tabula\Tests\TestCase;

final class AiTokenBudgetConfigAndEstimatorTest extends TestCase
{
    public function test_config_is_opt_in_by_default_and_make_keeps_store_null_for_dynamic_resolution(): void
    {
        $this->assertFalse((bool) config('tabula.ai.token_budgets.enabled'));
        $this->assertSame('cache', config('tabula.ai.token_budgets.store'));
        $this->assertSame('UTC', config('tabula.ai.token_budgets.timezone'));
        $this->assertSame(80, config('tabula.ai.token_budgets.warning_threshold_percent'));

        config()->set('tabula.ai.token_budgets.limits.user_daily', 99_999);
        config()->set('tabula.ai.token_budgets.timezone', 'America/New_York');
        config()->set('tabula.ai.token_budgets.warning_threshold_percent', 85);
        config()->set('tabula.ai.token_budgets.store', 'database');

        $perTable = AiTokenBudgetConfig::make()->userDaily(10_000);
        $this->assertTrue($perTable->isEnabled());
        $this->assertNull($perTable->getStore());
        $this->assertSame(10_000, $perTable->getUserDailyLimit());
        $this->assertNull($perTable->getUserMonthlyLimit());
        $this->assertNull($perTable->getTenantDailyLimit());
        $this->assertNull($perTable->getTenantMonthlyLimit());
        $this->assertSame('America/New_York', $perTable->getTimezone());
        $this->assertSame(85, $perTable->getWarningThresholdPercent());

        $fromConfig = AiTokenBudgetConfig::fromConfig();
        $this->assertFalse($fromConfig->isEnabled());
        $this->assertNull($fromConfig->getStore());
        $this->assertSame(99_999, $fromConfig->getUserDailyLimit());

        $disabled = AiTokenBudgetConfig::disabled();
        $this->assertFalse($disabled->isEnabled());
    }

    public function test_config_validates_bounds_and_invalid_arguments(): void
    {
        $cfg = AiTokenBudgetConfig::make()
            ->userDaily(0)
            ->userMonthly(1000)
            ->tenantDaily(2000)
            ->tenantMonthly(null)
            ->warningThreshold(90)
            ->store('Database')
            ->timezone('Europe/London')
            ->reserveEstimatedTokens(true, 128, 900)
            ->charsPerToken(0)
            ->weighted(input: 1.0, output: 4.0, thought: 4.0, cached: 0.25)
            ->missingTenantBehavior('SKIP');

        $this->assertSame(0, $cfg->getUserDailyLimit());
        $this->assertSame(1000, $cfg->getUserMonthlyLimit());
        $this->assertSame(2000, $cfg->getTenantDailyLimit());
        $this->assertNull($cfg->getTenantMonthlyLimit());
        $this->assertTrue($cfg->hasAnyLimit());
        $this->assertTrue($cfg->hasTenantLimit());
        $this->assertSame(90, $cfg->getWarningThresholdPercent());
        $this->assertSame('database', $cfg->getStore());
        $this->assertSame('Europe/London', $cfg->getTimezone());
        $this->assertSame(128, $cfg->getMinReserveTokens());
        $this->assertSame(600, $cfg->getReservationTtlSeconds());
        $this->assertSame(1, $cfg->getCharsPerToken());
        $this->assertSame('weighted', $cfg->getWeightingMode());
        $this->assertSame('skip', $cfg->getMissingTenantBehavior());

        $cfg->totalWeighting();
        $this->assertSame('total', $cfg->getWeightingMode());

        foreach ([
            static fn () => AiTokenBudgetConfig::make()->userDaily(-1),
            static fn () => AiTokenBudgetConfig::make()->userMonthly(-5),
            static fn () => AiTokenBudgetConfig::make()->tenantDaily(-1),
            static fn () => AiTokenBudgetConfig::make()->tenantMonthly(-1),
            static fn () => AiTokenBudgetConfig::make()->warningThreshold(0),
            static fn () => AiTokenBudgetConfig::make()->warningThreshold(100),
            static fn () => AiTokenBudgetConfig::make()->timezone('Invalid/Zone'),
            static fn () => AiTokenBudgetConfig::make()->timezone(''),
            static fn () => AiTokenBudgetConfig::make()->weighted(output: -0.5),
            static fn () => AiTokenBudgetConfig::make()->missingTenantBehavior('ignore'),
        ] as $invalidCall) {
            try {
                $invalidCall();
                $this->fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_token_usage_billable_tokens_supports_total_and_weighted_modes(): void
    {
        $usage = new AiTokenUsage(
            inputTokens: 1000,
            outputTokens: 200,
            totalTokens: 1500,
            estimatedCostUsd: 0.002,
            thoughtTokens: 300,
            cachedTokens: 400,
            estimated: false,
        );

        $totalConfig = AiTokenBudgetConfig::make()->totalWeighting();
        $this->assertSame(1500, $usage->billableTokens($totalConfig));

        $usageWithoutTotal = new AiTokenUsage(
            inputTokens: 100,
            outputTokens: 50,
            totalTokens: 0,
            thoughtTokens: 25,
        );
        $this->assertSame(175, $usageWithoutTotal->billableTokens($totalConfig));

        // Non-cached input = 1000 - 400 = 600 (1x = 600)
        // Cached input     = 400 (0.25x = 100)
        // Output           = 200 (4x = 800)
        // Thought          = 300 (4x = 1200)
        // Total weighted   = 2700
        $weightedConfig = AiTokenBudgetConfig::make()->weighted(input: 1.0, output: 4.0, thought: 4.0, cached: 0.25);
        $this->assertSame(2700, $usage->billableTokens($weightedConfig));

        // Cached tokens exceeding input tokens are safely clamped to 0 non-cached input.
        $oddUsage = new AiTokenUsage(inputTokens: 100, outputTokens: 10, totalTokens: 110, cachedTokens: 250);
        $this->assertSame(103, $oddUsage->billableTokens($weightedConfig));

        $this->assertSame([
            'input_tokens' => 1000,
            'output_tokens' => 200,
            'total_tokens' => 1500,
            'thought_tokens' => 300,
            'cached_tokens' => 400,
            'estimated_cost_usd' => 0.002,
            'estimated' => false,
        ], $usage->toArray());
    }

    public function test_token_estimator_computes_input_reserve_and_fallback_usage(): void
    {
        $estimator = new AiTokenEstimator;

        $shortEstimate = $estimator->estimateInputTokens('hello', charsPerToken: 4, minReserve: 256);
        $this->assertSame(256, $shortEstimate);

        $requestDto = new AiQueryRequest(
            tableName: 'orders',
            prompt: str_repeat('a', 1200),
            schema: new AiTableSchema(
                tableName: 'orders',
                schemaHash: 'h1',
                locale: 'en',
                timezone: 'UTC',
                currentDate: '2026-12-09',
                searchEnabled: true,
                structuredSearch: false,
                searchMaxLength: 100,
                columns: [],
                sortableColumns: [],
                maxSortColumns: 2,
                filters: [],
                tabs: [],
                filterPresets: [],
                groupByOptions: [],
                viewModes: [],
                perPageOptions: [10],
            ),
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
        );

        $dtoEstimate = $estimator->estimateInputTokens($requestDto, charsPerToken: 4, minReserve: 256);
        $this->assertGreaterThan(300, $dtoEstimate);

        $fallback = $estimator->estimateFallbackUsage('12345678', '1234', charsPerToken: 4);
        $this->assertSame(2, $fallback->inputTokens);
        $this->assertSame(1, $fallback->outputTokens);
        $this->assertSame(3, $fallback->totalTokens);
        $this->assertTrue($fallback->estimated);
    }

    public function test_enforcer_config_precedence_and_tenant_resolver_priority(): void
    {
        $enforcer = $this->app->make(AiTokenBudgetEnforcer::class);
        $request = Request::create('/orders/ai/query', 'POST');

        // 1. Disabled globally and unset per-table -> null.
        $this->assertNull($enforcer->resolveConfig(AiConfig::make(), $request));

        // 2. Enabled per-table via true uses global limits even when global enabled === false.
        config()->set('tabula.ai.token_budgets.limits.user_daily', 4200);
        $fromTrue = $enforcer->resolveConfig(AiConfig::make()->tokenBudget(true), $request);
        $this->assertNotNull($fromTrue);
        $this->assertTrue($fromTrue->isEnabled());
        $this->assertSame(4200, $fromTrue->getUserDailyLimit());

        // 3. Enabled globally, opted-out per-table via false -> null.
        config()->set('tabula.ai.token_budgets.enabled', true);
        $this->assertNotNull($enforcer->resolveConfig(AiConfig::make(), $request));
        $this->assertNull($enforcer->resolveConfig(AiConfig::make()->tokenBudget(false), $request));

        // 4. Dynamic Closure plan resolution.
        $closureAi = AiConfig::make()->tokenBudget(
            static fn (Request $req): AiTokenBudgetConfig => $req->header('X-Plan') === 'enterprise'
                ? AiTokenBudgetConfig::make()->tenantMonthly(10_000_000)
                : AiTokenBudgetConfig::make()->tenantMonthly(250_000),
        );
        $this->assertSame(250_000, $enforcer->resolveConfig($closureAi, $request)?->getTenantMonthlyLimit());
        $enterpriseRequest = Request::create('/orders/ai/query', 'POST', server: ['HTTP_X_PLAN' => 'enterprise']);
        $this->assertSame(10_000_000, $enforcer->resolveConfig($closureAi, $enterpriseRequest)?->getTenantMonthlyLimit());

        // 5. Tenant resolver priority: AiConfig > Tabula::resolveTenantUsing > config > PreferenceManager.
        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (): string => 'pref-tenant');
        $this->assertSame('pref-tenant', $enforcer->resolveTenantId(AiConfig::make(), $request));

        config()->set('tabula.ai.token_budgets.tenant_resolver', FakeInvokableTenantResolver::class);
        $this->assertSame('invokable-tenant', $enforcer->resolveTenantId(AiConfig::make(), $request));

        Tabula::resolveTenantUsing(static fn (): string => "  global\n-tenant-".str_repeat('x', 200));
        $resolvedGlobal = $enforcer->resolveTenantId(AiConfig::make(), $request);
        $this->assertNotNull($resolvedGlobal);
        $this->assertSame(128, mb_strlen($resolvedGlobal));
        $this->assertStringStartsWith('global-tenant-', $resolvedGlobal);

        $tableOverrideAi = AiConfig::make()->tenantResolver(static fn (): string => 'table-tenant');
        $this->assertSame('table-tenant', $enforcer->resolveTenantId($tableOverrideAi, $request));

        // Explicit table resolver returning null does not fall through to global resolver.
        $nullTableAi = AiConfig::make()->tenantResolver(static fn (): ?string => null);
        $this->assertNull($enforcer->resolveTenantId($nullTableAi, $request));

        Tabula::clearTenantResolver();
    }

    public function test_build_windows_computes_timezone_aligned_keys_and_utc_reset_timestamps(): void
    {
        $enforcer = $this->app->make(AiTokenBudgetEnforcer::class);
        $config = AiTokenBudgetConfig::make()
            ->userDaily(1000)
            ->userMonthly(10_000)
            ->tenantDaily(5000)
            ->tenantMonthly(50_000)
            ->timezone('America/New_York');

        // 2026-12-09 23:30:00 EST (UTC-5) === 2026-12-10 04:30:00 UTC
        $now = CarbonImmutable::parse('2026-12-10T04:30:00Z');
        $windows = $enforcer->buildWindows($config, 'user:42', 'acme', $now);

        $this->assertCount(4, $windows);
        $this->assertSame(AiTokenBudgetScope::UserDaily, $windows[0]->scope);
        $this->assertSame('2026-12-09', $windows[0]->windowKey);
        $this->assertSame('2026-12-10T05:00:00Z', $windows[0]->resetAt->toIso8601ZuluString());

        $this->assertSame(AiTokenBudgetScope::UserMonthly, $windows[1]->scope);
        $this->assertSame('2026-12', $windows[1]->windowKey);
        $this->assertSame('2027-01-01T05:00:00Z', $windows[1]->resetAt->toIso8601ZuluString());

        // Same user in a different tenant receives an isolated user subjectKey.
        $otherTenantWindows = $enforcer->buildWindows($config, 'user:42', 'globex', $now);
        $this->assertNotSame($windows[0]->subjectKey, $otherTenantWindows[0]->subjectKey);
    }

    public function test_budget_manager_rejects_unknown_or_invalid_store_classes(): void
    {
        $manager = $this->app->make(AiTokenBudgetManager::class);

        config()->set('tabula.ai.token_budgets.stores.bad.driver', \stdClass::class);
        $this->expectException(InvalidArgumentException::class);
        $manager->driver('bad');
    }
}

final class FakeInvokableTenantResolver
{
    public function __invoke(Request $request): string
    {
        return 'invokable-tenant';
    }
}
