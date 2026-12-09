<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Tabula\Support\AiErrorSanitizer;
use Throwable;

/**
 * Thrown when no AI driver is configured (NullAiDriver), API keys are missing, or a capability is unsupported.
 */
final class AiDriverUnavailableException extends RuntimeException
{
    public readonly ?string $provider;

    public readonly ?string $detail;

    public function __construct(
        string $message = '',
        public readonly string $driver = 'null',
        public readonly ?string $capability = null,
        ?Throwable $previous = null,
        ?string $provider = null,
        public readonly ?string $model = null,
        public readonly ?string $reason = null,
        ?string $detail = null,
    ) {
        $cleaned = $message !== '' ? AiErrorSanitizer::scrubSecrets($message) : '';
        $resolved = $cleaned !== '' ? $cleaned : trans('tabula::tabula.ai.unavailable');
        $this->provider = $provider ?? ($driver !== '' ? $driver : null);
        $this->detail = AiErrorSanitizer::sanitizeDetail($detail);

        parent::__construct($resolved, 503, $previous);
    }

    public static function missingApiKey(string $driver = 'gemini', ?string $model = null, ?string $detail = null): self
    {
        $cleanDriver = trim($driver) !== '' ? trim($driver) : 'gemini';
        $cleanModel = is_string($model) && trim($model) !== '' ? trim($model) : null;

        $message = strtolower($cleanDriver) === 'gemini'
            ? ($cleanModel !== null
                ? "Gemini ({$cleanModel}) is unavailable: GEMINI_API_KEY is not configured."
                : 'Gemini is unavailable: GEMINI_API_KEY is not configured.')
            : sprintf(
                "AI driver '%s'%s is unavailable: API key is not configured.",
                $cleanDriver,
                $cleanModel !== null ? " ({$cleanModel})" : '',
            );

        return new self(
            message: $message,
            driver: $cleanDriver,
            provider: $cleanDriver,
            model: $cleanModel,
            reason: 'missing_api_key',
            detail: $detail,
        );
    }

    public static function unconfigured(
        string $driver = 'null',
        ?string $model = null,
        ?string $reason = 'unconfigured_driver',
        ?string $detail = null,
    ): self {
        $cleanDriver = trim($driver) !== '' ? trim($driver) : 'null';
        $cleanModel = is_string($model) && trim($model) !== '' ? trim($model) : null;

        return new self(
            message: "AI assistant is disabled: no AI driver is configured (active driver: '{$cleanDriver}').",
            driver: $cleanDriver,
            provider: $cleanDriver,
            model: $cleanModel,
            reason: $reason ?? 'unconfigured_driver',
            detail: $detail,
        );
    }

    public static function unsupportedCapability(string $driver, string $capability, ?string $model = null): self
    {
        $cleanModel = is_string($model) && trim($model) !== '' ? trim($model) : null;

        return new self(
            message: "AI driver [{$driver}] does not support capability [{$capability}].",
            driver: $driver,
            capability: $capability,
            provider: $driver,
            model: $cleanModel,
            reason: 'unsupported_capability',
        );
    }

    public static function capabilityUnsupported(string $driver, string $capability, ?string $model = null): self
    {
        return self::unsupportedCapability($driver, $capability, $model);
    }

    public function withContext(
        ?string $provider = null,
        ?string $model = null,
        ?string $reason = null,
        ?string $detail = null,
    ): self {
        $resolvedProvider = $provider ?? $this->provider;
        $resolvedDriver = ($resolvedProvider !== null && $resolvedProvider !== '') ? $resolvedProvider : $this->driver;

        return new self(
            message: $this->getMessage(),
            driver: $resolvedDriver,
            capability: $this->capability,
            previous: $this->getPrevious(),
            provider: $resolvedProvider,
            model: $model ?? $this->model,
            reason: $reason ?? $this->reason,
            detail: $detail ?? $this->detail,
        );
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(
            AiErrorSanitizer::buildErrorPayload(
                message: $this->getMessage(),
                code: 'ai_driver_unavailable',
                provider: $this->provider,
                model: $this->model,
                reason: $this->reason,
                detail: $this->detail,
            ),
            503,
        );
    }
}
