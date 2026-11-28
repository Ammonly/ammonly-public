<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Contract for Dashboard Widgets Service.
 *
 * @package App\Modules\Dashboard\Application\Service
 */
interface DashboardWidgetsServiceInterface
{
    public const string WIDGET_CURRENT = 'current_calendar_events';
    public const string WIDGET_OVERDUE = 'overdue_calendar_events';

    /**
     * Returns current ongoing or upcoming calendar events.
     *
     * @param PermissionContext $context Security permission context.
     * @param int               $limit   Maximum records to return.
     * @return array<int, array<string, mixed>> List of current events.
     */
    public function getCurrentCalendarEvents(PermissionContext $context, int $limit = 5): array;

    /**
     * Returns total count of current ongoing or upcoming calendar events.
     *
     * @param PermissionContext $context Security permission context.
     * @return int Total count of upcoming calendar events.
     */
    public function getCurrentCalendarEventsCount(PermissionContext $context): int;

    /**
     * Returns overdue calendar events requiring immediate attention.
     *
     * @param PermissionContext $context Security permission context.
     * @param int               $limit   Maximum records to return.
     * @return array<int, array<string, mixed>> List of overdue events.
     */
    public function getOverdueCalendarEvents(PermissionContext $context, int $limit = 5): array;

    /**
     * Returns total count of overdue calendar events requiring immediate attention.
     *
     * @param PermissionContext $context Security permission context.
     * @return int Total count of overdue calendar events.
     */
    public function getOverdueCalendarEventsCount(PermissionContext $context): int;

    /**
     * Returns list of all available widgets with active status for the given user.
     *
     * @param int               $userId  User record ID.
     * @param PermissionContext $context Security context.
     * @return array<string, array<string, mixed>> Map of widget definitions.
     */
    public function getAvailableWidgets(int $userId, PermissionContext $context): array;

    /**
     * Returns inactive widgets available to be restored by the user.
     *
     * @param int               $userId  User record ID.
     * @param PermissionContext $context Security context.
     * @return array<int, array<string, mixed>> List of inactive widget metadata.
     */
    public function getInactiveWidgets(int $userId, PermissionContext $context): array;

    /**
     * Returns array of active widget names for user.
     *
     * @param int $userId User record ID.
     * @return array<int, string> Active widget keys.
     */
    public function getActiveWidgetKeys(int $userId): array;

    /**
     * Toggles visibility of a specific widget for user and saves preference.
     *
     * @param int    $userId    User record ID.
     * @param string $widgetKey Widget identifier.
     * @param bool   $enable    True to activate, false to hide.
     * @return array<int, string> Updated active widget keys.
     */
    public function toggleWidget(int $userId, string $widgetKey, bool $enable): array;

    /**
     * Checks whether calendar features and widgets are active for the deployment profile.
     *
     * @return bool True if calendar module/table is available and profile is user.
     */
    public function isCalendarAvailable(): bool;
}
