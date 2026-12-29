<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Mobile Bottom Navigation Dock UI Plugin Block (`Menu` Module `#12`, `mobile-nav` position).
 *
 * Replaces hardcoded mobile dock links with a configurable `#1081` plugin and registers the mobile
 * drawer & quick-create modal companions via `register_companion`.
 */
final readonly class MobileBottomNavPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'compact'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveVariant($options);
        $basePath = rtrim((string) ($options['base_path'] ?? ''), '/');
        $canFn = isset($options['can']) && is_callable($options['can']) ? $options['can'] : null;
        $hasDashboard = $canFn === null || $canFn('view', 'dashboard') === true;
        $hasCalendar = $this->isTierModuleEnabled('calendar', $options)
            && ($canFn === null || $canFn('view', 'calendar') === true);
        $hasWebmail = $this->isTierModuleEnabled('webmail', $options)
            && ($canFn === null || $canFn('view', 'webmail') === true);
        $hasQuickAdd = $canFn === null
            || $canFn('action', 'create', 'contacts') === true
            || $canFn('action', 'create', 'companies') === true
            || $canFn('action', 'create', 'tickets') === true
            || $canFn('action', 'create', 'calendar') === true;

        $this->registerCompanionTemplate(
            $options,
            'mobile_drawer_offcanvas',
            'layouts/mobile/_mobile_drawer.twig',
            $options
        );
        if ($hasQuickAdd) {
            $this->registerCompanionTemplate(
                $options,
                'mobile_quick_create_modal',
                'layouts/mobile/_mobile_quick_create_modal.twig',
                $options
            );
        }

        $viewData = [
            'variant'         => $variant,
            'base_path'       => $basePath,
            'has_dashboard'   => $hasDashboard,
            'has_calendar'    => $hasCalendar,
            'has_webmail'     => $hasWebmail,
            'has_quick_add'   => $hasQuickAdd,
            'nav_aria'        => $this->translate('ui_mobile_bottom_nav', 'Mobile navigation'),
            'label_modules'   => $this->translate('ui_mobile_modules', 'Modules'),
            'label_calendar'  => $this->translate('ui_calendar_module', 'Calendar'),
            'label_quick_add' => $this->translate('ui_mobile_quick_add', 'Quick add'),
            'label_mail'      => $this->translate('ui_mail_inbox', 'Mail'),
            'label_more'      => $this->translate('ui_mobile_more', 'Profile'),
        ];

        $rendered = $this->renderBlockTemplate('blocks/mobile_bottom_nav.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }

        return sprintf(
            '<nav class="mobile-bottom-nav fixed-bottom bg-body border-top shadow-lg d-flex align-items-center '
            . 'justify-content-around z-3 px-2 ammonly-plugin-mobile-nav" id="mobile-bottom-navigation" '
            . 'aria-label="%s"><a href="%s/dashboard" id="mobile-nav-launcher" class="mobile-nav-item">%s</a></nav>',
            $this->esc($viewData['nav_aria']),
            $this->esc($basePath),
            $this->esc($viewData['label_modules'])
        );
    }
}
