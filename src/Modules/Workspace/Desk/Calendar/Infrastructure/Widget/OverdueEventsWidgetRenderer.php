<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Infrastructure\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\WidgetMetadata;

/**
 * Overdue Calendar Events Widget Renderer for Dashboard & Gridstack Catalog.
 *
 * Belongs directly to the Calendar domain module and installs onto the main dashboard.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Infrastructure\Widget
 */
final readonly class OverdueEventsWidgetRenderer extends AbstractCalendarEventsWidgetRenderer
{
    public const string WIDGET_NAME = 'overdue_calendar_events';

    /**
     * {@inheritdoc}
     */
    public static function getWidgetDefinition(): array
    {
        return [
            'name'              => self::WIDGET_NAME,
            'label'             => 'Overdue Events',
            'category'          => 'calendar',
            'handler_class'     => self::class,
            'source_module'     => 'calendar',
            'allowed_profiles'  => ['workspace'],
            'target_placement'  => 'dashboard',
            'default_w'         => 6,
            'default_h'         => 5,
            'min_w'             => 4,
            'max_w'             => 12,
            'min_h'             => 3,
            'max_h'             => 10,
            'is_resizable'      => 1,
            'is_movable'        => 1,
            'is_active'         => 1,
            'is_system'         => 1,
            'description'       => 'List of overdue calendar events and tasks requiring urgent attention.',
            'default_params'    => [
                'limit'         => 5,
                'source_module' => 'calendar',
            ],
            'default_placement' => [
                'target'      => 'dashboard',
                'module_name' => 'dashboard',
                'width'       => 6,
                'height'      => 5,
                'pos_x'       => 6,
                'pos_y'       => 0,
                'is_active'   => 1,
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === self::WIDGET_NAME
            || $widget->handlerClass === self::class;
    }

    protected function fetchEvents(PermissionContext $context, int $limit): array
    {
        return $this->widgetsService->getOverdueCalendarEvents($context, $limit);
    }

    protected function fetchEventsCount(PermissionContext $context): int
    {
        return $this->widgetsService->getOverdueCalendarEventsCount($context);
    }

    protected function getTemplatePath(): string
    {
        return 'dashboard/partials/widget_overdue_events.twig';
    }

    protected function getErrorMessagePrefix(): string
    {
        return 'Overdue events widget error';
    }
}
