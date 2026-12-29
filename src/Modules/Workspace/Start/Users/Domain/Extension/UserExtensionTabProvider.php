<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;

/**
 * Extension Tab Provider for User module (Access Matrix, Profile Matrix, Impersonation).
 *
 * @package App\Modules\Workspace\Start\Users\User\Domain\Extension
 */
final readonly class UserExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return in_array(strtolower($moduleName), ['users', 'system_users'], true);
    }

    /** {@inheritdoc} */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        return [
            [
                'id'        => 'access_matrix',
                'label'     => 'Access Permission Matrix',
                'category'  => 'app',
                'icon'      => 'bi bi-shield-check',
                'partial'   => '@Users/partials/user_access_matrix_tab.twig',
                'has_add'   => false,
                'add_title' => '',
                'views'     => ['detail'],
            ],
            [
                'id'        => 'profile_matrix',
                'label'     => 'Profile Permission Matrix',
                'category'  => 'app',
                'icon'      => 'bi bi-shield-lock',
                'partial'   => '@Users/partials/user_profile_matrix_tab.twig',
                'has_add'   => false,
                'add_title' => '',
                'views'     => ['detail'],
            ],
            [
                'id'        => 'impersonation_grants',
                'label'     => 'User Impersonation',
                'category'  => 'menu',
                'icon'      => 'bi bi-arrow-left-right',
                'partial'   => '@Users/partials/user_impersonation_tab.twig',
                'has_add'   => false,
                'add_title' => '',
                'views'     => ['detail'],
            ],
        ];
    }
}
