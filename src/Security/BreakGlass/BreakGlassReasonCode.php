<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

/**
 * Immutable preset justification reason descriptor for break-glass PII reveals.
 */
final readonly class BreakGlassReasonCode
{
    public function __construct(
        public string $code,
        public string $label,
        public bool $requiresNote = false,
    ) {}

    public static function make(string $code, string $label, bool $requiresNote = false): self
    {
        return new self(trim($code), trim($label), $requiresNote);
    }

    /**
     * @return array{code: string, label: string, requires_note: bool}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'label' => $this->label,
            'requires_note' => $this->requiresNote,
        ];
    }
}
