<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ArtisanGeneratorsTest extends TestCase
{
    private string $tempBase;

    private string $originalBasePath;

    private string $originalAppPath;

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        $this->originalBasePath = $this->app->basePath();
        $this->originalAppPath = $this->app->path();

        $this->tempBase = sys_get_temp_dir().'/tabula-gen-'.bin2hex(random_bytes(6));
        (new Filesystem)->ensureDirectoryExists($this->tempBase.'/app');
        (new Filesystem)->ensureDirectoryExists($this->tempBase.'/resources');

        $this->app->setBasePath($this->tempBase);
        $this->app->useAppPath($this->tempBase.'/app');
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBasePath);
        $this->app->useAppPath($this->originalAppPath);

        if (is_dir($this->tempBase)) {
            (new Filesystem)->deleteDirectory($this->tempBase);
        }

        parent::tearDown();
    }

    public function test_make_table_command_generates_table_with_authorize_model_introspection_and_route_snippet(): void
    {
        $this->artisan('make:table', [
            'name' => 'OrdersTable',
            '--model' => Order::class,
            '--route' => true,
        ])
            ->expectsOutputToContain('Route::table(')
            ->assertExitCode(0);

        $file = $this->tempBase.'/app/Tables/OrdersTable.php';
        $this->assertFileExists($file);

        $contents = (string) file_get_contents($file);
        $this->assertStringContainsString('declare(strict_types=1);', $contents);
        $this->assertStringContainsString('namespace App\Tables;', $contents);
        $this->assertStringContainsString('public function authorize(Request $request): bool', $contents);
        $this->assertStringContainsString('Order::query()', $contents);
        $this->assertStringContainsString("TextColumn::make('order_number')", $contents);

        // Fails without --force when target already exists.
        $this->artisan('make:table', ['name' => 'OrdersTable'])
            ->assertExitCode(1);

        // Succeeds with --force.
        $this->artisan('make:table', ['name' => 'OrdersTable', '--force' => true])
            ->assertExitCode(0);
    }

    public function test_make_table_component_command_generates_php_and_optional_vue_and_interactive_stubs(): void
    {
        $this->artisan('make:table-component', [
            'name' => 'TruncatedText',
            '--extends' => 'TextCell',
            '--vue' => true,
            '--interactive' => true,
        ])->assertExitCode(0);

        $phpFile = $this->tempBase.'/app/Tables/Components/TruncatedTextCell.php';
        $vueFile = $this->tempBase.'/resources/js/components/tables/TruncatedTextCell.vue';

        $this->assertFileExists($phpFile);
        $this->assertFileExists($vueFile);

        $phpContents = (string) file_get_contents($phpFile);
        $this->assertStringContainsString('namespace App\Tables\Components;', $phpContents);
        $this->assertStringContainsString('class TruncatedTextCell extends TextCell', $phpContents);
        $this->assertStringContainsString("return 'app:truncated-text';", $phpContents);
        $this->assertStringContainsString("ComponentInteraction::make('update')", $phpContents);

        $vueContents = (string) file_get_contents($vueFile);
        $this->assertStringContainsString('CellComponentProps', $vueContents);
        $this->assertStringContainsString("props.invoke('update'", $vueContents);

        // --row generates a RowComponent subclass.
        $this->artisan('make:table-component', [
            'name' => 'Highlight',
            '--row' => true,
        ])->assertExitCode(0);

        $rowFile = $this->tempBase.'/app/Tables/Components/HighlightRow.php';
        $this->assertFileExists($rowFile);
        $this->assertStringContainsString('class HighlightRow extends RowComponent', (string) file_get_contents($rowFile));
    }
}
