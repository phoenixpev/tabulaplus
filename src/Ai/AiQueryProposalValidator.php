<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Exceptions\AiProposalException;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;

/**
 * Sanitizes untrusted AI driver query proposals, validates strictly through TableRequestValidator,
 * records dropped/hallucinated fields, and builds preview chips for human confirmation.
 */
final class AiQueryProposalValidator
{
    public function __construct(
        private readonly TableRequestValidator $requestValidator,
        private readonly ?AiRowDrillDownProposalValidator $drillDownValidator = null,
        private readonly ?AiProposalFieldSanitizer $fieldSanitizer = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiQueryDriverResponse $response,
        array $currentState,
        string $mergeMode,
        Request $request,
        bool $cached = false,
    ): AiQueryProposal {
        $sanitizer = $this->fieldSanitizer ?? new AiProposalFieldSanitizer;
        $drillDownValidator = $this->drillDownValidator ?? new AiRowDrillDownProposalValidator($this->requestValidator, $sanitizer);

        $ambiguities = $sanitizer->sanitizeAmbiguities($response->ambiguities);
        $droppedFields = [];
        $schemaContext = $sanitizer->buildSchemaContext($schema);

        if (! $schema->queryEnabled) {
            foreach (array_keys($response->proposedState) as $rawKey) {
                $droppedFields[] = (string) $rawKey;
            }
            $patch = [];
        } else {
            $patch = $sanitizer->sanitizeQueryFields(
                rawInput: $response->proposedState,
                schema: $schema,
                schemaContext: $schemaContext,
                mergeMode: $mergeMode,
                currentState: $currentState,
                allowedKeys: AiProposalFieldSanitizer::QUERY_FIELD_KEYS,
                droppedFields: $droppedFields,
            );
        }

        $rowDrillDownRule = $drillDownValidator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: $response->proposedRowDrillDown,
            request: $request,
            droppedFields: $droppedFields,
            ambiguities: $ambiguities,
            schemaContext: $schemaContext,
        );

        $droppedFields = array_values(array_unique($droppedFields));

        if ($patch === [] && $rowDrillDownRule === null) {
            throw AiProposalException::emptyProposal($ambiguities, $droppedFields);
        }

        $baseState = ($patch !== [] && $mergeMode === 'merge') || ($patch === [] && $rowDrillDownRule !== null)
            ? $sanitizer->sanitizeBaseState($this->requestValidator, $table, $config, $currentState, $request)
            : [];

        $strictConfig = (clone $config)->strictApiValidation(true);

        if ($patch !== []) {
            $validatedState = $sanitizer->validateIteratively(
                requestValidator: $this->requestValidator,
                table: $table,
                strictConfig: $strictConfig,
                baseState: $baseState,
                patch: $patch,
                mergeMode: $mergeMode,
                request: $request,
                droppedFields: $droppedFields,
                ambiguities: $ambiguities,
                throwOnEmpty: $rowDrillDownRule === null,
            );

            if ($validatedState === null) {
                $validatedState = $sanitizer->validateBaseOnly(
                    $this->requestValidator,
                    $table,
                    $strictConfig,
                    $sanitizer->sanitizeBaseState($this->requestValidator, $table, $config, $currentState, $request),
                    $request,
                );
            }
        } else {
            $validatedState = $sanitizer->validateBaseOnly(
                $this->requestValidator,
                $table,
                $strictConfig,
                $baseState,
                $request,
            );
        }

        $appliedChips = $patch !== [] ? $sanitizer->buildChips($patch, $schemaContext) : [];

        return new AiQueryProposal(
            proposalId: (string) Str::ulid(),
            validatedState: $validatedState,
            patch: $patch,
            appliedChips: $appliedChips,
            explanation: $sanitizer->sanitizeText($response->explanation, 500),
            confidence: max(0.0, min(1.0, $response->confidence)),
            ambiguities: $ambiguities,
            droppedFields: array_values(array_unique($droppedFields)),
            cached: $cached,
            schemaHash: $schema->schemaHash,
            usage: $response->usage,
            rowDrillDownRule: $rowDrillDownRule,
        );
    }
}
