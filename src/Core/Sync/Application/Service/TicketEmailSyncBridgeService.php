<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\TicketEmailSyncRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlTicketEmailSyncRepository;
use Exception;
use PDO;

/**
 * Ticket Email Synchronization Bridge Service.
 *
 * Replicates ticket-linked email correspondence between CRM (`c_mod_emails_records`)
 * and Helpdesk (`h_mod_emails_records`) when `is_sync_enabled = 1` and records the
 * cross-tier mapping in `p_core_sync_identity_map`.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class TicketEmailSyncBridgeService
{
    private ?TicketEmailSyncRepositoryInterface $repository;

    /**
     * @param TicketEmailSyncRepositoryInterface|PDO|null $pdo      Optional email sync repository or PDO handle.
     * @param SyncRecordIdMapperService|null              $idMapper Optional record/module ID mapper.
     */
    public function __construct(
        TicketEmailSyncRepositoryInterface|PDO|null $pdo = null,
        private ?SyncRecordIdMapperService $idMapper = null
    ) {
        if ($pdo instanceof TicketEmailSyncRepositoryInterface) {
            $this->repository = $pdo;
        } elseif ($pdo instanceof PDO) {
            $this->repository = new SqlTicketEmailSyncRepository($pdo);
        } else {
            $this->repository = null;
        }
    }

    /**
     * Synchronizes a CRM ticket-linked email to Helpdesk `h_mod_emails_records` when eligible.
     */
    public function syncCrmEmailToHelpdesk(int $crmEmailId): ?int
    {
        if ($this->repository === null || $crmEmailId <= 0) {
            return null;
        }

        $email = $this->repository->findCrmEmailById($crmEmailId);
        $hdTicketId = $this->resolveEligibleHelpdeskTicketId($email);
        if ($email === null || $hdTicketId === null || $hdTicketId <= 0) {
            return null;
        }

        $syncedId = null;
        try {
            $targetId = $this->repository->upsertHelpdeskEmailFromCrm($crmEmailId, $hdTicketId, $email);
            if ($this->idMapper !== null && $targetId > 0) {
                $this->idMapper->recordFullMapping(
                    new SyncIdentityMapPayloadDto(1, 'crm', 'emails', $crmEmailId, 'helpdesk', 'emails', $targetId),
                    $email,
                    ['ticket_id' => $hdTicketId, 'subject' => $email['subject'] ?? '']
                );
            }
            $syncedId = $targetId > 0 ? $targetId : null;
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $syncedId;
    }

    /** @param array<string, mixed>|null $email */
    private function resolveEligibleHelpdeskTicketId(?array $email): ?int
    {
        if ($email === null) {
            return null;
        }
        $isEmailSyncEnabled = !array_key_exists('is_sync_enabled', $email) || (int) $email['is_sync_enabled'] === 1;
        $crmTicketId = (int) ($email['ticket_id'] ?? 0);

        return ($isEmailSyncEnabled && $crmTicketId > 0) ? $this->resolveHelpdeskTicketId($crmTicketId) : null;
    }

    /**
     * Synchronizes all sync-enabled emails linked to a CRM ticket into Helpdesk.
     */
    public function syncAllTicketEmailsToHelpdesk(int $crmTicketId): int
    {
        if ($this->repository === null || $crmTicketId <= 0) {
            return 0;
        }

        $count = 0;
        foreach ($this->repository->findSyncEnabledCrmEmailIdsByTicket($crmTicketId) as $eid) {
            if ($this->syncCrmEmailToHelpdesk($eid) !== null) {
                $count++;
            }
        }

        return $count;
    }

    private function resolveHelpdeskTicketId(int $crmTicketId): ?int
    {
        if ($this->idMapper !== null) {
            $mapped = $this->idMapper->resolveTargetRecordId('crm', 'tickets', $crmTicketId, 'helpdesk', 'tickets');
            if ($mapped !== null && $mapped > 0) {
                return $mapped;
            }
        }

        return $this->repository?->findHelpdeskTicketIdFromIdentityMap($crmTicketId);
    }
}
