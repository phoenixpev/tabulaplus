<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Tabula\Components\CellComponent;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Components\RowComponent;

/**
 * Artisan command scaffolding a paired PHP CellComponent (or RowComponent) and optional Vue component.
 */
final class MakeTableComponentCommand extends Command
{
    protected $signature = 'make:table-component
                            {name : The component class name (e.g. TruncatedText)}
                            {--extends=CellComponent : Parent PHP component class (e.g. TextCell, NumberCell)}
                            {--row : Generate a RowComponent instead of a CellComponent}
                            {--vue : Also scaffold a typed Vue 3 component}
                            {--interactive : Pre-wire a sample ComponentInteraction in PHP and invoke() in Vue}
                            {--force : Overwrite existing files if they already exist}';

    protected $description = 'Create a new Tabula cell or row component';

    public function __construct(
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $rawName = trim((string) $this->argument('name'));
        $normalized = ltrim(str_replace('/', '\\', $rawName), '\\');
        $segments = explode('\\', $normalized);
        $baseName = array_pop($segments);

        if ($baseName === '') {
            $this->error('Component name cannot be empty.');

            return self::FAILURE;
        }

        $isRow = (bool) $this->option('row');
        $suffix = $isRow ? 'Row' : 'Cell';
        $className = str_ends_with($baseName, $suffix) ? $baseName : $baseName.$suffix;
        $stem = preg_replace('/(Cell|Row)$/', '', $className) ?: $className;
        $componentKey = 'app:'.Str::kebab($stem);

        $subNamespace = $segments !== [] ? '\\'.implode('\\', $segments) : '';
        $namespace = 'App\\Tables\\Components'.$subNamespace;
        $relativePath = ($segments !== [] ? implode('/', $segments).'/' : '').$className.'.php';
        $phpPath = $this->laravel->path('Tables/Components/'.$relativePath);

        if ($this->files->exists($phpPath) && ! (bool) $this->option('force')) {
            $this->error("Component [{$phpPath}] already exists. Use --force to overwrite.");

            return self::FAILURE;
        }

        $extendsOption = trim((string) ($this->option('extends') ?: ($isRow ? 'RowComponent' : 'CellComponent')));
        $parentFqcn = $this->resolveParentClass($extendsOption, $isRow);
        $parentShort = class_basename($parentFqcn);

        $imports = ["use {$parentFqcn};"];
        $interactionsMethod = '';

        $interactive = (bool) $this->option('interactive');

        if ($interactive) {
            $imports[] = 'use '.ComponentInteraction::class.';';
            $imports[] = 'use '.ComponentInteractionResult::class.';';
            $interactionsMethod = <<<'PHP'

    /**
     * @return list<ComponentInteraction>
     */
    public function interactions(): array
    {
        return [
            ComponentInteraction::make('update')
                ->rules(['required', 'string'])
                ->handle(static function (mixed $row, array $payload): ComponentInteractionResult {
                    return ComponentInteractionResult::updated($row);
                }),
        ];
    }
PHP;
        }

        $imports = array_values(array_unique($imports));
        sort($imports);

        $phpStub = $this->files->get($this->resolveStubPath('cell-component.php.stub'));
        $phpContent = str_replace(
            ['{{ namespace }}', '{{ imports }}', '{{ class }}', '{{ extends }}', '{{ componentKey }}', '{{ interactionsMethod }}'],
            [$namespace, implode("\n", $imports)."\n", $className, $parentShort, $componentKey, $interactionsMethod],
            $phpStub,
        );

        $this->files->ensureDirectoryExists(dirname($phpPath));
        $this->files->put($phpPath, $phpContent);
        $this->info("PHP component [{$namespace}\\{$className}] created at [{$phpPath}].");

        if ((bool) $this->option('vue')) {
            $vueRelative = ($segments !== [] ? implode('/', $segments).'/' : '').$className.'.vue';
            $vuePath = $this->laravel->resourcePath('js/components/tables/'.$vueRelative);

            if ($this->files->exists($vuePath) && ! (bool) $this->option('force')) {
                $this->error("Vue component [{$vuePath}] already exists. Use --force to overwrite.");

                return self::FAILURE;
            }

            $scriptBody = '';
            $templateBody = '';

            if ($interactive) {
                $scriptBody = <<<'TS'

async function onUpdate(nextValue: unknown): Promise<void> {
  await props.invoke('update', { value: nextValue })
}
TS;
                $templateBody = <<<'HTML'
    <button
      v-if="props.allowedInteractions.includes('update')"
      type="button"
      :disabled="props.isBusy"
      @click="onUpdate(props.value)"
    >
      Update
    </button>
HTML;
                $scriptBody .= "\n";
                $templateBody .= "\n";
            }

            $vueStub = $this->files->get($this->resolveStubPath('cell-component.vue.stub'));
            $vueContent = str_replace(
                ['{{ scriptBody }}', '{{ templateBody }}'],
                [$scriptBody, $templateBody],
                $vueStub,
            );

            $this->files->ensureDirectoryExists(dirname($vuePath));
            $this->files->put($vuePath, $vueContent);
            $this->info("Vue component created at [{$vuePath}] (key: '{$componentKey}').");
        }

        return self::SUCCESS;
    }

    private function resolveParentClass(string $extends, bool $isRow): string
    {
        if ($isRow && $extends === 'CellComponent') {
            return RowComponent::class;
        }

        if ($extends === 'CellComponent') {
            return CellComponent::class;
        }

        if ($extends === 'RowComponent') {
            return RowComponent::class;
        }

        if (str_contains($extends, '\\')) {
            return ltrim($extends, '\\');
        }

        $builtInCell = "Tabula\\Components\\Cells\\{$extends}";

        if (class_exists($builtInCell)) {
            return $builtInCell;
        }

        $builtInComponent = "Tabula\\Components\\{$extends}";

        if (class_exists($builtInComponent)) {
            return $builtInComponent;
        }

        return "App\\Tables\\Components\\{$extends}";
    }

    private function resolveStubPath(string $stub): string
    {
        $custom = $this->laravel->basePath("stubs/tabula/{$stub}");

        if ($this->files->exists($custom)) {
            return $custom;
        }

        return dirname(__DIR__, 2)."/stubs/{$stub}";
    }
}
