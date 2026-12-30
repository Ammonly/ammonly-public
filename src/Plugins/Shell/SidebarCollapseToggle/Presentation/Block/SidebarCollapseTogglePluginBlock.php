<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\SidebarCollapseToggle\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Sidebar Collapse/Expand Toggle Page Plugin (`sidebar-bottom` position).
 */
final readonly class SidebarCollapseTogglePluginBlock extends AbstractConfigurablePluginBlock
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
        $variant = $this->resolveVariant($options);
        $label = trim((string) ($options['label'] ?? ''))
            ?: $this->translate('ui_collapse_sidebar', 'Collapse or expand sidebar');

        return $this->renderPluginTemplate(
            'sidebar_collapse_toggle',
            [
                'variant' => $variant,
                'label'   => $label,
            ],
            'blocks/sidebar_collapse_toggle.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
