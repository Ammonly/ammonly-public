<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Workspace\WebmailQuickAction\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Webmail Quick Action Page Plugin (`status` position).
 */
final readonly class WebmailQuickActionPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'labeled'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        if (!$this->isTierModuleEnabled('webmail', $options)) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $href = rtrim((string) ($options['base_path'] ?? ''), '/') . '/mail';
        $label = trim((string) ($options['label'] ?? '')) ?: $this->translate('ui_mail_inbox', 'Mail');

        return $this->renderPluginTemplate(
            'quick_webmail',
            [
                'variant'        => $variant,
                'is_wcag'        => $this->isWcag($options),
                'href'           => $href,
                'button_id'      => 'btn-topbar-mail',
                'icon_cls'       => 'bi-envelope fs-3',
                'wcag_icon_cls'  => 'bi-envelope-fill',
                'label'          => $label,
                'badge_id'       => 'topbar-mail-badge',
                'responsive_cls' => 'd-none d-md-inline-flex',
            ],
            'blocks/quick_action_button.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
