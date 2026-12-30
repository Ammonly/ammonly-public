<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Auth\ImpersonationSwitcher\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic User Impersonation Switcher & Active Revert Pill Page Plugin (`status` position).
 */
final readonly class ImpersonationSwitcherPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'pill'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveVariant($options);
        $this->registerCompanionTemplate($options, 'user_switch_modal', 'layouts/_user_switch_modal.twig', $options);

        $viewData = array_merge($options, [
            'variant'             => $variant,
            'switch_title'        => $this->translate('ui_switch_user', 'Switch user'),
            'impersonating_label' => $this->translate('ui_impersonating_as', 'Impersonating:'),
            'revert_title'        => $this->translate('ui_revert_impersonation', 'Return to original account'),
            'revert_short'        => $this->translate('ui_revert_short', 'Return'),
        ]);

        $fromTwig = $this->renderBlockTemplate('blocks/impersonation_switcher.twig', $viewData);
        if ($fromTwig !== null) {
            return $fromTwig;
        }
        if (($options['can_impersonate'] ?? false) !== true) {
            return '';
        }

        return $this->renderPluginTemplate(
            'impersonation_switcher',
            $viewData,
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
