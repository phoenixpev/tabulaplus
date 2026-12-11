<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Tables\AiAssistantShowcaseTable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use Tabula\Ai\AiTokenBudgetConfig;
use Tabula\Ai\TokenBudgets\AiTokenBudgetEnforcer;
use Tabula\Ai\TokenBudgets\AiTokenBudgetScope;

/**
 * Supplies live AI token budget usage, capability schema, and observability props.
 */
final class DemoAiAssistantController extends Controller
{
    /**
     * @return array{
     *     aiTokenUsageSummary: array<string, mixed>,
     * }
     */
    public function assistantProps(Request $request): array
    {
        return [
            'aiTokenUsageSummary' => $this->tokenUsageSummary($request),
        ];
    }

    public function observability(Request $request): Response
    {
        return Inertia::render('Demo/AiObservability', [
            'aiTokenUsageSummary' => $this->tokenUsageSummary($request),
            'aiObservabilitySummary' => $this->observabilitySummary(),
            'aiCapabilityConfig' => $this->aiCapabilityConfig($request),
        ]);
    }

    /**
     * @return array{
     *     ai: array<string, mixed>|null,
     *     capabilities: array<string, mixed>,
     * }
     */
    public function aiCapabilityConfig(Request $request): array
    {
        $payload = app(AiAssistantShowcaseTable::class)->toInertiaProp($request);
        $schema = is_array($payload['schema'] ?? null) ? $payload['schema'] : [];

        return [
            'ai' => is_array($schema['ai'] ?? null) ? $schema['ai'] : null,
            'capabilities' => is_array($schema['capabilities'] ?? null) ? $schema['capabilities'] : [],
        ];
    }

    /**
     * @return array{
     *     telemetry_enabled: bool,
     *     feedback_enabled: bool,
     *     model_tiers: array<string, string>,
     *     eval_command: string,
     *     eval_dataset_path: string,
     *     eval_cases_count: int,
     * }
     */
    public function observabilitySummary(): array
    {
        $aiConfig = app(AiAssistantShowcaseTable::class)->resolveConfig()->getAiConfig();
        $datasetFullPath = base_path('tabula/ai-evals/golden.json');
        $evalCasesCount = 0;

        if (is_file($datasetFullPath) && is_readable($datasetFullPath)) {
            $raw = file_get_contents($datasetFullPath);

            if (is_string($raw)) {
                $decoded = json_decode($raw, true);

                if (is_array($decoded) && is_array($decoded['cases'] ?? null)) {
                    $evalCasesCount = count($decoded['cases']);
                }
            }
        }

        return [
            'telemetry_enabled' => (bool) config('tabula.ai.telemetry.enabled', true),
            'feedback_enabled' => (bool) config('tabula.ai.telemetry.feedback', true),
            'model_tiers' => $aiConfig?->getModelTiers() ?? [],
            'eval_command' => 'php artisan tabula:ai-eval',
            'eval_dataset_path' => 'tabula/ai-evals/golden.json',
            'eval_cases_count' => $evalCasesCount,
        ];
    }

    /**
     * @return array{
     *     enabled: bool,
     *     tenant_scope: string,
     *     user_daily_limit: int,
     *     user_daily_used: int,
     *     tenant_daily_limit: int,
     *     tenant_daily_used: int,
     *     request_count: int,
     *     warning_threshold_percent: int|null,
     * }
     */
    public function tokenUsageSummary(Request $request): array
    {
        $user = $request->user();
        $tenantScope = $user instanceof User && $user->team_id ? 'team:'.$user->team_id : 'demo-public';
        $actorId = $user instanceof User ? 'user:'.$user->id : 'guest';

        $userDailyUsed = 0;
        $tenantDailyUsed = 0;
        $requestCount = 0;

        if (Schema::hasTable('tabula_ai_token_usage')) {
            $now = CarbonImmutable::now('UTC');
            $config = AiTokenBudgetConfig::make(true)
                ->userDaily(250_000)
                ->userMonthly(2_000_000)
                ->tenantDaily(1_000_000)
                ->tenantMonthly(10_000_000)
                ->warningThreshold(80)
                ->store('database')
                ->missingTenantBehavior('skip');

            /** @var AiTokenBudgetEnforcer $enforcer */
            $enforcer = app(AiTokenBudgetEnforcer::class);
            $windows = $enforcer->buildWindows($config, $actorId, $tenantScope, $now);

            $userDailyWindow = null;
            $tenantDailyWindow = null;

            foreach ($windows as $window) {
                if ($window->scope === AiTokenBudgetScope::UserDaily) {
                    $userDailyWindow = $window;
                } elseif ($window->scope === AiTokenBudgetScope::TenantDaily) {
                    $tenantDailyWindow = $window;
                }
            }

            if ($userDailyWindow !== null) {
                $row = DB::table('tabula_ai_token_usage')
                    ->where('scope_type', $userDailyWindow->scope->subjectType())
                    ->where('subject_key', $userDailyWindow->subjectKey)
                    ->where('window_type', $userDailyWindow->scope->windowType())
                    ->where('window_key', $userDailyWindow->windowKey)
                    ->first();

                if ($row !== null) {
                    $userDailyUsed = (int) $row->billable_tokens;
                    $requestCount = (int) $row->request_count;
                }
            }

            if ($tenantDailyWindow !== null) {
                $row = DB::table('tabula_ai_token_usage')
                    ->where('scope_type', $tenantDailyWindow->scope->subjectType())
                    ->where('subject_key', $tenantDailyWindow->subjectKey)
                    ->where('window_type', $tenantDailyWindow->scope->windowType())
                    ->where('window_key', $tenantDailyWindow->windowKey)
                    ->first();

                if ($row !== null) {
                    $tenantDailyUsed = (int) $row->billable_tokens;
                    $requestCount = max($requestCount, (int) $row->request_count);
                }
            }
        }

        return [
            'enabled' => true,
            'tenant_scope' => $tenantScope,
            'user_daily_limit' => 250_000,
            'user_daily_used' => $userDailyUsed,
            'tenant_daily_limit' => 1_000_000,
            'tenant_daily_used' => $tenantDailyUsed,
            'request_count' => $requestCount,
            'warning_threshold_percent' => 80,
        ];
    }
}
