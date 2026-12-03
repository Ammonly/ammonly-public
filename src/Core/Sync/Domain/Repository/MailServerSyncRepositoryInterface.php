<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Persistence contract for one-way Panel -> Workload Tier `mail_servers` synchronization.
 */
interface MailServerSyncRepositoryInterface
{
    public function hasTierMailServersTable(AppTier $tier): bool;

    /**
     * @return array<string, mixed>|null
     */
    public function findPanelMailServerById(int $recordId): ?array;

    /**
     * @return array<string, int|string>
     */
    public function applyDeleteOnTier(AppTier $targetTier, int $recordId): array;

    /**
     * @param array<string, mixed> $record
     * @return array<string, int|string>
     */
    public function applyUpsertOnTier(AppTier $targetTier, int $recordId, array $record): array;
}
