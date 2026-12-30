<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Workspace\MapToolsSidebar\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Configurable Maps Tools & Navigation Sidebar Page Plugin (`sidebar-right` / `workspace-left` position).
 */
final readonly class MapToolsSidebarPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getDisplayConditions(): array
    {
        return ['modules' => ['maps']];
    }

    /** {@inheritdoc} */
    public function getDefaultOptions(): array
    {
        return ['display_variant' => 'default', 'chrome' => 'raw'];
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'compact', 'wcag'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $currentModule = strtolower(trim((string) ($options['current_module'] ?? '')));
        if ($currentModule !== 'maps' || !$this->isTierModuleEnabled('maps', $options)) {
            return '';
        }

        $positionCode = strtolower(trim((string) ($options['position_code'] ?? 'sidebar-right')));
        $side = in_array($positionCode, ['workspace-left', 'sidebar-left'], true) ? 'left' : 'right';

        $title = trim((string) ($options['title'] ?? ''));
        if ($title === '' || $title === 'Map Tools & Navigation') {
            $title = $this->translate('map_tools_sidebar_title', 'Map Tools & Navigation');
        }

        $viewData = [
            'variant'          => $this->resolveVariant($options),
            'module_name'      => 'maps',
            'title'            => $title,
            'side'             => $side,
            'is_wcag'          => $this->isWcag($options),
            'external_nav_url' => trim((string) ($options['external_nav_url'] ?? '')),
        ];

        return $this->renderPluginTemplate(
            'map_tools_sidebar',
            $viewData,
            'blocks/map_tools_sidebar.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
