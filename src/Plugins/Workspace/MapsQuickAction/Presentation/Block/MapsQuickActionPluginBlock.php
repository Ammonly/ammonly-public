<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Workspace\MapsQuickAction\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Maps Quick Action Page Plugin (`status` position).
 */
final readonly class MapsQuickActionPluginBlock extends AbstractConfigurablePluginBlock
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
        if (!$this->isTierModuleEnabled('maps', $options)) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $href = rtrim((string) ($options['base_path'] ?? ''), '/') . '/maps';
        $label = trim((string) ($options['label'] ?? '')) ?: $this->translate('ui_maps_module', 'Maps');

        return $this->renderPluginTemplate(
            'quick_maps',
            [
                'variant'        => $variant,
                'is_wcag'        => $this->isWcag($options),
                'href'           => $href,
                'button_id'      => 'btn-topbar-maps',
                'icon_cls'       => 'bi-geo-alt fs-3',
                'wcag_icon_cls'  => 'bi-geo-alt-fill',
                'label'          => $label,
                'badge_id'       => '',
                'responsive_cls' => 'd-none d-lg-inline-flex',
            ],
            'blocks/quick_action_button.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
