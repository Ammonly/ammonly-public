<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Domain\Repository\ShopSyncOutboxRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Shop Tier Local Outbox Writer & Debounce Service.
 *
 * Buffers high-frequency cart mutations (`sync.cart_debounce_seconds`) while queuing
 * customer inquiries, newsletter opt-ins, appointments, tickets, and placed orders
 * immediately (`0s`) in `s_core_sync_outbox` for downward Panel Control Plane ingestion
 * (`ShopToCrmSyncOutboxWorker`). Never initiates upward HTTP calls to Panel.
 */
final readonly class ShopSyncOutboxService
{
    public const int DEFAULT_CART_DEBOUNCE_SECONDS = 45;

    public function __construct(
        private ShopSyncOutboxRepositoryInterface $repository,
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
            AppTier::shop()->prefix(),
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
     * Enqueues a hub outbox event carrying an explicit JSON payload (e.g. `ephemeral_hydration_request`,
     * `newsletter_unsubscribe_request`, `ephemeral_form_submissions`, `quote_sign_submission`).
     *
     * @param array<string, mixed> $payload
     */
    public function enqueueHubPayloadEvent(
        string $moduleName,
        int $recordId,
        string $operation,
        array $payload,
        ?AppTier $tier = null,
    ): ?string {
        if (!$this->pdo instanceof PDO || trim($moduleName) === '') {
            return null;
        }

        return (new SqlCoreSyncOutboxRepository($this->pdo, $tier ?? AppTier::shop()))
            ->enqueue($moduleName, max(0, $recordId), $operation, $payload);
    }
}
