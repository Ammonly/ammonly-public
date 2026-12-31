<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\DTO\CommerceSystemSyncDto;
use App\Core\Sync\Infrastructure\Repository\{SqlCommerceSystemSyncRepository, SqlSyncAuditRepository};
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Application service backing System-Plane Commerce synchronization endpoints:
 * - `GET /api/v1/system/sync/commerce`
 * - `PUT /api/v1/system/sync/commerce`
 *
 * Wraps inbound writes inside `SyncExecutionContext` to prevent loop re-broadcasts.
 */
final readonly class CommerceSystemSyncEndpointService
{
    private SqlCommerceSystemSyncRepository $repository;

    public function __construct(
        private PDO $pdo,
        ?SqlCommerceSystemSyncRepository $repository = null,
    ) {
        $this->repository = $repository ?? new SqlCommerceSystemSyncRepository($pdo);
    }

    /**
     * @param array<string, mixed> $queryParams
     * @return array<string, mixed>
     */
    public function handlePullQuery(AppTier $tier, array $queryParams): array
    {
        $entity = strtolower(trim((string) ($queryParams['entity'] ?? 'orders')));

        return [
            'tier'   => $tier->value,
            'entity' => $entity,
        ] + match ($entity) {
            'inquiries' => $this->repository->pullInquiries($tier, $queryParams),
            'carts'     => $this->repository->pullCarts($tier, $queryParams),
            default     => $this->repository->pullOrders($tier, $queryParams),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function handleInboundMutation(AppTier $tier, CommerceSystemSyncDto $dto): array
    {
        $isCms = $tier->hasCapability('cms') || $tier->descriptor()->exposesGuestPlane();
        $scopeModule = $this->resolveSyncScopeModule($dto->entity, $isCms);
        $scopeId = $dto->recordId ?? 0;

        SyncExecutionContext::enter($scopeModule, $scopeId);
        try {
            $result = match (true) {
                $dto->operation === 'resolve_party' && !$isCms => [
                    'party' => $this->repository->resolveWorkspaceParty($dto->record),
                ],
                $dto->operation === 'resolve_skus' && !$isCms => [
                    'sku_map' => $this->repository->resolveWorkspaceSkus($dto->items),
                ],
                $dto->entity === 'inquiries' => $this->repository->mutateInquiries(
                    $tier,
                    $dto->operation,
                    $dto->recordId,
                    $dto->record,
                    $dto->messages
                ),
                $dto->entity === 'carts' => $this->repository->mutateCarts(
                    $tier,
                    $dto->operation,
                    $dto->recordId,
                    $dto->record,
                    $dto->items,
                    $dto->idleMinutes(),
                    $dto->limit()
                ),
                default => $this->repository->mutateOrders(
                    $tier,
                    $dto->operation,
                    $dto->recordId,
                    $dto->record,
                    $dto->items
                ),
            };

            if (!in_array($dto->operation, ['resolve_party', 'resolve_skus'], true)) {
                $srcTier = $isCms ? AppTier::workspace()->value : AppTier::cms()->value;
                $targetId = (int) ($result['record_id'] ?? $result['id'] ?? $scopeId);
                SqlSyncAuditRepository::recordLocalTierEvent($this->pdo, $tier, [
                    'direction' => "{$srcTier}_to_{$tier->value}", 'source_tier' => $srcTier,
                    'target_tier' => $tier->value, 'module_name' => $scopeModule, 'source_record_id' => $scopeId,
                    'target_record_id' => $targetId > 0 ? $targetId : null, 'http_method' => 'PUT',
                    'endpoint_url' => "/api/v1/{$tier->folderName()}/system/sync/commerce",
                    'http_status' => 200, 'status' => 'success',
                ]);
            }

            return [
                'tier'      => $tier->value,
                'entity'    => $dto->entity,
                'operation' => $dto->operation,
            ] + $result;
        } finally {
            SyncExecutionContext::leave($scopeModule, $scopeId);
        }
    }

    private function resolveSyncScopeModule(string $entity, bool $isCms): string
    {
        return match ($entity) {
            'inquiries' => $isCms ? 'cms_inquiries' : 'inquiries',
            'carts'     => $isCms ? 'cms_carts' : 'carts',
            'catalog'   => 'contacts',
            default     => $isCms ? 'cms_orders' : 'orders',
        };
    }
}
