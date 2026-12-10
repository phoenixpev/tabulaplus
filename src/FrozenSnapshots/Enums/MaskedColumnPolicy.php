<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\Enums;

/**
 * Controls how MaskedTextCell / sensitive columns are captured inside frozen snapshots.
 */
enum MaskedColumnPolicy: string
{
    case Redacted = 'redacted';
    case Omit = 'omit';
    case AllowUnmaskedIfAuthorized = 'allow_unmasked_if_authorized';

    public function toStorageMode(): string
    {
        return match ($this) {
            self::Redacted => 'redacted',
            self::Omit => 'omit',
            self::AllowUnmaskedIfAuthorized => 'unmasked',
        };
    }
}
