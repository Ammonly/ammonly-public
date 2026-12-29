<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\ControlPlaneMutationObserver;
use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Database\MultiDbRouter;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\ModuleBuilder\Domain\Model\ModuleDefinitionDto;
use App\Core\ModuleBuilder\Domain\Repository\ModuleSchemaRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use Exception;
use PDO;

/** Core Application Service orchestrating atomic module creation, schema evolution, and queries. */
final class ModuleBuilderService implements ModuleBuilderServiceInterface
{
    private readonly string $tablePrefix;
    private readonly PhysicalTableManager $tableManager;
    private readonly ModuleBuilderQueryService $queryService;
    private readonly ModuleSchemaPersistenceManager $schemaManager;
    private readonly ModuleSchemaRepositoryInterface $schemaRepository;
    private readonly ModuleProvisioningService $provisioningService;
    private readonly ModuleDefinitionValidator $definitionValidator;

    public function __construct(
        private readonly PDO $pdo,
        ?PhysicalTableManager $tableManager = null,
        ?string $tablePrefix = null,
        ?ModuleBuilderQueryService $queryService = null,
        ?ModuleSchemaPersistenceManager $schemaManager = null,
        ?ModuleProvisioningService $provisioningService = null,
        ?MultiDbRouter $router = null,
        private readonly ?PermissionGuard $permissionGuard = null,
        ?ModuleDefinitionValidator $definitionValidator = null,
        private readonly ?Closure $apiCompilerNotifier = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tableManager = $tableManager ?? new PhysicalTableManager($this->pdo, $this->tablePrefix, $router);
        $this->queryService = $queryService ?? new ModuleBuilderQueryService($this->pdo, $this->tablePrefix);
        $this->schemaManager = $schemaManager ?? new ModuleSchemaPersistenceManager($this->pdo, $this->tablePrefix);
        $this->schemaRepository = $this->schemaManager->repository();
        $this->provisioningService = $provisioningService
            ?? new ModuleProvisioningService($this->pdo, $this->tablePrefix, $router);
        $this->definitionValidator = $definitionValidator
            ?? new ModuleDefinitionValidator($this->pdo, $this->tablePrefix, $this->tableManager);
    }

    /** {@inheritdoc} */
    public function createModule(ModuleDefinitionDto $definition, ?PermissionContext $context = null): int
    {
        $this->assertModulePermission($context, 'create');
        $normalized = $this->definitionValidator->normalizeAndValidateCreateDefinition($definition);
        $basic = $normalized->basicInfo;
        $activeTier = $this->definitionValidator->resolveActiveTier($basic->tableName, $basic->tier);
        $now = date('Y-m-d H:i:s');
        $userId = ($context !== null && $context->actorUserId > 0) ? $context->actorUserId : 1;

        $createdPhysicalTable = null;
        try {
            $this->provisioningService->runWithDdlRole(fn (): string => $this->tableManager->createTable($normalized));
            $createdPhysicalTable = $basic->tableName;
            $this->provisioningService->grantTableDmlToTierUser($basic->tableName);

            $persistMetadata = function () use ($basic, $activeTier, $normalized, $now, $userId): int {
                $this->pdo->beginTransaction();
                $moduleId = $this->schemaRepository->insertModuleCatalogRow(
                    $basic,
                    $activeTier->value,
                    $activeTier->tierId(),
                    $now,
                    $userId
                );
                $secMap = $this->schemaManager->insertSections($moduleId, $normalized->sections, $userId, $now);
                $this->schemaManager->insertFields(
                    $moduleId,
                    $normalized->fields,
                    $secMap,
                    $basic->tableAlias,
                    $userId,
                    $now
                );
                $this->schemaManager->insertFilters($moduleId, $normalized->filters, $userId, $now);
                $this->schemaManager->insertRelations($moduleId, $normalized->relations, $userId, $now);
                $this->provisioningService->grantInitialPermissions($moduleId, $basic->name, $activeTier->tierId());
                $this->provisioningService->registerNavigationMenuItem($basic, $userId);
                $this->pdo->commit();

                return $moduleId;
            };
            $isMysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            $moduleId = $isMysql
                ? (int) DistributedLockService::createMysql($this->pdo)
                    ->executeSynchronized('module_id_alloc:' . $this->tablePrefix, $persistMetadata, 10)
                : $persistMetadata();
            $createdPhysicalTable = null;
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($createdPhysicalTable !== null) {
                $this->dropCreatedTableSafely($createdPhysicalTable);
            }
            throw $e;
        }

        $this->notifyApiCompiler($moduleId, 'module_builder.create', $basic->name, $activeTier, $context);

        return $moduleId;
    }

