<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\ControlPlaneMutationObserver;
use App\Core\Database\MultiDbRouter;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\ModuleBuilder\Domain\Model\ModuleDefinitionDto;
use App\Core\ModuleBuilder\Infrastructure\Repository\SqlModuleCatalogIdAllocator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use Exception;
use PDO;

/** Core Application Service orchestrating atomic module creation, schema evolution, and queries. */
final class ModuleBuilderService implements ModuleBuilderServiceInterface
{
    public const int CUSTOM_MODULE_ID_FLOOR = 10_000;

    private readonly string $tablePrefix;
    private readonly PhysicalTableManager $tableManager;
    private readonly ModuleBuilderQueryService $queryService;
    private readonly ModuleSchemaPersistenceManager $schemaManager;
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
                $moduleId = $this->insertModuleCatalogRow($basic, $activeTier, $now, $userId);
                $secMap = $this->schemaManager->insertSections($moduleId, $normalized->sections, $userId, $now);
                $this->schemaManager->insertFields(
                    $moduleId, $normalized->fields, $secMap, $basic->tableAlias, $userId, $now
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
                ? (int) \App\Core\Concurrency\Application\Service\DistributedLockService::createMysql($this->pdo)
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
        ?PermissionContext $context = null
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
            $this->updateModuleCatalogRow($moduleId, $basic, $activeTier, $now);
            $secMap = $this->schemaManager->syncSections($moduleId, $definition->sections, $userId, $now);
            $this->schemaManager->syncFields(
                $moduleId, $definition->fields, $secMap, $basic->tableAlias, $userId, $now
            );
            $this->syncDefaultFilterIfPresent($moduleId, $definition, $now);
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

    private function insertModuleCatalogRow(
        \App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto $basic,
        AppTier $activeTier,
        string $now,
        int $userId,
    ): int {
        $catalogTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $allocatedId = SqlModuleCatalogIdAllocator::nextCustomModuleId(
            $this->pdo,
            $this->tablePrefix,
            self::CUSTOM_MODULE_ID_FLOOR
        );

        $sql = "INSERT INTO {$catalogTable} "
            . '(id, type, name, label, route_url, api_endpoint, icon_class, version, is_active, '
            . 'has_list, has_grid, has_calendar, has_kanban, has_gantt, default_view, '
            . 'default_create_mode, create_presentation_mode, description, table_name, '
            . 'table_alias, primary_key, allowed_hosts, tier, special_access, created_at, '
            . 'updated_at, created_by, owner) '
            . 'VALUES (:id, :type, :name, :label, :route, :api, :icon, :ver, 1, '
            . ':has_list, :has_grid, :has_cal, :has_kan, :has_gantt, :def_view, '
            . ':def_create, :pres_mode, :desc, :table, :alias, :pk, :hosts, :tier, '
            . ':special, :created_at, :updated_at, :uid_cby, :uid_owner)';
        $stmt = $this->pdo->prepare($sql);
        $tierVal = $activeTier->value;
        $stmt->execute([
            ':id' => $allocatedId, ':type' => $basic->type, ':name' => $basic->name, ':label' => $basic->label,
            ':route' => $basic->routeUrl, ':api' => "/api/v1/{$tierVal}/user/engine/{$basic->name}",
            ':icon' => $basic->iconClass, ':ver' => $basic->version,
            ':has_list' => in_array('list', $basic->supportedViews, true) ? 1 : 0,
            ':has_grid' => in_array('grid', $basic->supportedViews, true) ? 1 : 0,
            ':has_cal' => in_array('calendar', $basic->supportedViews, true) ? 1 : 0,
            ':has_kan' => in_array('kanban', $basic->supportedViews, true) ? 1 : 0,
            ':has_gantt' => in_array('gantt', $basic->supportedViews, true) ? 1 : 0,
            ':def_view' => $basic->defaultView, ':def_create' => $basic->defaultCreateMode,
            ':pres_mode' => $basic->createPresentationMode, ':desc' => $basic->description,
            ':table' => $basic->tableName, ':alias' => $basic->tableAlias, ':pk' => 'id',
            ':hosts' => json_encode([1]), ':tier' => $tierVal,
            ':special' => $basic->specialAccess, ':created_at' => $now, ':updated_at' => $now,
            ':uid_cby' => $userId, ':uid_owner' => $userId,
        ]);

        return $allocatedId;
    }

    private function updateModuleCatalogRow(
        int $moduleId,
        \App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto $basic,
        AppTier $activeTier,
        string $now,
    ): void {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->tablePrefix}core_module_records SET label = :label, icon_class = :icon, "
            . 'default_view = :def_view, default_create_mode = :def_create, '
            . 'create_presentation_mode = :pres_mode, has_list = :has_list, has_grid = :has_grid, '
            . 'has_calendar = :has_cal, has_kanban = :has_kan, has_gantt = :has_gantt, '
            . 'description = :desc, tier = :tier, updated_at = :updated_at WHERE id = :id'
        );
        $stmt->execute([
            ':label' => $basic->label, ':icon' => $basic->iconClass, ':def_view' => $basic->defaultView,
            ':def_create' => $basic->defaultCreateMode, ':pres_mode' => $basic->createPresentationMode,
            ':has_list' => in_array('list', $basic->supportedViews, true) ? 1 : 0,
            ':has_grid' => in_array('grid', $basic->supportedViews, true) ? 1 : 0,
            ':has_cal' => in_array('calendar', $basic->supportedViews, true) ? 1 : 0,
            ':has_kan' => in_array('kanban', $basic->supportedViews, true) ? 1 : 0,
            ':has_gantt' => in_array('gantt', $basic->supportedViews, true) ? 1 : 0,
            ':desc' => $basic->description, ':tier' => $activeTier->value,
            ':updated_at' => $now, ':id' => $moduleId,
        ]);
    }

    private function syncDefaultFilterIfPresent(int $moduleId, ModuleDefinitionDto $definition, string $now): void
    {
        if (empty($definition->filters)) {
            return;
        }
        $flt = $definition->filters[0];
        $uFlt = $this->pdo->prepare(
            "UPDATE {$this->tablePrefix}core_filter_records SET visible_fields = :vis, "
            . 'default_sort = :sort, default_order = :ord, updated_at = :upd '
            . 'WHERE module_id = :mid AND is_default = 1'
        );
        $uFlt->execute([
            ':vis' => json_encode($flt->visibleFields), ':sort' => $flt->defaultSort,
            ':ord' => $flt->defaultOrder, ':upd' => $now, ':mid' => $moduleId,
        ]);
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
