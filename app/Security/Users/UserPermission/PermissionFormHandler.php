<?php namespace App\Security\Users\UserPermission;

use Anomaly\UsersModule\User\Contract\UserInterface;
use Anomaly\UsersModule\User\Contract\UserRepositoryInterface;
use Anomaly\UsersModule\User\Permission\PermissionFormBuilder as BasePermissionFormBuilder;
use Anomaly\UsersModule\User\Permission\PermissionFormHandler as BasePermissionFormHandler;
use App\Security\Users\PermissionGuard;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Arr;

/**
 * Class PermissionFormHandler
 *
 * Enforces privilege ceiling and target authorization on user permission
 * form submissions.
 */
class PermissionFormHandler extends BasePermissionFormHandler
{
    /**
     * Handle the form.
     *
     * @param BasePermissionFormBuilder $builder
     * @param UserRepositoryInterface   $users
     * @param Redirector                $redirect
     */
    public function handle(
        BasePermissionFormBuilder $builder,
        UserRepositoryInterface $users,
        Redirector $redirect
    ) {
        /* @var UserInterface|null $user */
        $user = $builder->getEntry();

        /* @var UserInterface|null $actor */
        $actor = app('auth')->user();

        if (!$user || !PermissionGuard::canManageUserPermissions($actor, $user)) {
            abort(403);
        }

        $submitted = array_filter(Arr::flatten((array) $builder->getFormInput()));
        $filtered  = PermissionGuard::filterPermissions(
            $actor,
            (array) $user->getPermissions(),
            $submitted
        );

        $users->save($user->setAttribute('permissions', $filtered));

        $builder->setFormResponse($redirect->refresh());
    }
}
