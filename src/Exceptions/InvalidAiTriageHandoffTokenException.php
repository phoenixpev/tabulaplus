<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Thrown when an encoded tb_ai_trg_... approval triage handoff token fails signature, expiry, scope, or query verification.
 */
final class InvalidAiTriageHandoffTokenException extends RuntimeException
{
    public readonly int $httpStatus;

    public readonly string $errorCode;

    private function __construct(string $message, int $httpStatus = 403, string $errorCode = 'invalid_ai_triage_handoff_token')
    {
        parent::__construct($message, $httpStatus);
        $this->httpStatus = $httpStatus;
        $this->errorCode = $errorCode;
    }

    public static function malformed(): self
    {
        return new self(self::resolveMessage('The provided approval triage handoff token is malformed.'));
    }

    public static function verificationFailed(): self
    {
        return new self(self::resolveMessage('The provided approval triage handoff token failed signature or scope verification.'));
    }

    public static function expired(): self
    {
        return new self(self::resolveMessage('The provided approval triage handoff token has expired.'));
    }

    public static function queryMismatch(): self
    {
        return new self(self::resolveMessage('The provided approval triage handoff token does not match the target query.'));
    }

    public static function missingApplicationKey(): self
    {
        return new self('Cannot sign approval triage handoff token without a configured application encryption key.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'error' => $this->getMessage(),
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
        ], $this->httpStatus);
    }

    private static function resolveMessage(string $fallback): string
    {
        if (function_exists('trans')) {
            $translated = trans('tabula::tabula.errors.invalid_ai_triage_handoff_token');

            if (is_string($translated) && $translated !== '' && $translated !== 'tabula::tabula.errors.invalid_ai_triage_handoff_token') {
                return $translated;
            }
        }

        return $fallback;
    }
}
