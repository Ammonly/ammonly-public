<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Domain Repository Contract for resolving calendar events and organizers for webmail invitations.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Repository
 */
interface WebmailCalendarInviteRepositoryInterface
{
    /**
     * Finds calendar event record by primary ID.
     *
     * @param int                    $recordId Calendar record ID.
     * @param PermissionContext|null $context  Authenticated permission context.
     * @return array<string, mixed>|null Event record or null if not found.
     */
    public function lookupCalendarEvent(int $recordId, ?PermissionContext $context = null): ?array;

    /**
     * Resolves user name and email for event organizer by user ID.
     *
     * @param int $userId Target user ID.
     * @return array{name: string, email: string}|null
     */
    public function resolveEventOrganizer(int $userId): ?array;
}
