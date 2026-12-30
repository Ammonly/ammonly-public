<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Auth\UserProfileLauncher\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic User Profile & Avatar Launcher Page Plugin (`status` position).
 */
final readonly class UserProfileLauncherPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'avatar_pill', 'labeled'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveVariant($options);
        $profileLabel = $this->translate('ui_user_profile', 'User profile');

        $this->registerCompanionTemplate(
            $options,
            'user_profile_offcanvas',
            'layouts/_user_profile_offcanvas.twig',
            $options
        );
        $this->registerCompanionTemplate(
            $options,
            'change_password_modal',
            'layouts/_change_password_modal.twig',
            $options
        );
        $this->registerCompanionTemplate(
            $options,
            'mfa_management_modal',
            'layouts/_mfa_management_modal.twig',
            $options
        );

        $userName = (string) ($options['user_name'] ?? 'User');
        $initial = mb_substr(trim($userName), 0, 1) ?: 'U';

        return $this->renderPluginTemplate(
            'user_profile_launcher',
            array_merge($options, [
                'variant'       => $variant,
                'profile_label' => $profileLabel,
                'avatar_aria'   => $profileLabel . ': ' . $userName,
                'avatar_init'   => $initial,
            ]),
            'blocks/user_profile_launcher.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
