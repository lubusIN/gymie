<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Shared authorization rules for assigning roles and protecting privileged accounts.
 */
final class RoleAssignmentGuard
{
    private function __construct() {}

    public static function superAdminRoleName(): string
    {
        return (string) config('filament-shield.super_admin.name', 'super_admin');
    }

    public static function isSuperAdmin(?Authenticatable $user): bool
    {
        return $user instanceof User && $user->hasRole(self::superAdminRoleName());
    }

    public static function isSuperAdminRole(Role $role): bool
    {
        return $role->name === self::superAdminRoleName();
    }

    public static function canAssignRoles(?Authenticatable $user): bool
    {
        return self::isSuperAdmin($user)
            || ($user instanceof User && $user->can('Update:Role'));
    }

    /**
     * Return role IDs an actor may assign, or null when unrestricted (super_admin).
     *
     * @return list<int>|null
     */
    public static function assignableRoleIds(?Authenticatable $user): ?array
    {
        if (self::isSuperAdmin($user)) {
            return null;
        }

        if (! self::canAssignRoles($user) || ! $user instanceof User) {
            return [];
        }

        $superAdminRoleId = self::superAdminRoleId();

        return $user->roles()
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->reject(static fn (int $id): bool => $superAdminRoleId !== null && $id === $superAdminRoleId)
            ->values()
            ->all();
    }

    /**
     * Scope a Role query to roles the actor is permitted to assign.
     *
     * @param  Builder<Role>  $query
     * @return Builder<Role>
     */
    public static function scopeAssignableRoles(Builder $query, ?Authenticatable $user): Builder
    {
        $allowedIds = self::assignableRoleIds($user);

        if ($allowedIds === null) {
            return $query;
        }

        if ($allowedIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereKey($allowedIds);
    }

    /**
     * Validate that the actor may assign every requested role ID.
     *
     * @param  array<int|string>  $roleIds
     */
    public static function validateAssignableRoles(?Authenticatable $actor, array $roleIds, string $errorKey = 'role_ids'): void
    {
        if (self::isSuperAdmin($actor)) {
            return;
        }

        $requestedIds = array_values(array_unique(array_map('intval', $roleIds)));

        if ($requestedIds === []) {
            return;
        }

        if (! self::canAssignRoles($actor)) {
            throw ValidationException::withMessages([
                $errorKey => ['You are not authorized to assign roles.'],
            ]);
        }

        $superAdminRoleId = self::superAdminRoleId();

        if ($superAdminRoleId !== null && in_array($superAdminRoleId, $requestedIds, true)) {
            throw ValidationException::withMessages([
                $errorKey => ['You cannot assign the super_admin role.'],
            ]);
        }

        $allowedIds = self::assignableRoleIds($actor) ?? [];
        $disallowedIds = array_diff($requestedIds, $allowedIds);

        if ($disallowedIds !== []) {
            throw ValidationException::withMessages([
                $errorKey => ['You cannot assign roles you do not hold.'],
            ]);
        }
    }

    /**
     * Validate and return the role IDs the actor is allowed to sync.
     *
     * @param  array<int|string>  $roleIds
     * @return list<int>
     */
    public static function resolveSyncableRoleIds(?Authenticatable $actor, array $roleIds, string $errorKey = 'role_ids'): array
    {
        self::validateAssignableRoles($actor, $roleIds, $errorKey);

        return array_values(array_unique(array_map('intval', $roleIds)));
    }

    private static function superAdminRoleId(): ?int
    {
        $id = Role::query()->where('name', self::superAdminRoleName())->value('id');

        return $id !== null ? (int) $id : null;
    }
}
