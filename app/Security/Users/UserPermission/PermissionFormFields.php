<?php namespace App\Security\Users\UserPermission;

use Anomaly\Streams\Platform\Addon\AddonCollection;
use Anomaly\UsersModule\User\Contract\UserInterface;
use Anomaly\UsersModule\User\Permission\PermissionFormBuilder as BasePermissionFormBuilder;
use Anomaly\UsersModule\User\Permission\PermissionFormFields as BasePermissionFormFields;
use App\Security\Users\PermissionGuard;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Translation\Translator;

/**
 * Class PermissionFormFields
 *
 * Disables permission checkboxes that the acting user does not themselves
 * possess (in addition to role-inherited permissions).
 */
class PermissionFormFields extends BasePermissionFormFields
{
    /**
     * Handle the fields.
     *
     * @param BasePermissionFormBuilder $builder
     * @param AddonCollection           $addons
     * @param Translator                $translator
     * @param Repository                $config
     */
    public function handle(
        BasePermissionFormBuilder $builder,
        AddonCollection $addons,
        Translator $translator,
        Repository $config
    ) {
        parent::handle($builder, $addons, $translator, $config);

        /* @var UserInterface|null $actor */
        $actor = app('auth')->user();

        /* @var UserInterface|null $user */
        $user      = $builder->getEntry();
        $inherited = ($user && method_exists($user, 'getRoles') && $user->getRoles())
            ? (array) $user->getRoles()->permissions()
            : [];

        $fields = (array) $builder->getFields();

        foreach ($fields as $key => $field) {
            if (!is_array($field) || !isset($field['config']['options']) || !is_array($field['config']['options'])) {
                continue;
            }

            $existingDisabled = isset($field['config']['disabled']) && is_array($field['config']['disabled'])
                ? $field['config']['disabled']
                : $inherited;

            $fields[$key]['config']['disabled'] = PermissionGuard::disabledPermissions(
                $actor,
                PermissionGuard::optionKeys($field['config']['options']),
                $existingDisabled
            );
        }

        $builder->setFields($fields);
    }
}
