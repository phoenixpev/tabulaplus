<?php

declare(strict_types=1);

namespace Tabula\Console\Concerns;

/**
 * Shared Artisan stub resolution checking application overrides before package defaults.
 *
 * @internal
 */
trait ResolvesTableStubs
{
    protected function resolveStubPath(string $stub): string
    {
        $custom = $this->laravel->basePath("stubs/tabula/{$stub}");

        if ($this->files->exists($custom)) {
            return $custom;
        }

        return dirname(__DIR__, 3)."/stubs/{$stub}";
    }
}
