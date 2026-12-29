<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mfa\MfaTicketIssuerInterface;
use App\Core\Security\Mfa\MfaTicketService;
use App\Core\Security\Sso\Domain\Repository\SsoAuthStateRepositoryInterface;

/**
 * Generates and validates signed, tamper-proof temporary tickets for pending MFA login stages.
 *
 * Delegates persistence to atomic SQL state storage via MfaTicketService (zero runtime JSON files).
 *
 * @package App\Modules\Workspace\Start\Users\Presentation\Api
 */
final readonly class AuthMfaTicketManager implements MfaTicketIssuerInterface
{
    private MfaTicketService $ticketService;

    public function __construct(
        ?SsoAuthStateRepositoryInterface $stateRepository = null,
        ?MfaTicketService $ticketService = null
    ) {
        $this->ticketService = $ticketService ?? new MfaTicketService($stateRepository);
    }

    /** {@inheritdoc} */
    public function generateMfaTicket(int $userId, int $tierId = 0): string
    {
        return $this->ticketService->generateMfaTicket($userId, $tierId);
    }

    /** {@inheritdoc} */
    public function consumeMfaTicket(string $ticket): void
    {
        $this->ticketService->consumeMfaTicket($ticket);
    }

    /** {@inheritdoc} */
    public function validateMfaTicket(string $ticket, int $expectedTierId = 0): ?int
    {
        return $this->ticketService->validateMfaTicket($ticket, $expectedTierId);
    }

    /**
     * Atomically verifies and consumes the single-use MFA ticket in one operation.
     */
    public function validateAndConsumeMfaTicket(string $ticket, int $expectedTierId = 0): ?int
    {
        return $this->ticketService->validateAndConsumeMfaTicket($ticket, $expectedTierId);
    }

    /**
     * Alias for validateMfaTicket.
     */
    public function verifyMfaTicket(string $ticket, int $expectedTierId = 0): ?int
    {
        return $this->ticketService->validateMfaTicket($ticket, $expectedTierId);
    }
}
