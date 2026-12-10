<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\Evals\AiEvalCase;
use Tabula\Ai\Evals\AiEvalDataset;
use Tabula\Ai\Evals\AiEvalRunner;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\TableAiDriver;
use Tabula\Events\TableAiProposalGenerated;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\TabulaManager;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiEvalCommandTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        Order::query()->create([
            'order_number' => 'ORD-1001',
            'status' => 'pending',
            'amount_cents' => 450000,
            'currency' => 'USD',
        ]);
        Order::query()->create([
            'order_number' => 'ORD-1002',
            'status' => 'paid',
            'amount_cents' => 120000,
            'currency' => 'USD',
        ]);

        config()->set('tabula.typegen.paths', [__DIR__.'/../../Fixtures/Tables']);

        $this->tempDir = sys_get_temp_dir().'/tabula-ai-eval-'.uniqid('', true);
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir.'/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    #[DataProvider('goldenCases')]
    public function test_golden_dataset_case(AiEvalCase $case): void
    {
        $report = $this->app->make(AiEvalRunner::class)->run(
            new AiEvalDataset('golden', [$case]),
            live: false,
        );

        $this->assertSame(0, $report->casesErrored, implode("\n", $report->cases[0]['failures']));
        $this->assertTrue($report->cases[0]['passed'], implode("\n", $report->cases[0]['failures']));
    }

    public static function goldenCases(): iterable
    {
        return AiEvalDataset::fromFile(__DIR__.'/../../Fixtures/Ai/golden.json')->asDataProvider();
    }

    public function test_command_runs_golden_dataset_and_emits_canonical_json_and_restores_isolated_config(): void
    {
        config()->set('tabula.ai.cache_ttl_seconds', 300);
        config()->set('tabula.ai.summary_cache_ttl_seconds', 120);
        config()->set('tabula.ai.token_budgets.enabled', true);
        config()->set('tabula.ai.daily_limit', 50);

        $goldenPath = __DIR__.'/../../Fixtures/Ai/golden.json';

        $exitCode = Artisan::call('tabula:ai-eval', [
            '--dataset' => $goldenPath,
            '--format' => 'json',
        ]);

        $this->assertSame(0, $exitCode);

        /** @var array<string, mixed> $report */
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $report['version']);
        $this->assertSame('golden', $report['dataset']);
        $this->assertSame('deterministic', $report['mode']);
        $this->assertSame('fake', $report['driver']);
        $this->assertSame(6, $report['totals']['cases']);
        $this->assertSame(6, $report['totals']['passed']);
        $this->assertSame(0, $report['totals']['errored']);
        $this->assertSame(1, (int) $report['totals']['accuracy']);
        $this->assertArrayHasKey('latency_ms', $report['totals']);
        $this->assertArrayHasKey('tokens', $report['totals']);

        // Isolation restored
        $this->assertSame(300, config('tabula.ai.cache_ttl_seconds'));
        $this->assertSame(120, config('tabula.ai.summary_cache_ttl_seconds'));
        $this->assertTrue(config('tabula.ai.token_budgets.enabled'));
        $this->assertSame(50, config('tabula.ai.daily_limit'));
    }

    public function test_dry_run_validates_dataset_without_invoking_driver(): void
    {
        $exitCode = Artisan::call('tabula:ai-eval', [
            '--dataset' => __DIR__.'/../../Fixtures/Ai/golden.json',
            '--dry-run' => true,
            '--format' => 'json',
        ]);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($decoded['dry_run']);
        $this->assertSame(6, $decoded['cases_count']);
    }

    public function test_threshold_breach_and_baseline_regression_exit_codes(): void
    {
        $brokenDataset = $this->tempDir.'/broken.json';
        file_put_contents($brokenDataset, json_encode([
            'name' => 'broken',
            'version' => 1,
            'cases' => [[
                'id' => 'broken-key',
                'table' => 'OrdersTable',
                'capability' => 'query',
                'prompt' => 'Show pending orders',
                'fake' => [
                    'response' => [
                        'proposed_state' => ['filters' => ['status' => 'pending']],
                        'explanation' => 'Pending.',
                    ],
                ],
                'expect' => [
                    'status' => 'ok',
                    'must_include_keys' => ['patch.nonexistent_key'],
                ],
            ]],
        ], JSON_THROW_ON_ERROR));

        // Without enforcement -> exit 0 even when accuracy drops
        config()->set('tabula.ai.eval.fail_on_regression', false);
        $exitNoEnforce = Artisan::call('tabula:ai-eval', [
            '--dataset' => $brokenDataset,
            '--format' => 'json',
        ]);
        $this->assertSame(0, $exitNoEnforce);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $report['totals']['passed']);

        // With min_accuracy threshold + --fail-on-regression -> exit 1
        config()->set('tabula.ai.eval.thresholds.min_accuracy', 0.9);
        $exitEnforced = Artisan::call('tabula:ai-eval', [
            '--dataset' => $brokenDataset,
            '--fail-on-regression' => true,
            '--format' => 'json',
        ]);
        $this->assertSame(1, $exitEnforced);

        // Baseline: update baseline with golden, then compare broken against golden baseline
        $baselineFile = $this->tempDir.'/baseline.json';
        config()->set('tabula.ai.eval.thresholds.min_accuracy', null);

        $updateExit = Artisan::call('tabula:ai-eval', [
            '--dataset' => __DIR__.'/../../Fixtures/Ai/golden.json',
            '--baseline' => $baselineFile,
            '--update-baseline' => true,
            '--format' => 'json',
        ]);
        $this->assertSame(0, $updateExit);
        $this->assertFileExists($baselineFile);

        $secondRun = Artisan::call('tabula:ai-eval', [
            '--dataset' => __DIR__.'/../../Fixtures/Ai/golden.json',
            '--baseline' => $baselineFile,
            '--fail-on-regression' => true,
            '--format' => 'json',
        ]);
        $this->assertSame(0, $secondRun);

        $regressedExit = Artisan::call('tabula:ai-eval', [
            '--dataset' => $brokenDataset,
            '--baseline' => $baselineFile,
            '--fail-on-regression' => true,
            '--format' => 'json',
        ]);
        $this->assertSame(1, $regressedExit);
        $regressedReport = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($regressedReport['regressions']);
    }

    public function test_error_and_invalid_exit_codes(): void
    {
        // Unknown table -> exit 1 (case error)
        $unknownTableDataset = $this->tempDir.'/unknown-table.json';
        file_put_contents($unknownTableDataset, json_encode([
            'name' => 'unknown-table',
            'version' => 1,
            'cases' => [[
                'id' => 'c1',
                'table' => 'MissingTable',
                'capability' => 'query',
                'prompt' => 'Show orders',
            ]],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(1, Artisan::call('tabula:ai-eval', [
            '--dataset' => $unknownTableDataset,
        ]));

        // Malformed JSON -> exit 2
        $malformed = $this->tempDir.'/malformed.json';
        file_put_contents($malformed, '{bad');
        $this->assertSame(2, Artisan::call('tabula:ai-eval', [
            '--dataset' => $malformed,
        ]));

        // --live with null driver -> exit 2
        config()->set('tabula.ai.driver', 'null');
        $this->assertSame(2, Artisan::call('tabula:ai-eval', [
            '--dataset' => __DIR__.'/../../Fixtures/Ai/golden.json',
            '--live' => true,
        ]));

        // Invalid model_tiers (default / tiers.* / capabilities.*) -> exit 2 in both dry-run and normal run
        config()->set('tabula.ai.model_tiers.default', 'bad model!');
        $this->assertSame(2, Artisan::call('tabula:ai-eval', [
            '--dataset' => __DIR__.'/../../Fixtures/Ai/golden.json',
            '--dry-run' => true,
        ]));
        $this->assertSame(2, Artisan::call('tabula:ai-eval', [
            '--dataset' => __DIR__.'/../../Fixtures/Ai/golden.json',
        ]));

        config()->set('tabula.ai.model_tiers.default', null);
        config()->set('tabula.ai.model_tiers.tiers.unknown_tier', 'gemini-3.5-flash');
        $this->assertSame(2, Artisan::call('tabula:ai-eval', [
            '--dataset' => __DIR__.'/../../Fixtures/Ai/golden.json',
        ]));

        config()->set('tabula.ai.model_tiers.tiers', []);
        config()->set('tabula.ai.model_tiers.capabilities.query', 'invalid model!');
        $this->assertSame(2, Artisan::call('tabula:ai-eval', [
            '--dataset' => __DIR__.'/../../Fixtures/Ai/golden.json',
        ]));

        // redact_prompts !== true -> exit 2
        config()->set('tabula.ai.model_tiers.capabilities', []);
        config()->set('tabula.ai.telemetry.redact_prompts', false);
        $this->assertSame(2, Artisan::call('tabula:ai-eval', [
            '--dataset' => __DIR__.'/../../Fixtures/Ai/golden.json',
        ]));
        config()->set('tabula.ai.telemetry.redact_prompts', true);
    }

    public function test_feedback_isolation_and_fake_extension_cleanup_and_live_driver_override(): void
    {
        Cache::store()->clear();
        config()->set('tabula.ai.telemetry.feedback', true);

        $capturedFeedbackDuringEval = null;
        Event::listen(TableAiProposalGenerated::class, static function () use (&$capturedFeedbackDuringEval): void {
            $capturedFeedbackDuringEval = config('tabula.ai.telemetry.feedback');
        });

        $manager = $this->app->make(TabulaManager::class);
        $this->assertArrayNotHasKey('fake', $manager->aiDriverExtensions());

        $exitCode = Artisan::call('tabula:ai-eval', [
            '--dataset' => __DIR__.'/../../Fixtures/Ai/golden.json',
            '--capability' => ['query'],
            '--format' => 'json',
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertFalse($capturedFeedbackDuringEval);
        $this->assertTrue(config('tabula.ai.telemetry.feedback'));
        $this->assertArrayNotHasKey('fake', $manager->aiDriverExtensions());

        // --live --driver=custom-live overrides even table-level driver('other') uniformly
        Tabula::extendAiDriver('custom-live', static fn (): TableAiDriver => new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse(
                    proposedState: ['filters' => ['status' => 'paid']],
                    explanation: 'Live override.',
                );
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse('Ok', []);
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse([]);
            }
        });

        $liveDataset = $this->tempDir.'/live-override.json';
        file_put_contents($liveDataset, json_encode([
            'name' => 'live-override',
            'version' => 1,
            'cases' => [[
                'id' => 'live-1',
                'table' => CustomDriverEvalOrdersTable::class,
                'capability' => 'query',
                'prompt' => 'Show paid orders',
                'expect' => [
                    'status' => 'ok',
                    'patch' => ['filters' => ['status' => 'paid']],
                ],
            ]],
        ], JSON_THROW_ON_ERROR));

        $liveExit = Artisan::call('tabula:ai-eval', [
            '--dataset' => $liveDataset,
            '--live' => true,
            '--driver' => 'custom-live',
            '--format' => 'json',
        ]);
        $this->assertSame(0, $liveExit);
        $liveReport = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('custom-live', $liveReport['driver']);
        $this->assertSame(1, $liveReport['totals']['passed']);
    }

    public function test_unauthorized_case_records_unauthorized_error_and_chart_composer_resolves_cleanly(): void
    {
        $unauthDataset = $this->tempDir.'/unauth.json';
        file_put_contents($unauthDataset, json_encode([
            'name' => 'unauth',
            'version' => 1,
            'cases' => [[
                'id' => 'unauth-1',
                'table' => UnauthorizedEvalOrdersTable::class,
                'capability' => 'query',
                'prompt' => 'Show pending orders',
            ]],
        ], JSON_THROW_ON_ERROR));

        $exit = Artisan::call('tabula:ai-eval', [
            '--dataset' => $unauthDataset,
            '--format' => 'json',
        ]);
        $this->assertSame(1, $exit);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $report['totals']['errored']);
        $this->assertStringContainsString('unauthorized', $report['cases'][0]['failures'][0]);

        $chartDataset = $this->tempDir.'/chart.json';
        file_put_contents($chartDataset, json_encode([
            'name' => 'chart',
            'version' => 1,
            'cases' => [[
                'id' => 'chart-1',
                'table' => ChartEvalOrdersTable::class,
                'capability' => 'chart_composer',
                'prompt' => 'Chart total amount by status',
                'fake' => [
                    'response' => [
                        'proposed_state' => [],
                        'chart_proposal' => [
                            'chart_type' => 'bar',
                            'x_column' => 'status',
                            'aggregate' => 'sum',
                            'metric_column' => 'amount_cents',
                            'title' => 'Amount by Status',
                        ],
                        'explanation' => 'Bar chart of amount by status.',
                    ],
                ],
                'expect' => [
                    'status' => 'ok',
                    'capability' => 'chart_composer',
                    'must_include_keys' => ['chart_proposal.chart_type', 'chart_preview.series.points'],
                ],
            ]],
        ], JSON_THROW_ON_ERROR));

        $chartExit = Artisan::call('tabula:ai-eval', [
            '--dataset' => $chartDataset,
            '--format' => 'json',
        ]);
        $chartOutput = Artisan::output();
        $this->assertSame(0, $chartExit, $chartOutput);
        $chartReport = json_decode($chartOutput, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $chartReport['totals']['passed']);
    }

    public function test_eval_runner_isolates_and_restores_approval_triage_cache_ttl_and_chart_gate(): void
    {
        config()->set('tabula.ai.approval_triage.cache_ttl_seconds', 60);
        config()->set('tabula.ai.cache_ttl_seconds', 300);
        config()->set('tabula.ai.token_budgets.enabled', true);
        config()->set('tabula.ai.daily_limit', 50);

        $capturedDuringRun = [];
        Event::listen(TableAiProposalGenerated::class, static function () use (&$capturedDuringRun): void {
            $capturedDuringRun = [
                'approval_triage_cache_ttl' => config('tabula.ai.approval_triage.cache_ttl_seconds'),
                'cache_ttl' => config('tabula.ai.cache_ttl_seconds'),
                'token_budgets_enabled' => config('tabula.ai.token_budgets.enabled'),
                'daily_limit' => config('tabula.ai.daily_limit'),
                'feedback' => config('tabula.ai.telemetry.feedback'),
            ];
        });

        $runner = $this->app->make(AiEvalRunner::class);
        $dataset = AiEvalDataset::fromFile(__DIR__.'/../../Fixtures/Ai/golden.json');

        $report = $runner->run(
            dataset: $dataset,
            live: false,
            capabilities: ['query'],
        );

        $this->assertGreaterThan(0, $report->casesPassed);
        $this->assertSame(0, $capturedDuringRun['approval_triage_cache_ttl']);
        $this->assertSame(0, $capturedDuringRun['cache_ttl']);
        $this->assertFalse($capturedDuringRun['token_budgets_enabled']);
        $this->assertNull($capturedDuringRun['daily_limit']);
        $this->assertFalse($capturedDuringRun['feedback']);

        // Restored in finally
        $this->assertSame(60, config('tabula.ai.approval_triage.cache_ttl_seconds'));
        $this->assertSame(300, config('tabula.ai.cache_ttl_seconds'));
        $this->assertTrue(config('tabula.ai.token_budgets.enabled'));
        $this->assertSame(50, config('tabula.ai.daily_limit'));

        // Chart capability gate rejects chart_composer when DataSource::$charts is false
        $chartDisabledReport = $runner->run(
            new AiEvalDataset('chart-gate', [
                new AiEvalCase(
                    id: 'chart-no-query',
                    table: ChartWithoutQueryEvalOrdersTable::class,
                    capability: 'chart_composer',
                    prompt: 'Chart amount by status',
                ),
            ]),
            live: false,
        );

        $this->assertSame(1, $chartDisabledReport->casesErrored);
        $this->assertStringContainsString('unauthorized', $chartDisabledReport->cases[0]['failures'][0]);
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class CustomDriverEvalOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai->driver('nonexistent-table-driver')->query(true);
        });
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
            SelectFilter::make('status')->options([
                'pending' => 'Pending',
                'paid' => 'Paid',
            ]),
        ];
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class UnauthorizedEvalOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return false;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai->query(true);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class ChartEvalOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai->query(true)->chartComposer(true);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currency('USD')->inCents(true),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options([
                'pending' => 'Pending',
                'paid' => 'Paid',
            ]),
        ];
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class ChartWithoutQueryEvalOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai->query(false)->chartComposer(true);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currency('USD')->inCents(true),
        ];
    }
}
