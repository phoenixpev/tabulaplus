<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;
use JsonException;
use Tabula\Ai\AiManager;
use Tabula\Ai\Drivers\NullAiDriver;
use Tabula\Ai\Evals\AiEvalCase;
use Tabula\Ai\Evals\AiEvalDataset;
use Tabula\Ai\Evals\AiEvalReport;
use Tabula\Ai\Evals\AiEvalRunner;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Support\ContainerConfig;

/**
 * Console command executing golden prompt evaluation datasets through the Tabula AI pipeline (FEAT-48).
 */
final class AiEvalCommand extends Command
{
    protected $signature = 'tabula:ai-eval
        {--dataset= : Dataset file, or directory of *.json datasets (defaults to tabula.ai.eval.default_dataset under tabula.ai.eval.path)}
        {--table=* : Only run cases for these table names}
        {--capability=* : Only run cases for these capabilities}
        {--driver= : Override tabula.ai.driver for this run (null|array|fake|gemini|custom)}
        {--live : Call the real configured driver instead of the deterministic fixture driver}
        {--format=table : Output format: table|json}
        {--baseline= : Compare against a baseline JSON report}
        {--update-baseline : Write the current report as the new baseline}
        {--fail-on-regression : Exit 1 on threshold breach or baseline regression}
        {--dry-run : Validate datasets and print the plan without invoking any driver}';

    protected $description = 'Run golden prompt datasets against the Tabula AI pipeline and report accuracy, schema fallback rate, latency, and token cost';

