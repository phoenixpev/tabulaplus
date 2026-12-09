<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\TextCell;
use Tabula\Enums\Alignment;
use Tabula\Enums\WrapMode;
use Tabula\Exceptions\FormulaSecurityException;
use Tabula\Exceptions\FormulaSyntaxException;
use Tabula\Formulas\CompiledSqlFormula;
use Tabula\Formulas\FormulaAst;
use Tabula\Formulas\FormulaEvaluator;
use Tabula\Formulas\FormulaParser;
use Tabula\Formulas\FormulaReferenceContext;
use Tabula\Formulas\FormulaSqlCompiler;
use Tabula\Query\SqlQueryHelpers;
use WeakMap;
use WeakReference;

/**
 * Computed table column evaluated via safe AST formulas with optional portable SQL compilation.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends ComputedColumn<TRow>
 */
class FormulaColumn extends ComputedColumn
{
    protected string $expression = '';

    protected string $outputFormat = 'number';

    protected ?string $formulaId = null;

    protected bool $compileToSql = false;

    private ?FormulaAst $parsedAst = null;

    private ?string $parsedExpression = null;

    /** @var WeakMap<Request, array{context: FormulaReferenceContext, accessible: bool, sql_compilable: bool, sql_selected: bool, timezone: string}>|null */
    private ?WeakMap $requestStates = null;

    /** @var WeakReference<Request>|null */
    private ?WeakReference $activeRequestRef = null;

    protected function setUp(): void
    {
        $this->component = NumberCell::make();
        $this->align = Alignment::Right;
        $this->wrap = WrapMode::Nowrap;
    }

    public function expression(string $expression): static
    {
        $this->expression = $expression;
        $this->parsedAst = null;
        $this->parsedExpression = null;

        return $this;
    }

    public function getExpression(): string
    {
        return $this->expression;
    }

    public function formulaId(?string $formulaId): static
    {
        $this->formulaId = $formulaId;

        return $this;
    }

    public function getFormulaId(): ?string
    {
        return $this->formulaId;
    }

    public function getOutputFormat(): string
    {
        return $this->outputFormat;
    }

    public function compileToSql(bool $compile = true): static
    {
        $this->compileToSql = $compile;

        return $this;
    }

    public function shouldCompileToSql(): bool
    {
        return $this->compileToSql;
    }

    public function formatNumber(
        int $decimals = 2,
        ?string $prefix = null,
        ?string $suffix = null,
        ?string $locale = null,
    ): static {
        $this->outputFormat = 'number';
        $this->align = Alignment::Right;
        $this->wrap = WrapMode::Nowrap;

        return $this->component(
            NumberCell::make()
                ->decimals($decimals)
                ->prefix($prefix)
                ->suffix($suffix)
                ->locale($locale),
        );
    }

    public function formatMoney(
        string $currency = 'USD',
        int $decimals = 2,
        ?string $currencyColumn = null,
        bool $inCents = false,
    ): static {
        $this->outputFormat = 'money';
        $this->align = Alignment::Right;
        $this->wrap = WrapMode::Nowrap;

        return $this->component(
            MoneyCell::make()
                ->currency($currency)
                ->decimals($decimals)
                ->currencyColumn($currencyColumn)
                ->inCents($inCents),
        );
    }

    public function formatText(): static
    {
        $this->outputFormat = 'text';
        $this->align = Alignment::Left;

        return $this->component(TextCell::make());
    }

    public function formatBoolean(string $trueLabel = 'Yes', string $falseLabel = 'No'): static
    {
        $this->outputFormat = 'boolean';
        $this->align = Alignment::Left;

        return $this->component(
            BooleanCell::make()
                ->trueLabel($trueLabel)
                ->falseLabel($falseLabel),
        );
    }

    public function formatDate(string $format = 'date', ?string $timezone = null): static
    {
        $this->outputFormat = 'date';
        $this->align = Alignment::Right;
        $this->wrap = WrapMode::Nowrap;

        return $this->component(
            DateCell::make()
                ->format($format)
                ->timezone($timezone),
        );
    }

