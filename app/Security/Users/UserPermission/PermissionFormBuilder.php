<?php namespace App\Security\Users\UserPermission;

use Anomaly\Streams\Platform\Message\MessageBag;
use Anomaly\Streams\Platform\Ui\Breadcrumb\BreadcrumbCollection;
use Anomaly\UsersModule\Role\Contract\RoleRepositoryInterface;
use Anomaly\UsersModule\User\Contract\UserInterface;
use Anomaly\UsersModule\User\Contract\UserRepositoryInterface;
use Anomaly\UsersModule\User\Permission\PermissionFormBuilder as BasePermissionFormBuilder;
use Anomaly\UsersModule\User\Permission\PermissionFormSections;
use App\Security\Users\PermissionGuard;
use Illuminate\Routing\Redirector;

/**
 * Class PermissionFormBuilder
 *
 * Hardens user permission form lifecycle hooks so non-admin actors cannot
 * target themselves, target admin accounts, or wipe unowned permissions via
 * an empty POST.
 */
class PermissionFormBuilder extends BasePermissionFormBuilder
{
    /**
     * Explicit form fields handler.
     *
     * @var string
     */
    protected $fields = PermissionFormFields::class;

    /**
     * Explicit form submit handler.
     *
     * @var string
     */
    protected $handler = PermissionFormHandler::class;

    /**
     * Keep original sections handler (SetDefaultParameters derives names from subclass).
     *
     * @var string
     */
    protected $sections = PermissionFormSections::class;

    /**
     * Fired when builder is ready to build.
     *
     * @param  UserRepositoryInterface $users
     * @param  RoleRepositoryInterface $roles
     * @param  BreadcrumbCollection    $breadcrumbs
     * @param  MessageBag              $messages
     * @param  Redirector              $redirect
     * @return void
     */
    public function onReady(
        UserRepositoryInterface $users,
        RoleRepositoryInterface $roles,
        BreadcrumbCollection $breadcrumbs,
        MessageBag $messages,
        Redirector $redirect
    ) {
        $this->setEntry($user = $users->find($this->getEntry()));

        if (!$user) {
            abort(404);
        }

        if ($user->hasRole($roles->findBySlug('admin')) || $user->isAdmin()) {
            $messages->warning(
                'anomaly.module.users::warning.modify_admin_permissions'
            );

            $this->setFormResponse($redirect->to('admin/users'));

            return;
        }

        /* @var UserInterface|null $actor */
        $actor = app('auth')->user();

        if (!PermissionGuard::canManageUserPermissions($actor, $user)) {
            abort(403);
        }

        $breadcrumbs->add(
            $user->getDisplayName(),
            'admin/users/edit/' . $user->getId()
        );

        $breadcrumbs->add(
            'anomaly.module.users::breadcrumb.permissions',
            'admin/users/permissions/' . $user->getId()
        );
    }

    /**
     * If nothing is posted then only permissions the acting user is
     * allowed to manage are cleared; higher unowned permissions remain.
     *
     * @param UserRepositoryInterface $users
     */
    public function onPost(UserRepositoryInterface $users)
    {
        if (!$this->hasPostData() && $entry = $this->getEntry()) {
            /* @var UserInterface|null $actor */
            $actor = app('auth')->user();

            if (!PermissionGuard::canManageUserPermissions($actor, $entry)) {
                abort(403);
            }

            $filtered = PermissionGuard::filterPermissions(
                $actor,
                (array) $entry->getPermissions(),
                []
            );

            $users->save($entry->setAttribute('permissions', $filtered));
        }
    }
}
