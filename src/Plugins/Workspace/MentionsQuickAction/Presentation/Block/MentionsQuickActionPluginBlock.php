<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Workspace\MentionsQuickAction\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Mentions (`@`) Quick Action Page Plugin (`status` position).
 */
final readonly class MentionsQuickActionPluginBlock extends AbstractConfigurablePluginBlock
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
        if (!$this->isTierModuleEnabled('comments', $options)) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $href = rtrim((string) ($options['base_path'] ?? ''), '/') . '/mentions';
        $label = trim((string) ($options['label'] ?? '')) ?: $this->translate('ui_mentions_inbox', 'Mentions (@)');

        return $this->renderPluginTemplate(
            'quick_mentions',
            [
                'variant'        => $variant,
                'is_wcag'        => $this->isWcag($options),
                'href'           => $href,
                'button_id'      => 'btn-topbar-mentions',
                'icon_cls'       => 'bi-at fs-2',
                'wcag_icon_cls'  => 'bi-at',
                'label'          => $label,
                'badge_id'       => 'topbar-mentions-badge',
                'responsive_cls' => 'd-none d-md-inline-flex',
            ],
            'blocks/quick_action_button.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
