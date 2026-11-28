<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for revoking active Tier 2 Helpdesk user sessions upon account suspension/deactivation.
 *
 * @package App\Core\Sync\Domain\Service
 */
interface HelpdeskSessionRevokerInterface
{
    /**
     * Terminates all active web sessions strictly in the Helpdesk tier (`h_mod_user_sessions`).
     *
     * @param int $helpdeskUserId Target Helpdesk user primary key.
     * @return int Number of revoked Helpdesk sessions.
     */
    public function revokeHelpdeskUserSessions(int $helpdeskUserId): int;
}
