<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Issues, validates, and consumes short-lived signed tickets for pending MFA challenges.
 */
interface MfaTicketIssuerInterface
{
    /**
     * Generates a signed, tier-bound temporary ticket for a pending MFA verification stage.
     */
    public function generateMfaTicket(int $userId, int $tierId = 0): string;

    /**
     * Validates signature, expiration, tier binding, and single-use state, returning user ID or null.
     */
    public function validateMfaTicket(string $ticket, int $expectedTierId = 0): ?int;

    /**
     * Marks a ticket as permanently consumed after verification or lockout.
     */
    public function consumeMfaTicket(string $ticket): void;
}
