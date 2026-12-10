<?php

declare(strict_types=1);

namespace Tabula\History\DTO;

/**
 * Immutable field-level diff entry comparing pre- and post-mutation values.
 */
final readonly class FieldChange
{
    public function __construct(
        public string $field,
        public mixed $oldValue,
        public mixed $newValue,
        public bool $redacted = false,
        public ?string $redactedLabel = null,
        public ?string $oldHash = null,
        public ?string $newHash = null,
        public ?string $columnLabel = null,
        public ?string $oldDisplay = null,
        public ?string $newDisplay = null,
        public bool $revertible = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromStorageArray(array $data): self
    {
        $field = isset($data['field']) && is_string($data['field']) ? $data['field'] : '';
        $oldValue = array_key_exists('old', $data) ? $data['old'] : ($data['old_value'] ?? null);
        $newValue = array_key_exists('new', $data) ? $data['new'] : ($data['new_value'] ?? null);
        $label = isset($data['label']) && is_string($data['label'])
            ? $data['label']
            : (isset($data['column_label']) && is_string($data['column_label']) ? $data['column_label'] : null);

        return new self(
            field: $field,
            oldValue: $oldValue,
            newValue: $newValue,
            redacted: (bool) ($data['redacted'] ?? false),
            redactedLabel: isset($data['redacted_label']) && is_string($data['redacted_label']) ? $data['redacted_label'] : null,
            oldHash: isset($data['old_hash']) && is_string($data['old_hash']) ? $data['old_hash'] : null,
            newHash: isset($data['new_hash']) && is_string($data['new_hash']) ? $data['new_hash'] : null,
            columnLabel: $label,
            oldDisplay: isset($data['old_display']) && is_string($data['old_display']) ? $data['old_display'] : null,
            newDisplay: isset($data['new_display']) && is_string($data['new_display']) ? $data['new_display'] : null,
            revertible: (bool) ($data['revertible'] ?? false),
        );
    }

    /**
     * Compact storage representation keeping HMAC hashes server-side while omitting plaintext when redacted.
     *
     * @return array<string, mixed>
     */
    public function toStorageArray(): array
    {
        $payload = [
            'field' => $this->field,
            'label' => $this->columnLabel ?? $this->field,
            'old' => $this->redacted ? null : $this->oldValue,
            'new' => $this->redacted ? null : $this->newValue,
            'redacted' => $this->redacted,
        ];

        if ($this->redacted && $this->redactedLabel !== null) {
            $payload['redacted_label'] = $this->redactedLabel;
        }

        if ($this->oldHash !== null) {
            $payload['old_hash'] = $this->oldHash;
        }

        if ($this->newHash !== null) {
            $payload['new_hash'] = $this->newHash;
        }

        return $payload;
    }

    /**
     * Public wire representation serialized inside HTTP history responses.
     *
     * @return array{
     *     field: string,
     *     label: string,
     *     old_value: mixed,
     *     new_value: mixed,
     *     old_display: string|null,
     *     new_display: string|null,
     *     redacted: bool,
     *     redacted_label: string|null,
     *     revertible: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'label' => $this->columnLabel ?? $this->field,
            'old_value' => $this->redacted ? null : $this->oldValue,
            'new_value' => $this->redacted ? null : $this->newValue,
            'old_display' => $this->redacted ? null : $this->oldDisplay,
            'new_display' => $this->redacted ? null : $this->newDisplay,
            'redacted' => $this->redacted,
            'redacted_label' => $this->redactedLabel,
            'revertible' => ! $this->redacted && $this->revertible,
        ];
    }
}
