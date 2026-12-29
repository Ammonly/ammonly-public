<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\FieldVisibilityPolicyInterface;
use App\Core\Engine\Domain\Model\CardViewConfig;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\DefaultModuleFilterMaterializerInterface;
use App\Core\Engine\Domain\Repository\FilterUserColumnsRepositoryInterface;
use App\Core\Engine\Domain\Repository\MetadataCacheInvalidatorInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Repository\UserSavedFilterCreatorInterface;
use Exception;
use InvalidArgumentException;

/**
 * Application service coordinating DataGrid column preferences, Business Card slot customizations,
 * and saved filter materialization across per-user filter repositories and metadata caches.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class FilterViewCustomizationService
{
    public function __construct(
        private MetadataRepositoryInterface $metadataRepo,
        private ?FilterUserColumnsRepositoryInterface $userColumnsRepo = null,
        private ?UserSavedFilterCreatorInterface $filterCreator = null,
        private ?FieldVisibilityPolicyInterface $securityPolicy = null,
    ) {
    }

    public static function fromSources(
        object $metadataOrService,
        ?object $secondaryRepo = null,
        ?FieldVisibilityPolicyInterface $securityPolicy = null,
    ): self {
        if ($metadataOrService instanceof self) {
            return $metadataOrService;
        }
        if (!$metadataOrService instanceof MetadataRepositoryInterface) {
            throw new InvalidArgumentException(
                'Expected MetadataRepositoryInterface or FilterViewCustomizationService.'
            );
        }

        return new self(
            metadataRepo: $metadataOrService,
            userColumnsRepo: $secondaryRepo instanceof FilterUserColumnsRepositoryInterface ? $secondaryRepo : null,
            filterCreator: $secondaryRepo instanceof UserSavedFilterCreatorInterface ? $secondaryRepo : null,
            securityPolicy: $securityPolicy,
        );
    }

    public function findModule(string $moduleName): ModuleMetadata
    {
        return $this->metadataRepo->findModule($moduleName);
    }

    public function findFilter(int $moduleId, ?int $filterId, int $actorUserId): FilterMetadata
    {
        return $this->metadataRepo->findFilter($moduleId, $filterId, $actorUserId);
    }

    /** @return array<int, FieldMetadata> */
    public function findPermittedFields(int $moduleId, string $moduleName, PermissionContext $ctx): array
    {
        $allFields = $this->metadataRepo->findFields($moduleId);

        return $this->securityPolicy !== null
            ? $this->securityPolicy->filterVisibleFieldsByProfile($moduleName, $allFields, $ctx)
            : $allFields;
    }

    public function resolveTargetFilterId(ModuleMetadata $module, int $filterId, PermissionContext $ctx): int
    {
        if ($filterId !== 0) {
            return $filterId;
        }
        if ($this->metadataRepo instanceof DefaultModuleFilterMaterializerInterface) {
            return $this->metadataRepo->ensureDefaultModuleFilterId($module->id, $ctx->actorUserId);
        }
        $defaultFilter = $this->metadataRepo->findFilter($module->id, null, $ctx->actorUserId);

        return ($defaultFilter->id > 0 && $defaultFilter->moduleId === $module->id) ? $defaultFilter->id : 0;
    }

    public function hasUserColumns(int $filterId, int $actorUserId): bool
    {
        return $this->requireUserColumnsRepo()->hasUserColumns($filterId, $actorUserId);
    }

    /** @param array<string, mixed> $statePayload */
    public function saveUserFilterState(int $moduleId, int $filterId, int $actorUserId, array $statePayload): void
    {
        $this->requireUserColumnsRepo()->saveUserFilterState($filterId, $actorUserId, $statePayload);
        $this->invalidateFilterMetadata($moduleId, $filterId, $actorUserId);
    }

    /** @param list<string> $columns */
    public function saveUserColumns(
        int $moduleId,
        int $filterId,
        int $actorUserId,
        array $columns,
        ?string $letterField = null,
    ): void {
        $repo = $this->requireUserColumnsRepo();
        if ($letterField !== null) {
            $repo->saveUserColumns($filterId, $actorUserId, $columns, $letterField);
        } else {
            $repo->saveUserColumns($filterId, $actorUserId, $columns);
        }
        $this->invalidateFilterMetadata($moduleId, $filterId, $actorUserId);
    }

    public function resetUserColumns(int $moduleId, int $filterId, int $actorUserId): void
    {
        $this->requireUserColumnsRepo()->resetUserColumns($filterId, $actorUserId);
        $this->invalidateFilterMetadata($moduleId, $filterId, $actorUserId);
    }

    public function saveCardConfig(
        int $moduleId,
        int $filterId,
        int $actorUserId,
        CardViewConfig $cardConfig,
        ?string $letterField,
    ): void {
        $patch = ['card_config' => $cardConfig->toArray()];
        if ($letterField !== null) {
            $patch['letter_field'] = $letterField;
        }
        $this->saveUserFilterState($moduleId, $filterId, $actorUserId, $patch);
    }

    public function resetCardConfig(int $moduleId, int $filterId, int $actorUserId): FilterMetadata
    {
        $this->saveUserFilterState($moduleId, $filterId, $actorUserId, ['card_config' => null]);

        return $this->metadataRepo->findFilter($moduleId, $filterId, $actorUserId);
    }

    /**
     * @param list<string>               $visibleFields
     * @param list<array<string, mixed>> $conditions
     * @param array<string, mixed>       $options
     */
    public function createSavedFilter(
        int $moduleId,
        string $label,
        array $visibleFields,
        array $conditions,
        array $options,
        int $actorUserId,
    ): int {
        if ($this->filterCreator === null) {
            throw new InvalidArgumentException('UserSavedFilterCreatorInterface is not configured.');
        }
        $newId = $this->filterCreator->createSavedFilter($moduleId, $label, $visibleFields, $conditions, $options);
        $this->invalidateFilterMetadata($moduleId, $newId, $actorUserId);

        return $newId;
    }

    /**
     * @param array<int, FieldMetadata> $permittedFields
     * @return list<string>
     */
    public function resolveInheritedVisibleFields(
        ModuleMetadata $module,
        ?int $sourceFilterId,
        array $permittedFields,
        PermissionContext $ctx,
    ): array {
        $permittedKeys = [];
        foreach ($permittedFields as $f) {
            if ($f->isVisibleInList()) {
                $permittedKeys[$f->fieldKey] = true;
            }
        }
        if ($sourceFilterId !== null && $sourceFilterId > 0) {
            try {
                $baseFilter = $this->metadataRepo->findFilter($module->id, $sourceFilterId, $ctx->actorUserId);
                $inherited = array_values(array_filter(
                    $baseFilter->visibleFields,
                    static fn(string $k): bool => isset($permittedKeys[$k])
                ));
                if ($inherited !== []) {
                    return $inherited;
                }
            } catch (Exception $e) {
                error_log('[FilterViewCustomizationService] Base filter fallback: ' . $e->getMessage());
            }
        }
        $defaults = array_slice(array_keys($permittedKeys), 0, 8);

        return $defaults !== [] ? $defaults : ['id'];
    }

    public function invalidateFilterMetadata(int $moduleId, int $filterId, int $userId): void
    {
        if ($this->metadataRepo instanceof MetadataCacheInvalidatorInterface) {
            $this->metadataRepo->invalidateFilters($moduleId, $filterId, $userId);
        }
        $this->metadataRepo->clearCache($moduleId);
    }

    private function requireUserColumnsRepo(): FilterUserColumnsRepositoryInterface
    {
        if ($this->userColumnsRepo === null) {
            throw new InvalidArgumentException('FilterUserColumnsRepositoryInterface is not configured.');
        }

        return $this->userColumnsRepo;
    }
}
