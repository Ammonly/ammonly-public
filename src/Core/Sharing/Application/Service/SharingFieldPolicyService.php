<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sharing\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\MetadataCacheInvalidatorInterface;
use App\Core\Sharing\Application\Dto\BulkUpdateSharingPolicyDto;
use App\Core\Sharing\Application\Dto\UpdateSharingPolicyDto;
use App\Core\Sharing\Domain\Model\SharingFieldPolicy;
use App\Core\Sharing\Domain\Repository\SharingFieldPolicyRepositoryInterface;
use App\Core\Sharing\Infrastructure\Repository\SqlSharingFieldPolicyRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Application service orchestrating per-tier, per-module ownership field governance (`#245 /system/sharing`).
 *
 * @package App\Core\Sharing\Application\Service
 */
final readonly class SharingFieldPolicyService
{
    public function __construct(
        private SharingFieldPolicyRepositoryInterface $repository,
        private ?MetadataCacheInvalidatorInterface $cacheInvalidator = null,
    ) {
    }

    public static function fromPdo(
        ?PDO $pdo,
        ?MetadataCacheInvalidatorInterface $cacheInvalidator = null
    ): ?self {
        if ($pdo === null) {
            return null;
        }

        return new self(new SqlSharingFieldPolicyRepository($pdo), $cacheInvalidator);
    }

    /**
     * Resolves effective ownership field policy for runtime CBAC and field metadata filtering.
     */
    public function getEffectivePolicy(int $tierId, string $moduleName): SharingFieldPolicy
    {
        $safeTierId = AppTier::tryFromTierId($tierId)?->tierId() ?? 1;
        $persisted = $this->repository->findPolicy($safeTierId, $moduleName);

        return $persisted ?? SharingFieldPolicy::allEnabled($safeTierId, $moduleName);
    }

    /**
     * Builds full sharing governance matrix for the requested tier, seeding missing module rows idempotently.
     *
     * @return array{
     *     tier: string,
     *     tier_id: int,
     *     modules: list<array{
     *         id: int,
     *         name: string,
     *         label: string,
     *         icon_class: string,
     *         enable_owner: bool,
     *         enable_co_owners: bool,
     *         enable_shared_with: bool
     *     }>
     * }
     */
    public function getMatrixForTier(string|int $tier): array
    {
        $tierObj = $this->resolveTier($tier);
        $tierId = $tierObj->tierId();
        $crudModules = $this->repository->fetchCrudModulesForTier($tierId);
        $policies = $this->repository->findPoliciesForTier($tierId);
        $rows = [];

        foreach ($crudModules as $mod) {
            $name = $mod['name'];
            $modId = $mod['id'];
            $policy = $policies[$name] ?? null;
            if ($policy === null) {
                $policy = SharingFieldPolicy::defaultForTier($tierId, $name, $modId);
                $this->repository->upsertPolicy($policy, null);
            }
            $rows[] = [
                'id'                 => $modId,
                'name'               => $name,
                'label'              => $mod['label'],
                'icon_class'         => $mod['icon_class'],
                'enable_owner'       => $policy->enableOwner,
                'enable_co_owners'   => $policy->enableCoOwners,
                'enable_shared_with' => $policy->enableSharedWith,
            ];
        }

        return [
            'tier'    => $tierObj->value,
            'tier_id' => $tierId,
            'modules' => $rows,
        ];
    }

    /**
     * Updates a single `(tier, module, field)` toggle and invalidates metadata caches.
     */
    public function updateModuleField(UpdateSharingPolicyDto $dto, ?int $actorUserId = null): SharingFieldPolicy
    {
        $tierId = $this->resolveTier($dto->tier)->tierId();
        $existing = $this->repository->findPolicy($tierId, $dto->module_name)
            ?? SharingFieldPolicy::defaultForTier($tierId, $dto->module_name, max(0, $dto->module_id));
        $updated = $existing->withFieldToggled($dto->field, $dto->isEnabled());
        $this->repository->upsertPolicy($updated, $actorUserId);
        $this->cacheInvalidator?->invalidateAll();

        return $updated;
    }

    /**
     * Bulk-updates an entire column across specified (or all CRUD) modules in the selected tier.
     */
    public function bulkUpdateColumn(BulkUpdateSharingPolicyDto $dto, ?int $actorUserId = null): int
    {
        $tierId = $this->resolveTier($dto->tier)->tierId();
        $targets = [];
        foreach ($dto->modules as $rawName) {
            if (is_string($rawName) && preg_match('/^[a-z0-9_]{1,64}$/', $rawName) === 1) {
                $targets[] = $rawName;
            }
        }
        if ($targets === []) {
            foreach ($this->repository->fetchCrudModulesForTier($tierId) as $mod) {
                $targets[] = $mod['name'];
            }
        }

        $count = $this->repository->bulkUpdateColumn(
            $tierId,
            array_values(array_unique($targets)),
            $dto->field,
            $dto->isEnabled(),
            $actorUserId
        );
        $this->cacheInvalidator?->invalidateAll();

        return $count;
    }

    public function resolveTier(string|int $tier): AppTier
    {
        if (is_int($tier) || ctype_digit((string) $tier)) {
            return AppTier::tryFromTierId((int) $tier) ?? AppTier::from('panel');
        }

        return AppTier::tryFromProfile(strtolower(trim($tier))) ?? AppTier::from('panel');
    }
}
