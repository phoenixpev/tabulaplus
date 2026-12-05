<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;

/**
 * Exports real PHP-serialized TableInitialPayload JSON fixtures for Vitest and Playwright frontend test suites.
 */
final class GenerateFixturesCommand extends Command
{
    protected $signature = 'tabula:fixtures
                            {table : Table class name or FQCN}
                            {--output= : Output JSON file path}
                            {--pretty : Pretty-print JSON output}';

    protected $description = 'Export a serialized TableInitialPayload JSON fixture from an AbstractTable';

    public function __construct(
        private readonly Filesystem $files,
        private readonly TableDiscoverer $discoverer,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $tableArg = (string) $this->argument('table');
        $tableClass = $this->discoverer->resolveClass($tableArg);

        if ($tableClass === null) {
            $this->error("Table [{$tableArg}] could not be resolved.");

            return self::FAILURE;
        }

        $table = $this->laravel->make($tableClass);
        $payload = $table->toInertiaProp(Request::create('/'));

        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES;

        if ((bool) $this->option('pretty')) {
            $flags |= JSON_PRETTY_PRINT;
        }

        $json = json_encode($payload, $flags)."\n";
        $outputOpt = $this->option('output');

        if (is_string($outputOpt) && trim($outputOpt) !== '') {
            $target = trim($outputOpt);
            $this->files->ensureDirectoryExists(dirname($target));
            $this->files->put($target, $json);
            $this->info("Exported fixture for [{$tableClass}] to [{$target}].");

            return self::SUCCESS;
        }

        $this->output->write($json);

        return self::SUCCESS;
    }
}
