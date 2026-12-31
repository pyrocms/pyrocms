<?php namespace App\Security\Users\Controller;

use Anomaly\Streams\Platform\Support\Authorizer;
use Anomaly\UsersModule\Http\Controller\Admin\RolesController;
use Anomaly\UsersModule\Role\Contract\RoleInterface;
use Anomaly\UsersModule\Role\Contract\RoleRepositoryInterface;
use Anomaly\UsersModule\Role\Permission\PermissionFormBuilder;
use Anomaly\UsersModule\User\Contract\UserInterface;
use App\Security\Users\PermissionGuard;

/**
 * Class SecureRolesController
 *
 * Enforces own-role modification protection, admin-role protection, and
 * delegated permission boundaries on `admin/users/roles/permissions/{id}`.
 */
class SecureRolesController extends RolesController
{
    /**
     * Return the form for editing permissions.
     *
     * @param  Authorizer            $authorizer
     * @param  PermissionFormBuilder $form
     * @param  mixed                 $id
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function permissions(Authorizer $authorizer, PermissionFormBuilder $form, $id)
    {
        if (!$authorizer->authorize(PermissionGuard::MANAGE_PERMISSION)) {
            abort(403);
        }

        /* @var RoleRepositoryInterface $roles */
        $roles = app(RoleRepositoryInterface::class);

        /* @var RoleInterface|null $role */
        if (!$role = $roles->find($id)) {
            abort(404);
        }

        if ($role->getSlug() === 'admin') {
            $this->messages->warning('anomaly.module.users::warning.modify_admin_permissions');

            return $this->redirect->to('admin/users/roles');
        }

        /* @var UserInterface|null $actor */
        $actor = app('auth')->user();

        if (!PermissionGuard::canManageRolePermissions($actor, $role)) {
            abort(403);
        }

        return $form->render($id);
    }
}
