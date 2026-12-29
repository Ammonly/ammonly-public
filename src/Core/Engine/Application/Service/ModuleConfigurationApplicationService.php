<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Repository\ModuleFieldsRepositoryInterface;
use App\Core\Engine\Domain\Repository\ModuleRelationsRepositoryInterface;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Utils\JsonArrayHelper;
use Exception;

/**
 * Cohesive application facade for module fields, form sections, and module relation/filter/picklist
 * administration, owning `is_system` deletion guards, JSON validation-rule normalization, and metadata
 * cache invalidation so API controllers hold zero persistence imports.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class ModuleConfigurationApplicationService
{
    private const array VALUE_ONLY_KEYS = ['name', 'subject', 'label', 'title'];

    public function __construct(
        private ?ModuleFieldsRepositoryInterface $fieldsRepository = null,
        private ?ModuleRelationsRepositoryInterface $relationsRepository = null,
        private ?MetadataRepositoryInterface $metadataRepository = null,
        private ?ModuleFieldReorderService $reorderService = null,
        private ?ModuleFieldCreationService $creationService = null,
    ) {
    }

    public static function forFields(
        object $repoOrPdo,
        ?object $metadataSource = null,
        ?ModuleFieldReorderService $reorderService = null,
        ?ModuleFieldCreationService $creationService = null,
        ?string $tablePrefix = null,
        ?PermissionGuard $permissionGuard = null,
    ): self {
        if ($repoOrPdo instanceof self) {
            return $repoOrPdo;
        }
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();

        return new self(
            fieldsRepository: EnginePresentationWiringFactory::resolveModuleFieldsRepository($repoOrPdo, $prefix),
            relationsRepository: null,
            metadataRepository: $metadataSource instanceof MetadataRepositoryInterface ? $metadataSource : null,
            reorderService: $reorderService
                ?? EnginePresentationWiringFactory::createModuleFieldReorderService(
                    $repoOrPdo,
                    $prefix,
                    $permissionGuard
                ),
            creationService: $creationService
                ?? EnginePresentationWiringFactory::createModuleFieldCreationService($repoOrPdo, $prefix),
        );
    }

    public static function forRelations(
        object $repoOrPdo,
        ?object $metadataSource = null,
        ?string $tablePrefix = null,
    ): self {
        if ($repoOrPdo instanceof self) {
            return $repoOrPdo;
        }
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();

        return new self(
            fieldsRepository: null,
            relationsRepository: EnginePresentationWiringFactory::resolveModuleRelationsRepository($repoOrPdo, $prefix),
            metadataRepository: $metadataSource instanceof MetadataRepositoryInterface ? $metadataSource : null,
        );
    }

    /** @return array{data: list<array<string, mixed>>, sections: array<int, array<string, mixed>>} */
    public function listFieldsWithSections(int $moduleId): array
    {
        $repo = $this->requireFieldsRepository();
        $rows = $repo->listFields($moduleId);
        foreach ($rows as &$row) {
            $rules = !empty($row['validation_rules'])
                ? JsonArrayHelper::decode((string) $row['validation_rules'])
                : [];
            $defaultMode = in_array((string) ($row['field_key'] ?? ''), self::VALUE_ONLY_KEYS, true)
                ? 'value_only'
                : 'icon_label_value';
            $row['form_display_mode'] = $rules['form_display_mode'] ?? ($rules['display_mode'] ?? $defaultMode);
        }
        unset($row);

        return [
            'data'     => $rows,
            'sections' => $repo->listSections($moduleId),
        ];
    }

    /** @param array<string, mixed> $orderPayload */
    public function reorderFields(array $orderPayload, int $moduleId, PermissionContext $ctx): int
    {
        $updatedCount = $this->reorderService !== null
            ? $this->reorderService->reorder($orderPayload, $moduleId, $ctx)
            : -1;
        if ($updatedCount !== -1) {
            $this->invalidateMetadataCache($moduleId);
        }

        return $updatedCount;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createField(int $moduleId, array $payload, PermissionContext $ctx): array
    {
        $result = $this->creationService !== null
            ? $this->creationService->create($moduleId, $payload, $ctx)
            : ['success' => false, 'error' => 'Field creation service is not configured.'];
        if (!empty($result['success'])) {
            $this->invalidateMetadataCache($moduleId);
        }

        return $result;
    }

    /** @return 'deleted'|'not_found'|'system' */
    public function deleteField(int $moduleId, int $fieldId): string
    {
        $repo = $this->requireFieldsRepository();
        $row = $repo->findField($moduleId, $fieldId);
        if (!$row) {
            return 'not_found';
        }
        if (!empty($row['is_system'])) {
            return 'system';
        }
        $repo->deleteField($moduleId, $fieldId);
        $this->invalidateMetadataCache($moduleId);

        return 'deleted';
    }

    public function toggleFieldFlag(int $moduleId, int $fieldId, string $columnName): ?int
    {
        $repo = $this->requireFieldsRepository();
        $row = $repo->findFieldFlag($moduleId, $fieldId, $columnName);
        if (!$row) {
            return null;
        }
        $newVal = !empty($row[$columnName]) ? 0 : 1;
        $repo->updateFieldFlag($fieldId, $columnName, $newVal);
        $this->invalidateMetadataCache($moduleId);

        return $newVal;
    }

    public function updateFieldDisplayMode(int $moduleId, int $fieldId, string $displayMode): bool
    {
        $repo = $this->requireFieldsRepository();
        $row = $repo->findValidationRules($moduleId, $fieldId);
        if (!$row) {
            return false;
        }
        $rules = !empty($row['validation_rules'])
            ? JsonArrayHelper::decode((string) $row['validation_rules'])
            : [];
        $rules['form_display_mode'] = $displayMode;
        $repo->updateValidationRules($fieldId, JsonArrayHelper::encode($rules));
        $this->invalidateMetadataCache($moduleId);

        return true;
    }

    /** @return array<int, array<string, mixed>> */
    public function listFilters(int $moduleId): array
    {
        return $this->requireRelationsRepository()->listFilters($moduleId);
    }

    /** @return array<int, array<string, mixed>> */
    public function availableFilters(int $moduleId): array
    {
        return $this->requireRelationsRepository()->availableFilters($moduleId);
    }

    /** @return 'deleted'|'not_found'|'system' */
    public function deleteFilter(int $moduleId, int $filterId): string
    {
        $repo = $this->requireRelationsRepository();
        $row = $repo->findFilter($moduleId, $filterId);
        if ($row === null) {
            return 'not_found';
        }
        if (!empty($row['is_system'])) {
            return 'system';
        }
        $repo->deleteFilter($moduleId, $filterId);
        $this->invalidateMetadataCache($moduleId);

        return 'deleted';
    }

    /** @return array<int, array<string, mixed>> */
    public function listPicklists(int $moduleId): array
    {
        return $this->requireRelationsRepository()->listPicklists($moduleId);
    }

    /** @return array<int, array<string, mixed>> */
    public function availablePicklists(int $moduleId): array
    {
        return $this->requireRelationsRepository()->availablePicklists($moduleId);
    }

    /** @return 'deleted'|'not_found'|'system' */
    public function deletePicklist(int $moduleId, int $picklistId): string
    {
        $repo = $this->requireRelationsRepository();
        $row = $repo->findPicklist($moduleId, $picklistId);
        if ($row === null) {
            return 'not_found';
        }
        if (!empty($row['is_system'])) {
            return 'system';
        }
        $repo->deletePicklist($moduleId, $picklistId);
        $this->invalidateMetadataCache($moduleId);

        return 'deleted';
    }

    /** @return array<int, array<string, mixed>> */
    public function listGridRelations(?int $moduleId = null, ?int $widgetId = null): array
    {
        return $this->requireRelationsRepository()->listGridRelations($moduleId, $widgetId);
    }

    public function deleteGridRelation(int $relationId): bool
    {
        $repo = $this->requireRelationsRepository();
        $row = $repo->findGridRelation($relationId);
        if ($row === null) {
            return false;
        }
        $deleted = $repo->deleteGridRelation($relationId);
        if ($deleted) {
            $this->invalidateMetadataCache((int) $row['module_id']);
        }

        return $deleted;
    }

    public function invalidateMetadataCache(?int $moduleId = null): void
    {
        if ($this->metadataRepository === null) {
            return;
        }
        try {
            $this->metadataRepository->clearCache($moduleId);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    private function requireFieldsRepository(): ModuleFieldsRepositoryInterface
    {
        if ($this->fieldsRepository === null) {
            throw new \LogicException('ModuleFieldsRepositoryInterface is not configured.');
        }

        return $this->fieldsRepository;
    }

    private function requireRelationsRepository(): ModuleRelationsRepositoryInterface
    {
        if ($this->relationsRepository === null) {
            throw new \LogicException('ModuleRelationsRepositoryInterface is not configured.');
        }

        return $this->relationsRepository;
    }
}
