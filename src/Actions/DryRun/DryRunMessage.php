<?php

declare(strict_types=1);

namespace Tabula\Actions\DryRun;

use InvalidArgumentException;

/**
 * Structured informational, warning, or execution-blocking message emitted by a bulk-action dry-run preview.
 */
final readonly class DryRunMessage
{
    private const array SEVERITIES = ['info', 'warning', 'blocker'];

    public function __construct(
        public string $code,
        public string $severity,
        public string $message,
    ) {
        if (! in_array($severity, self::SEVERITIES, true)) {
            throw new InvalidArgumentException("Unsupported dry-run message severity [{$severity}].");
        }
    }

    public static function info(string $code, string $message): self
    {
        return new self($code, 'info', $message);
    }

    public static function warning(string $code, string $message): self
    {
        return new self($code, 'warning', $message);
    }

    public static function blocker(string $code, string $message): self
    {
        return new self($code, 'blocker', $message);
    }

    /**
     * @return array{code: string, severity: string, message: string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'severity' => $this->severity,
            'message' => $this->message,
        ];
    }
}
