<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Service\HierarchyService;
use App\Core\Engine\Application\Service\RecordFavoriteService;
use App\Core\Engine\Application\Service\RecordPinService;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Engine\Presentation\Api\Support\OmniboxRelationOptionsSearcher;
use App\Core\Engine\Presentation\Api\Support\RemoteCrudAccessGuard;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Utils\JsonArrayHelper;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles record hierarchy, favorites, pin states, and relational option lookups.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class RecordRelationsApiController
{
    use ApiResponseTrait;

    private const string ERR_AUTH_REQUIRED = 'Authentication required.';

    public function __construct(
        private UniversalCrudService $crudService,
        private Psr17Factory $psr17,
        private ?HierarchyService $hierarchyService = null,
        private ?object $pdo = null,
        private ?RecordFavoriteService $favoriteService = null,
        private ?RecordPinService $pinService = null,
        private ?RemoteInstanceApiClient $remoteClient = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function fetchHierarchy(
        string $moduleName,
        int $id,
        PermissionContext $context,
        ?string $level = null
    ): array {
        if (!$context->isAuthenticated()) {
            throw new PermissionDeniedException(self::ERR_AUTH_REQUIRED, 401);
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($level, $context);
        RemoteCrudAccessGuard::authorizeOperation($this->crudService, $moduleName, $context, 'read');

        $remoteInstance = SystemLevelResolver::resolveCrossTierInstance($safeLevel);
        if ($remoteInstance !== null) {
            return $this->fetchRemoteHierarchy($remoteInstance, $moduleName, $id, $context);
        }

        $meta = $this->crudService->getMetadataRepository();
        $module = $meta->findModule($moduleName);
        $fields = $meta->findFields($module->id);
        $resolver = $this->crudService->getSystemLevelResolver();
        if ($module->isPanelManaged() || $resolver->isLevelScopedModule($moduleName)) {
            $module = $module->withTableName($resolver->resolveTableName($module, $safeLevel ?? ''));
            $fields = $resolver->adaptFieldsForLevel($fields, $safeLevel ?? '');
        }
        $this->assertRecordAccess($context, $module, $id, 'read', 'Access denied to record hierarchy.');

        return $this->hierarchyService !== null
            ? $this->hierarchyService->getHierarchy(
                $module->name,
                $id,
                $module->tableName,
                $fields,
                $module->routeUrl,
                $context,
                $module
            )
            : ['has_hierarchy' => false, 'related_count' => 0, 'tree' => null];
    }

    /** @return array<string, mixed> */
    private function fetchRemoteHierarchy(
        UserInstance $instance,
        string $moduleName,
        int $id,
        PermissionContext $context,
    ): array {
        try {
            $client = ($this->remoteClient ?? new RemoteInstanceApiClient())->withActorContext($context);
            $res = $client->get($instance, sprintf('/engine/%s/%d/hierarchy', $moduleName, $id));
            $data = $res['data'] ?? $res;
            if (is_array($data) && isset($data['has_hierarchy'])) {
                return $data;
            }
        } catch (\Exception $e) {
            error_log('Remote hierarchy fetch failed: ' . $e->getMessage());
        }

        return ['has_hierarchy' => false, 'related_count' => 0, 'tree' => null];
    }

    /** Handles GET /api/v1/engine/{module}/{id}/hierarchy. */
    public function actionHierarchy(
        string $moduleName,
        int $id,
        PermissionContext $context,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        if (!$context->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_AUTH_REQUIRED, 401);
        }
        try {
            $q = $request !== null ? $request->getQueryParams() : [];
            $rawLevel = $q['level'] ?? ($q['tier'] ?? null);
            $level = is_string($rawLevel) && trim($rawLevel) !== '' ? trim($rawLevel) : null;
            $data = $this->fetchHierarchy($moduleName, $id, $context, $level);

            return $this->jsonSuccess($this->psr17, array_merge(['module' => $moduleName, 'record_id' => $id], $data));
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /** Handles POST /api/v1/engine/{module}/{id}/favorite. */
    public function actionToggleFavorite(
        string $moduleName,
        int $id,
        PermissionContext $context
    ): ResponseInterface {
        if (!$context->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_AUTH_REQUIRED, 401);
        }
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
            $module = $this->crudService->getMetadataRepository()->findModule($moduleName);
            $this->crudService->getGuard()->assertReadAccess($module, $context);
            $this->assertRecordAccess($context, $module, $id, 'read', 'Access denied to record favorite.');

            $favService = $this->favoriteService ?? EnginePresentationWiringFactory::createFavoriteService($this->pdo);

            return $favService === null
                ? $this->jsonError($this->psr17, 'Favorite service unavailable.', 500)
                : $this->jsonSuccess($this->psr17, [
                    'module'      => $module->name,
                    'record_id'   => $id,
                    'is_favorite' => $favService->toggleFavorite(
                    $module->name,
                    $id,
                    $context->actorUserId,
                    $module->tableName
                ),
                ]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /** Handles POST /api/v1/engine/{module}/{id}/pin. */
    public function actionTogglePin(string $moduleName, int $id, PermissionContext $context): ResponseInterface
    {
        if (!$context->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_AUTH_REQUIRED, 401);
        }
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
            $module = $this->crudService->getMetadataRepository()->findModule($moduleName);
            $this->crudService->getGuard()->assertWriteAccess($module, $context);
            $this->assertRecordAccess($context, $module, $id, 'edit', 'Access denied to modify record pin state.');

            $pinService = $this->pinService
                ?? EnginePresentationWiringFactory::createPinService($this->pdo, $this->crudService->getGuard());

            return $pinService === null
                ? $this->jsonError($this->psr17, 'Pin service unavailable.', 500)
                : $this->jsonSuccess($this->psr17, [
                    'module'    => $module->name,
                    'record_id' => $id,
                    'is_pinned' => $pinService->togglePin($module->tableName, $id, $context, $module->name),
                ]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /** Handles GET /api/v1/engine/{module}/relation-options. */
    public function actionRelationOptions(
        ServerRequestInterface $request,
        string $moduleName,
        PermissionContext $context
    ): ResponseInterface {
        if (!$context->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_AUTH_REQUIRED, 401);
        }
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
            $params = $request->getQueryParams();
            $rawLevel = $params['level'] ?? ($params['tier'] ?? null);
            $level = CrossTierBoundaryGuard::assertAndResolveLevel(
                is_string($rawLevel) && trim($rawLevel) !== '' ? trim($rawLevel) : null,
                $context
            );
            RemoteCrudAccessGuard::authorizeOperation($this->crudService, $moduleName, $context, 'read');
            $remoteInstance = SystemLevelResolver::resolveCrossTierInstance($level);

            return $remoteInstance !== null
                ? $this->fetchRemoteRelationOptions($remoteInstance, $moduleName, $params, $context)
                : $this->queryLocalRelationOptions($moduleName, $params, $level, $context);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /** @param array<string, mixed> $params */
    private function fetchRemoteRelationOptions(
        UserInstance $remoteInstance,
        string $moduleName,
        array $params,
        PermissionContext $context,
    ): ResponseInterface {
        unset($params['level'], $params['tier']);
        $client = ($this->remoteClient ?? new RemoteInstanceApiClient())->withActorContext($context);
        $res = $client->get($remoteInstance, sprintf('/engine/%s/relation-options', $moduleName), $params);
        $data = $res['data'] ?? $res;

        return $this->jsonSuccess($this->psr17, is_array($data) ? $data : []);
    }

    /** @param array<string, mixed> $params */
    private function queryLocalRelationOptions(
        string $moduleName,
        array $params,
        ?string $level,
        PermissionContext $context
    ): ResponseInterface {
        $fieldKey = (string) ($params['field_key'] ?? '');
        $meta = $this->crudService->getMetadataRepository();
        $module = $meta->findModule($moduleName);
        $this->crudService->getGuard()->assertReadAccess($module, $context);

        $allFields = $meta->findFields($module->id);
        $targetField = array_find($allFields, static fn(FieldMetadata $f): bool => $f->fieldKey === $fieldKey);
        if ($targetField === null) {
            return $this->jsonError($this->psr17, 'Relation field not found.', 404);
        }
        $rawTargetMod = strtolower(trim((string) ($params['target_module'] ?? '')));
        if ($targetField->isVirtualRelationOmnibox() || $rawTargetMod === 'all') {
            $multi = (new OmniboxRelationOptionsSearcher($this->crudService, $this->hierarchyService))
                ->searchAcrossAuthorizedModules($module, $targetField, $allFields, $params, $level, $context);

            return $this->jsonSuccess($this->psr17, $multi);
        }

        $targetModuleName = $this->resolveRelationTargetModule($targetField, $moduleName, $params);
        $limit = max(1, min(100, (int) ($params['limit'] ?? 20)));
        $query = trim((string) ($params['q'] ?? ''));
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($targetModuleName, $context);
            $targetModule = $meta->findModule($targetModuleName);
            $this->crudService->getGuard()->assertReadAccess($targetModule, $context);
            $targetTable = $this->resolveScopedTargetTable($targetModule, $targetModuleName, $level);
            $targetFields = $meta->findFields($targetModule->id);
            $targetLabel = $targetModule->label;
        } catch (\App\Core\Engine\Domain\Exception\ModuleNotFoundException $e) {
            $auxTable = trim((string) ($targetField->relationTable ?? ''));
            $auxCol = trim((string) ($targetField->relationLabel ?? ''));
            if ($auxTable === '' || $auxCol === '') {
                throw $e;
            }
            $targetModule = $module->withTableAlias('aux');
            $targetTable = $auxTable;
            $targetFields = [new FieldMetadata(
                id: 1, moduleId: $module->id, fieldKey: $auxCol, columnExpression: 'aux.' . $auxCol,
                label: $targetField->label, uitypeName: 'string_input',
                isSortable: true, isFilterable: true, isMandatory: false,
                isUnique: false, isSystem: false, isReadonly: false, sortOrder: 10,
                isTitle: true, isSearchableType: true
            )];
            $targetLabel = $targetField->label;
        }
        $excludedIds = $this->resolveExcludedOptionIds($params, $moduleName, $targetModuleName, $targetTable);
        $items = $this->hierarchyService !== null
            ? $this->hierarchyService->searchRelationOptions(
                $targetTable, $targetFields, $query, $excludedIds, $limit, $context, $targetModule
            )
            : [];

        return $this->jsonSuccess($this->psr17, [
            'items' => $items, 'total' => count($items),
            'target_module' => $targetModuleName, 'target_label' => $targetLabel,
        ]);
    }

    private function resolveScopedTargetTable(
        ModuleMetadata $targetModule, string $targetModuleName, ?string $level
    ): string {
        $resolver = $this->crudService->getSystemLevelResolver();
        return ($targetModule->isPanelManaged() || $resolver->isLevelScopedModule($targetModuleName))
            ? $resolver->resolveTableName($targetModule, $level ?? '') : $targetModule->tableName;
    }

    /** @param array<string, mixed> $params @return list<int> */
    private function resolveExcludedOptionIds(
        array $params, string $moduleName, string $targetModuleName, string $targetTable
    ): array {
        $recordId = isset($params['record_id']) && is_numeric($params['record_id']) ? (int) $params['record_id'] : 0;
        if ($recordId <= 0 || $targetModuleName !== $moduleName) {
            return [];
        }
        return $this->hierarchyService !== null
            ? $this->hierarchyService->getExcludedDescendantIds($targetTable, $recordId) : [$recordId];
    }

    /** @param array<string, mixed> $params */
    public function resolveRelationTargetModule(FieldMetadata $field, string $defaultModule, array $params): string
    {
        $rawTarget = trim((string) ($params['target_module'] ?? ''));
        $allowed = trim((string) ($field->relationModule ?: $defaultModule));
        $allowedModules = $this->parseAllowedTargetModules($allowed, $defaultModule);

        return ($rawTarget !== '' && in_array($rawTarget, $allowedModules, true))
            ? $rawTarget
            : ($allowedModules[0] ?? $defaultModule);
    }

    /** @return list<string> */
    private function parseAllowedTargetModules(string $allowed, string $defaultModule): array
    {
        $rawList = (str_starts_with($allowed, '[') && str_ends_with($allowed, ']'))
            ? JsonArrayHelper::decode($allowed)
            : explode(',', $allowed);
        $items = array_values(array_filter(
            array_map(static fn(mixed $v): string => trim((string) $v), $rawList),
            static fn(string $m): bool => $m !== ''
        ));

        return $items !== [] ? $items : [$defaultModule];
    }

    private function handleException(\Exception $e): ResponseInterface
    {
        return $this->handleApiException($this->psr17, $e);
    }

    private function assertRecordAccess(
        PermissionContext $context,
        ModuleMetadata $module,
        int $id,
        string $operation,
        string $deniedMessage
    ): void {
        $record = $this->fetchRecordRow($module, $id);
        if ($record === null) {
            throw RecordNotFoundException::forId($module->name, $id);
        }
        $record['module_name'] = $module->name;
        if (!$this->crudService->getGuard()->canRecord($context, $record, $operation)) {
            throw new PermissionDeniedException($deniedMessage);
        }
    }

    /** @return array<string, mixed>|null */
    private function fetchRecordRow(ModuleMetadata $module, int $id): ?array
    {
        try {
            return $this->crudService->getPersistenceManager()->fetchSnapshot($module, $id);
        } catch (\Exception $e) {
            error_log('Failed to fetch record row: ' . $e->getMessage());
            return null;
        }
    }
}
