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
     * @param  array{used: int, max: int}|null  $quota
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
        public readonly ?array $quota = null,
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
    ): self {
        return new self(
            message: trans('tabula::tabula.ai.proposal_empty'),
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
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    public static function simulationError(
        string $message,
        string $errorCode = 'ai_simulation_error',
        array $ambiguities = [],
        array $droppedFields = [],
        ?string $provider = null,
        ?string $model = null,
        ?string $reason = null,
        ?string $detail = null,
    ): self {
        return new self(
            message: $message,
            httpStatus: 422,
            errorCode: $errorCode,
            ambiguities: array_values(array_map('strval', $ambiguities)),
            droppedFields: array_values(array_map('strval', $droppedFields)),
            provider: $provider,
            model: $model,
            reason: $reason,
            detail: $detail,
        );
    }

    /**
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    public static function simulationNoColumns(
        array $ambiguities = [],
        array $droppedFields = [],
        ?string $provider = null,
        ?string $model = null,
        ?string $detail = null,
    ): self {
        return self::simulationError(
            message: 'No visible, non-sensitive numeric or money columns are available for What-If simulation.',
            errorCode: 'ai_simulation_no_columns',
            ambiguities: $ambiguities,
            droppedFields: $droppedFields,
            provider: $provider,
            model: $model,
            reason: 'no_simulatable_columns',
            detail: $detail,
        );
    }

    /**
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    public static function simulationInvalidTarget(
        string $targetColumn = '',
        array $ambiguities = [],
        array $droppedFields = [],
        ?string $provider = null,
        ?string $model = null,
        ?string $detail = null,
    ): self {
        $cleanTarget = mb_substr(trim($targetColumn), 0, 128);
        $message = $cleanTarget !== ''
            ? "Target column [{$cleanTarget}] is not authorized or eligible for What-If simulation."
            : 'Target column is not authorized or eligible for What-If simulation.';

        return self::simulationError(
            message: $message,
            errorCode: 'ai_simulation_invalid_target',
            ambiguities: $ambiguities,
            droppedFields: $droppedFields,
            provider: $provider,
            model: $model,
            reason: 'invalid_target',
            detail: $detail,
        );
    }

    /**
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    public static function simulationInvalidOperation(
        string $operation = '',
        array $ambiguities = [],
        array $droppedFields = [],
        ?string $provider = null,
        ?string $model = null,
        ?string $detail = null,
    ): self {
        $cleanOp = mb_substr(trim($operation), 0, 64);
        $message = $cleanOp !== ''
            ? "Simulation operation [{$cleanOp}] is not supported."
            : 'Simulation operation is not supported.';

        return self::simulationError(
            message: $message,
            errorCode: 'ai_simulation_invalid_operation',
            ambiguities: $ambiguities,
            droppedFields: $droppedFields,
            provider: $provider,
            model: $model,
            reason: 'invalid_operation',
            detail: $detail,
        );
    }

    /**
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    public static function simulationInvalidOperand(
        string $message = 'Simulation operand is outside allowed bounds.',
        array $ambiguities = [],
        array $droppedFields = [],
        ?string $provider = null,
        ?string $model = null,
        ?string $detail = null,
    ): self {
        return self::simulationError(
            message: $message,
            errorCode: 'ai_simulation_invalid_operand',
            ambiguities: $ambiguities,
            droppedFields: $droppedFields,
            provider: $provider,
            model: $model,
            reason: 'invalid_operand',
            detail: $detail,
        );
    }

    /**
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    public static function simulationInvalidScope(
        array $ambiguities = [],
        array $droppedFields = [],
        ?string $provider = null,
        ?string $model = null,
        ?string $detail = null,
    ): self {
        return self::simulationError(
            message: 'Simulation scope filters are invalid or unauthorized.',
            errorCode: 'ai_simulation_invalid_scope',
            ambiguities: $ambiguities,
            droppedFields: $droppedFields,
            provider: $provider,
            model: $model,
            reason: 'invalid_scope',
            detail: $detail,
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

    public static function viewQuotaExceeded(
        int $used,
        int $max,
        ?string $provider = null,
        ?string $model = null,
    ): self {
        return new self(
            message: trans('tabula::tabula.ai.saved_view_quota_exceeded', ['used' => $used, 'max' => $max]),
            httpStatus: 422,
            errorCode: 'ai_view_quota_exceeded',
            provider: $provider,
            model: $model,
            reason: 'view_quota_exceeded',
            quota: [
                'used' => $used,
                'max' => $max,
            ],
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
            quota: $this->quota,
        );
    }

    public function render(Request $request): JsonResponse
    {
        $extra = [];

        if ($this->errorCode === 'ai_proposal_empty' || str_starts_with($this->errorCode, 'ai_simulation_')) {
            $extra['ambiguities'] = $this->ambiguities;
            $extra['dropped_fields'] = $this->droppedFields;
        } elseif ($this->errorCode === 'ai_view_quota_exceeded' && $this->quota !== null) {
            $extra['quota'] = $this->quota;
        }

        return response()->json(
            AiErrorSanitizer::buildErrorPayload(
                message: $this->getMessage(),
                code: $this->errorCode,
                provider: $this->provider,
                model: $this->model,
                reason: $this->reason,
                detail: $this->detail,
                extra: $extra,
            ),
            $this->httpStatus,
        );
    }
}
