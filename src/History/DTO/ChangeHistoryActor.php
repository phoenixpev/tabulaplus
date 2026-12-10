<?php

declare(strict_types=1);

namespace Tabula\History\DTO;

use Illuminate\Database\Eloquent\Model;

/**
 * Immutable actor metadata associated with a change history entry.
 */
final readonly class ChangeHistoryActor
{
    public function __construct(
        public ?string $type,
        public ?string $id,
        public string $label,
    ) {}

    public static function system(string $label = 'System'): self
    {
        return new self(
            type: null,
            id: null,
            label: $label,
        );
    }

    public static function fromModel(?object $user, ?string $fallbackLabel = null): self
    {
        if ($user === null) {
            return self::system($fallbackLabel ?? 'System');
        }

        $type = $user instanceof Model ? $user->getMorphClass() : $user::class;

        $rawId = null;

        if ($user instanceof Model) {
            $rawId = $user->getKey();
        } elseif (method_exists($user, 'getAuthIdentifier')) {
            $rawId = $user->getAuthIdentifier();
        } elseif (property_exists($user, 'id')) {
            $rawId = $user->id;
        }

        $id = $rawId !== null && (is_scalar($rawId)) && (string) $rawId !== ''
            ? (string) $rawId
            : null;

        $label = null;

        foreach (['name', 'display_name', 'full_name', 'email'] as $prop) {
            if ($user instanceof Model) {
                $val = $user->getAttribute($prop);
            } elseif (isset($user->{$prop})) {
                $val = $user->{$prop};
            } else {
                $val = null;
            }

            if (is_string($val) && trim($val) !== '') {
                $label = trim($val);

                break;
            }
        }

        if ($label === null) {
            $label = $fallbackLabel ?? ($id !== null ? "User #{$id}" : 'System');
        }

        return new self(
            type: $type,
            id: $id,
            label: $label,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $id = isset($data['id']) && is_scalar($data['id']) && (string) $data['id'] !== ''
            ? (string) $data['id']
            : null;
        $label = isset($data['label']) && is_string($data['label']) && trim($data['label']) !== ''
            ? trim($data['label'])
            : ($id !== null ? "User #{$id}" : 'System');

        return new self(
            type: isset($data['type']) && is_string($data['type']) && $data['type'] !== '' ? $data['type'] : null,
            id: $id,
            label: $label,
        );
    }

    /**
     * @return array{id: string|null, label: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
        ];
    }
}
