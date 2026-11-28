<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Evaluates whether a CBAC permission profile enforces mandatory MFA enrollment.
 */
interface ProfileMfaPolicyCheckerInterface
{
    /**
     * Returns true when the given profile ID has mandatory MFA (`require_mfa = 1`) enabled on the active tier.
     */
    public function isMfaRequiredForProfile(?int $profileId): bool;
}
