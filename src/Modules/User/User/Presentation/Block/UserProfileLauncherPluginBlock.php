<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic User Profile & Avatar Launcher UI Plugin Block (`Users` Module `#250`, `status` position).
 *
 * Renders overrideable `blocks/user_profile_launcher.twig` and registers the user profile offcanvas,
 * change-password modal, and MFA management modal via `register_companion`.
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

        $rendered = $this->renderBlockTemplate(
            'blocks/user_profile_launcher.twig',
            array_merge($options, [
                'variant'       => $variant,
                'profile_label' => $profileLabel,
            ])
        );
        if ($rendered !== null) {
            return $rendered;
        }

        $nameEsc = $this->esc((string) ($options['user_name'] ?? 'User'));
        $initEsc = $this->esc(substr($nameEsc, 0, 1) ?: 'U');
        $ariaEsc = $this->esc($profileLabel . ': ' . (string) ($options['user_name'] ?? 'User'));

        return sprintf(
            '<button type="button" class="btn btn-icon p-0 border-0 bg-transparent rounded-circle '
            . 'topbar-profiles-btn" id="btn-topbar-user-profiles" data-bs-toggle="offcanvas" '
            . 'data-bs-target="#offcanvas-user-profiles" aria-controls="offcanvas-user-profiles" '
            . 'title="%s" aria-label="%s">'
            . '<span class="avatar avatar-sm rounded-circle topbar-avatar-ring '
            . 'bg-primary-subtle text-primary">%s</span></button>',
            $ariaEsc,
            $ariaEsc,
            $initEsc
        );
    }
}
