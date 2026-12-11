<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;

/**
 * Role-driven authorization policy for Order records across Admin, Manager, Viewer, and Guest personas.
 */
final class OrderPolicy
{
    public function resolveRole(?User $user): ?UserRole
    {
        if ($user === null) {
            return null;
        }

        if ($user->role instanceof UserRole) {
            return $user->role;
        }

        return is_string($user->role) ? UserRole::tryFrom($user->role) : null;
    }

    public function viewAny(?User $user): bool
    {
        return self::allowsRole($this->resolveRole($user), 'viewAny');
    }

    public function view(?User $user, ?Order $order = null): bool
    {
        return self::allowsRole($this->resolveRole($user), 'view');
    }

    public function create(?User $user): bool
    {
        return self::allowsRole($this->resolveRole($user), 'create');
    }

    public function update(?User $user, ?Order $order = null): bool
    {
        return self::allowsRole($this->resolveRole($user), 'update');
    }

    public function delete(?User $user, ?Order $order = null): bool
    {
        return self::allowsRole($this->resolveRole($user), 'delete');
    }

    public function restore(?User $user, ?Order $order = null): bool
    {
        return self::allowsRole($this->resolveRole($user), 'restore');
    }

    public function forceDelete(?User $user, ?Order $order = null): bool
    {
        return self::allowsRole($this->resolveRole($user), 'forceDelete');
    }

    public function export(?User $user): bool
    {
        return self::allowsRole($this->resolveRole($user), 'export');
    }

    public function import(?User $user): bool
    {
        return self::allowsRole($this->resolveRole($user), 'import');
    }

    private static function allowsRole(?UserRole $role, string $ability): bool
    {
        return match ($ability) {
            'viewAny', 'view' => true,
            'create', 'update', 'delete', 'restore', 'import' => $role === UserRole::Admin || $role === UserRole::Manager,
            'forceDelete' => $role === UserRole::Admin,
            'export' => $role === UserRole::Admin || $role === UserRole::Manager || $role === UserRole::Viewer,
            default => false,
        };
    }
}