    public function formatOutput(
        string $format,
        ?int $decimals = null,
        ?string $currency = null,
        ?string $suffix = null,
        ?string $dateFormat = null,
        bool $inCents = false,
    ): static {
        return match ($format) {
            'money' => $this->formatMoney(
                currency: ($currency !== null && $currency !== '') ? $currency : 'USD',
                decimals: $decimals ?? 2,
                inCents: $inCents,
            ),
            'text' => $this->formatText(),
            'boolean' => $this->formatBoolean(),
            'date' => $this->formatDate(format: ($dateFormat !== null && $dateFormat !== '') ? $dateFormat : 'date'),
            default => $this->formatNumber(
                decimals: $decimals ?? 2,
                suffix: $suffix,
            ),
        };
    }

    /**
     * @param  list<string>  $relations
     */
    public function dependsOnEagerLoads(array $relations): static
    {
        foreach ($relations as $relation) {
            if (! in_array($relation, $this->eagerLoads, true)) {
                $this->eagerLoads[] = $relation;
            }
        }

        return $this;
    }

    public function isSubqueryAlias(): bool
    {
        return $this->isSqlCompiledForRequest($this->currentActiveRequest());
    }

    public function isSortable(): bool
    {
        if ($this->sortable instanceof \Closure) {
            return true;
        }

        if ($this->sortable === false || ! $this->compileToSql) {
            return false;
        }

        $state = $this->resolveState($this->currentActiveRequest());

        if ($state !== null) {
            return $state['accessible'] && $state['sql_compilable'];
        }

        return $this->compileToSql;
    }

    public function isVisible(Request $request): bool
    {
        if (! parent::isVisible($request)) {
            return false;
        }

        $state = $this->resolveState($request);

        if ($state !== null) {
            return $state['accessible'];
        }

        return true;
    }

    public function parsedAst(?FormulaParser $parser = null): FormulaAst
    {
        if ($this->parsedAst !== null && $this->parsedExpression === $this->expression) {
            return $this->parsedAst;
        }

        $parser ??= self::resolveParser();
        $this->parsedAst = $parser->parse($this->expression);
        $this->parsedExpression = $this->expression;

        return $this->parsedAst;
    }

    /**
     * @internal
     */
    public function bindResolvedContext(
        Request $request,
        FormulaReferenceContext $context,
        bool $accessible,
        bool $sqlCompilable,
        string $timezone = 'UTC',
    ): void {
        $this->requestStates ??= new WeakMap;
        $this->requestStates[$request] = [
            'context' => $context,
            'accessible' => $accessible,
            'sql_compilable' => $sqlCompilable,
            'sql_selected' => false,
            'timezone' => $timezone,
        ];
        $this->activeRequestRef = WeakReference::create($request);
    }

    /**
     * @internal
     */
    public function activateRequest(?Request $request): void
    {
        if ($request !== null) {
            $this->activeRequestRef = WeakReference::create($request);
        }
    }

