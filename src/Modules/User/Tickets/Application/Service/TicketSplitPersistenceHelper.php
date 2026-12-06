<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Tickets\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Tickets\Infrastructure\Repository\SqlTicketSplitRepository;
use PDO;

/**
 * Coordinates persistence and autonumber allocation (`#34`) for ticket splitting,
 * delegating all SQL operations to `SqlTicketSplitRepository`.
 */
final readonly class TicketSplitPersistenceHelper
{
    private SqlTicketSplitRepository $repository;

    public function __construct(
        private PDO $pdo,
        private PrefixGeneratorService $prefixGenerator,
        ?SqlTicketSplitRepository $repository = null,
    ) {
        $this->repository = $repository ?? new SqlTicketSplitRepository($this->pdo);
    }

    /** @return array<string, mixed>|null */
    public function fetchTicket(string $tableName, int $ticketId): ?array
    {
        return $this->repository->fetchTicket($tableName, $ticketId);
    }

    /** @return array<string, mixed>|null */
    public function fetchTicketEmail(string $tierPrefix, int $sourceTicketId, int $emailId): ?array
    {
        return $this->repository->fetchTicketEmail($tierPrefix, $sourceTicketId, $emailId);
    }

    public function fetchTicketComment(string $tierPrefix, int $sourceTicketId, int $commentId): ?string
    {
        return $this->repository->fetchTicketComment($tierPrefix, $sourceTicketId, $commentId);
    }

    public function generateTicketNumber(int $moduleId, string $tableName): string
    {
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        $crmPrefix = AppTier::crm()->prefix();
        $generated = $moduleId > 0 ? $this->prefixGenerator->generateNextValue($moduleId, 'ticket_no') : null;
        if ($generated !== null && $generated !== '') {
            return $generated;
        }
        $tierPrefix = str_starts_with($tableName, $helpdeskPrefix) ? $helpdeskPrefix : $crmPrefix;

        return SqlNumberingPrefixRepository::allocateNextNumberForModule(
            'tickets',
            $this->pdo,
            $tierPrefix,
            $tableName
        );
    }

    /**
     * @param array<string, mixed> $parentTicket
     * @param array<string, mixed> $childAttributes
     */
    public function insertChildTicketRecord(
        string $tableName,
        array $parentTicket,
        array $childAttributes
    ): int {
        return $this->repository->insertChildTicketRecord($tableName, $parentTicket, $childAttributes);
    }

    public function copyTicketContacts(string $tierPrefix, int $sourceTicketId, int $newTicketId): void
    {
        $this->repository->copyTicketContacts($tierPrefix, $sourceTicketId, $newTicketId);
    }

    public function relinkEmailToSplitTicket(
        string $tierPrefix,
        int $emailId,
        int $sourceTicketId,
        int $newTicketId
    ): void {
        $this->repository->relinkEmailToSplitTicket($tierPrefix, $emailId, $sourceTicketId, $newTicketId);
    }

    public function relinkCommentToSplitTicket(
        string $tierPrefix,
        int $commentId,
        int $sourceTicketId,
        int $newTicketId
    ): void {
        $this->repository->relinkCommentToSplitTicket($tierPrefix, $commentId, $sourceTicketId, $newTicketId);
    }

    public function insertSplitSystemComment(string $tierPrefix, int $ticketId, string $text, int $actorId): void
    {
        $this->repository->insertSplitSystemComment($tierPrefix, $ticketId, $text, $actorId);
    }
}
