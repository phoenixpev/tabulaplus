<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Base exception for fail-closed export governance and data-loss prevention aborts.
 */
class ExportGovernanceException extends HttpException
{
    /**
     * @param  array<string, string|list<string>>  $headers
     */
    public function __construct(
        string $message,
        public readonly string $errorCode = 'export_governance_forbidden',
        int $statusCode = 403,
        ?Throwable $previous = null,
        array $headers = [],
    ) {
        parent::__construct($statusCode, $message, $previous, $headers);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
        ], $this->getStatusCode(), $this->getHeaders());
    }
}
