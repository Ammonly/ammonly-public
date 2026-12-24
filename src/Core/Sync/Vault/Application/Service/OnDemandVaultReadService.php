<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Domain\Model\OnDemandLeaseContext;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlOnDemandLeaseRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use Yiisoft\Session\SessionInterface;

/**
 * Guarded Read Boundary Service for `On-Demand` Tiers (`TierResidencyMode::OnDemand`).
 *
 * Enforces an active `OnDemandLeaseContext` (`status = 'ready'`, `expires_at > NOW()`) AND
 * record-level `{prefix}core_ephemeral_lease_records` membership (BOLA defense) before
 * returning any private/business data on an `On-Demand` tier.
 *
 * @package App\Core\Sync\Vault\Application\Service
 */
final readonly class OnDemandVaultReadService
{
    private TierResidencyPolicy $residencyPolicy;
    private OnDemandLeaseContextFactory $leaseFactory;
    private SqlOnDemandLeaseRepository $leaseRepo;

    public function __construct(
        private PDO $pdo,
        ?TierResidencyPolicy $residencyPolicy = null,
        ?OnDemandLeaseContextFactory $leaseFactory = null,
        ?SqlOnDemandLeaseRepository $leaseRepo = null,
    ) {
        $this->residencyPolicy = $residencyPolicy ?? new TierResidencyPolicy($this->pdo);
        $this->leaseRepo = $leaseRepo ?? new SqlOnDemandLeaseRepository($this->pdo);
        $this->leaseFactory = $leaseFactory ?? new OnDemandLeaseContextFactory($this->pdo, $this->leaseRepo);
    }

    public function isOnDemandActive(AppTier $tier): bool
    {
        return $this->residencyPolicy->isOnDemandTier($tier, $this->pdo);
    }

    /**
     * Evaluates session hydration readiness for an authenticated customer route on `$tier`.
     *
     * @return array{on_demand: bool, allowed: bool, status: string, lease: ?OnDemandLeaseContext}
     */
    public function inspectSessionHydration(
        AppTier $tier,
        ?SessionInterface $session,
        ?int $customerId,
    ): array {
        if (!$this->isOnDemandActive($tier)) {
            return [
                'on_demand' => false,
                'allowed'   => $customerId !== null && $customerId > 0,
                'status'    => 'persistent',
                'lease'     => null,
            ];
        }

        $lease = $this->leaseFactory->resolveOrIssueSessionLease($tier, $session, $customerId);
        if ($lease === null) {
            return ['on_demand' => true, 'allowed' => false, 'status' => 'unauthenticated', 'lease' => null];
        }
        $ready = $lease->isReady();
        $resolvedStatus = 'pending';
        if ($ready) {
            $resolvedStatus = 'ready';
        } elseif ($lease->isDenied()) {
            $resolvedStatus = 'denied';
        }

        return [
            'on_demand' => true,
            'allowed'   => $ready,
            'status'    => $resolvedStatus,
            'lease'     => $lease,
        ];
    }

    public function findLeaseByUuid(AppTier $tier, string $leaseUuid): ?OnDemandLeaseContext
    {
        return $this->leaseRepo->findLeaseByUuid($tier, $leaseUuid);
    }

    public function isRecordLeased(OnDemandLeaseContext $lease, string $moduleName, int $recordId): bool
    {
        if (!$lease->isReady() || $recordId <= 0) {
            return false;
        }
        $leasedIds = $this->leaseRepo->listLeasedRecordIds($lease->tier, $lease->leaseUuid, $moduleName);

        return in_array($recordId, $leasedIds, true);
    }

    /**
     * Filters a collection of hydrated rows strictly to IDs bound to `$lease` (record-level BOLA defense).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function filterLeasedRecords(
        OnDemandLeaseContext $lease,
        string $moduleName,
        array $rows,
        string $idColumn = 'id',
    ): array {
        if (!$lease->isReady() || $rows === []) {
            return [];
        }
        $allowedIds = array_flip($this->leaseRepo->listLeasedRecordIds($lease->tier, $lease->leaseUuid, $moduleName));
        $filtered = [];
        foreach ($rows as $row) {
            $id = (int) ($row[$idColumn] ?? 0);
            if ($id > 0 && isset($allowedIds[$id])) {
                $filtered[] = $row;
            }
        }

        return $filtered;
    }

    /** @return array<string, mixed>|null */
    public function fetchSharedResourceForLease(OnDemandLeaseContext $lease): ?array
    {
        if (!$lease->isReady() || $lease->grantSelector === null || $lease->grantSelector === '') {
            return null;
        }

        return $this->leaseRepo->findHydratedSharedResource($lease->tier, $lease->leaseUuid, $lease->grantSelector);
    }
}
