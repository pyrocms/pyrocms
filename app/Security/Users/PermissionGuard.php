<?php namespace App\Security\Users;

use Anomaly\UsersModule\Role\Contract\RoleInterface;
use Anomaly\UsersModule\User\Contract\UserInterface;

/**
 * Class PermissionGuard
 *
 * Enforces privilege boundaries when managing user and role permissions so
 * delegated permission managers cannot modify their own permissions, modify
 * admin accounts/roles, or grant/revoke permissions they do not themselves hold.
 */
class PermissionGuard
{
    public const MANAGE_PERMISSION = 'anomaly.module.users::users.manage_permissions';

    /**
     * Determine whether the acting user is allowed to edit a target user's permissions.
     *
     * @param  UserInterface|null $actor
     * @param  UserInterface      $target
     * @return bool
     */
    public static function canManageUserPermissions(?UserInterface $actor, UserInterface $target): bool
    {
        if (!$actor) {
            return false;
        }

        if ($target->isAdmin()) {
            return false;
        }

        if ($actor->isAdmin()) {
            return true;
        }

        if (!$actor->hasPermission(self::MANAGE_PERMISSION)) {
            return false;
        }

        // Prevent non-admin users from modifying their own direct permissions.
        if ((string) $actor->getId() === (string) $target->getId()) {
            return false;
        }

        return true;
    }

    /**
     * Determine whether the acting user is allowed to edit a target role's permissions.
     *
     * @param  UserInterface|null $actor
     * @param  RoleInterface      $role
     * @return bool
     */
    public static function canManageRolePermissions(?UserInterface $actor, RoleInterface $role): bool
    {
        if (!$actor) {
            return false;
        }

        if ($role->getSlug() === 'admin') {
            return false;
        }

        if ($actor->isAdmin()) {
            return true;
        }

        if (!$actor->hasPermission(self::MANAGE_PERMISSION)) {
            return false;
        }

        // Prevent non-admin users from modifying permissions on roles they belong to.
        if ($actor->hasRole($role)) {
            return false;
        }

        return true;
    }

    /**
     * Filter submitted permissions so non-admin actors can only grant or revoke
     * permissions that they themselves already possess.
     *
     * Existing permissions on the target that the actor does not hold are
     * preserved untouched so a lower-privileged actor cannot silently revoke
     * higher privileges either.
     *
     * @param  UserInterface|null $actor
     * @param  array              $currentPermissions
     * @param  array              $requestedPermissions
     * @return array<int, string>
     */
    public static function filterPermissions(
        ?UserInterface $actor,
        array $currentPermissions,
        array $requestedPermissions
    ): array {
        $current   = self::normalizePermissions($currentPermissions);
        $requested = self::normalizePermissions($requestedPermissions);

        if (!$actor) {
            return $current;
        }

        if ($actor->isAdmin()) {
            return $requested;
        }

        // Preserve any existing permissions the actor does not hold.
        $preserved = [];
        foreach ($current as $permission) {
            if (!$actor->hasPermission($permission)) {
                $preserved[] = $permission;
            }
        }

        // Accept only requested permissions that the actor actually holds.
        $allowed = [];
        foreach ($requested as $permission) {
            if ($actor->hasPermission($permission)) {
                $allowed[] = $permission;
            }
        }

        return array_values(array_unique(array_merge($preserved, $allowed)));
    }

    /**
     * Determine which permission checkboxes should be disabled in the UI for the actor.
     *
     * @param  UserInterface|null $actor
     * @param  array<int, string> $availableKeys
     * @param  array<int, string> $inherited
     * @return array<int, string>
     */
    public static function disabledPermissions(
        ?UserInterface $actor,
        array $availableKeys,
        array $inherited = []
    ): array {
        $disabled = self::normalizePermissions($inherited);

        if (!$actor) {
            return array_values(array_unique(array_merge($disabled, self::normalizePermissions($availableKeys))));
        }

        if ($actor->isAdmin()) {
            return $disabled;
        }

        foreach (self::normalizePermissions($availableKeys) as $permission) {
            if (!$actor->hasPermission($permission)) {
                $disabled[] = $permission;
            }
        }

        return array_values(array_unique($disabled));
    }

    /**
     * Extract permission identifiers from a checkboxes field options array.
     *
     * @param  array $options
     * @return array<int, string>
     */
    public static function optionKeys(array $options): array
    {
        if (empty($options)) {
            return [];
        }

        $isList = array_keys($options) === range(0, count($options) - 1);

        return self::normalizePermissions($isList ? array_values($options) : array_keys($options));
    }

    /**
     * Normalize a permission list to unique non-empty strings.
     *
     * @param  array $permissions
     * @return array<int, string>
     */
    protected static function normalizePermissions(array $permissions): array
    {
        $normalized = [];

        foreach ($permissions as $permission) {
            if (is_string($permission) && trim($permission) !== '') {
                $normalized[] = trim($permission);
            }
        }

        return array_values(array_unique($normalized));
    }
}
