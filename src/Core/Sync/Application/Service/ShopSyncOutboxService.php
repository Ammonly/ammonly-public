<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Domain\Repository\ShopSyncOutboxRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use Exception;
use PDO;

/**
 * Shop Tier Outbox Dispatcher & Debounce Service.
 *
 * Buffers high-frequency cart mutations (`sync.cart_debounce_seconds`) while queuing
 * customer inquiries and placed orders immediately (`0s`) for deterministic Panel relay.
 */
final readonly class ShopSyncOutboxService
{
    public const int DEFAULT_CART_DEBOUNCE_SECONDS = 45;
    private const int FALLBACK_STALE_LEASE_SECONDS = 300;
    private const int FALLBACK_MAX_ATTEMPTS = 5;

    public function __construct(
        private ShopSyncOutboxRepositoryInterface $repository,
        private ?StorefrontControlPlaneRelay $relay = null,
        private ?PDO $pdo = null,
    ) {
    }

    public function enqueueCartSync(
        int $cartId,
        ?string $payloadHash = null,
        ?int $debounceSeconds = null
    ): void {
        if ($cartId <= 0 || !$this->repository->hasOutboxTable()) {
            return;
        }
        $effectiveDebounce = $debounceSeconds ?? RuntimeSettingResolver::getInt(
            'sync.cart_debounce_seconds',
            $this->pdo,
            's_',
            self::DEFAULT_CART_DEBOUNCE_SECONDS
        );

        $this->repository->upsertEvent(
            'shop_cart',
            $cartId,
            'update',
            $payloadHash,
            max(0, $effectiveDebounce)
        );
    }

    public function enqueueImmediateSync(
        string $entityType,
        int $entityId,
        string $operation = 'create',
        ?string $payloadHash = null
    ): void {
        if ($entityId <= 0 || trim($entityType) === '' || !$this->repository->hasOutboxTable()) {
            return;
        }

        $this->repository->upsertEvent($entityType, $entityId, $operation, $payloadHash, 0);
    }

    /**
     * Reclaims stale worker locks, claims due jobs, and relays each entity to the Panel Control Plane.
     *
     * @return array{processed: int, completed: int, failed: int}
     */
    public function dispatchDueBatch(int $limit = 50): array
    {
        if (!$this->repository->hasOutboxTable()) {
            return ['processed' => 0, 'completed' => 0, 'failed' => 0];
        }

        $staleLease = RuntimeSettingResolver::getInt(
            'sync.outbox_stale_lease_seconds',
            $this->pdo,
            's_',
            self::FALLBACK_STALE_LEASE_SECONDS
        );
        $this->repository->reclaimStaleLocks(max(1, $staleLease));
        $batch = $this->repository->claimDueBatch($limit);
        $summary = ['processed' => 0, 'completed' => 0, 'failed' => 0];

        foreach ($batch as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $summary['processed']++;
            if ($this->dispatchSingleRow($id, $row)) {
                $summary['completed']++;
            } else {
                $summary['failed']++;
            }
        }

        return $summary;
    }

    /** @param array<string, mixed> $row */
    private function dispatchSingleRow(int $id, array $row): bool
    {
        if ($this->relay === null || !$this->relay->isConfigured()) {
            $this->recordFailure($id, (int) ($row['attempts'] ?? 0), 'Control plane relay is not configured');
            return false;
        }

        $entityType = (string) ($row['entity_type'] ?? '');
        $profileId = SqlDeclarativeSyncProfileReader::findProfileIdForModulePair(
            'crm',
            'shop',
            'orders',
            $entityType !== '' ? $entityType : 'shop_orders',
            $this->pdo
        );

        $dispatched = false;
        try {
            $result = $this->relay->relayRecordSync(
                'shop',
                $entityType,
                (int) ($row['entity_id'] ?? 0),
                (string) ($row['operation'] ?? 'update'),
                $profileId
            );
            if (is_array($result) && ($result['status'] ?? '') !== 'failed') {
                $this->repository->markCompleted($id);
                $dispatched = true;
            } else {
                $err = is_array($result) && isset($result['error'])
                    ? (string) $result['error']
                    : 'Panel relay returned empty or failed response';
                $this->recordFailure($id, (int) ($row['attempts'] ?? 0), $err);
            }
        } catch (Exception $e) {
            $this->recordFailure($id, (int) ($row['attempts'] ?? 0), $e->getMessage());
        }

        return $dispatched;
    }

    private function recordFailure(int $id, int $attempts, string $error): void
    {
        $maxAttempts = max(1, RuntimeSettingResolver::getInt(
            'sync.outbox_max_attempts',
            $this->pdo,
            's_',
            self::FALLBACK_MAX_ATTEMPTS
        ));
        $nextAttempts = $attempts + 1;
        $backoffSeconds = 30 * (2 ** min($attempts, 5));
        $this->repository->markRetryOrFailed($id, $error, $backoffSeconds, $nextAttempts >= $maxAttempts);
    }
}
