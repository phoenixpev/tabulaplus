<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Thrown when a tb_mrg_... merge preview token fails verification, structure checks, or has expired.
 */
final class InvalidMergeTokenException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $tokenPayload
     */
    private function __construct(
        string $message,
        public readonly int $httpStatus = 409,
        public readonly string $errorCode = 'merge_token_invalid',
        public readonly ?array $tokenPayload = null,
    ) {
        parent::__construct($message, $httpStatus);
    }

    public static function malformed(): self
    {
        return new self(
            self::resolveMessage('tabula::tabula.merge.errors.token_invalid', 'The provided merge preview token is malformed.'),
            409,
            'merge_token_malformed',
        );
    }

    public static function verificationFailed(): self
    {
        return new self(
            self::resolveMessage('tabula::tabula.merge.errors.token_invalid', 'The provided merge preview token failed signature or scope verification.'),
            409,
            'merge_token_invalid',
        );
    }

    /**
     * @param  array<string, mixed>|null  $tokenPayload
     */
    public static function expired(?array $tokenPayload = null): self
    {
        return new self(
            self::resolveMessage('tabula::tabula.merge.errors.token_expired', 'Your merge preview expired. Refresh the preview to continue.'),
            409,
            'merge_token_expired',
            $tokenPayload,
        );
    }

    public static function missingApplicationKey(): self
    {
        return new self(
            'Cannot sign merge preview token without a configured application encryption key.',
            409,
            'merge_token_missing_key',
        );
    }

    public function render(Request $request): JsonResponse
    {
        $wireCode = $this->errorCode === 'merge_token_expired'
            ? 'merge_token_expired'
            : 'merge_token_invalid';

        return response()->json([
            'message' => $this->getMessage(),
            'code' => $wireCode,
        ], $this->httpStatus);
    }

    private static function resolveMessage(string $key, string $fallback): string
    {
        if (function_exists('trans')) {
            $translated = trans($key);

            if (is_string($translated) && $translated !== '' && $translated !== $key) {
                return $translated;
            }
        }

        return $fallback;
    }
}
