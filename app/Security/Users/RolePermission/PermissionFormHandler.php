<?php namespace App\Security\Users\RolePermission;

use Anomaly\UsersModule\Role\Contract\RoleInterface;
use Anomaly\UsersModule\Role\Contract\RoleRepositoryInterface;
use Anomaly\UsersModule\Role\Permission\PermissionFormBuilder as BasePermissionFormBuilder;
use Anomaly\UsersModule\Role\Permission\PermissionFormHandler as BasePermissionFormHandler;
use Anomaly\UsersModule\User\Contract\UserInterface;
use App\Security\Users\PermissionGuard;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Arr;

/**
 * Class PermissionFormHandler
 *
 * Enforces privilege ceiling and target authorization on role permission
 * form submissions.
 */
class PermissionFormHandler extends BasePermissionFormHandler
{
    /**
     * Handle the form.
     *
     * @param BasePermissionFormBuilder $builder
     * @param RoleRepositoryInterface   $roles
     * @param Redirector                $redirect
     */
    public function handle(
        BasePermissionFormBuilder $builder,
        RoleRepositoryInterface $roles,
        Redirector $redirect
    ) {
        /* @var RoleInterface|null $role */
        $role = $builder->getEntry();

        /* @var UserInterface|null $actor */
        $actor = app('auth')->user();

        if (!$role || !PermissionGuard::canManageRolePermissions($actor, $role)) {
            abort(403);
        }

        $submitted = array_filter(Arr::flatten((array) $builder->getFormInput()));
        $filtered  = PermissionGuard::filterPermissions(
            $actor,
            (array) $role->getPermissions(),
            $submitted
        );

        $roles->save($role->setAttribute('permissions', $filtered));

        $builder->setFormResponse($redirect->refresh());
    }
}