    /** {@inheritdoc} */
    public function updateModule(
        int $moduleId,
        ModuleDefinitionDto $definition,
        ?PermissionContext $context = null,
    ): void {
        $this->assertModulePermission($context, 'edit');
        $lockedDefinition = $this->definitionValidator->loadLockedDefinitionForUpdate($moduleId, $definition);
        $basic = $lockedDefinition->basicInfo;
        $activeTier = $this->definitionValidator->resolveActiveTier($basic->tableName, $basic->tier);

        $this->provisioningService->runWithDdlRole(
            fn (): array => $this->tableManager->syncTableColumns($lockedDefinition)
        );

        $now = date('Y-m-d H:i:s');
        $userId = ($context !== null && $context->actorUserId > 0) ? $context->actorUserId : 1;

        $this->pdo->beginTransaction();
        try {
            $this->schemaRepository->updateModuleCatalogRow($moduleId, $basic, $activeTier->value, $now);
            $secMap = $this->schemaManager->syncSections($moduleId, $definition->sections, $userId, $now);
            $this->schemaManager->syncFields(
                $moduleId,
                $definition->fields,
                $secMap,
                $basic->tableAlias,
                $userId,
                $now
            );
            if (!empty($definition->filters)) {
                $this->schemaRepository->updateDefaultFilter($moduleId, $definition->filters[0], $now);
            }
            $this->pdo->commit();
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $this->notifyApiCompiler($moduleId, 'module_builder.update', $basic->name, $activeTier, $context);
    }

    /** {@inheritdoc} */
    public function deleteModule(
        int $moduleId,
        bool $dropTable = true,
        ?PermissionContext $context = null,
    ): void {
        $this->assertModulePermission($context, 'delete');
        $mod = $this->definitionValidator->loadValidatedModuleForDelete($moduleId);
        $activeTier = $this->definitionValidator->resolveActiveTier($mod['table_name'], $mod['tier']);

        $this->pdo->beginTransaction();
        try {
            $this->provisioningService->deleteModuleMetadata($moduleId, $mod['route_url'], $mod['table_name']);
            $this->pdo->commit();
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        if (
            $dropTable
            && $mod['type'] === 'dynamic'
            && $mod['table_name'] !== ''
            && !$this->definitionValidator->isTableReferencedByAnotherModule($mod['table_name'], $moduleId)
        ) {
            $this->provisioningService->runWithDdlRole(
                fn () => $this->tableManager->dropTableIfExists($mod['table_name'])
            );
        }

        $this->notifyApiCompiler($moduleId, 'module_builder.delete', $mod['name'], $activeTier, $context);
    }

    /** {@inheritdoc} */
    public function getModuleDefinition(int $moduleId, ?PermissionContext $context = null): ModuleDefinitionDto
    {
        $this->assertModulePermission($context, 'read');

        return $this->queryService->getModuleDefinition($moduleId);
    }

    /** {@inheritdoc} */
    public function getBuilderMetadata(?PermissionContext $context = null): array
    {
        $this->assertModulePermission($context, 'read');

        return $this->queryService->getBuilderMetadata();
    }

    private function dropCreatedTableSafely(string $tableName): void
    {
        try {
            $this->provisioningService->runWithDdlRole(
                fn () => $this->tableManager->dropTableIfExists($tableName)
            );
        } catch (Exception $dropError) {
            error_log('ModuleBuilderService rollback dropTable failed: ' . $dropError->getMessage());
        }
    }

    private function assertModulePermission(?PermissionContext $context, string $action): void
    {
        if ($this->permissionGuard === null || $context === null || !$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired('system_modules');
        }
        $allowed = $action === 'read'
            ? ($this->permissionGuard->canView($context, 'system_modules', 'system_modules')
                || $this->permissionGuard->canAction($context, 'read', 'system_modules'))
            : $this->permissionGuard->canAction($context, $action, 'system_modules');
        if (!$allowed) {
            throw PermissionDeniedException::superuserRequired('system_modules');
        }
    }

    private function notifyApiCompiler(
        int $id,
        string $act,
        string $name,
        AppTier $targetTier,
        ?PermissionContext $ctx,
    ): void {
        if ($this->apiCompilerNotifier !== null) {
            ($this->apiCompilerNotifier)($id, $act, $name, $targetTier, $ctx);

            return;
        }

        ControlPlaneMutationObserver::fromPdo($this->pdo, $this->permissionGuard)
            ->recordMutation('system_modules', $id, $act, ['module_name' => $name], $targetTier, $ctx, true);
    }
}
