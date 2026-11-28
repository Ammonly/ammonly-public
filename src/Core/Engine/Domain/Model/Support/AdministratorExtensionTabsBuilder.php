<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Builds extension tabs configuration for the system_administrators module.
 *
 * Defines tabs for authentication history, password resets,
 * and geographic login map visualization.
 *
 * @package App\Core\Engine\Domain\Model\Support
 */
final class AdministratorExtensionTabsBuilder
{
    /**
     * Appends security audit and login map tabs for system_administrators.
     *
     * @param array<int, array<string, mixed>> &$extensionTabs Target tabs list.
     */
    public static function appendTabs(array &$extensionTabs): void
    {
        $extensionTabs[] = [
            'id'        => 'auth_history',
            'label'     => 'Sign-in history',
            'category'  => 'app',
            'icon'      => 'bi bi-shield-check',
            'partial'   => '@Administrator/partials/auth_history_tab.twig',
            'has_add'   => false,
            'add_title' => '',
            'views'     => ['detail', 'edit'],
        ];

        $extensionTabs[] = [
            'id'        => 'password_reset_history',
            'label'     => 'Password Reset History',
            'category'  => 'app',
            'icon'      => 'bi bi-arrow-repeat',
            'partial'   => '@Administrator/partials/password_reset_tab.twig',
            'has_add'   => false,
            'add_title' => '',
            'views'     => ['detail', 'edit'],
        ];

        $extensionTabs[] = [
            'id'        => 'login_map',
            'label'     => 'Sign-in map',
            'category'  => 'app',
            'icon'      => 'bi bi-geo-alt',
            'partial'   => '@Administrator/partials/login_map_tab.twig',
            'has_add'   => false,
            'add_title' => '',
            'views'     => ['detail', 'edit'],
        ];
    }
}
