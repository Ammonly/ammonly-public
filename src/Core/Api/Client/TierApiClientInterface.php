<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Unified API Client contract for Presentation controllers, CLI workers, and Panel One-Way Hub.
 *
 * Supports explicit 3-plane routing (`System`, `User`, `Guest`), `Idempotency-Key` headers,
 * and enforces strictly one-way inter-tier communication (`Always Panel -> Tier System API`).
 *
 * @package App\Core\Api\Client
 */
interface TierApiClientInterface
{
    /**
     * Executes an authenticated GET request against target tier endpoint.
     *
     * @param array<string, mixed> $queryParams
     */
    public function get(
        AppTier $targetTier,
        string $endpoint,
        array $queryParams = [],
        ?ApiPlane $plane = null,
    ): TierApiResponse;

    /**
     * Executes an authenticated POST request against target tier endpoint.
     *
     * @param array<string, mixed> $payload
     */
    public function post(
        AppTier $targetTier,
        string $endpoint,
        array $payload = [],
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse;

    /**
     * Executes an authenticated PUT request against target tier endpoint.
     *
     * @param array<string, mixed> $payload
     */
    public function put(
        AppTier $targetTier,
        string $endpoint,
        array $payload = [],
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse;

    /**
     * Executes an authenticated DELETE request against target tier endpoint.
     */
    public function delete(
        AppTier $targetTier,
        string $endpoint,
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse;
}
