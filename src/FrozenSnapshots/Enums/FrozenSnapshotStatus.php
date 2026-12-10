<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\Enums;

/**
 * Lifecycle state of an immutable period-close frozen dataset snapshot.
 */
enum FrozenSnapshotStatus: string
{
    case Pending = 'pending';
    case Capturing = 'capturing';
    case Ready = 'ready';
    case PartiallySigned = 'partially_signed';
    case SignedOff = 'signed_off';
    case Failed = 'failed';

    public function isReadyForRead(): bool
    {
        return match ($this) {
            self::Ready, self::PartiallySigned, self::SignedOff => true,
            self::Pending, self::Capturing, self::Failed => false,
        };
    }

    public function isSignable(): bool
    {
        return $this->isReadyForRead();
    }

    public function isTerminal(): bool
    {
        return match ($this) {
            self::SignedOff, self::Failed => true,
            self::Pending, self::Capturing, self::Ready, self::PartiallySigned => false,
        };
    }
}
