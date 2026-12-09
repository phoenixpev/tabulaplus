<?php

declare(strict_types=1);

namespace Tabula\Plugins;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\FormulaColumn;
use Tabula\Contracts\FormulaColumnProvider;
use Tabula\Contracts\TablePlugin;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Formulas\DatabaseFormulaColumnProvider;
use Tabula\Formulas\FormulaColumnDefinition;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;

/**
 * Registers dynamic tenant/user formula columns and FormulaColumnsConfig onto TableBuilder.
 */
final readonly class FormulaColumnsPlugin implements TablePlugin
{
    public function __construct(
        public FormulaColumnsConfig $config,
    ) {}

    public static function configure(Closure $callback): self
    {
        $config = FormulaColumnsConfig::make();
        $callback($config);

        return new self($config);
    }

    public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void
    {
        $builder->setFormulaColumnsConfig($this->config);

        $provider = $this->resolveProvider();
        $builder->setFormulaColumnProvider($provider);

        $tenantToken = $this->resolveTenantToken($request, $provider);

        if ($tenantToken !== null) {
            $builder->addTenantScopeToken('formula_columns', $tenantToken);
        }

        if ($provider === null) {
            return;
        }

        $builder->addSchemaFingerprintPart('formula_columns', $provider->fingerprintFor($table, $request));

        $definitions = $provider->formulasFor($table, $request);
        $maxColumns = $this->config->getMaxColumns();

        if (count($definitions) > $maxColumns) {
            usort($definitions, static function (FormulaColumnDefinition $a, FormulaColumnDefinition $b): int {
                $posCmp = $a->position <=> $b->position;

                return $posCmp !== 0 ? $posCmp : strcmp($a->key, $b->key);
            });
            $definitions = array_slice($definitions, 0, $maxColumns);
            $this->logWarning('Tabula formula columns exceeded limit and were truncated.', [
                'table' => $table->name(),
                'limit' => $maxColumns,
            ]);
        }

        foreach ($definitions as $def) {
            if ($builder->hasColumn($def->key)) {
                $this->logWarning('Tabula formula column key collided with existing column and was skipped.', [
                    'table' => $table->name(),
                    'key' => $def->key,
                ]);

                continue;
            }

            $allowSql = $def->sqlSortable && $this->config->allowsSqlCompilation();

            $column = FormulaColumn::make($def->key, $def->label)
                ->formulaId($def->id)
                ->expression($def->expression)
                ->formatOutput(
                    format: $def->format,
                    decimals: $def->decimals,
                    currency: $def->currency,
                    suffix: $def->suffix,
                    dateFormat: $def->dateFormat,
                    inCents: $def->inCents,
                )
                ->compileToSql($allowSql)
                ->sortable($allowSql);

            $builder->addColumn($column);
        }
    }

    public function resolveProvider(): ?FormulaColumnProvider
    {
        $provider = $this->config->getProvider();

        if ($provider === null) {
            return null;
        }

        if (is_string($provider)) {
            $resolved = Container::getInstance()->make($provider);

            if (! $resolved instanceof FormulaColumnProvider) {
                throw new InvalidArgumentException("Formula column provider [{$provider}] must implement ".FormulaColumnProvider::class.'.');
            }

            $provider = $resolved;
        }

        if ($provider instanceof DatabaseFormulaColumnProvider) {
            return $provider->withScoping(
                $this->config->getTenantResolver(),
                $this->config->requiresTenantScope(),
                $this->config->hasExplicitRequireTenantScope(),
            );
        }

        return $provider;
    }

    private function resolveTenantToken(Request $request, ?FormulaColumnProvider $provider): ?string
    {
        if ($provider instanceof DatabaseFormulaColumnProvider) {
            return $provider->resolveTenantScope($request) ?? '__null__';
        }

        $resolver = $this->config->getTenantResolver();

        if ($resolver !== null) {
            $val = ScalarNormalizer::toNullableString($resolver($request));

            return $val !== null && $val !== '' ? $val : '__null__';
        }

        $container = Container::getInstance();

        if ($container->bound(PreferenceManager::class)) {
            $prefScope = $container->make(PreferenceManager::class)->resolveTenantScope($request);

            return $prefScope ?? '__null__';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        $container = Container::getInstance();

        if ($container->bound('log')) {
            $container->make('log')->warning($message, $context);
        }
    }
}
