<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Identifies the principal authorization mechanism backing an `OnDemandLeaseContext`
 * on an `On-Demand` tier (`TierResidencyMode::OnDemand`).
 *
 * @package App\Core\Sync\Vault\Domain\Model
 */
enum OnDemandPrincipalType: string
{
    case AuthenticatedSession = 'authenticated_session';
    case DedicatedLink = 'dedicated_link';
}
