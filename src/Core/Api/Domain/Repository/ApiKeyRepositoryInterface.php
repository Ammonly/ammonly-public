<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiKey;
use App\Core\Api\Domain\Model\ApiPlane;

/**
 * API Key & 3-Plane API Account Domain Repository Interface.
 */
interface ApiKeyRepositoryInterface
{
    /**
     * Finds active API key matching raw bearer token.
     */
    public function findByToken(string $rawToken): ?ApiKey;

    /**
     * Resolves built-in plane account (e.g. `guest_<tier>`, `system_panel`, `local_cron_<tier>`) for a tier.
     */
    public function findBuiltInAccount(ApiPlane $plane, int $tierId, ?string $keyPrefix = null): ?ApiKey;

    /**
     * Records timestamp of successful API key usage.
     */
    public function touchLastUsed(int $id): void;
}
