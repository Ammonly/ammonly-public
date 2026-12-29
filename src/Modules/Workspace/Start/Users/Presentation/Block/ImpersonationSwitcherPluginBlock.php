<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic User Impersonation Switcher & Active Revert Pill UI Plugin Block (`Users` `#250`, `status`).
 *
 * Evaluates CBAC `can_impersonate()` / `is_impersonating()` via overrideable
 * `blocks/impersonation_switcher.twig` and registers `_user_switch_modal.twig` via `register_companion`.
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

        $rendered = $this->renderBlockTemplate('blocks/impersonation_switcher.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }

        if (($options['can_impersonate'] ?? false) !== true) {
            return '';
        }

        $swEsc = $this->esc($viewData['switch_title']);

        return sprintf(
            '<button class="btn btn-icon btn-ghost-secondary rounded-circle position-relative" '
            . 'type="button" id="btn-topbar-user-switcher" data-bs-toggle="modal" '
            . 'data-bs-target="#userSwitchModal" title="%s" aria-label="%s">'
            . '<i class="bi bi-arrow-left-right fs-3 text-body" aria-hidden="true"></i></button>',
            $swEsc,
            $swEsc
        );
    }
}
