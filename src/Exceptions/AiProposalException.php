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
     * @param  array<string, mixed>  $extraPayload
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
        public readonly ?int $matchedCount = null,
        public readonly ?int $minRows = null,
        public readonly array $extraPayload = [],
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
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    public static function actionNotAllowed(
        ?string $message = null,
        array $ambiguities = [],
        array $droppedFields = [],
        ?string $provider = null,
        ?string $model = null,
        string $reason = 'action_not_allowed',
        ?string $detail = null,
    ): self {
        return new self(
            message: $message ?? trans('tabula::tabula.errors.ai_action_not_allowed'),
            httpStatus: 422,
            errorCode: 'ai_action_not_allowed',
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

    public static function noEditableColumns(
        ?string $provider = null,
        ?string $model = null,
        string $reason = 'no_editable_columns',
        ?string $detail = null,
    ): self {
        return new self(
            message: trans('tabula::tabula.ai.no_editable_columns'),
            httpStatus: 422,
            errorCode: 'ai_no_editable_columns',
            provider: $provider,
            model: $model,
            reason: $reason,
            detail: $detail,
        );
    }

    public static function dataSourceUnsupported(): self
    {
        return self::actionNotAllowed(
            message: trans('tabula::tabula.ai.actions.datasource_unsupported'),
            reason: 'datasource_unsupported',
        );
    }

    /**
     * @param  list<array{code: string, message: string}>  $blockers
     */
    public static function actionBlocked(
        ?string $message = null,
        array $blockers = [],
        string $reason = 'action_blocked',
    ): self {
        return new self(
            message: $message ?? trans('tabula::tabula.errors.ai_action_blocked'),
            httpStatus: 422,
            errorCode: 'ai_action_blocked',
            reason: $reason,
            extraPayload: $blockers !== [] ? ['blockers' => $blockers] : [],
        );
    }

    public static function invalidToken(?string $message = null, string $reason = 'invalid_token'): self
    {
        return new self(
            message: $message ?? trans('tabula::tabula.errors.invalid_ai_action_token'),
            httpStatus: 403,
            errorCode: 'invalid_ai_action_token',
            reason: $reason,
        );
    }

    public static function tokenExpired(?string $message = null, string $reason = 'expired'): self
    {
        return new self(
            message: $message ?? trans('tabula::tabula.errors.ai_action_expired'),
            httpStatus: 409,
            errorCode: 'ai_action_expired',
            reason: $reason,
            extraPayload: ['refresh_required' => true],
        );
    }

    public static function selectionDrift(
        ?int $expectedCount = null,
        ?int $actualCount = null,
        string $driftReason = 'state_changed',
        ?string $message = null,
    ): self {
        $extra = [
            'drift_reason' => $driftReason,
            'refresh_required' => true,
        ];

        if ($expectedCount !== null) {
            $extra['expected_count'] = $expectedCount;
        }

        if ($actualCount !== null) {
            $extra['actual_count'] = $actualCount;
        }

        return new self(
            message: $message ?? trans('tabula::tabula.errors.selection_drift'),
            httpStatus: 409,
            errorCode: 'selection_drift',
            reason: $driftReason,
            extraPayload: $extra,
        );
    }

    public static function previewStale(?string $message = null): self
    {
        return new self(
            message: $message ?? trans('tabula::tabula.errors.preview_stale'),
            httpStatus: 409,
            errorCode: 'preview_stale',
            reason: 'preview_stale',
            extraPayload: ['refresh_required' => true],
        );
    }

    /**
     * @param  array{user_id: string|int, name: string, expires_at: string}|null  $lockedBy
     */
    public static function rowLocked(?array $lockedBy = null, ?string $message = null): self
    {
        $resolvedMessage = $message ?? ($lockedBy !== null
            ? trans('tabula::tabula.errors.row_locked', ['name' => (string) ($lockedBy['name'] ?? '')])
            : trans('tabula::tabula.ai.actions.locked_row_conflict'));

        $extra = ['refresh_required' => true];

        if ($lockedBy !== null) {
            $extra['locked_by'] = $lockedBy;
        }

        return new self(
            message: $resolvedMessage,
            httpStatus: 409,
            errorCode: 'row_locked',
            reason: 'row_locked',
            extraPayload: $extra,
        );
    }

    public static function batchEditTargetRequired(
        ?string $provider = null,
        ?string $model = null,
        string $reason = 'batch_edit_target_required',
        ?string $detail = null,
    ): self {
        return new self(
            message: trans('tabula::tabula.ai.batch_edit_target_required'),
            httpStatus: 422,
            errorCode: 'ai_batch_edit_target_required',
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

    /**
     * @param  list<string>  $ambiguities
     */
    public static function insufficientComparisonRows(
        int $matchedCount,
        int $minRows,
        string $message,
        array $ambiguities = [],
        ?string $provider = null,
        ?string $model = null,
    ): self {
        return new self(
            message: $message,
            httpStatus: 422,
            errorCode: 'ai_compare_insufficient_rows',
            ambiguities: array_values(array_map('strval', $ambiguities)),
            droppedFields: [],
            provider: $provider,
            model: $model,
            reason: 'insufficient_rows',
            detail: null,
            matchedCount: $matchedCount,
            minRows: $minRows,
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
            matchedCount: $this->matchedCount,
            minRows: $this->minRows,
            extraPayload: $this->extraPayload,
            quota: $this->quota,
        );
    }

    public function render(Request $request): JsonResponse
    {
        $extra = $this->extraPayload;

        if ($this->errorCode === 'ai_proposal_empty'
            || $this->errorCode === 'ai_action_not_allowed'
            || str_starts_with($this->errorCode, 'ai_simulation_')
        ) {
            $extra['ambiguities'] = $this->ambiguities;
            $extra['dropped_fields'] = $this->droppedFields;
        } elseif ($this->errorCode === 'ai_compare_insufficient_rows') {
            $extra['matched_count'] = $this->matchedCount ?? 0;
            $extra['min_rows'] = $this->minRows ?? 2;
            $extra['ambiguities'] = $this->ambiguities;
        } elseif ($this->errorCode === 'ai_view_quota_exceeded' && $this->quota !== null) {
            $extra['quota'] = $this->quota;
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
