<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Contract for Dashboard Calendar Action Service.
 *
 * @package App\Modules\Dashboard\Application\Service
 */
interface DashboardCalendarActionServiceInterface
{
    /**
     * Fetches detailed information for a single calendar event.
     *
     * @param int               $eventId Record identifier in calendar table.
     * @param PermissionContext $context Security permission context.
     * @return array<string, mixed>|null Event record or null if not found.
     */
    public function getEventDetails(int $eventId, PermissionContext $context): ?array;

    /**
     * Marks a calendar event as completed.
     *
     * @param int               $eventId Record identifier.
     * @param PermissionContext $context Security permission context.
     * @return bool True on success.
     */
    public function completeEvent(int $eventId, PermissionContext $context): bool;

    /**
     * Marks a calendar event as cancelled.
     *
     * @param int               $eventId Record identifier.
     * @param PermissionContext $context Security permission context.
     * @return bool True on success.
     */
    public function cancelEvent(int $eventId, PermissionContext $context): bool;

    /**
     * Postpones a calendar event to a new date and sets status to planned.
     *
     * @param int               $eventId      Target event record ID.
     * @param string            $newStartDate New start datetime string (Y-m-d H:i:s).
     * @param string|null       $newEndDate   New end datetime string (Y-m-d H:i:s).
     * @param PermissionContext $context      Security context.
     * @return bool True on success.
     */
    public function postponeEvent(
        int               $eventId,
        string            $newStartDate,
        ?string           $newEndDate,
        PermissionContext $context
    ): bool;
}
