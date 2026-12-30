<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Workspace\CalendarQuickAction\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Calendar Quick Action Page Plugin (`status` position).
 */
final readonly class CalendarQuickActionPluginBlock extends AbstractConfigurablePluginBlock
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
        if (!$this->isTierModuleEnabled('calendar', $options)) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $href = rtrim((string) ($options['base_path'] ?? ''), '/') . '/calendar';
        $label = trim((string) ($options['label'] ?? '')) ?: $this->translate('ui_calendar_module', 'Calendar');

        return $this->renderPluginTemplate(
            'quick_calendar',
            [
                'variant'        => $variant,
                'is_wcag'        => $this->isWcag($options),
                'href'           => $href,
                'button_id'      => 'btn-topbar-calendar',
                'icon_cls'       => 'bi-calendar3 fs-3',
                'wcag_icon_cls'  => 'bi-calendar3',
                'label'          => $label,
                'badge_id'       => '',
                'responsive_cls' => 'd-none d-md-inline-flex',
            ],
            'blocks/quick_action_button.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
