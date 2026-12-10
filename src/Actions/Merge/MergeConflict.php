<?php

declare(strict_types=1);

namespace Tabula\Actions\Merge;

/**
 * Readonly conflict DTO surfaced during merge preview and re-validated on commit.
 */
final readonly class MergeConflict
{
    private const int MAX_MESSAGE_LENGTH = 500;

    /**
     * @param  'blocker'|'warning'  $severity
     * @param  list<string>  $rowKeys
     */
    public function __construct(
        public string $code,
        public string $severity,
        public string $message,
        public ?string $field = null,
        public array $rowKeys = [],
    ) {}

    /**
     * @param  list<string>  $rowKeys
     */
    public static function blocker(
        string $code,
        string $message,
        ?string $field = null,
        array $rowKeys = [],
    ): self {
        return new self(
            code: $code,
            severity: 'blocker',
            message: $message,
            field: $field,
            rowKeys: array_values(array_map('strval', $rowKeys)),
        );
    }

    /**
     * @param  list<string>  $rowKeys
     */
    public static function warning(
        string $code,
        string $message,
        ?string $field = null,
        array $rowKeys = [],
    ): self {
        return new self(
            code: $code,
            severity: 'warning',
            message: $message,
            field: $field,
            rowKeys: array_values(array_map('strval', $rowKeys)),
        );
    }

    /**
     * @return array{
     *     code: string,
     *     severity: 'blocker'|'warning',
     *     message: string,
     *     field: string|null,
     *     row_keys: list<string>,
     * }
     */
    public function toArray(): array
    {
        return [
            'code' => self::sanitizeText($this->code, 120, ''),
            'severity' => $this->severity === 'warning' ? 'warning' : 'blocker',
            'message' => self::sanitizeText($this->message, self::MAX_MESSAGE_LENGTH, ' '),
            'field' => $this->field !== null ? self::sanitizeText($this->field, 120, '') : null,
            'row_keys' => array_values(array_map(
                static fn (string $key): string => self::sanitizeText($key, 512, ''),
                $this->rowKeys,
            )),
        ];
    }

    private static function sanitizeText(string $value, int $maxLength, string $controlReplacement): string
    {
        $stripped = preg_replace('/[\x00-\x1F\x7F]+/u', $controlReplacement, $value);

        if ($stripped === null) {
            $stripped = preg_replace('/[\x00-\x1F\x7F]+/', $controlReplacement, $value);
        }

        $trimmed = trim((string) $stripped);

        return mb_substr($trimmed, 0, $maxLength, 'UTF-8');
    }
}
