<?php

declare(strict_types=1);

namespace Tabula\Ai\Formulas;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\DTO\AiFormulaPreviewRow;
use Tabula\Ai\DTO\ValidatedFormulaProposal;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableConfig;
use Throwable;

/**
 * Evaluates a validated formula AST locally in PHP against up to maxFormulaPreviewRows
 * rows from the actor's current filtered/sorted page, exposing strictly AST-referenced inputs.
 */
final class AiFormulaPreviewEvaluator
{
    /** @var array<string, string> */
    private const array CURRENCY_SYMBOLS = [
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£',
        'JPY' => '¥',
        'CAD' => 'CA$',
        'AUD' => 'A$',
        'CHF' => 'CHF ',
    ];

    public function __construct(
        private readonly TableRequestValidator $requestValidator,
        private readonly TableQueryEngine $engine,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly SafeFormulaEngine $safeEngine = new SafeFormulaEngine,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawState
     * @return list<AiFormulaPreviewRow>
     */
    public function evaluate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        ValidatedFormulaProposal $proposal,
        FormulaBridgeConfig $bridgeConfig,
        FormulaReferenceMetadata $referenceContext,
        array $rawState,
        Request $request,
    ): array {
        $lenientConfig = (clone $config)->strictApiValidation(false);

        try {
            $state = $this->requestValidator->validateQueryStateArray($table, $lenientConfig, $rawState, $request);
        } catch (ValidationException) {
            $state = $this->requestValidator->validateQueryStateArray($table, $lenientConfig, [], $request);
        }

        $execution = $this->engine->execute($table, $config, $state, $request, [
            'endpoint' => 'ai_formula_preview',
            'include_counts' => false,
            'include_summaries' => false,
            'include_groups' => false,
            'include_charts' => false,
        ]);

        $maxRows = $aiConfig->getMaxFormulaPreviewRows();
        $rows = $execution->result->rows->take($maxRows);

        if ($rows->isEmpty()) {
            return [];
        }

        $rowKeyColumn = $config->getRowKey();
        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $tableScope = $this->rowKeyEncoders->tableScope($table);
        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $actorScope = $this->rowKeyEncoders->actorScope($request);

        $timezone = $execution->context->state->timezone;
        $maxStringLength = ContainerConfig::int('tabula.formulas.max_string_length', $bridgeConfig->maxStringLength, min: 1);

        $nativeEvaluator = null;

        if (! ($proposal->ast instanceof SafeFormulaAst)
            && class_exists('Tabula\\Formulas\\FormulaEvaluator')
            && $referenceContext->nativeContext !== null) {
            /** @var class-string $evalClass */
            $evalClass = 'Tabula\\Formulas\\FormulaEvaluator';
            $nativeEvaluator = Container::getInstance()->make($evalClass);
        }

        $previewRows = [];
        $fallbackIndex = 0;

        foreach ($rows as $row) {
            $fallbackIndex++;
            $rawKey = data_get($row, $rowKeyColumn);
            $rowKey = (is_int($rawKey) || (is_string($rawKey) && $rawKey !== ''))
                ? $encoder->encode($rawKey, $tableScope, $routeScope, $actorScope)
                : (string) $fallbackIndex;

            $inputs = [];

            foreach ($proposal->referencedColumns as $colKey) {
                $col = $referenceContext->column($colKey);

                if ($col === null) {
                    continue;
                }

                $inputs[$colKey] = $this->normalizePreviewScalar($col->extractValue($row));
            }

            if ($nativeEvaluator !== null && $referenceContext->nativeContext !== null) {
                $rawValue = $nativeEvaluator->evaluate($proposal->ast, $row, $referenceContext->nativeContext, $timezone);
            } elseif ($proposal->ast instanceof SafeFormulaAst) {
                $rawValue = $this->safeEngine->evaluate(
                    ast: $proposal->ast,
                    row: $row,
                    referenceContext: $referenceContext,
                    timezone: $timezone,
                    maxStringLength: $maxStringLength,
                );
            } else {
                $rawValue = null;
            }

            $value = $this->normalizePreviewScalar($rawValue);
            $formatted = $this->formatValue($value, $proposal, $timezone);

            $previewRows[] = new AiFormulaPreviewRow(
                rowKey: $rowKey,
                inputs: $inputs,
                value: $value,
                formatted: $formatted,
            );
        }

        return $previewRows;
    }

    private function normalizePreviewScalar(mixed $value): string|int|float|bool|null
    {
        $value = ScalarNormalizer::enumValue($value);

        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return is_finite($value) ? ($value == 0.0 ? 0.0 : $value) : null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toIso8601String();
        }

        if (is_string($value)) {
            return $value;
        }

        return ScalarNormalizer::toNullableString($value);
    }

    private function formatValue(string|int|float|bool|null $value, ValidatedFormulaProposal $proposal, string $timezone): ?string
    {
        if ($value === null) {
            return null;
        }

        $base = match ($proposal->format) {
            'money' => $this->formatMoney($value, $proposal),
            'number' => $this->formatNumber($value, $proposal),
            'boolean' => (is_bool($value) ? $value : (bool) $value)
                ? trans('tabula::tabula.filters.yes')
                : trans('tabula::tabula.filters.no'),
            'date' => $this->formatDate($value, $timezone),
            default => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value,
        };

        return ($proposal->prefix ?? '').$base.($proposal->suffix ?? '');
    }

    private function formatMoney(string|int|float|bool $value, ValidatedFormulaProposal $proposal): string
    {
        if (! is_numeric($value)) {
            return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        $decimals = $proposal->decimals ?? 2;
        $num = (float) $value;
        $sign = $num < 0 ? '-' : '';
        $currency = $proposal->currencyCode ?? 'USD';
        $symbol = self::CURRENCY_SYMBOLS[$currency] ?? ($currency.' ');

        return $sign.$symbol.number_format(abs($num), $decimals, '.', ',');
    }

    private function formatNumber(string|int|float|bool $value, ValidatedFormulaProposal $proposal): string
    {
        if (! is_numeric($value)) {
            return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        if ($proposal->decimals !== null) {
            return number_format((float) $value, $proposal->decimals, '.', ',');
        }

        if (is_int($value)) {
            return number_format($value, 0, '.', ',');
        }

        $formatted = number_format((float) $value, 6, '.', ',');
        $trimmed = rtrim($formatted, '0');

        return rtrim($trimmed, '.');
    }

    private function formatDate(string|int|float|bool $value, string $timezone): string
    {
        if (is_string($value) && trim($value) !== '' && ! is_numeric(trim($value))) {
            try {
                return CarbonImmutable::parse($value, $timezone)->setTimezone($timezone)->format('Y-m-d');
            } catch (Throwable) {
                return $value;
            }
        }

        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }
}
