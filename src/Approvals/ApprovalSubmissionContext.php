<?php

declare(strict_types=1);

namespace Tabula\Approvals;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Immutable context passed into ApprovalSubmissionDriver::submit() and ::withdraw().
 */
final readonly class ApprovalSubmissionContext
{
    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        public Model $model,
        public Request $request,
        public mixed $actor,
        public array $input,
        public ?ApprovalChain $chain,
        public ?string $tenantScope,
        public string $idempotencyKey,
        public array $config = [],
    ) {}
}
