<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\DeleteAction;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\SelectFilter;
use Tabula\Security\TableGuardrails;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\TabulaServiceProvider;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ArtisanCliSuiteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_install_types_inspect_fixtures_and_diff_components_commands(): void
    {
        $files = new Filesystem;
        $tmpDir = sys_get_temp_dir().'/tabula_cli_'.uniqid('', true);
        $files->makeDirectory($tmpDir.'/resources/css', 0755, true);
        $files->makeDirectory($tmpDir.'/resources/js/vendor/tabula/components', 0755, true);
        $files->makeDirectory($tmpDir.'/config', 0755, true);
        $files->makeDirectory($tmpDir.'/database/migrations', 0755, true);

        $originalBase = $this->app->basePath();
        $originalConfig = $this->app->configPath();
        $originalDatabase = $this->app->databasePath();
        $provider = new TabulaServiceProvider($this->app);

        try {
            $files->put($tmpDir.'/vite.config.ts', "import vue from '@vitejs/plugin-vue';\nexport default { plugins: [vue()] };\n");
            $files->put($tmpDir.'/tsconfig.json', json_encode(['compilerOptions' => ['paths' => ['@/*' => ['./resources/js/*']]]], JSON_PRETTY_PRINT));
            $files->put($tmpDir.'/resources/css/app.css', "@import \"tailwindcss\";\n");
            $files->put($tmpDir.'/package.json', json_encode([
                'dependencies' => [
                    'vue' => '^3.5.0',
                    '@tanstack/vue-table' => '^9.0.0',
                    '@inertiajs/vue3' => '^3.0.0',
                ],
                'devDependencies' => [
                    'tailwindcss' => '^4.0.0',
                    'typescript' => '^6.0.0',
                ],
            ], JSON_PRETTY_PRINT));

            $this->app->setBasePath($tmpDir);
            $this->app->useConfigPath($tmpDir.'/config');
            $this->app->useDatabasePath($tmpDir.'/database');
            $provider->registerPublishables();

            // 1. tabula:install patches vite/tsconfig/css & publishes config/migrations.
            $this->artisan('tabula:install', [
                '--no-interaction' => true,
                '--transport' => 'inertia',
                '--preferences' => 'database',
                '--patch' => true,
                '--force' => true,
            ])->assertExitCode(0);

            $viteContents = $files->get($tmpDir.'/vite.config.ts');
            $this->assertStringContainsString('./vendor/resurgencebird/tabulaplus/resources/js/vite-plugin.mjs', $viteContents);
            $this->assertStringContainsString('tabula()', $viteContents);

            $tsconfig = json_decode($files->get($tmpDir.'/tsconfig.json'), true);
            $this->assertSame(['./vendor/resurgencebird/tabulaplus/resources/js/index.ts'], $tsconfig['compilerOptions']['paths']['@tabula']);
            $this->assertSame(['./vendor/resurgencebird/tabulaplus/resources/js/*'], $tsconfig['compilerOptions']['paths']['@tabula/*']);

            $appCss = $files->get($tmpDir.'/resources/css/app.css');
            $this->assertStringContainsString('../../vendor/resurgencebird/tabulaplus/resources/css/tabula.css', $appCss);

            $publishedCfg = $files->get($tmpDir.'/config/tabula.php');
            $this->assertStringContainsString("'transport' => env('TABULA_TRANSPORT', 'inertia')", $publishedCfg);
            $this->assertStringContainsString("'driver' => env('TABULA_PREFERENCE_DRIVER', 'database')", $publishedCfg);

            // Running --patch a second time is idempotent.
            $this->artisan('tabula:install', [
                '--no-interaction' => true,
                '--transport' => 'inertia',
                '--preferences' => 'client',
                '--patch' => true,
                '--force' => true,
            ])->assertExitCode(0);
            $this->assertSame(1, substr_count($files->get($tmpDir.'/vite.config.ts'), 'vite-plugin.mjs'));

            // 2. tabula:diff-components compares ejected file against upstream.
            $upstreamDataTable = dirname(__DIR__, 2).'/resources/js/components/DataTable.vue';
            if ($files->exists($upstreamDataTable)) {
                $files->put($tmpDir.'/resources/js/vendor/tabula/components/DataTable.vue', $files->get($upstreamDataTable)."\n<!-- local tweak -->\n");
                $this->artisan('tabula:diff-components', ['--stat' => true, '--component' => 'DataTable.vue'])
                    ->expectsOutputToContain('Modified: DataTable.vue')
                    ->assertExitCode(0);
            }
        } finally {
            $this->app->setBasePath($originalBase);
            $this->app->useConfigPath($originalConfig);
            $this->app->useDatabasePath($originalDatabase);
            $provider->registerPublishables();
            $files->deleteDirectory($tmpDir);
        }

        // 3. tabula:types + --check (including ->dynamic() Record<string, unknown> and SelectCell::multiple() string[] emission).
        Route::table('/cli-orders', CliHealthyOrdersTable::class)->name('cli.orders');
        Route::table('/cli-select-types', CliSelectTypesTable::class)->name('cli.select_types');
        $typesOut = sys_get_temp_dir().'/tabula_types_'.uniqid('', true).'.d.ts';

        try {
            $this->artisan('tabula:types', ['--output' => $typesOut])
                ->assertExitCode(0);

            $dts = $files->get($typesOut);
            $this->assertStringContainsString('export type CliHealthyOrdersTableCells = {', $dts);
            $this->assertStringContainsString('& Record<string, unknown>;', $dts);
            $this->assertStringContainsString('export interface CliHealthyOrdersTableFilters', $dts);
            $this->assertStringContainsString('export type CliHealthyOrdersTablePayload =', $dts);
            $this->assertStringContainsString('export interface CliSelectTypesTableCells {', $dts);
            $this->assertStringContainsString('    status: string | null;', $dts);
            $this->assertStringContainsString('    multi_statuses: string[];', $dts);

            $this->artisan('tabula:types', ['--output' => $typesOut, '--check' => true])
                ->assertExitCode(0);

            $files->put($typesOut, $dts."\n// tampered\n");
            $this->artisan('tabula:types', ['--output' => $typesOut, '--check' => true])
                ->assertExitCode(1);
        } finally {
            if ($files->exists($typesOut)) {
                @unlink($typesOut);
            }
        }

        // 4. tabula:inspect outputs SQL, columns, filters, tabs, and routes.
        $this->artisan('tabula:inspect', ['table' => CliHealthyOrdersTable::class])
            ->expectsOutputToContain('DataSource: Eloquent')
            ->expectsOutputToContain('Sample SQL:')
            ->assertExitCode(0);

        // 5. tabula:fixtures writes serialized JSON fixture.
        Order::create(['order_number' => 'ORD-FIX-1', 'status' => 'pending', 'amount_cents' => 1200]);
        $fixtureOut = sys_get_temp_dir().'/tabula_fixture_'.uniqid('', true).'.json';

        try {
            $this->artisan('tabula:fixtures', [
                'table' => CliHealthyOrdersTable::class,
                '--output' => $fixtureOut,
                '--pretty' => true,
            ])->assertExitCode(0);

            $fixture = json_decode($files->get($fixtureOut), true);
            $this->assertSame(1, $fixture['contract_version']);
            $this->assertSame('ORD-FIX-1', $fixture['data'][0]['cells']['order_number']);
        } finally {
            if ($files->exists($fixtureOut)) {
                @unlink($fixtureOut);
            }
        }
    }

    public function test_doctor_command_flags_unhealthy_tables_in_strict_mode_and_passes_healthy_tables(): void
    {
        Route::table('/cli-healthy', CliHealthyOrdersTable::class)->name('cli.healthy');

        // Notice emitted for SQLite guardrails, exit 0 even with --strict on healthy table.
        $this->artisan('tabula:doctor', ['--strict' => true])
            ->expectsOutputToContain('no-op on SQLite')
            ->assertExitCode(0);

        // Now mount an unhealthy table with unindexed sort, missing eager load, unsafe cursor sort, and guest mutation!
        Route::table('/cli-unhealthy', CliUnhealthyOrdersTable::class)->name('cli.unhealthy');

        $this->artisan('tabula:doctor', ['--strict' => true])
            ->expectsOutputToContain('has no database index')
            ->expectsOutputToContain("missing ->with(['customer'])")
            ->expectsOutputToContain('requires ->coalesce(...)')
            ->expectsOutputToContain('mutating table allows guest')
            ->assertExitCode(1);
    }
}

final class CliHealthyOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null || app()->runningInConsole();
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('id')->sortable(),
            TextColumn::make('order_number')->sortable()->unindexedOk(),
            MoneyColumn::make('amount_cents'),
            BooleanColumn::make('is_priority'),
            TextColumn::make('custom_fields')->dynamic(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('pending', 'Pending')->matchesValue('status', 'pending'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->guardrails(static fn (TableGuardrails $g) => $g->maxExecutionMs(3000));
    }
}

final class CliUnhealthyOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('customer.name'),
            TextColumn::make('notes')->sortable()->nulls(NullsPosition::Last),
            ComputedColumn::make('calc')
                ->value(static fn (Order $o): string => $o->order_number)
                ->component(EditableTextCell::make()),
        ];
    }

    public function rowActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->paginationMode(PaginationMode::LoadMore);
    }
}

final class CliSelectTypesTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('status')->component(
                SelectCell::make()->options(['pending' => 'Pending', 'completed' => 'Completed']),
            ),
            TextColumn::make('multi_statuses')->component(
                SelectCell::make()->multiple()->options(['pending' => 'Pending', 'completed' => 'Completed']),
            ),
        ];
    }
}
