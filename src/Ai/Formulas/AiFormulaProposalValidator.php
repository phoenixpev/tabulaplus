<?php

declare(strict_types=1);

namespace Tabula\Ai\Formulas;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\DTO\AiFormulaDriverResponse;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\ValidatedFormulaProposal;
use Tabula\Exceptions\AiProposalException;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Throwable;

/**
 * Authoritatively parses LLM formula expressions without eval(), enforces complexity caps and
 * non-oracle column allowlists, sanitizes metadata, and clamps SQL sortability.
 */
final class AiFormulaProposalValidator
{
    /** @var list<string> */
    private const array ALLOWED_FORMATS = ['number', 'money', 'text', 'boolean', 'date'];

    private const string DISALLOWED_COLUMN_MESSAGE = 'The suggested formula references a column that is not available for formulas.';

    public function __construct(
        private readonly SafeFormulaEngine $safeEngine = new SafeFormulaEngine,
        private readonly AiFormulaBridge $bridge = new AiFormulaBridge,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiFormulaDriverResponse $response,
        FormulaBridgeConfig $bridgeConfig,
        FormulaReferenceMetadata $referenceContext,
        Request $request,
    ): ValidatedFormulaProposal {
        $label = $this->sanitizePlainText($response->label, 120);

        if ($label === '') {
            throw AiProposalException::invalidFormula('The suggested formula must include a non-empty label.');
        }

        $format = strtolower(trim($this->stripControlBytes($response->format)));

        if (! in_array($format, self::ALLOWED_FORMATS, true)) {
            throw AiProposalException::invalidFormula('The suggested formula output format is invalid.');
        }

        $expression = trim($response->expression);
        $ast = $this->parseExpression($expression, $bridgeConfig);

        /** @var list<string> $referencedColumns */
        $referencedColumns = array_values(array_unique(array_map(
            'strval',
            property_exists($ast, 'referencedColumns') && is_array($ast->referencedColumns)
                ? $ast->referencedColumns
                : [],
        )));

        $rejectedColumns = [];

        foreach ($referencedColumns as $colKey) {
            if (! $referenceContext->hasColumn($colKey)) {
                $rejectedColumns[] = $colKey;
            }
        }

        if ($rejectedColumns !== []) {
            throw AiProposalException::invalidFormula(
                message: self::DISALLOWED_COLUMN_MESSAGE,
                droppedFields: $rejectedColumns,
            );
        }

        $warnings = [];

        $decimals = null;

        if (in_array($format, ['number', 'money'], true) && $response->decimals !== null) {
            $decimals = max(0, min(6, $response->decimals));
        }

        $currencyCode = null;

        if ($format === 'money') {
            $rawCurrency = $response->currencyCode !== null
                ? strtoupper(trim($this->stripControlBytes($response->currencyCode)))
                : '';

            if (preg_match('/^[A-Z]{3}$/', $rawCurrency) === 1) {
                $currencyCode = $rawCurrency;
            } else {
                $fallbackCurrency = strtoupper(trim(ContainerConfig::string('tabula.defaults.currency', 'USD')));
                $currencyCode = preg_match('/^[A-Z]{3}$/', $fallbackCurrency) === 1 ? $fallbackCurrency : 'USD';
                $warnings[] = "Currency code was invalid or missing and defaulted to {$currencyCode}.";
            }
        }

        $prefix = $response->prefix !== null ? $this->sanitizeAffix($response->prefix, 16) : null;
        $suffix = $response->suffix !== null ? $this->sanitizeAffix($response->suffix, 16) : null;

        [$sqlCompilable, $sqlNonCompilableReason] = $this->resolveSqlCompilability(
            table: $table,
            ast: $ast,
            bridgeConfig: $bridgeConfig,
            referenceContext: $referenceContext,
        );

        $sqlSortable = $sqlCompilable ? $response->sqlSortable : false;

        if (! $sqlCompilable && $response->sqlSortable) {
            $reasonText = $sqlNonCompilableReason ?? 'SQL compilation is unavailable for this formula.';
            $warnings[] = $this->sanitizePlainText("SQL sorting disabled: {$reasonText}", 240);
        }

        $explanation = $this->sanitizePlainText($response->explanation, 500);
        $confidence = is_finite($response->confidence) ? max(0.0, min(1.0, $response->confidence)) : 0.0;
        $ambiguities = $this->sanitizeStringList($response->ambiguities, maxItems: 6, maxLength: 240);
        $warnings = $this->sanitizeStringList($warnings, maxItems: 6, maxLength: 240);

        return new ValidatedFormulaProposal(
            ast: $ast,
            label: $label,
            expression: $expression,
            format: $format,
            decimals: $decimals,
            currencyCode: $currencyCode,
            prefix: $prefix,
            suffix: $suffix,
            sqlSortable: $sqlSortable,
            sqlCompilable: $sqlCompilable,
            sqlNonCompilableReason: $sqlNonCompilableReason,
            referencedColumns: $referencedColumns,
            explanation: $explanation,
            confidence: $confidence,
            ambiguities: $ambiguities,
            warnings: $warnings,
            droppedFields: [],
            usage: $response->usage,
        );
    }

