<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/**
 * Compares locally ejected styled Vue components against current upstream package components.
 */
final class DiffComponentsCommand extends Command
{
    protected $signature = 'tabula:diff-components
                            {--stat : Show summary diff statistics only}
                            {--component= : Inspect a single component filename}';

    protected $description = 'Diff locally ejected Tabula Vue components against upstream package versions';

    public function __construct(
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $ejectedRoot = $this->laravel->resourcePath('js/vendor/tabula/components');
        $upstreamRoot = dirname(__DIR__, 2).'/resources/js/components';

        if (! $this->files->isDirectory($ejectedRoot)) {
            $this->info("No ejected Tabula components found at [{$ejectedRoot}].");

            return self::SUCCESS;
        }

        $targetComponent = $this->option('component');
        $statOnly = (bool) $this->option('stat');

        $ejectedFiles = $this->collectRelativeFiles($ejectedRoot);
        $upstreamFiles = $this->files->isDirectory($upstreamRoot)
            ? $this->collectRelativeFiles($upstreamRoot)
            : [];

        if (is_string($targetComponent) && trim($targetComponent) !== '') {
            $target = ltrim(trim($targetComponent), '/');

            if (! isset($ejectedFiles[$target])) {
                $this->error("Ejected component [{$target}] not found in [{$ejectedRoot}].");

                return self::FAILURE;
            }

            $ejectedFiles = [$target => $ejectedFiles[$target]];
        }

        $modifiedCount = 0;

        foreach ($ejectedFiles as $relative => $ejectedPath) {
            if (! isset($upstreamFiles[$relative])) {
                $this->warn("Local only: {$relative}");

                continue;
            }

            $localContents = $this->files->get($ejectedPath);
            $upstreamContents = $this->files->get($upstreamFiles[$relative]);

            if ($localContents === $upstreamContents) {
                $this->line("Unchanged: {$relative}");

                continue;
            }

            $modifiedCount++;
            $stats = $this->computeLineStats($upstreamContents, $localContents);
            $this->info("Modified: {$relative} (+{$stats['added']} -{$stats['removed']})");

            if (! $statOnly) {
                $this->renderSimpleDiff($upstreamContents, $localContents, $relative);
            }
        }

        if ($modifiedCount === 0) {
            $this->info('All ejected components match upstream.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, string>
     */
    private function collectRelativeFiles(string $root): array
    {
        $map = [];
        $normalizedRoot = rtrim($root, '/').'/';

        foreach ($this->files->allFiles($root) as $file) {
            $full = $file->getRealPath() ?: $file->getPathname();
            $relative = str_starts_with($full, $normalizedRoot)
                ? substr($full, strlen($normalizedRoot))
                : $file->getRelativePathname();
            $map[$relative] = $full;
        }

        ksort($map);

        return $map;
    }

    /**
     * @return array{added: int, removed: int}
     */
    private function computeLineStats(string $upstream, string $local): array
    {
        $upLines = explode("\n", str_replace("\r\n", "\n", $upstream));
        $locLines = explode("\n", str_replace("\r\n", "\n", $local));

        $removed = count(array_diff($upLines, $locLines));
        $added = count(array_diff($locLines, $upLines));

        return [
            'added' => $added,
            'removed' => $removed,
        ];
    }

    private function renderSimpleDiff(string $upstream, string $local, string $relative): void
    {
        $upLines = explode("\n", str_replace("\r\n", "\n", $upstream));
        $locLines = explode("\n", str_replace("\r\n", "\n", $local));
        $max = max(count($upLines), count($locLines));

        $this->line("--- upstream/{$relative}");
        $this->line("+++ local/{$relative}");

        for ($i = 0; $i < $max; $i++) {
            $up = $upLines[$i] ?? null;
            $loc = $locLines[$i] ?? null;

            if ($up === $loc) {
                continue;
            }

            if ($up !== null) {
                $this->line('- '.$up);
            }

            if ($loc !== null) {
                $this->line('+ '.$loc);
            }
        }
    }
}