    public function isSqlCompiledForRequest(?Request $request = null): bool
    {
        if (! $this->compileToSql) {
            return false;
        }

        $state = $this->resolveState($request);

        return $state !== null && $state['accessible'] && $state['sql_compilable'];
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public function canCompileForQuery(EloquentBuilder|QueryBuilder $query, ?Request $request = null): bool
    {
        if (! $this->compileToSql || $this->expression === '') {
            return false;
        }

        $state = $this->resolveState($request ?? $this->currentActiveRequest());

        if ($state === null || ! $state['accessible'] || ! $state['sql_compilable']) {
            return false;
        }

        try {
            $ast = $this->parsedAst();
        } catch (FormulaSyntaxException) {
            return false;
        }

        return self::resolveSqlCompiler()->canCompile(
            $ast,
            $state['context'],
            $query->getConnection()->getDriverName(),
        );
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public function compileForQuery(EloquentBuilder|QueryBuilder $query, ?Request $request = null): ?CompiledSqlFormula
    {
        if (! $this->canCompileForQuery($query, $request)) {
            return null;
        }

        $effectiveRequest = $request ?? $this->currentActiveRequest();
        $state = $this->resolveState($effectiveRequest);

        if ($state === null) {
            return null;
        }

        try {
            return self::resolveSqlCompiler()->compile($this->parsedAst(), $state['context'], $query);
        } catch (FormulaSecurityException $e) {
            if ($e->diagnosticCode === 'non_sql_compilable') {
                if ($effectiveRequest !== null && $this->requestStates !== null && isset($this->requestStates[$effectiveRequest])) {
                    $entry = $this->requestStates[$effectiveRequest];
                    $entry['sql_compilable'] = false;
                    $this->requestStates[$effectiveRequest] = $entry;
                }

                return null;
            }

            throw $e;
        }
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public function applyFormulaSelect(EloquentBuilder|QueryBuilder $query, ?Request $request = null): void
    {
        $effectiveRequest = $request ?? $this->currentActiveRequest();
        $compiled = $this->compileForQuery($query, $effectiveRequest);

        if ($compiled === null) {
            return;
        }

        SqlQueryHelpers::ensureBaseStarSelect($query);
        $grammar = $query instanceof EloquentBuilder ? $query->getQuery()->getGrammar() : $query->getGrammar();
        $query->selectRaw("({$compiled->sql}) AS {$grammar->wrap($this->key)}", $compiled->bindings);

        if ($effectiveRequest !== null && $this->requestStates !== null && isset($this->requestStates[$effectiveRequest])) {
            $entry = $this->requestStates[$effectiveRequest];
            $entry['sql_selected'] = true;
            $this->requestStates[$effectiveRequest] = $entry;
        }
    }

    public function extractValue(mixed $row): mixed
    {
        if ($this->expression === '') {
            return null;
        }

        $activeRequest = $this->currentActiveRequest();
        $state = $this->resolveState($activeRequest);

        if ($state !== null && ! $state['accessible']) {
            return null;
        }

        if ($state !== null && $state['sql_selected']) {
            if ($row instanceof Model && array_key_exists($this->key, $row->getAttributes())) {
                return $row->getAttribute($this->key);
            }

            if (is_object($row) && property_exists($row, $this->key)) {
                return $row->{$this->key};
            }
        }

        try {
            $ast = $this->parsedAst();
        } catch (FormulaSyntaxException) {
            return null;
        }

        if ($state === null) {
            if ($ast->referencedColumns !== []) {
                return null;
            }

            return self::resolveEvaluator()->evaluate($ast, $row, FormulaReferenceContext::empty());
        }

        return self::resolveEvaluator()->evaluate($ast, $row, $state['context'], $state['timezone']);
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchema(Request $request): array
    {
        $this->activateRequest($request);
        $schema = parent::toSchema($request);
        $schema['meta'] = array_merge($schema['meta'], [
            'origin' => 'formula',
            'formula_id' => $this->formulaId,
            'formula_expression' => $this->expression,
            'formula_format' => $this->outputFormat,
            'formula_sql_compiled' => $this->isSqlCompiledForRequest($request),
        ]);

        return $schema;
    }

    private function currentActiveRequest(): ?Request
    {
        if ($this->activeRequestRef !== null) {
            $req = $this->activeRequestRef->get();

            if ($req instanceof Request && $this->requestStates !== null && isset($this->requestStates[$req])) {
                return $req;
            }
        }

        $container = Container::getInstance();

        if ($container->bound('request')) {
            $req = $container->make('request');

            if ($req instanceof Request && $this->requestStates !== null && isset($this->requestStates[$req])) {
                return $req;
            }
        }

        return null;
    }

    /**
     * @return array{context: FormulaReferenceContext, accessible: bool, sql_compilable: bool, sql_selected: bool, timezone: string}|null
     */
    private function resolveState(?Request $request): ?array
    {
        if ($request === null || $this->requestStates === null) {
            return null;
        }

        return $this->requestStates[$request] ?? null;
    }

    private static function resolveParser(): FormulaParser
    {
        $container = Container::getInstance();

        return $container->bound(FormulaParser::class)
            ? $container->make(FormulaParser::class)
            : new FormulaParser;
    }

    private static function resolveEvaluator(): FormulaEvaluator
    {
        $container = Container::getInstance();

        return $container->bound(FormulaEvaluator::class)
            ? $container->make(FormulaEvaluator::class)
            : new FormulaEvaluator;
    }

    private static function resolveSqlCompiler(): FormulaSqlCompiler
    {
        $container = Container::getInstance();

        return $container->bound(FormulaSqlCompiler::class)
            ? $container->make(FormulaSqlCompiler::class)
            : new FormulaSqlCompiler;
    }
}