    public function __construct(
        private readonly AiEvalRunner $runner,
        private readonly AiManager $aiManager,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $format = strtolower(trim((string) $this->option('format')));

        if (! in_array($format, ['table', 'json'], true)) {
            $this->error("Invalid --format [{$format}]. Expected 'table' or 'json'.");

            return self::INVALID;
        }

        $live = (bool) $this->option('live');
        $dryRun = (bool) $this->option('dry-run');
        $updateBaseline = (bool) $this->option('update-baseline');
        $driverOption = $this->option('driver');
        $driverOverride = is_string($driverOption) && trim($driverOption) !== '' ? trim($driverOption) : null;

        /** @var list<string> $tables */
        $tables = is_array($this->option('table'))
            ? array_values(array_filter(array_map('strval', $this->option('table')), static fn (string $v): bool => trim($v) !== ''))
            : [];
        /** @var list<string> $capabilities */
        $capabilities = is_array($this->option('capability'))
            ? array_values(array_filter(array_map('strval', $this->option('capability')), static fn (string $v): bool => trim($v) !== ''))
            : [];

        $datasetPath = $this->resolveDatasetPath();

        if ($datasetPath === null) {
            $this->error('Unable to resolve AI eval dataset path.');

            return self::INVALID;
        }

        try {
            $datasets = AiEvalDataset::fromPath($datasetPath);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        $allCases = [];
        $datasetNames = [];

        foreach ($datasets as $dataset) {
            $datasetNames[] = $dataset->name;
            array_push($allCases, ...$dataset->cases);
        }

        $maxCases = max(1, ContainerConfig::int('tabula.ai.eval.max_cases', 200));

        if (count($allCases) > $maxCases) {
            $this->error("AI eval dataset exceeds tabula.ai.eval.max_cases ({$maxCases}).");

            return self::INVALID;
        }

        $combinedName = count($datasets) === 1 ? $datasets[0]->name : implode('+', $datasetNames);
        $combinedDataset = new AiEvalDataset($combinedName, $allCases);

        $baselineOpt = $this->option('baseline');
        $baselinePath = is_string($baselineOpt) && trim($baselineOpt) !== '' ? trim($baselineOpt) : null;
        $baselineData = null;

        if ($baselinePath !== null && ! $updateBaseline) {
            $baselineData = $this->readBaseline($baselinePath);

            if ($baselineData === null) {
                return self::INVALID;
            }
        }

        if ($dryRun) {
            try {
                $plannedCases = $this->runner->validateCases($combinedDataset, $tables, $capabilities);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::INVALID;
            }

            if ($plannedCases === []) {
                $this->error('No AI eval cases matched the provided filters.');

                return self::INVALID;
            }

            $this->renderDryRun($combinedName, $plannedCases, $format, $live, $driverOverride);

            return self::SUCCESS;
        }

        $configRepo = ContainerConfig::config();
        $savedConfig = $this->snapshotIsolatedConfig($configRepo);

        try {
            if ($configRepo !== null) {
                foreach ($this->isolatedConfigOverrides() as $key => $value) {
                    $configRepo->set($key, $value);
                }

                if ($driverOverride !== null) {
                    $configRepo->set('tabula.ai.driver', $driverOverride);
                }
            }

            try {
                $this->runner->validateConfiguration($combinedDataset, $tables, $capabilities);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::INVALID;
            }

            if ($live) {
                $effectiveDriver = strtolower(trim((string) ($driverOverride ?? ($configRepo?->get('tabula.ai.driver') ?? 'null'))));

                if ($effectiveDriver === '' || $effectiveDriver === 'null') {
                    $this->error('Live AI eval requires a non-null AI driver (tabula.ai.driver is currently "null").');

                    return self::INVALID;
                }

                try {
                    $resolvedDriver = $this->aiManager->driver($effectiveDriver);

                    if ($resolvedDriver instanceof NullAiDriver) {
                        $this->error("Live AI eval driver [{$effectiveDriver}] resolved to NullAiDriver.");

                        return self::INVALID;
                    }
                } catch (AiDriverUnavailableException $e) {
                    $this->error($e->getMessage());

                    return self::INVALID;
                }
            }

            $filteredCount = count($this->runner->filterCases($combinedDataset, $tables, $capabilities));

            if ($filteredCount === 0) {
                $this->error('No AI eval cases matched the provided filters.');

                return self::INVALID;
            }

            $report = $this->runner->run(
                dataset: $combinedDataset,
                live: $live,
                tables: $tables,
                capabilities: $capabilities,
                driverOverride: $driverOverride,
            );

            $thresholds = ContainerConfig::array('tabula.ai.eval.thresholds', []);
            $report = $report->withThresholdsAndBaseline($thresholds, $baselineData);

            if ($updateBaseline) {
                $targetBaseline = $baselinePath ?? rtrim((string) ContainerConfig::get('tabula.ai.eval.path', base_path('tabula/ai-evals')), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'baseline.json';
                $this->writeBaseline($targetBaseline, $report);
            }

            if ($format === 'json') {
                $this->line(json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            } else {
                $this->table(
                    ['ID', 'Table', 'Capability', 'Status', 'Result', 'Latency', 'Tokens', 'Fallback', 'Failures'],
                    $report->toTableRows(),
                );

                foreach ($report->toSummaryLines() as $line) {
                    $this->line($line);
                }
            }

            if ($report->hasErroredCases) {
                return self::FAILURE;
            }

            $enforce = ((bool) $this->option('fail-on-regression')
                || ContainerConfig::bool('tabula.ai.eval.fail_on_regression', true))
                && ! $updateBaseline;

            if ($enforce && ! $report->passesEnforcedThresholds()) {
                return self::FAILURE;
            }

            return self::SUCCESS;
        } finally {
            if ($configRepo !== null) {
                foreach ($savedConfig as $key => $value) {
                    $configRepo->set($key, $value);
                }
            }
        }
    }

    private function resolveDatasetPath(): ?string
    {
        $evalBasePath = rtrim((string) ContainerConfig::get('tabula.ai.eval.path', base_path('tabula/ai-evals')), DIRECTORY_SEPARATOR);
        $datasetOpt = $this->option('dataset');

        if (is_string($datasetOpt) && trim($datasetOpt) !== '') {
            $candidate = trim($datasetOpt);

            if (file_exists($candidate)) {
                return $candidate;
            }

            $underBase = $evalBasePath.DIRECTORY_SEPARATOR.$candidate;

            if (file_exists($underBase)) {
                return $underBase;
            }

            if (! str_ends_with($underBase, '.json') && file_exists($underBase.'.json')) {
                return $underBase.'.json';
            }

            return $candidate;
        }

        $defaultDataset = trim((string) ContainerConfig::get('tabula.ai.eval.default_dataset', 'golden'));

        if ($defaultDataset === '') {
            return null;
        }

        $jsonCandidate = $evalBasePath.DIRECTORY_SEPARATOR.(str_ends_with($defaultDataset, '.json') ? $defaultDataset : "{$defaultDataset}.json");

        if (is_file($jsonCandidate)) {
            return $jsonCandidate;
        }

        $dirCandidate = $evalBasePath.DIRECTORY_SEPARATOR.$defaultDataset;

        if (is_dir($dirCandidate)) {
            return $dirCandidate;
        }

        return $jsonCandidate;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readBaseline(string $path): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Baseline file [{$path}] does not exist or is not readable.");

            return null;
        }

        $raw = file_get_contents($path);

        if ($raw === false) {
            $this->error("Unable to read baseline file [{$path}].");

            return null;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->error("Malformed JSON in baseline file [{$path}]: {$e->getMessage()}");

            return null;
        }

        if (! is_array($decoded)) {
            $this->error("Baseline file [{$path}] must decode to a JSON object.");

            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function writeBaseline(string $path, AiEvalReport $report): void
    {
        $dir = dirname($path);

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents(
            $path,
            json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL,
        );
    }

    /**
     * @param  list<AiEvalCase>  $cases
     */
    private function renderDryRun(
        string $datasetName,
        array $cases,
        string $format,
        bool $live,
        ?string $driverOverride,
    ): void {
        if ($format === 'json') {
            $this->line(json_encode([
                'version' => 1,
                'dry_run' => true,
                'dataset' => $datasetName,
                'mode' => $live ? 'live' : 'deterministic',
                'driver' => $driverOverride ?? ($live ? (string) ContainerConfig::get('tabula.ai.driver', 'null') : 'fake'),
                'cases_count' => count($cases),
                'cases' => array_map(static fn (AiEvalCase $case): array => [
                    'id' => $case->id,
                    'table' => $case->table,
                    'capability' => $case->capability,
                ], $cases),
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return;
        }

        $this->table(
            ['ID', 'Table', 'Capability'],
            array_map(static fn (AiEvalCase $case): array => [$case->id, $case->table, $case->capability], $cases),
        );
        $this->info(sprintf('Dry-run validated %d case(s) in dataset [%s].', count($cases), $datasetName));
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotIsolatedConfig(?ConfigRepository $configRepo): array
    {
        if ($configRepo === null) {
            return [];
        }

        $keys = array_merge(array_keys($this->isolatedConfigOverrides()), ['tabula.ai.driver']);
        $snapshot = [];

        foreach ($keys as $key) {
            $snapshot[$key] = $configRepo->get($key);
        }

        return $snapshot;
    }

    /**
     * @return array<string, mixed>
     */
    private function isolatedConfigOverrides(): array
    {
        return AiEvalRunner::isolatedConfigOverrides();
    }
}
