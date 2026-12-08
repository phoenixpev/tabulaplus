<?php

declare(strict_types=1);

namespace Tabula\Drivers\Preferences;

/**
 * Client-side localStorage preference driver (server methods are non-persistent no-ops).
 */
final class ClientPreferenceStore extends NullPreferenceStore
{
    public function __construct(
        private readonly string $storagePrefix = 'tabula',
    ) {}

    public function storagePrefix(): string
    {
        return $this->storagePrefix;
    }
}
