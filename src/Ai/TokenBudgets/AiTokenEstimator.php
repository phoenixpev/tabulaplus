<?php

declare(strict_types=1);

namespace Tabula\Ai\TokenBudgets;

use JsonException;
use Stringable;
use Tabula\Ai\DTO\AiTokenUsage;

/**
 * Estimates pre-flight input token reserves and fallback token usage when custom drivers omit usage telemetry.
 */
final class AiTokenEstimator
{
    public function estimateInputTokens(mixed $payload, int $charsPerToken = 4, int $minReserve = 256): int
    {
        $divisor = max(1, $charsPerToken);
        $bytes = $this->measureByteLength($payload);
        $estimated = (int) ceil($bytes / $divisor);

        return max(max(0, $minReserve), $estimated);
    }

    public function estimateFallbackUsage(mixed $inputPayload, mixed $outputPayload, int $charsPerToken = 4): AiTokenUsage
    {
        $divisor = max(1, $charsPerToken);
        $inputBytes = $this->measureByteLength($inputPayload);
        $outputBytes = $this->measureByteLength($outputPayload);

        $inputTokens = max(1, (int) ceil($inputBytes / $divisor));
        $outputTokens = max(1, (int) ceil($outputBytes / $divisor));

        return new AiTokenUsage(
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            totalTokens: $inputTokens + $outputTokens,
            estimated: true,
        );
    }

    private function measureByteLength(mixed $payload): int
    {
        if (is_string($payload)) {
            return strlen($payload);
        }

        if (is_object($payload) && method_exists($payload, 'toArray')) {
            $payload = $payload->toArray();
        }

        try {
            $encoded = json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            );

            return strlen($encoded);
        } catch (JsonException) {
            if ($payload instanceof Stringable || is_scalar($payload)) {
                return strlen((string) $payload);
            }

            return 0;
        }
    }
}
