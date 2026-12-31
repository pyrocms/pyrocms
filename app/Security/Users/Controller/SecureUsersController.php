<?php namespace App\Security\Users\Controller;

use Anomaly\Streams\Platform\Support\Authorizer;
use Anomaly\UsersModule\Http\Controller\Admin\UsersController;
use Anomaly\UsersModule\User\Contract\UserInterface;
use Anomaly\UsersModule\User\Contract\UserRepositoryInterface;
use Anomaly\UsersModule\User\Permission\PermissionFormBuilder;
use App\Security\Users\PermissionGuard;

/**
 * Class SecureUsersController
 *
 * Enforces self-modification, admin-account protection, and delegated
 * permission boundaries on `admin/users/permissions/{id}`.
 */
class SecureUsersController extends UsersController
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

        /* @var UserRepositoryInterface $users */
        $users = app(UserRepositoryInterface::class);

        /* @var UserInterface|null $user */
        if (!$user = $users->find($id)) {
            abort(404);
        }

        if ($user->isAdmin()) {
            $this->messages->warning('anomaly.module.users::warning.modify_admin_permissions');

            return $this->redirect->to('admin/users');
        }

        /* @var UserInterface|null $actor */
        $actor = app('auth')->user();

        if (!PermissionGuard::canManageUserPermissions($actor, $user)) {
            abort(403);
        }

        return $form->render($id);
    }
}
