<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Right-Sidebar Calendar Filter UI Plugin Block (`Calendar` Module, `sidebar-right` position).
 *
 * Renders persistent day-range (5 vs 7 days), status badge pills, and multi-user filtering
 * directly on the right side of the Calendar workspace (`blocks/calendar_filter_sidebar.twig`).
 */
final readonly class CalendarFilterSidebarPluginBlock extends AbstractConfigurablePluginBlock
{
    /** @var list<array{code: string, label_key: string, fallback: string, tone: string, icon: string}> */
    private const array STATUS_OPTIONS = [
        [
            'code'      => 'planned',
            'label_key' => 'status_planned',
            'fallback'  => 'Planned',
            'tone'      => 'info',
            'icon'      => 'bi-calendar-event',
        ],
        [
            'code'      => 'in_progress',
            'label_key' => 'status_in_progress',
            'fallback'  => 'In progress',
            'tone'      => 'warning',
            'icon'      => 'bi-play-circle',
        ],
        [
            'code'      => 'overdue',
            'label_key' => 'status_overdue',
            'fallback'  => 'Overdue',
            'tone'      => 'danger',
            'icon'      => 'bi-exclamation-triangle',
        ],
        [
            'code'      => 'completed',
            'label_key' => 'status_completed',
            'fallback'  => 'Completed',
            'tone'      => 'success',
            'icon'      => 'bi-check2-circle',
        ],
        [
            'code'      => 'postponed',
            'label_key' => 'status_postponed',
            'fallback'  => 'Postponed',
            'tone'      => 'secondary',
            'icon'      => 'bi-arrow-repeat',
        ],
        [
            'code'      => 'cancelled',
            'label_key' => 'status_cancelled',
            'fallback'  => 'Cancelled',
            'tone'      => 'secondary',
            'icon'      => 'bi-x-circle',
        ],
    ];

    /** {@inheritdoc} */
    public function getDisplayConditions(): array
    {
        return ['modules' => ['calendar'], 'view_types' => ['list']];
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
        $viewType = strtolower(trim((string) ($options['view_type'] ?? '')));
        if (
            $currentModule !== 'calendar'
            || $viewType !== 'list'
            || !$this->isTierModuleEnabled('calendar', $options)
        ) {
            return '';
        }

        $statuses = [];
        foreach (self::STATUS_OPTIONS as $item) {
            $statuses[] = [
                'code'  => $item['code'],
                'label' => $this->translate($item['label_key'], $item['fallback'], 'calendar'),
                'tone'  => $item['tone'],
                'icon'  => $item['icon'],
            ];
        }

        $title = trim((string) ($options['title'] ?? ''));
        if ($title === '' || $title === 'Calendar Filters') {
            $title = $this->translate('calendar_filters_title', 'Calendar Filters', 'calendar');
        }

        $positionCode = strtolower(trim((string) ($options['position_code'] ?? 'sidebar-right')));
        $side = in_array($positionCode, ['workspace-left', 'sidebar-left'], true) ? 'left' : 'right';

        $viewData = [
            'variant'        => $this->resolveVariant($options),
            'module_name'    => 'calendar',
            'title'          => $title,
            'side'           => $side,
            'show_header'    => !(bool) ($options['show_title'] ?? false),
            'base_path'      => rtrim((string) ($options['base_path'] ?? ''), '/'),
            'is_wcag'        => $this->isWcag($options),
            'status_options' => $statuses,
        ];

        $rendered = $this->renderBlockTemplate('blocks/calendar_filter_sidebar.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($title);
    }

    private function renderFallbackHtml(string $title): string
    {
        $titleEsc = $this->esc($title);

        return sprintf(
            '<section class="card shadow-sm border-secondary-subtle ammonly-calendar-filter-sidebar" '
            . 'data-calendar-filter-sidebar="calendar" aria-label="%s">'
            . '<div class="card-header py-2 px-3"><span class="fw-semibold">%s</span></div>'
            . '<div class="card-body p-3"></div></section>',
            $titleEsc,
            $titleEsc
        );
    }
}
