<?php

declare(strict_types=1);

namespace Tabula\Approvals;

/**
 * Immutable result DTO returned by ApprovalSubmissionDriver::submit() and ::withdraw().
 */
final readonly class ApprovalSubmissionResult
{
    /**
     * @param  'submitted'|'resubmitted'|'withdrawn'|'skipped'|'failed'  $status
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public bool $ok,
        public string $status,
        public ?string $message = null,
        public ?string $driverName = null,
        public ?int $submissionAttempt = null,
        public ?string $externalId = null,
        public ?string $externalUrl = null,
        public ?ApprovalRequestData $approvalRequest = null,
        public array $meta = [],
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function submitted(
        ?string $message = null,
        ?string $driverName = null,
        ?int $submissionAttempt = null,
        ?string $externalId = null,
        ?string $externalUrl = null,
        ?ApprovalRequestData $approvalRequest = null,
        array $meta = [],
    ): self {
        return new self(
            ok: true,
            status: 'submitted',
            message: $message ?? 'Submitted for approval.',
            driverName: $driverName,
            submissionAttempt: $submissionAttempt,
            externalId: $externalId,
            externalUrl: $externalUrl,
            approvalRequest: $approvalRequest,
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function resubmitted(
        ?string $message = null,
        ?string $driverName = null,
        ?int $submissionAttempt = null,
        ?string $externalId = null,
        ?string $externalUrl = null,
        ?ApprovalRequestData $approvalRequest = null,
        array $meta = [],
    ): self {
        return new self(
            ok: true,
            status: 'resubmitted',
            message: $message ?? 'Re-submitted for approval.',
            driverName: $driverName,
            submissionAttempt: $submissionAttempt,
            externalId: $externalId,
            externalUrl: $externalUrl,
            approvalRequest: $approvalRequest,
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function withdrawn(
        ?string $message = null,
        ?string $driverName = null,
        ?int $submissionAttempt = null,
        ?ApprovalRequestData $approvalRequest = null,
        array $meta = [],
    ): self {
        return new self(
            ok: true,
            status: 'withdrawn',
            message: $message ?? 'Submission withdrawn.',
            driverName: $driverName,
            submissionAttempt: $submissionAttempt,
            approvalRequest: $approvalRequest,
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function skipped(
        ?string $message = null,
        ?string $driverName = null,
        array $meta = [],
    ): self {
        return new self(
            ok: true,
            status: 'skipped',
            message: $message ?? 'Submission skipped.',
            driverName: $driverName,
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function failed(
        ?string $message = null,
        ?string $driverName = null,
        array $meta = [],
    ): self {
        return new self(
            ok: false,
            status: 'failed',
            message: $message ?? 'Submission failed.',
            driverName: $driverName,
            meta: $meta,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toMetaArray(string $fallbackDriver = 'chain'): array
    {
        return [
            'driver' => $this->driverName ?? $fallbackDriver,
            'status' => $this->status,
            'submission_attempt' => $this->submissionAttempt,
            'external_id' => $this->externalId,
            'external_url' => $this->externalUrl,
            'stage_key' => $this->approvalRequest?->currentStageKey,
            'due_at' => $this->approvalRequest?->stageDueAt?->utc()->toIso8601ZuluString(),
        ];
    }
}