    private function parseExpression(string $expression, FormulaBridgeConfig $bridgeConfig): object
    {
        $maxLength = ContainerConfig::int('tabula.formulas.max_expression_length', $bridgeConfig->maxExpressionLength, min: 1);
        $maxDepth = ContainerConfig::int('tabula.formulas.max_ast_depth', $bridgeConfig->maxAstDepth, min: 1);
        $maxNodes = ContainerConfig::int('tabula.formulas.max_ast_nodes', $bridgeConfig->maxAstNodes, min: 1);

        if (class_exists('Tabula\\Formulas\\FormulaParser') && $bridgeConfig->nativeConfig !== null) {
            try {
                /** @var class-string $parserClass */
                $parserClass = 'Tabula\\Formulas\\FormulaParser';
                $parser = Container::getInstance()->make($parserClass);

                /** @var object $ast */
                $ast = $parser->parse($expression);

                return $ast;
            } catch (Throwable $e) {
                throw AiProposalException::invalidFormula($e->getMessage());
            }
        }

        try {
            return $this->safeEngine->parse(
                expression: $expression,
                maxExpressionLength: $maxLength,
                maxAstDepth: $maxDepth,
                maxAstNodes: $maxNodes,
            );
        } catch (Throwable $e) {
            throw AiProposalException::invalidFormula($e->getMessage());
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{0: bool, 1: string|null}
     */
    private function resolveSqlCompilability(
        AbstractTable $table,
        object $ast,
        FormulaBridgeConfig $bridgeConfig,
        FormulaReferenceMetadata $referenceContext,
    ): array {
        if (! $bridgeConfig->allowSqlCompilation) {
            return [false, 'SQL compilation is disabled for formula columns on this table.'];
        }

        if (class_exists('Tabula\\Formulas\\FormulaSqlCompiler')
            && ! ($ast instanceof SafeFormulaAst)
            && $referenceContext->nativeContext !== null) {
            /** @var class-string $compilerClass */
            $compilerClass = 'Tabula\\Formulas\\FormulaSqlCompiler';
            $compiler = Container::getInstance()->make($compilerClass);
            $driver = $this->bridge->resolveSqlDriverName($table);
            $compilable = (bool) $compiler->canCompile($ast, $referenceContext->nativeContext, $driver);

            return [
                $compilable,
                $compilable ? null : "Formula expression cannot be compiled to SQL on [{$driver}].",
            ];
        }

        if ($ast instanceof SafeFormulaAst) {
            $result = $this->safeEngine->canCompileSql($ast, $referenceContext, $bridgeConfig);

            return [$result['compilable'], $result['reason']];
        }

        return [false, 'SQL compilation is unavailable for this formula.'];
    }

    /**
     * @param  list<string>  $items
     * @return list<string>
     */
    private function sanitizeStringList(array $items, int $maxItems, int $maxLength): array
    {
        $out = [];

        foreach ($items as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $clean = $this->sanitizePlainText((string) $item, $maxLength);

            if ($clean === '') {
                continue;
            }

            $out[] = $clean;

            if (count($out) >= $maxItems) {
                break;
            }
        }

        return $out;
    }

    private function sanitizePlainText(string $value, int $maxLength): string
    {
        return mb_substr(trim($this->stripControlBytes($value)), 0, $maxLength, 'UTF-8');
    }

    private function sanitizeAffix(string $value, int $maxLength): ?string
    {
        $clean = $this->stripControlBytes($value);

        if (trim($clean) === '') {
            return null;
        }

        return mb_substr($clean, 0, $maxLength, 'UTF-8');
    }

    private function stripControlBytes(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return (string) $cleaned;
    }
}
