<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/**
 * Interactive / CI setup command publishing config, migrations, and Vite/Tailwind/TypeScript wiring.
 */
final class InstallCommand extends Command
{
    private const array VALID_TRANSPORTS = ['tanstack-query', 'inertia', 'fetch'];

    private const array VALID_PREFERENCES = ['client', 'session', 'database', 'null'];

    protected $signature = 'tabula:install
                            {--transport= : Default frontend transport (tanstack-query, inertia, fetch)}
                            {--preferences= : Default preference driver (client, session, database, null)}
                            {--patch : Patch vite.config.ts, tsconfig.json, and resources/css/app.css when present}
                            {--migrate : Run database migrations when the database preference driver is selected}
                            {--force : Overwrite existing published files}';

    protected $description = 'Install and configure Tabula for Laravel, Inertia, Vue 3, and Tailwind CSS v4';

    public function __construct(
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $transport = $this->resolveOptionOrChoice(
            'transport',
            self::VALID_TRANSPORTS,
            'tanstack-query',
            'Select the default frontend transport',
        );

        if ($transport === null) {
            return self::FAILURE;
        }

        $preferences = $this->resolveOptionOrChoice(
            'preferences',
            self::VALID_PREFERENCES,
            'client',
            'Select the default preference store driver',
        );

        if ($preferences === null) {
            return self::FAILURE;
        }

        $force = (bool) $this->option('force');

        $this->call('vendor:publish', [
            '--tag' => 'tabula-config',
            '--force' => $force,
        ]);

        $this->updatePublishedConfig($transport, $preferences);

        if ($preferences === 'database') {
            $this->call('vendor:publish', [
                '--tag' => 'tabula-migrations',
                '--force' => $force,
            ]);

            $shouldMigrate = (bool) $this->option('migrate')
                || ($this->input->isInteractive() && $this->confirm('Run published Tabula database migrations now?', false));

            if ($shouldMigrate) {
                $this->call('migrate');
            }
        }

        $vendorDir = $this->resolveVendorDir();
        $this->checkFrontendPeerDependencies($transport);

        if ((bool) $this->option('patch')) {
            $this->patchFrontendWiring($vendorDir);
        } else {
            $this->printWiringInstructions($vendorDir);
        }

        $this->info("Tabula installed (transport: {$transport}, preferences: {$preferences}).");

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $allowed
     */
    private function resolveOptionOrChoice(
        string $optionName,
        array $allowed,
        string $default,
        string $question,
    ): ?string {
        $raw = $this->option($optionName);

        if (is_string($raw) && $raw !== '') {
            $normalized = strtolower(trim($raw));

            if (! in_array($normalized, $allowed, true)) {
                $this->error(sprintf(
                    'Invalid --%s value [%s]. Allowed values: %s.',
                    $optionName,
                    $raw,
                    implode(', ', $allowed),
                ));

                return null;
            }

            return $normalized;
        }

        if (! $this->input->isInteractive()) {
            return $default;
        }

        $chosen = (string) $this->choice($question, $allowed, $default);

        return in_array($chosen, $allowed, true) ? $chosen : $default;
    }

    private function updatePublishedConfig(string $transport, string $preferences): void
    {
        $configPath = $this->laravel->configPath('tabula.php');

        if (! $this->files->exists($configPath)) {
            return;
        }

        $contents = $this->files->get($configPath);
        $updated = preg_replace(
            "/'transport'\s*=>\s*env\('TABULA_TRANSPORT',\s*'[^']*'\)/",
            "'transport' => env('TABULA_TRANSPORT', '{$transport}')",
            $contents,
            1,
        ) ?? $contents;

        $updated = preg_replace(
            "/'driver'\s*=>\s*env\('TABULA_PREFERENCE_DRIVER',\s*'[^']*'\)/",
            "'driver' => env('TABULA_PREFERENCE_DRIVER', '{$preferences}')",
            $updated,
            1,
        ) ?? $updated;

        if ($updated !== $contents) {
            $this->files->put($configPath, $updated);
        }
    }

    private function checkFrontendPeerDependencies(string $transport): void
    {
        $packageJsonPath = $this->laravel->basePath('package.json');

        if (! $this->files->exists($packageJsonPath)) {
            $this->warn('No package.json found; skipping frontend peer-dependency inspection.');

            return;
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($this->files->get($packageJsonPath), true);

        if (! is_array($decoded)) {
            return;
        }

        $installed = array_merge(
            is_array($decoded['dependencies'] ?? null) ? $decoded['dependencies'] : [],
            is_array($decoded['devDependencies'] ?? null) ? $decoded['devDependencies'] : [],
        );

        $required = ['vue', '@tanstack/vue-table'];

        if ($transport === 'tanstack-query') {
            $required[] = '@tanstack/vue-query';
        } elseif ($transport === 'inertia') {
            $required[] = '@inertiajs/vue3';
        }

        $missing = [];

        foreach ($required as $pkg) {
            if (! array_key_exists($pkg, $installed)) {
                $missing[] = $pkg;
            }
        }

        if ($missing !== []) {
            $this->warn('Missing frontend peer dependencies: '.implode(', ', $missing));
            $this->line('Run: npm install '.implode(' ', $missing));
        } else {
            $this->line('Frontend peer dependencies verified.');
        }
    }

    private function resolveVendorDir(): string
    {
        $composerPath = $this->laravel->basePath('composer.json');

        if ($this->files->exists($composerPath)) {
            /** @var array<string, mixed>|null $decoded */
            $decoded = json_decode($this->files->get($composerPath), true);
            $dir = $decoded['config']['vendor-dir'] ?? null;

            if (is_string($dir) && trim($dir) !== '') {
                return trim($dir, '/');
            }
        }

        return 'vendor';
    }

    private function patchFrontendWiring(string $vendorDir): void
    {
        $this->patchViteConfig($vendorDir);
        $this->patchTsConfig($vendorDir);
        $this->patchAppCss($vendorDir);
    }

    private function patchViteConfig(string $vendorDir): void
    {
        $candidates = ['vite.config.ts', 'vite.config.js'];

        foreach ($candidates as $filename) {
            $path = $this->laravel->basePath($filename);

            if (! $this->files->exists($path)) {
                continue;
            }

            $contents = $this->files->get($path);

            if (str_contains($contents, 'resurgencebird/tabulaplus/resources/js/vite-plugin.mjs')) {
                return;
            }

            $importLine = "import tabula from './{$vendorDir}/resurgencebird/tabulaplus/resources/js/vite-plugin.mjs';\n";

            if (preg_match('/^(import\s+.+\n)/m', $contents) === 1) {
                $contents = preg_replace('/(import\s+[^\n]+\n)(?!import\s)/s', "$1{$importLine}", $contents, 1) ?? ($importLine.$contents);
            } else {
                $contents = $importLine.$contents;
            }

            $contents = preg_replace('/plugins\s*:\s*\[/', "plugins: [\n        tabula(),", $contents, 1) ?? $contents;
            $this->files->put($path, $contents);
            $this->line("Patched {$filename}.");

            return;
        }
    }

    private function patchTsConfig(string $vendorDir): void
    {
        $path = $this->laravel->basePath('tsconfig.json');

        if (! $this->files->exists($path)) {
            return;
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($this->files->get($path), true);

        if (! is_array($decoded)) {
            return;
        }

        $compilerOptions = is_array($decoded['compilerOptions'] ?? null) ? $decoded['compilerOptions'] : [];
        $paths = is_array($compilerOptions['paths'] ?? null) ? $compilerOptions['paths'] : [];
        $paths['@tabula'] = ["./{$vendorDir}/resurgencebird/tabulaplus/resources/js/index.ts"];
        $paths['@tabula/*'] = ["./{$vendorDir}/resurgencebird/tabulaplus/resources/js/*"];
        $compilerOptions['paths'] = $paths;
        $decoded['compilerOptions'] = $compilerOptions;

        $this->files->put($path, json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        $this->line('Patched tsconfig.json.');
    }

    private function patchAppCss(string $vendorDir): void
    {
        $path = $this->laravel->resourcePath('css/app.css');

        if (! $this->files->exists($path)) {
            return;
        }

        $contents = $this->files->get($path);
        $import = "@import \"../../{$vendorDir}/resurgencebird/tabulaplus/resources/css/tabula.css\";";

        if (str_contains($contents, 'resurgencebird/tabulaplus/resources/css/tabula.css')) {
            return;
        }

        $updated = str_contains($contents, '@import "tailwindcss";')
            ? str_replace('@import "tailwindcss";', "@import \"tailwindcss\";\n{$import}", $contents)
            : rtrim($contents)."\n{$import}\n";

        $this->files->put($path, $updated);
        $this->line('Patched resources/css/app.css.');
    }

    private function printWiringInstructions(string $vendorDir): void
    {
        $this->line('');
        $this->line('Add to vite.config.ts:');
        $this->line("  import tabula from './{$vendorDir}/resurgencebird/tabulaplus/resources/js/vite-plugin.mjs'");
        $this->line('  plugins: [..., tabula()]');
        $this->line('');
        $this->line('Add to tsconfig.json compilerOptions.paths:');
        $this->line("  \"@tabula\": [\"./{$vendorDir}/resurgencebird/tabulaplus/resources/js/index.ts\"]");
        $this->line("  \"@tabula/*\": [\"./{$vendorDir}/resurgencebird/tabulaplus/resources/js/*\"]");
        $this->line('');
        $this->line('Add to resources/css/app.css:');
        $this->line("  @import \"../../{$vendorDir}/resurgencebird/tabulaplus/resources/css/tabula.css\";");
    }
}
