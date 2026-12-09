<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

/**
 * Fluent export justification / reason capture configuration.
 */
final class ExportReasonConfig
{
    protected bool $required = true;

    protected int $minLength = 1;

    protected int $maxLength = 500;

    /** @var array<string, string> */
    protected array $presets = [];

    protected bool $allowCustomReason = true;

    /** @var list<string> */
    protected array $requireNoteWhenPreset = [];

    protected bool $includeInMetadataHeader = true;

    final protected function __construct() {}

    public static function make(): static
    {
        return new self;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        $config = new self;

        if (array_key_exists('required', $data)) {
            $config->required((bool) $data['required']);
        }

        if (isset($data['min_length']) && is_numeric($data['min_length'])) {
            $config->minLength((int) $data['min_length']);
        }

        if (isset($data['max_length']) && is_numeric($data['max_length'])) {
            $config->maxLength((int) $data['max_length']);
        }

        if (isset($data['presets']) && is_array($data['presets'])) {
            $config->presets($data['presets']);
        }

        if (array_key_exists('allow_custom_reason', $data)) {
            $config->allowCustomReason((bool) $data['allow_custom_reason']);
        }

        if (isset($data['require_note_when_preset']) && is_array($data['require_note_when_preset'])) {
            $config->requireNoteWhenPreset(array_values(array_map('strval', $data['require_note_when_preset'])));
        }

        if (array_key_exists('include_in_metadata_header', $data)) {
            $config->includeInMetadataHeader((bool) $data['include_in_metadata_header']);
        }

        return $config;
    }

    public function required(bool $required = true): static
    {
        $this->required = $required;

        return $this;
    }

    public function optional(): static
    {
        $this->required = false;

        return $this;
    }

    public function minLength(int $length): static
    {
        $this->minLength = max(0, $length);

        return $this;
    }

    public function maxLength(int $length): static
    {
        $this->maxLength = max(1, $length);

        return $this;
    }

    /**
     * @param  array<string, string|array{label: string, requires_note?: bool}>  $presets
     */
    public function presets(array $presets): static
    {
        $normalized = [];

        foreach ($presets as $code => $entry) {
            $codeKey = trim((string) $code);

            if ($codeKey === '') {
                continue;
            }

            if (is_array($entry)) {
                $normalized[$codeKey] = (string) ($entry['label'] ?? $codeKey);

                if (($entry['requires_note'] ?? false) === true && ! in_array($codeKey, $this->requireNoteWhenPreset, true)) {
                    $this->requireNoteWhenPreset[] = $codeKey;
                }
            } else {
                $normalized[$codeKey] = (string) $entry;
            }
        }

        $this->presets = $normalized;

        return $this;
    }

    public function allowCustomReason(bool $allow = true): static
    {
        $this->allowCustomReason = $allow;

        return $this;
    }

    /**
     * @param  list<string>  $presetCodes
     */
    public function requireNoteWhenPreset(array $presetCodes): static
    {
        $this->requireNoteWhenPreset = array_values(array_unique(array_map('strval', $presetCodes)));

        return $this;
    }

    public function includeInMetadataHeader(bool $include = true): static
    {
        $this->includeInMetadataHeader = $include;

        return $this;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    public function getMinLength(): int
    {
        return $this->minLength;
    }

    public function getMaxLength(): int
    {
        return max($this->minLength, $this->maxLength);
    }

    /**
     * @return array<string, string>
     */
    public function getPresets(): array
    {
        return $this->presets;
    }

    public function allowsCustomReason(): bool
    {
        return $this->allowCustomReason;
    }

    /**
     * @return list<string>
     */
    public function getRequireNoteWhenPreset(): array
    {
        return $this->requireNoteWhenPreset;
    }

    public function shouldIncludeInMetadataHeader(): bool
    {
        return $this->includeInMetadataHeader;
    }

    /**
     * @return array{
     *     required: bool,
     *     min_length: int,
     *     max_length: int,
     *     presets: list<array{code: string, label: string, requires_note: bool}>,
     *     allow_custom_reason: bool,
     * }
     */
    public function toSchema(): array
    {
        $presetItems = [];

        foreach ($this->presets as $code => $label) {
            $presetItems[] = [
                'code' => $code,
                'label' => $label,
                'requires_note' => in_array($code, $this->requireNoteWhenPreset, true),
            ];
        }

        return [
            'required' => $this->required,
            'min_length' => $this->minLength,
            'max_length' => $this->getMaxLength(),
            'presets' => $presetItems,
            'allow_custom_reason' => $this->allowCustomReason,
        ];
    }
}
