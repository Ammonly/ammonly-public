<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use UnexpectedValueException;
use App\Core\Engine\Application\Security\{
    CrossTierBoundaryGuard, PermissionGuard, PostHookPayloadSanitizer, TimelineEventFieldFilter
};
use App\Core\Engine\Domain\Event\{RecordCreatedEvent, RecordDeletedEvent, RecordUpdatedEvent};
use App\Core\Engine\Domain\Model\{FieldMetadata, ModuleMetadata, PermissionContext, RecordNavigationResult};
use App\Core\Engine\Domain\Repository\{AuditRepositoryInterface, MetadataRepositoryInterface};
use App\Core\Grid\{GridRequest, GridResult};
use App\Core\Tier\Domain\{Model\AppTier, Service\TierRegistry};
use App\Core\Database\Transaction\SqlTransactionManager;
use App\Core\Engine\Application\Navigation\RecordNavigationServiceInterface;
use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Application\Query\UniversalQueryBuilder;
use App\Core\Engine\Application\Transformer\UiTypeTransformerPipeline;
use App\Core\Engine\Application\Validator\UniversalValidationEngine;
use App\Core\Engine\Domain\DataSource\DynamicDataProviderRegistry;
use App\Core\Engine\Domain\Service\WorkflowEngineInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Panel\Identity\Profiles\Application\Service\ProfilePermissionService;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/** Central application service orchestrating all data operations for any module. */
final readonly class UniversalCrudService implements UniversalCrudServiceInterface, ResettableCacheInterface
{
    private EventDispatcherInterface $eventDispatcher;
    private ?RecordNavigationServiceInterface $navigationService;
    private ?AuditRepositoryInterface $auditRepository;
    private ?DynamicDataProviderRegistry $dataProviderRegistry;
    private ?WorkflowEngineInterface $workflowEngine;
    private ?ProfilePermissionRepositoryInterface $profileRepo;
    private UniversalCrudSubcomponents $components;
    public function __construct(
        private MetadataRepositoryInterface $metadata, private PermissionGuard $guard,
        private UniversalQueryBuilder $queryBuilder, private UniversalPersistenceManager $persistence,
        private UiTypeTransformerPipeline $transformers, private UniversalValidationEngine $validator,
        EventDispatcherInterface|UniversalCrudCollaborators $collaborators
    ) {
        $c = $collaborators instanceof UniversalCrudCollaborators
            ? $collaborators : new UniversalCrudCollaborators($collaborators);
        [$this->eventDispatcher, $this->navigationService] = [$c->eventDispatcher, $c->navigationService];
        [$this->auditRepository, $this->dataProviderRegistry] = [$c->auditRepository, $c->dataProviderRegistry];
        [$this->workflowEngine, $this->profileRepo] = [$c->workflowEngine, $c->profileRepo];
        $this->components = $c->components ?? UniversalCrudSubcomponents::createDefault(
            $this->metadata, $this->guard, $this->persistence, $this->transformers, $this->eventDispatcher, $c
        );
    }
    public static function resetMemoryState(): void { ProfilePermissionService::clearCompiledMatrixCache(); }
    public function getMetadataRepository(): MetadataRepositoryInterface {
        return array_key_exists('metadata', get_object_vars($this))
            ? $this->metadata : throw new UnexpectedValueException('Metadata repository is not initialized.');
    }
    public function getSystemLevelResolver(): SystemLevelResolverInterface {
        return array_key_exists('components', get_object_vars($this))
            ? $this->components->systemLevelResolver : new SystemLevelResolver();
    }
    public function getGuard(): PermissionGuard {
        return array_key_exists('guard', get_object_vars($this))
            ? $this->guard : throw new UnexpectedValueException('Permission guard is not initialized.');
    }
    public function getPermissionGuard(): PermissionGuard { return $this->getGuard(); }
    public function getProfileRepository(): ?ProfilePermissionRepositoryInterface { return $this->profileRepo; }
    public function getDataProviderRegistry(): ?DynamicDataProviderRegistry { return $this->dataProviderRegistry; }
    public function getTransformers(): UiTypeTransformerPipeline { return $this->transformers; }
    public function getValidator(): UniversalValidationEngine { return $this->validator; }
    public function getEventDispatcher(): EventDispatcherInterface { return $this->eventDispatcher; }
    public function getWorkflowEngine(): ?WorkflowEngineInterface { return $this->workflowEngine; }
    public function getPersistenceManager(): UniversalPersistenceManager {
        return array_key_exists('persistence', get_object_vars($this))
            ? $this->persistence : throw new UnexpectedValueException('Persistence manager is not initialized.');
    }
    public function list(
        string $moduleName, GridRequest $request, PermissionContext $context, ?int $filterId = null
    ): GridResult {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($request->level, $context);
        $module = $this->metadata->findModule(
            SystemLevelResolver::resolveModuleLookupName($moduleName, $safeLevel, $this->metadata)
        );
        $this->guard->assertReadAccess($module, $context);
        if ($module->type === 'dynamic' || $module->tableName === '') {
            return $this->components->dynamicListFetcher->fetchDynamicList($module, $request, $context, $filterId);
        }
        $allFields = $this->metadata->findFields($module->id);
        $fields = $this->components->securityPolicy->filterVisibleFieldsByProfile($moduleName, $allFields, $context);
        $baseFilter = $this->metadata->findFilter($module->id, $filterId, $context->actorUserId);
        $filter = !empty($request->filters['_export_columns'])
            ? $baseFilter->withVisibleFields(explode(',', (string) $request->filters['_export_columns'])) : $baseFilter;
        $hasOwner = array_filter($allFields, static fn(FieldMetadata $f): bool => $f->fieldKey === 'owner') !== [];
        $applyOwner = $hasOwner && $this->guard->shouldApplyOwnerScope($module, $context);
        if ($module->isPanelManaged() || $this->components->systemLevelResolver->isLevelScopedModule($moduleName)) {
            $resolvedTable = $this->components->systemLevelResolver->resolveTableName($module, $safeLevel ?? '');
            $module = $module->withTableName($resolvedTable);
            $allFields = $this->components->systemLevelResolver->adaptFieldsForLevel($allFields, $safeLevel ?? '');
            $fields = $this->components->systemLevelResolver->adaptFieldsForLevel($fields, $safeLevel ?? '');
            $cpTier = AppTier::controlPlane();
            if ($module->isModuleCatalog() && $resolvedTable === $cpTier->coreTable('module_records')
                && !isset($request->filters['tier'])
            ) {
                $request = $request->withFilter('tier', $cpTier->value);
            }
        }
        $result = $this->queryBuilder->buildAndExecute(
            $module, $fields, $filter, $request, $context, $applyOwner, $allFields
        );
        return $this->components->enricher->transformRecords($result, $fields, $this->persistence->getPdo(), $context);
    }
    public function read(string $moduleName, int $id, PermissionContext $context, ?string $level = null): array {
        return $this->components->recordReader->read($moduleName, $id, $context, $level);
    }
    public function getNavigation(
        string $moduleName, int $id, GridRequest $request, PermissionContext $context, ?int $filterId = null
    ): RecordNavigationResult {
        return $this->navigationService?->resolveNavigation($moduleName, $id, $request, $context, $filterId)
            ?? new RecordNavigationResult(null, null, 1, 0, 1, 1);
    }
    public function schema(string $moduleName, PermissionContext $context): array {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        return $this->components->schemaBuilder->buildSchema($moduleName, $context);
    }
    public function create(string $moduleName, array $input, PermissionContext $context): int
    {
        [$module, $fields] = $this->resolveScopedModuleAndFields($moduleName, $input, $context);
        $this->guard->assertWriteAccess($module, $context, null, [], 'user', 'create');
        $this->guard->assertOperationMfaStepUp($context, $moduleName, 'create', $module->name);
        $this->guard->assertIdentityPrivilegeCeiling($module, $context, $input);
        $safeInput = $this->components->securityPolicy->sanitizeSideEffectInput($moduleName, $module, $input, $context);
        $transformed = $this->components->inputTransformer->transformInput($fields, $input);
        $this->components->polymorphicService->synchronizePolymorphicColumns($moduleName, $transformed);
        $policy = $this->components->securityPolicy;
        $policy->enforceHelpdeskWriteCompanyScope($moduleName, $fields, $transformed, $context, true);
        $data = $policy->sanitizeWriteFields($moduleName, $transformed, $context);
        $policy->enforceHelpdeskWriteCompanyScope($moduleName, $fields, $data, $context, true);
        $data = $this->components->lifecycleEnricher->prepareCreatePayload(
            $moduleName, $module, $fields, $data, $safeInput, $context, false
        );
        $autoKeys = $this->components->lifecycleEnricher->getAutoPrefixTargetFieldKeys($module, $fields);
        $preValFields = $autoKeys === [] ? $fields : array_values(array_filter(
            $fields, static fn(FieldMetadata $f): bool => !in_array($f->fieldKey, $autoKeys, true)
                || (isset($data[$f->fieldKey]) && $data[$f->fieldKey] !== '' && $data[$f->fieldKey] !== '[auto]')
        ));
        $this->validator->validate($preValFields, $data, $module->tableName, null, [], $context);
        $pdo = $this->persistence->getPdo();
        $enricher = $this->components->lifecycleEnricher;
        $newId = DuplicateBlockConcurrencyGuard::runTransactionalCreate(
            $pdo, $preValFields, $data, $module->tableName,
            function () use ($moduleName, $module, $fields, $data, $safeInput, $context, $pdo, $enricher): int {
                $data = $enricher->allocateCreatePrefixes($module, $fields, $data);
                $id = $this->persistence->insert($module, $data, $context);
                $enricher->handlePostCreateSideEffects($module, $id, $data, $safeInput, $context);
                $this->components->polymorphicService->withPermissionContext($context)->persistPolymorphicRelations(
                    $pdo, $module->id, $id, $data, $this->metadata, $fields, $module
                );
                $this->runPostPersistHooks($module, $id, $data, null, $context->actorUserId);
                $this->eventDispatcher->dispatch(new RecordCreatedEvent($moduleName, $id, $data, $context));
                return $id;
            }
        );
        $this->navigationService?->invalidateModule($moduleName, $module->tableName);
        return $newId;
    }
    public function update(string $moduleName, int $id, array $input, PermissionContext $context): void
    {
        [$module, $fields] = $this->resolveScopedModuleAndFields($moduleName, $input, $context);
        $tx = SqlTransactionManager::forPdo($this->persistence->getPdo());
        $diff = $tx->transactional(function () use ($moduleName, $module, $fields, $id, $input, $context): array {
            $snapshot = $this->persistence->fetchSnapshot($module, $id, $fields, null, [], true);
            $this->components->securityPolicy->assertNotSystemRecord($moduleName, $snapshot, 'modified');
            $this->assertRecordWritePermission($module, $snapshot, $context, 'update');
            $this->guard->assertOperationMfaStepUp($context, $moduleName, 'edit', $module->name);
            $this->guard->assertIdentityPrivilegeCeiling($module, $context, $input, $snapshot);
            $safeInput = $this->components->securityPolicy
                ->sanitizeSideEffectInput($moduleName, $module, $input, $context);
            $transformed = $this->components->inputTransformer->transformInput($fields, $input);
            $this->components->polymorphicService->synchronizePolymorphicColumns($moduleName, $transformed, $snapshot);
            $this->components->securityPolicy->enforceHelpdeskWriteCompanyScope(
                $moduleName, $fields, $transformed, $context, false
            );
            $data = $this->components->securityPolicy->sanitizeWriteFields($moduleName, $transformed, $context);
            $this->components->lifecycleEnricher->enrichUpdatePayload($module, $data, $safeInput, $snapshot, $context);
            $hookData = isset($safeInput['items']) && is_array($safeInput['items'])
                ? $data + ['items' => $safeInput['items']] : $data;
            $data = (new PostHookPayloadSanitizer($this->guard, $this->components->securityPolicy))
                ->runBeforeUpdate($this->workflowEngine, $module, $fields, $data, $hookData, $snapshot, $context);
            $this->validator->validate($fields, $data, $module->tableName, $id, $snapshot, $context);
            $computedDiff = $this->persistence->update($module, $id, $data, $fields);
            $this->handlePostUpdateSideEffects($module, $id, $data, $safeInput, $context);
            $this->components->polymorphicService->withPermissionContext($context)->persistPolymorphicRelations(
                $this->persistence->getPdo(), $module->id, $id, $data, $this->metadata, $fields, $module
            );
            $this->runPostPersistHooks($module, $id, $data, $snapshot, $context->actorUserId);
            if ($computedDiff !== []) {
                $this->eventDispatcher->dispatch(new RecordUpdatedEvent($moduleName, $id, $computedDiff, $context));
            }
            return $computedDiff;
        });
        if ($diff !== []) { $this->navigationService?->invalidateModule($moduleName, $module->tableName); }
    }
    public function delete(string $moduleName, int $id, PermissionContext $context, ?string $level = null): void
    {
        [$module, $fields] = $this->resolveScopedModuleAndFields($moduleName, $level ?? '', $context);
        $tx = SqlTransactionManager::forPdo($this->persistence->getPdo());
        $tx->transactional(function () use ($moduleName, $module, $fields, $id, $context): void {
            $snapshot = $this->persistence->fetchSnapshot($module, $id, $fields, null, [], true);
            $this->components->securityPolicy->assertNotSystemRecord($moduleName, $snapshot, 'deleted');
            $this->assertRecordWritePermission($module, $snapshot, $context, 'delete');
            $this->guard->assertOperationMfaStepUp($context, $moduleName, 'delete', $module->name);
            $tblPrefix = TierRegistry::extractTablePrefix(strtolower((string) ($module->tableName)));
            if ($module->isStructureModule()) {
                $this->components->structureService->assertStructureCanBeDeleted($id, $tblPrefix);
            } elseif ($module->isIdentityModule()) {
                $this->components->structureService->assertUserCanBeDeleted($id, $tblPrefix);
            }
            $this->workflowEngine?->executeBeforeHook($moduleName, 'before_delete', $snapshot, $snapshot, $context);
            $this->persistence->delete($module, $id, $fields);
            $this->components->polymorphicService->removePolymorphicRelations(
                $this->persistence->getPdo(), $module->id, $id, $this->metadata, $context
            );
            if ($module->isFieldDefinitionModule() && (string) ($snapshot['field_key'] ?? '') !== ''
                && (int) ($snapshot['module_id'] ?? 0) > 0
            ) {
                $this->components->fieldCleanupService->cleanupFieldReferences(
                    (string) $snapshot['field_key'], (int) $snapshot['module_id']
                );
            } elseif ($module->hasNestedSet) {
                $this->rebuildNestedSetForModule($module, [], $snapshot);
            }
            $this->components->postPersistDispatcher->dispatchDelete($module, $id, $snapshot, $context);
            $this->eventDispatcher->dispatch(new RecordDeletedEvent($moduleName, $id, $snapshot, $context));
        });
        $this->invalidateProfileCacheIfNeeded($moduleName, $id, $module);
        $this->navigationService?->invalidateModule($moduleName, $module->tableName);
    }
    public function updateRecordStatus(
        string $moduleName, int $id, int $status, PermissionContext $context, ?string $level = null
    ): void {
        $this->components->statusManager->updateRecordStatus($moduleName, $id, $status, $context, $level);
        $this->invalidateProfileCacheIfNeeded($moduleName, $id);
        $this->navigationService?->invalidateModule($moduleName);
    }
    public function invalidateNavigation(string $moduleName, string $tableName = ''): void {
        $this->navigationService?->invalidateModule($moduleName, $tableName);
    }
    public function updateSpecialAccess(string $moduleName, int $id, int $status, PermissionContext $context): void {
        $this->updateRecordStatus($moduleName, $id, $status, $context);
    }
    public function getTimeline(string $moduleName, int $id, PermissionContext $context, ?string $level = null): array {
        return $this->getTimelinePage($moduleName, $id, $context, 1, 500, $level)['events'];
    }
    /** @return array{events: list<array<string, mixed>>, total_count: int} */
    public function getTimelinePage(
        string $moduleName, int $id, PermissionContext $context, int $page = 1, int $limit = 0, ?string $level = null
    ): array {
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($level, $context);
        $this->components->recordReader->assertRecordAccess($moduleName, $id, $context, 'read', $safeLevel);
        if ($this->auditRepository === null) { return ['events' => [], 'total_count' => 0]; }
        $effLimit = $limit > 0
            ? $limit : RuntimeSettingResolver::getInt('timeline_page_limit', $this->persistence->getPdo());
        $auditModule = ($safeLevel !== null && $safeLevel !== '') ? "{$safeLevel}.{$moduleName}" : $moduleName;
        $params = [
            'module' => $moduleName, 'audit_module' => $auditModule, 'record_id' => $id,
            'page' => $page, 'limit' => $effLimit, 'level' => $safeLevel,
        ];
        return (new TimelineEventFieldFilter($this->guard))
            ->fetchAuthorizedPage($this->auditRepository, $this->metadata, $params, $context);
    }
    public function canAccessRecord(
        string $moduleName, int $id, PermissionContext $context, string $operation = 'read'
    ): bool { return $this->components->recordReader->canAccessRecord($moduleName, $id, $context, $operation); }
    public function listCalendarEvents(
        string $moduleName, string $start, string $end, PermissionContext $context, ?int $filterId = null,
        ?string $userId = null, ?\App\Core\Engine\Application\Dto\CalendarEventsFilterDto $advancedFilter = null
    ): array {
        return $this->components->calendarService->listCalendarEvents(
            $moduleName, $start, $end, $context, $filterId, $userId, $advancedFilter
        );
    }
    public function listCalendarUsers(
        string $moduleName, PermissionContext $context, ?int $filterId = null,
        ?\App\Core\Engine\Application\Dto\CalendarUsersQueryDto $query = null
    ): array { return $this->components->calendarService->listCalendarUsers($moduleName, $context, $filterId, $query); }
    public function listRelatedCalendarEvents(string $moduleName, int $id, ?PermissionContext $context = null): array {
        return $this->components->calendarService->listRelatedCalendarEvents($moduleName, $id, $context);
    }
    public function listRelatedWorkTimeRecords(string $moduleName, int $id, ?PermissionContext $context = null): array {
        return $this->components->calendarService->listRelatedWorkTimeRecords($moduleName, $id, $context);
    }
    /** @param array<string, mixed>|string $in @return array{0: ModuleMetadata, 1: array<int, FieldMetadata>} */
    private function resolveScopedModuleAndFields(
        string $moduleName, array|string $in, PermissionContext $context
    ): array {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $raw = $in;
        if (is_array($in)) {
            $tierVal = ModuleMetadata::matchesBootstrapCapability($moduleName, 'module_catalog')
                ? '' : ($in['tier'] ?? '');
            $raw = $in['_level'] ?? $in['level'] ?? $tierVal;
        }
        $levelStr = CrossTierBoundaryGuard::assertAndResolveLevel(is_string($raw) ? $raw : null, $context) ?? '';
        $module = $this->metadata->findModule(
            SystemLevelResolver::resolveModuleLookupName($moduleName, $levelStr, $this->metadata)
        );
        $fields = $this->metadata->findFields($module->id);
        if ($module->isPanelManaged() || $this->components->systemLevelResolver->isLevelScopedModule($moduleName)) {
            $tbl = $this->components->systemLevelResolver->resolveTableName($module, $levelStr);
            $module = $module->withTableName($tbl);
            $fields = $this->components->systemLevelResolver->adaptFieldsForLevel($fields, $levelStr);
        }
        return [$module, $fields];
    }
    /** @param array<string, mixed> $snapshot */
    private function assertRecordWritePermission(
        ModuleMetadata $m, array $snapshot, PermissionContext $ctx, string $act
    ): void {
        $this->guard->assertTargetRecordNotSuperuser($m, $ctx, $snapshot);
        $this->components->securityPolicy->assertHelpdeskCompanyIsolation($m, $snapshot, $ctx);
        $co = is_array($snapshot['co_owners'] ?? null) || is_string($snapshot['co_owners'] ?? null)
            ? $snapshot['co_owners'] : null;
        $this->guard->assertWriteAccess(
            $m, $ctx, (int) ($snapshot['owner'] ?? 0), $co,
            (string) ($snapshot['owner_type'] ?? 'user'), $act,
            $this->components->securityPolicy->resolveRecordStatus($snapshot)
        );
    }
    /** @param array<string, mixed> $data @param array<string, mixed> $safeInput */
    private function handlePostUpdateSideEffects(
        ModuleMetadata $m, int $id, array $data, array $safeInput, PermissionContext $ctx
    ): void {
        $this->syncIdentityStructuresOnUpdate($m, $id, $data, $safeInput, $ctx);
        $this->persistProfileMatrixOnUpdate($m, $id, $safeInput, $ctx);
        if (isset($safeInput['items']) && is_array($safeInput['items'])
            && ($m->hasLineItems || $this->guard->canField($ctx, $m->name, 'items', 'write'))
        ) {
            $this->components->lifecycleEnricher->saveLineItemsIfApplicable(
                $m, $id, $safeInput['items'], $ctx->actorUserId
            );
        }
        if ($m->isContactModule() && array_key_exists('organizations', $data)) {
            $this->components->lifecycleEnricher->syncContactOrganizationRelations($id, $data['organizations']);
        }
    }
    /** @param array<string, mixed> $data @param array<string, mixed> $safeInput */
    private function syncIdentityStructuresOnUpdate(
        ModuleMetadata $module, int $id, array $data, array $safeInput, PermissionContext $context
    ): void {
        if (!$module->isIdentityModule() || (!isset($safeInput['structures']) && !isset($data['structures']))
            || !$this->guard->canField($context, $module->name, 'structures', 'write')
        ) { return; }
        $tblPrefix = TierRegistry::extractTablePrefix($module->tableName);
        $this->components->structureService->syncUserStructures(
            $id, $safeInput['structures'] ?? $data['structures'], $tblPrefix
        );
    }
    /** @param array<string, mixed> $safeInput */
    private function persistProfileMatrixOnUpdate(
        ModuleMetadata $module, int $id, array $safeInput, PermissionContext $context
    ): void {
        if (!$module->isProfileModule()) { return; }
        $mods = $this->components->lifecycleEnricher->resolveMatrixPayload($safeInput, 'matrix_modules');
        $flds = $this->components->lifecycleEnricher->resolveMatrixPayload($safeInput, 'matrix_fields');
        if (is_array($mods) && is_array($flds) && $this->profileRepo !== null
            && $this->guard->canAction($context, 'manage_permissions', 'profiles')
        ) { $this->profileRepo->saveMatrix($id, $mods, $flds); }
        $this->invalidateProfileCacheIfNeeded($module->name, $id, $module);
    }
    private function invalidateProfileCacheIfNeeded(string $moduleName, int $id, ?ModuleMetadata $module = null): void {
        if (($module?->isProfileModule() ?? false)
            || ModuleMetadata::matchesBootstrapCapability($moduleName, 'profile_matrix')
        ) { $this->profileRepo?->invalidateCache($id); ProfilePermissionService::clearCompiledMatrixCache(); }
    }
    /** @param array<string, mixed> $data @param array<string, mixed>|null $snapshot */
    private function runPostPersistHooks(
        ModuleMetadata $module, int $id, array $data, ?array $snapshot = null, ?int $actorUserId = null
    ): void {
        $this->components->postPersistDispatcher->dispatch($module, $id, $data, $snapshot, $actorUserId);
        if ($module->hasNestedSet) { $this->rebuildNestedSetForModule($module, $data, $snapshot); }
    }
    /** @param array<string, mixed> $data @param array<string, mixed>|null $snapshot */
    private function rebuildNestedSetForModule(ModuleMetadata $module, array $data, ?array $snapshot = null): void {
        $tree = new NestedSetTreeService($this->persistence->getPdo());
        if (!$module->isMenuModule()) { $tree->rebuildTree($module->tableName, [], 'slug'); return; }
        $tiers = array_values(array_unique(array_filter([
            (int) ($snapshot['target_tier_id'] ?? 0), (int) ($data['target_tier_id'] ?? 0),
        ], static fn(int $tid): bool => $tid > 0)));
        if ($tiers === []) { $tree->rebuildMenuTree($module->tableName); return; }
        array_walk($tiers, static fn(int $tid) => $tree->rebuildMenuTree($module->tableName, $tid));
    }
}
