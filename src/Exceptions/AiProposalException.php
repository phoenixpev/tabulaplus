<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Tabula\Support\AiErrorSanitizer;
use Throwable;

/**
 * Thrown when an AI driver yields an empty/invalid proposal (422) or upstream driver failure (502).
 */
final class AiProposalException extends RuntimeException
{
    public readonly ?string $detail;

    /**
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    private function __construct(
        string $message,
        public readonly int $httpStatus,
        public readonly string $errorCode,
        public readonly array $ambiguities = [],
        public readonly array $droppedFields = [],
        ?Throwable $previous = null,
        public readonly ?string $provider = null,
        public readonly ?string $model = null,
        public readonly ?string $reason = null,
        ?string $detail = null,
    ) {
        $this->detail = AiErrorSanitizer::sanitizeDetail($detail);

        parent::__construct($message, $httpStatus, $previous);
    }

    /**
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    public static function emptyProposal(
        array $ambiguities = [],
        array $droppedFields = [],
        ?string $provider = null,
        ?string $model = null,
        string $reason = 'empty_proposal',
        ?string $detail = null,
        ?string $message = null,
    ): self {
        $resolvedMessage = is_string($message) && trim($message) !== ''
            ? $message
            : trans('tabula::tabula.ai.proposal_empty');

        return new self(
            message: $resolvedMessage,
            httpStatus: 422,
            errorCode: 'ai_proposal_empty',
            ambiguities: array_values(array_map('strval', $ambiguities)),
            droppedFields: array_values(array_map('strval', $droppedFields)),
            provider: $provider,
            model: $model,
            reason: $reason,
            detail: $detail,
        );
    }

    /**
     * @param  list<string>  $droppedFields
     */
    public static function invalidFormula(
        string $message = '',
        array $droppedFields = [],
        ?string $provider = null,
        ?string $model = null,
        string $reason = 'invalid_formula',
    ): self {
        $resolved = trim($message) !== '' ? $message : trans('tabula::tabula.ai.formula_invalid');

        return new self(
            message: $resolved,
            httpStatus: 422,
            errorCode: 'ai_formula_invalid',
            ambiguities: [],
            droppedFields: array_values(array_map('strval', $droppedFields)),
            provider: $provider,
            model: $model,
            reason: $reason,
            detail: null,
        );
    }

    public static function noReferenceableColumns(
        ?string $provider = null,
        ?string $model = null,
    ): self {
        return new self(
            message: trans('tabula::tabula.ai.no_referenceable_columns'),
            httpStatus: 422,
            errorCode: 'no_referenceable_columns',
            ambiguities: [],
            droppedFields: [],
            provider: $provider,
            model: $model,
            reason: 'no_referenceable_columns',
            detail: null,
        );
    }

    public static function driverError(
        string $message = '',
        ?Throwable $previous = null,
        ?string $provider = null,
        ?string $model = null,
        string $reason = 'upstream_error',
        ?string $detail = null,
    ): self {
        $sanitized = AiErrorSanitizer::sanitizeDetail($message, 400);

        return new self(
            message: $sanitized ?? trans('tabula::tabula.ai.driver_error'),
            httpStatus: 502,
            errorCode: 'ai_driver_error',
            previous: $previous,
            provider: $provider,
            model: $model,
            reason: $reason,
            detail: $detail,
        );
    }

    public function withContext(
        ?string $provider = null,
        ?string $model = null,
        ?string $reason = null,
        ?string $detail = null,
    ): self {
        return new self(
            message: $this->getMessage(),
            httpStatus: $this->httpStatus,
            errorCode: $this->errorCode,
            ambiguities: $this->ambiguities,
            droppedFields: $this->droppedFields,
            previous: $this->getPrevious(),
            provider: $provider ?? $this->provider,
            model: $model ?? $this->model,
            reason: $reason ?? $this->reason,
            detail: $detail ?? $this->detail,
        );
    }

    public function render(Request $request): JsonResponse
    {
        $extra = [];

        if ($this->errorCode === 'ai_proposal_empty') {
            $extra['ambiguities'] = $this->ambiguities;
            $extra['dropped_fields'] = $this->droppedFields;
        }

        $detail = in_array($this->errorCode, ['ai_formula_invalid', 'no_referenceable_columns'], true)
            ? null
            : $this->detail;

        return response()->json(
            AiErrorSanitizer::buildErrorPayload(
                message: $this->getMessage(),
                code: $this->errorCode,
                provider: $this->provider,
                model: $this->model,
                reason: $this->reason,
                detail: $detail,
                extra: $extra,
            ),
            $this->httpStatus,
        );
    }
}
