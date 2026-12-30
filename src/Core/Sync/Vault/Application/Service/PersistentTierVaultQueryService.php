<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Vault\Application\DTO\SystemVaultQueryDto;
use App\Core\Sync\Vault\Application\DTO\SystemVaultVerifyGrantDto;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlPersistentTierVaultQueryRepository;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlPublicProductFaqProjectorRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Application Service backing System-Plane Vault Extraction Endpoints on `Persistent` Tiers:
 * - `POST /api/v1/system/vault/query`
 * - `POST /api/v1/system/vault/verify-grant`
 * - `GET /api/v1/system/vault/public-faq`
 *
 * @package App\Core\Sync\Vault\Application\Service
 */
final readonly class PersistentTierVaultQueryService
{
    private SqlPersistentTierVaultQueryRepository $queryRepo;
    private PersistentShareGrantService $grantService;
    private SqlPublicProductFaqProjectorRepository $faqProjector;

    public function __construct(
        private PDO $pdo,
        ?SqlPersistentTierVaultQueryRepository $queryRepo = null,
        ?PersistentShareGrantService $grantService = null,
        ?SqlPublicProductFaqProjectorRepository $faqProjector = null,
    ) {
        $this->queryRepo = $queryRepo ?? new SqlPersistentTierVaultQueryRepository($this->pdo);
        $this->grantService = $grantService ?? new PersistentShareGrantService($this->pdo);
        $this->faqProjector = $faqProjector ?? new SqlPublicProductFaqProjectorRepository($this->pdo);
    }

    /**
     * @return array{lease_uuid: string, tier: string, count: int, items: list<array<string, mixed>>}
     */
    public function queryCustomerScope(AppTier $persistentTier, SystemVaultQueryDto $dto): array
    {
        $modules = array_values(array_filter(
            array_map(static fn(mixed $m): string => is_string($m) ? trim($m) : '', $dto->modules)
        ));
        $items = $this->queryRepo->extractCustomerScopedProjections(
            $persistentTier,
            $dto->actorEmail,
            $dto->sourceActorId,
            $dto->perModuleLimit,
            $modules,
            $dto->offset
        );

        return [
            'lease_uuid' => trim($dto->leaseUuid),
            'tier'       => $persistentTier->value,
            'count'      => count($items),
            'items'      => $items,
        ];
    }

    /**
     * @return array{verified: bool, denial_reason: ?string, lease_ttl_seconds?: int, resource?: array<string, mixed>}
     */
    public function verifyAndExtractGrant(AppTier $persistentTier, SystemVaultVerifyGrantDto $dto): array
    {
        return $this->grantService->verifyGrantAndExtractResource($persistentTier, $dto);
    }

    /**
     * @return array{tier: string, count: int, items: list<array<string, mixed>>}
     */
    public function extractPublicProductFaq(AppTier $persistentTier, int $limit = 100): array
    {
        $items = $this->faqProjector->extractPublicFaqFromPersistentTier($persistentTier, max(1, min(200, $limit)));

        return [
            'tier'  => $persistentTier->value,
            'count' => count($items),
            'items' => $items,
        ];
    }
}
