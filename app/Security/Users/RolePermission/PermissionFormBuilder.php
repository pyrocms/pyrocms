<?php namespace App\Security\Users\RolePermission;

use Anomaly\Streams\Platform\Message\MessageBag;
use Anomaly\Streams\Platform\Ui\Breadcrumb\BreadcrumbCollection;
use Anomaly\UsersModule\Role\Contract\RoleRepositoryInterface;
use Anomaly\UsersModule\Role\Permission\PermissionFormBuilder as BasePermissionFormBuilder;
use Anomaly\UsersModule\Role\Permission\PermissionFormSections;
use Anomaly\UsersModule\User\Contract\UserInterface;
use App\Security\Users\PermissionGuard;
use Illuminate\Routing\Redirector;

/**
 * Class PermissionFormBuilder
 *
 * Hardens role permission form lifecycle hooks so non-admin actors cannot
 * target roles they belong to, target the admin role, or wipe unowned
 * permissions via an empty POST.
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
     * @param  RoleRepositoryInterface $roles
     * @param  BreadcrumbCollection    $breadcrumbs
     * @param  MessageBag              $messages
     * @param  Redirector              $redirect
     * @return void
     */
    public function onReady(
        RoleRepositoryInterface $roles,
        BreadcrumbCollection $breadcrumbs,
        MessageBag $messages,
        Redirector $redirect
    ) {
        $this->setEntry($role = $roles->find($this->getEntry()));

        if (!$role) {
            abort(404);
        }

        if ($role->getSlug() === 'admin') {
            $messages->warning('anomaly.module.users::warning.modify_admin_permissions');

            $this->setFormResponse($redirect->to('admin/users/roles'));

            return;
        }

        /* @var UserInterface|null $actor */
        $actor = app('auth')->user();

        if (!PermissionGuard::canManageRolePermissions($actor, $role)) {
            abort(403);
        }

        $breadcrumbs->add($role->getName(), 'admin/users/roles/edit/' . $role->getId());
        $breadcrumbs->add(
            'anomaly.module.users::breadcrumb.permissions',
            'admin/users/roles/permissions/' . $role->getId()
        );
    }

    /**
     * If nothing is posted then only permissions the acting user is
     * allowed to manage are cleared; higher unowned permissions remain.
     *
     * @param RoleRepositoryInterface $roles
     */
    public function onPost(RoleRepositoryInterface $roles)
    {
        if (!$this->hasPostData() && $entry = $this->getEntry()) {
            /* @var UserInterface|null $actor */
            $actor = app('auth')->user();

            if (!PermissionGuard::canManageRolePermissions($actor, $entry)) {
                abort(403);
            }

            $filtered = PermissionGuard::filterPermissions(
                $actor,
                (array) $entry->getPermissions(),
                []
            );

            $roles->save($entry->setAttribute('permissions', $filtered));
        }
    }
}
