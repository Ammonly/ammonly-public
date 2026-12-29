<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use PDOException;

/**
 * Shared correlation-mapping and audit-trail recorder for Shop <-> CRM sales workflow synchronization.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class CmsSalesSyncAuditRecorder
{
    public const int SHOP_SYNC_PROFILE_ID = 2;

    public function __construct(
        private ?SyncIdentityMapRepositoryInterface $identityMap = null,
        private ?SyncAuditRepositoryInterface $auditRepository = null,
    ) {
    }

    public function resolveMappedTargetId(
        string $sourceTier,
        string $sourceModule,
        int $sourceRecordId,
        string $targetTier,
        string $targetModule,
    ): ?int {
        if ($this->identityMap === null || $sourceRecordId <= 0) {
            return null;
        }
        try {
            $mapped = $this->identityMap->resolveTargetId(
                $sourceTier,
                $sourceModule,
                $sourceRecordId,
                $targetTier,
                $targetModule
            );

            return ($mapped !== null && $mapped > 0) ? $mapped : null;
        } catch (PDOException $e) {
            error_log('[CmsSalesSyncAuditRecorder] Identity lookup skip: ' . $e->getMessage());
            return null;
        }
    }

    /** @param array<string, mixed> $payload */
    public function recordCorrelation(
        string $shopModule,
        int $shopId,
        string $crmModule,
        int $crmId,
        array $payload,
        string $direction,
    ): void {
        if ($this->identityMap === null || $shopId <= 0 || $crmId <= 0) {
            return;
        }
        try {
            $hash = hash('sha256', (string) json_encode($payload));
            $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                profileId: self::SHOP_SYNC_PROFILE_ID,
                sourceTier: 'cms',
                sourceModule: $shopModule,
                sourceRecordId: $shopId,
                targetTier: 'workspace',
                targetModule: $crmModule,
                targetRecordId: $crmId,
                sourceVersionHash: $hash,
                targetVersionHash: $hash,
                lastSyncDirection: $direction,
            ));
        } catch (PDOException $e) {
            error_log('[CmsSalesSyncAuditRecorder] Identity map skip: ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $entry */
    public function recordAudit(array $entry): void
    {
        if ($this->auditRepository === null) {
            return;
        }
        try {
            $entry['profile_id'] = self::SHOP_SYNC_PROFILE_ID;
            $this->auditRepository->log($entry);
        } catch (PDOException $e) {
            error_log('[CmsSalesSyncAuditRecorder] Audit log skip: ' . $e->getMessage());
        }
    }
}
