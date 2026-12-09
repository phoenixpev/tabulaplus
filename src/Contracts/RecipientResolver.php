<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * Optional application-supplied resolver validating and loading tenant-scoped team user recipients ("user:<id>").
 */
interface RecipientResolver
{
    /**
     * Resolve an active recipient user belonging to the given tenant scope, or null if invalid or cross-tenant.
     */
    public function resolveUser(string $userId, ?string $tenantScope, Request $request): Authenticatable|string|null;
}
