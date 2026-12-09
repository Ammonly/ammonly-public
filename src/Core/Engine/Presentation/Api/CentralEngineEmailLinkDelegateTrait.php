<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Facade delegation trait for record/ticket email link operations on CentralEngineApiController.
 *
 * @package App\Core\Engine\Presentation\Api
 */
trait CentralEngineEmailLinkDelegateTrait
{
    /** @return array<string, mixed>|null */
    public function fetchLinkedEmailForTicket(int $ticketId, ?PermissionContext $ctx = null): ?array
    {
        return $this->emailLinkService->fetchLinkedEmailsForRecord('tickets', $ticketId, $ctx)[0] ?? null;
    }

    /** @return array<int, array<string, mixed>> */
    public function fetchLinkedEmailsForRecord(string $mod, int $recId, ?PermissionContext $ctx = null): array
    {
        return $this->emailLinkService->fetchLinkedEmailsForRecord($mod, $recId, $ctx);
    }

    /** @return array<int, array<string, mixed>> */
    public function fetchLinkedEmailsForTicket(int $ticketId, ?PermissionContext $ctx = null): array
    {
        return $this->emailLinkService->fetchLinkedEmailsForRecord('tickets', $ticketId, $ctx);
    }

    /** @return array<string, mixed> */
    public function rescanAndLinkEmailsForRecord(string $mod, int $recId, ?PermissionContext $ctx = null): array
    {
        return $this->emailLinkService->rescanAndLinkEmailsForRecord($mod, $recId, $ctx);
    }

    public function unlinkEmailFromRecord(
        string $mod,
        int $recId,
        int $emailId,
        ?PermissionContext $ctx = null,
        ?PermissionGuard $guard = null
    ): bool {
        return $this->emailLinkService->unlinkEmailFromRecord($mod, $recId, $emailId, $ctx, $guard);
    }

    public function unlinkEmailFromTicket(int $ticketId, int $emailId, ?PermissionContext $ctx = null): bool
    {
        return $this->emailLinkService->unlinkEmailFromRecord('tickets', $ticketId, $emailId, $ctx);
    }

    public function linkEmailToRecord(
        string $mod,
        int $recId,
        int $emailId,
        ?PermissionContext $ctx = null,
        ?PermissionGuard $guard = null
    ): bool {
        return $this->emailLinkService->linkEmailToRecord($mod, $recId, $emailId, $ctx, $guard);
    }

    public function linkEmailToTicket(int $ticketId, int $emailId, ?PermissionContext $ctx = null): bool
    {
        return $this->emailLinkService->linkEmailToRecord('tickets', $ticketId, $emailId, $ctx);
    }

    /** @return array<int, array<string, mixed>> */
    public function fetchAvailableEmailsToLink(
        string|int $moduleOrId,
        ?string $query = null,
        int $limit = 20,
        ?PermissionContext $ctx = null
    ): array {
        return $this->emailLinkService->fetchAvailableEmailsToLink($moduleOrId, $query, $limit, $ctx);
    }

    /** @return array<string, mixed>|null */
    public function fetchTicketEmailContext(
        string|int $moduleOrId,
        ?int $recordId = null,
        ?PermissionContext $ctx = null,
    ): ?array {
        return $this->emailLinkService->fetchTicketEmailContext($moduleOrId, $recordId, $ctx);
    }

    /** @return array<int, array<string, mixed>> */
    public function fetchActiveMailboxes(?PermissionContext $ctx = null): array
    {
        return $this->emailLinkService->fetchActiveMailboxes($ctx);
    }
}
