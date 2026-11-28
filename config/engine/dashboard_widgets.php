<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative bootstrap catalog of dashboard calendar widgets when `#29 system_widgets`
 * (`*_core_widget_records`) or `#30 system_relations_grid` (`*_core_relation_grid_records`)
 * are not yet provisioned (pre-DB / minimal SQLite unit tests).
 *
 * @return array<string, array<string, mixed>>
 */
return [
    'current_calendar_events' => [
        'key'            => 'current_calendar_events',
        'name'           => 'current_calendar_events',
        'title'          => 'Current events',
        'label'          => 'Current events',
        'description'    => 'Scheduled and ongoing meetings and tasks in the calendar',
        'icon'           => 'bi bi-calendar-check',
        'badge_class'    => 'bg-primary text-white',
        'default_active' => true,
    ],
    'overdue_calendar_events' => [
        'key'            => 'overdue_calendar_events',
        'name'           => 'overdue_calendar_events',
        'title'          => 'Overdue events',
        'label'          => 'Overdue events',
        'description'    => 'Overdue tasks and events past their deadline',
        'icon'           => 'bi bi-exclamation-triangle-fill',
        'badge_class'    => 'bg-danger text-white',
        'default_active' => true,
    ],
];
