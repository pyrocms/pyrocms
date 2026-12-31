<?php namespace App\Security\Users\RolePermission;

use Anomaly\Streams\Platform\Addon\AddonCollection;
use Anomaly\UsersModule\Role\Permission\PermissionFormBuilder as BasePermissionFormBuilder;
use Anomaly\UsersModule\Role\Permission\PermissionFormFields as BasePermissionFormFields;
use Anomaly\UsersModule\User\Contract\UserInterface;
use App\Security\Users\PermissionGuard;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Translation\Translator;

/**
 * Class PermissionFormFields
 *
 * Disables role permission checkboxes that the acting user does not
 * themselves possess.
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

        $fields = (array) $builder->getFields();

        foreach ($fields as $key => $field) {
            if (!is_array($field) || !isset($field['config']['options']) || !is_array($field['config']['options'])) {
                continue;
            }

            $existingDisabled = isset($field['config']['disabled']) && is_array($field['config']['disabled'])
                ? $field['config']['disabled']
                : [];

            $fields[$key]['config']['disabled'] = PermissionGuard::disabledPermissions(
                $actor,
                PermissionGuard::optionKeys($field['config']['options']),
                $existingDisabled
            );
        }

        $builder->setFields($fields);
    }
}
