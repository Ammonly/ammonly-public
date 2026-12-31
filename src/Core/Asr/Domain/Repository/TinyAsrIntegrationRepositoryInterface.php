<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Persistence contract for `driver = 'tinyasr_local'` records in `{prefix}mod_integrations_records`.
 *
 * @package App\Core\Asr\Domain\Repository
 */
interface TinyAsrIntegrationRepositoryInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function findById(AppTier $tier, int $id): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function findDriverRecord(AppTier $tier, bool $requireActive = true): ?array;

    /**
     * @param array<string, mixed> $configParameters
     */
    public function updateConfiguration(
        AppTier $tier,
        int $id,
        array $configParameters,
        string $status,
        string $setupStatus,
        ?string $targetTiers = null,
    ): void;

    /**
     * Upserts replicated `tinyasr_local` configuration pushed downward by Control Plane (`Panel -> Tier`).
     *
     * @param array<string, mixed> $recordPayload
     */
    public function upsertSyncedTierRecord(AppTier $targetTier, array $recordPayload): void;
}
