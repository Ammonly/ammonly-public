<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Application\Service\DefaultUserRoleAssignmentResolver;
use App\Core\Assistant\Application\Context\AiExecutionAttributionContext;
use App\Core\Engine\Application\{
    Persistence\UniversalPersistenceManager, Security\PermissionGuard, Security\PostHookPayloadSanitizer,
    Transformer\PolymorphicRelationTransformer, Validator\FieldDefinitionUiTypeValidator
};
use App\Core\Engine\Domain\{
    Exception\PermissionDeniedException, Exception\ValidationException,
    Model\FieldMetadata, Model\ModuleMetadata, Model\PermissionContext,
    Repository\InventoryRecordRepositoryInterface, Service\WorkflowEngineInterface
};
use App\Core\Engine\Infrastructure\{
    Repository\SqlInventoryRecordRepository, Repository\SqlMetadataRepository,
    Repository\SqlNestedSetTreeRepository, Schema\SqlTableSchemaHelper
};
use App\Core\Process\{
    Application\Service\StageTransitionOrchestrator, Infrastructure\Repository\SqlProcessMetadataRepository
};
use App\Core\Search\Application\Service\SearchIndexOptimizer;
use App\Core\Settings\Domain\Service\SettingsSecretMasker;
use App\Core\Sync\{Application\Service\SyncExecutionContext, Domain\Policy\SharedRecordPolicy};
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Application\Service\Support\MarketingRecordPayloadNormalizer;
use App\Modules\Map\Application\Service\MapGeocodingService;
use App\Modules\Profiles\Application\Service\ProfilePermissionService;
use App\Modules\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use Exception;

/** Handles record lifecycle enrichment, integration configurations, geocoding, and post-create side effects. */
final readonly class UniversalRecordLifecycleEnricher
{
    private UserDefaultAvatarGenerator $avatarGenerator;
    private SystemFieldsLifecycleHandler $fieldsHandler;
    private SystemModulesLifecycleHandler $modulesHandler;
    private PermissionGuard $guard;

    public function __construct(
        private UniversalRecordEnricher $enricher, private UniversalCalendarService $calendarService,
        private UniversalUserStructureService $structureService, private UniversalPersistenceManager $persistence,
        private ?WorkflowEngineInterface $workflowEngine = null,
        private ?PrefixGeneratorService $prefixGenerator = null,
        private ?MapGeocodingService $geocodingService = null,
        private ?ProfilePermissionRepositoryInterface $profileRepo = null,
        private ?InventoryRecordRepositoryInterface $inventoryRecordRepository = null,
        ?UserDefaultAvatarGenerator $avatarGenerator = null, ?SystemFieldsLifecycleHandler $fieldsHandler = null,
        ?SystemModulesLifecycleHandler $modulesHandler = null, ?PermissionGuard $permissionGuard = null
    ) {
        $this->avatarGenerator = $avatarGenerator ?? new UserDefaultAvatarGenerator(dirname(__DIR__, 5) . '/public');
        $this->guard = $permissionGuard ?? new PermissionGuard(profileRepo: $this->profileRepo);
        $pdo = $this->persistence->getPdo();
        $validator = new FieldDefinitionUiTypeValidator($pdo, new InlinePicklistCreationService($pdo));
        $metaRepo = $this->enricher->getMetadataRepository() ?? new SqlMetadataRepository($pdo);
        $this->fieldsHandler = $fieldsHandler ?? new SystemFieldsLifecycleHandler(
            $validator, new PhysicalFieldColumnSynchronizer($pdo), $metaRepo, new SearchIndexOptimizer($pdo)
        );
        $this->modulesHandler = $modulesHandler ?? new SystemModulesLifecycleHandler($pdo);
    }

    /** Prepares and enriches payload before record creation. */
    public function prepareCreatePayload(
        string $moduleName, ModuleMetadata $module, array $fields, array $data, array $input,
        PermissionContext $context, bool $allocatePrefixes = true
    ): array {
        if ($module->isContactModule()) { $this->enrichContactFormattedName($data, $input); }
        $this->avatarGenerator->ensureUserAvatar($moduleName, $data);
        $data = (new PostHookPayloadSanitizer($this->guard, new UniversalRecordSecurityPolicy($this->guard)))
            ->runBeforeCreate($this->workflowEngine, $module, $fields, $data, $context);
        if ($module->isFieldDefinitionModule()) { $this->fieldsHandler->prepareCreate($data, $input, $context); }
        if ($module->isModuleCatalog()) { $this->modulesHandler->prepareCreate($data, $input); }
        if ($module->isIntegrationModule()) { $this->processIntegrationLifecycle($data, null, $module->tableName); }
        if ($allocatePrefixes && $this->prefixGenerator !== null) {
            $data = $this->prefixGenerator->generateForCreate($module, $fields, $data);
        }
        $deferredAutoKeys = $allocatePrefixes ? [] : $this->getAutoPrefixTargetFieldKeys($module, $fields);
        $this->ensureAutonumberAndOwnerDefaults($module, $fields, $data, $context, $deferredAutoKeys);
        $data = $this->applyDomainModuleCreateRules($module, $data, $input, $context);
        $this->applyProcessEnrichment($moduleName, $module->tableName, null, $data, []);
        return $data;
    }

    /** Allocates sequential prefix numbers inside the insert transaction so failed validation leaves zero gaps. */
    public function allocateCreatePrefixes(ModuleMetadata $module, array $fields, array $data): array
    {
        if ($this->prefixGenerator !== null) {
            $data = $this->prefixGenerator->generateForCreate($module, $fields, $data);
        }
        $this->populateAutonumberAndSharedFields($module, $fields, $data);

        return $data;
    }

    /** @param array<int, FieldMetadata> $fields @return list<string> */
    public function getAutoPrefixTargetFieldKeys(ModuleMetadata $module, array $fields): array
    {
        return $this->prefixGenerator !== null
            ? $this->prefixGenerator->resolveAutoTargetFieldKeys($module, $fields) : [];
    }

    private function applyDomainModuleCreateRules(
        ModuleMetadata $module, array $data, array $input, ?PermissionContext $context = null
    ): array {
        if ($this->geocodingService !== null && $module->supportsGeocoding()) { $this->autoGeocodeRecordData($data); }
        if ($module->isCalendarModule()) { $data['status'] = 'planned'; }
        if ($module->isIdentityModule()) {
            $data = $this->enrichUserAccountDefaults($module->tableName, $data, $input);
        }
        if ($this->isModuleType($module, 'lockout')) {
            (new AccountLockoutLifecycleHandler($this->persistence->getPdo()))->prepareCreate($module, $data, $input);
        }
        foreach (CrudPostPersistHookDispatcher::getCreateFieldDefaults($module->name) as $defKey => $defVal) {
            $data[$defKey] = empty($data[$defKey]) ? $defVal : $data[$defKey];
        }
        MarketingRecordPayloadNormalizer::normalizeForCreate($module, $data, $input, $context);
        return $data;
    }

    /** Handles post-creation side effects and relational synchronizations. */
    public function handlePostCreateSideEffects(
        ModuleMetadata $module, int $newId, array $data, array $input, PermissionContext $context
    ): void {
        if ($module->isFieldDefinitionModule()) { $this->fieldsHandler->handlePostCreate($data); }
        if ($module->isModuleCatalog()) { $this->modulesHandler->handlePostCreate($newId, $data, $context); }
        if ($module->isCalendarModule() && !empty($data['parent_id'])) {
            $parentId = (int) $data['parent_id'];
            $this->calendarService->markParentCalendarEventPostponed($parentId, $context, $module->tableName);
        }
        $this->syncIdentityStructuresPostCreate($module, $newId, $data, $input, $context);
        if ($module->isProfileModule()) { $this->handleProfilePostCreateSideEffects($newId, $input, $context); }
        if ($module->isPicklistModule() && !empty($input['duplicate_from'])) {
            $this->copyPicklistValues((int) $input['duplicate_from'], $newId, $context->actorUserId);
        }
        if (isset($input['items']) && is_array($input['items'])
            && $this->guard->canField($context, $module->name, 'items', 'write')
        ) {
            $this->saveInventoryItemsIfApplicable($module, $newId, $input['items'], $context->actorUserId);
        }
        if ($module->isContactModule() && array_key_exists('organizations', $data)) {
            $this->syncContactOrganizationRelations($newId, $data['organizations']);
        }
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $input */
    private function syncIdentityStructuresPostCreate(
        ModuleMetadata $module, int $newId, array $data, array $input, PermissionContext $context
    ): void {
        if (!$module->isIdentityModule() || (!isset($input['structures']) && !isset($data['structures']))
            || !$this->guard->canField($context, $module->name, 'structures', 'write')
        ) { return; }
        $tblPrefix = TierRegistry::extractTablePrefix($module->tableName)
            ?? (preg_match('/^([ptcshau]_)/', $module->tableName, $m) === 1 ? $m[1] : null);
        $this->structureService->syncUserStructures($newId, $input['structures'] ?? $data['structures'], $tblPrefix);
    }

    private function handleProfilePostCreateSideEffects(int $newId, array $input, PermissionContext $context): void
    {
        $mods = $this->resolveMatrixPayload($input, 'matrix_modules');
        $flds = $this->resolveMatrixPayload($input, 'matrix_fields');
        if ((!is_array($mods) || !is_array($flds)) && empty($input['duplicate_from'])) { return; }
        if (!$this->guard->canAction($context, 'manage_permissions', 'profiles')) {
            throw PermissionDeniedException::superuserRequired('profiles');
        }
        if ($this->profileRepo === null) { return; }
        is_array($mods) && is_array($flds)
            ? $this->profileRepo->saveMatrix($newId, $mods, $flds)
            : $this->profileRepo->copyPermissions((int) $input['duplicate_from'], $newId);
        ProfilePermissionService::clearCompiledMatrixCache();
    }

    /** Enriches write payload before record update. */
    public function enrichUpdatePayload(
        ModuleMetadata|string $module, array &$data, array $input, array $snapshot, ?PermissionContext $context = null
    ): void {
        $moduleName = is_string($module) ? $module : $module->name;
        if ($this->isModuleType($module, 'contact')) { $this->enrichContactFormattedName($data, $input, $snapshot); }
        $this->avatarGenerator->ensureUserAvatar($moduleName, $data, $snapshot);
        if ($this->isModuleType($module, 'fields')) {
            $this->fieldsHandler->enrichUpdate($data, $input, $snapshot, $context);
        }
        if ($this->isModuleType($module, 'integration')) {
            $tableName = is_string($module) ? null : $module->tableName;
            $this->processIntegrationLifecycle($data, $snapshot, $tableName);
        }
        if ($this->geocodingService !== null && $this->isModuleType($module, 'geo')) {
            $this->autoGeocodeRecordData($data, $snapshot);
        }
        if ($this->isModuleType($module, 'calendar')) { $this->protectCalendarStatus($data, $snapshot); }
        if ($this->isModuleType($module, 'lockout')) {
            (new AccountLockoutLifecycleHandler($this->persistence->getPdo()))
                ->enrichUpdate($data, $input, $snapshot, $context);
        }
        MarketingRecordPayloadNormalizer::normalizeForUpdate($module, $data);
        $tblName = $module instanceof ModuleMetadata ? $module->tableName : '';
        $this->applyProcessEnrichment(
            $moduleName, $tblName, isset($snapshot['id']) ? (int) $snapshot['id'] : null, $data, $snapshot
        );
        $this->removeUnchangedPasswordFields($data, $input);
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $snapshot */
    private function applyProcessEnrichment(
        string $mod, string $table, ?int $recId, array &$data, array $snapshot
    ): void {
        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($table)));
        $repo = new SqlProcessMetadataRepository($this->persistence->getPdo(), $prefix);
        (new StageTransitionOrchestrator($repo))->enrichWritePayload($mod, $recId, $data, $snapshot, $prefix);
    }

    private function isModuleType(ModuleMetadata|string $module, string $type): bool
    {
        $name = is_string($module) ? $module : $module->name;
        $modObj = $module instanceof ModuleMetadata ? $module
            : new ModuleMetadata(0, 'crud', $name, '', '', '', '', '1.0', true, '', '', '', 'id');
        return match ($type) {
            'contact' => $modObj->isContactModule(), 'fields' => $modObj->isFieldDefinitionModule(),
            'integration' => $modObj->isIntegrationModule(), 'geo' => $modObj->supportsGeocoding(),
            'calendar' => $modObj->isCalendarModule(),
            'lockout' => ModuleMetadata::matchesBootstrapCapability($name, 'account_lockout'),
            default => false,
        };
    }

    private function enrichContactFormattedName(array &$data, array $input, ?array $snapshot = null): void
    {
        $first = (string) ($data['first_name'] ?? $input['first_name'] ?? $snapshot['first_name'] ?? '');
        $last = (string) ($data['last_name'] ?? $input['last_name'] ?? $snapshot['last_name'] ?? '');
        if (($fn = trim("{$first} {$last}")) !== '') {
            $data['formatted_name'] = $fn;
        }
    }

    /** @param array<int, FieldMetadata> $fields @param list<string> $skipAutonumberKeys */
    private function ensureAutonumberAndOwnerDefaults(
        ModuleMetadata $module, array $fields, array &$data, PermissionContext $context, array $skipAutonumberKeys = []
    ): void {
        if (empty($data['owner']) && $context->actorUserId > 0) { $data['owner'] = $context->actorUserId; }
        $aiCreatorId = AiExecutionAttributionContext::currentAiCreatorUserId();
        if ($aiCreatorId !== null && $aiCreatorId > 0) {
            $data['created_by'] = $aiCreatorId;
        } elseif (empty($data['created_by']) && $context->actorUserId > 0) {
            $data['created_by'] = $context->getAuditActorUserId();
        }
        if (ModuleMetadata::matchesBootstrapCapability($module->name, 'cms_page') && empty($data['name'])) {
            $data['name'] = (string) ($data['title'] ?? '');
        }
        if (ModuleMetadata::matchesBootstrapCapability($module->name, 'menu_navigation') && empty($data['name'])) {
            $data['name'] = (string) ($data['label'] ?? '');
        }
        $this->populateDerivedCodeSlugs($module, $data);
        $this->populateAutonumberAndSharedFields($module, $fields, $data, $skipAutonumberKeys);
    }

    /** @param array<string, mixed> $data */
    private function populateDerivedCodeSlugs(ModuleMetadata $module, array &$data): void
    {
        $repo = new SqlNestedSetTreeRepository($this->persistence->getPdo());
        if (ModuleMetadata::matchesBootstrapCapability($module->name, 'slug_from_label')
            && trim((string) ($data['name'] ?? '')) === '' && trim((string) ($data['label'] ?? '')) !== ''
        ) {
            $data['name'] = $repo->resolveUniqueCodeSlug($module->tableName, 'name', (string) $data['label']);
        }
        if (ModuleMetadata::matchesBootstrapCapability($module->name, 'widget_key_from_title')
            && trim((string) ($data['widget_key'] ?? '')) === '' && trim((string) ($data['title'] ?? '')) !== ''
        ) {
            $data['widget_key'] = $repo->resolveUniqueCodeSlug(
                $module->tableName, 'widget_key', (string) $data['title']
            );
        }
    }

    /** @param array<int, FieldMetadata> $fields @param list<string> $skipAutonumberKeys */
    private function populateAutonumberAndSharedFields(
        ModuleMetadata $module, array $fields, array &$data, array $skipAutonumberKeys = []
    ): void {
        $prefix = strtoupper(substr($module->tableAlias !== '' ? $module->tableAlias : $module->name, 0, 3));
        foreach ($fields as $f) {
            if ($f->uitypeName === 'autonumber' && empty($data[$f->fieldKey])
                && !in_array($f->fieldKey, $skipAutonumberKeys, true)
            ) {
                $data[$f->fieldKey] = $prefix . '/' . date('Y') . '/' . random_int(10000, 99999);
            } elseif ($f->fieldKey === SharedRecordPolicy::FIELD_KEY) {
                $data['is_shared'] = SharedRecordPolicy::resolveSubmittedOrDefault(
                    $data['is_shared'] ?? null, $module->tableName, SyncExecutionContext::isOriginatingFromSync()
                );
            }
        }
    }

    private function protectCalendarStatus(array &$data, array $snapshot): void
    {
        $status = isset($data['status']) ? (string) $data['status'] : null;
        $oldStatus = (string) ($snapshot['status'] ?? '');
        if ($status !== null && $status !== $oldStatus && in_array($status, ['in_progress', 'overdue'], true)) {
            $data['status'] = $oldStatus;
        }
    }

    /** @param array<string, mixed> $data @param array<string, mixed>|null $snapshot @throws ValidationException */
    public function processIntegrationLifecycle(
        array &$data, ?array $snapshot = null, ?string $tableName = null
    ): void {
        (new IntegrationLifecyclePolicyGuard($this->persistence->getPdo()))->enforce($data, $snapshot, $tableName);
    }

    /** @param array<string, mixed> $data */
    public function autoGeocodeRecordData(array &$data, ?array $snapshot = null): void
    {
        if (!empty($data['address_latitude']) && !empty($data['address_longitude'])) { return; }
        $parts = [];
        foreach (['street', 'building_number', 'postal_code', 'city', 'country'] as $k) {
            $parts[$k] = trim((string) ($data['address_' . $k] ?? $snapshot['address_' . $k] ?? ''));
        }
        $missing = empty($snapshot['address_latitude']) || empty($snapshot['address_longitude']);
        $changed = isset($data['address_street']) || isset($data['address_city']) || isset($data['address_country'])
            || isset($data['address_building_number']) || isset($data['address_postal_code']);
        if (($parts['street'] === '' && $parts['city'] === '') || ($snapshot !== null && !$missing && !$changed)) {
            return;
        }
        try {
            $points = $this->geocodingService?->searchAddress(trim(implode(' ', array_filter($parts))), 1);
            if (!empty($points[0])) {
                $data['address_latitude'] = $points[0]->latitude;
                $data['address_longitude'] = $points[0]->longitude;
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    public function saveInventoryItemsIfApplicable(
        ModuleMetadata $module, int $recordId, array $items, int $owner
    ): void {
        if ($module->tableName === '' || !str_ends_with($module->tableName, '_records')) { return; }
        $invTable = (string) preg_replace('/_records$/', '_inventory', $module->tableName);
        $invRepo = $this->inventoryRecordRepository ?? new SqlInventoryRecordRepository($this->persistence->getPdo());
        try {
            $invRepo->saveItems($invTable, $recordId, $items, $owner);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /** @return list<array<string, mixed>>|null */
    public function resolveMatrixPayload(array $input, string $key): ?array {
        if (isset($input[$key]) && is_array($input[$key])) { return $input[$key]; }
        $raw = $input[$key . '_json'] ?? null;
        $decoded = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : null;
    }
    public function copyPicklistValues(int $sourceId, int $targetId, int $actorId): void {
        (new SqlNestedSetTreeRepository($this->persistence->getPdo()))
            ->copyPicklistValues($sourceId, $targetId, $actorId);
    }
    public function syncContactOrganizationRelations(int $contactId, mixed $orgRef): void {
        $p = PolymorphicRelationTransformer::parse($orgRef);
        (new SqlNestedSetTreeRepository($this->persistence->getPdo()))
            ->syncContactOrganizationRelations($contactId, $p['module'] ?? null, (int) ($p['id'] ?? 0));
    }
    private function enrichUserAccountDefaults(string $tableName, array $data, array $input): array {
        $rawPass = (string) ($input['password_hash'] ?? $input['password'] ?? bin2hex(random_bytes(32)));
        $data['password_hash'] = empty($data['password_hash'])
            ? password_hash($rawPass, PASSWORD_DEFAULT) : $data['password_hash'];
        $data['locale'] = empty($data['locale']) ? 'pl' : (string) $data['locale'];
        $data['timezone'] = empty($data['timezone']) ? 'Europe/Warsaw' : (string) $data['timezone'];
        $data['status'] = empty($data['status']) ? 'active' : (string) $data['status'];
        $pdo = $this->persistence->getPdo();
        $prefix = TierRegistry::extractTablePrefix(strtolower($tableName));
        $cols = $tableName !== '' ? SqlTableSchemaHelper::getTableColumns($pdo, $tableName) : [];
        if ($prefix === null) { return $data; }
        $defaults = DefaultUserRoleAssignmentResolver::resolve($pdo, $prefix);
        foreach (['profile_id', 'access_id', 'structure_id'] as $col) {
            if (empty($data[$col]) && ($cols === [] || isset($cols[$col])) && $defaults[$col] !== null) {
                $data[$col] = $defaults[$col];
            }
        }
        return $data;
    }
    private function removeUnchangedPasswordFields(array &$data, array $input = []): void {
        foreach ($data as $key => $val) {
            $rawInput = $input[$key] ?? null;
            $isMasked = (is_string($val) && SettingsSecretMasker::isMaskPlaceholder($val))
                || (is_string($rawInput) && SettingsSecretMasker::isMaskPlaceholder($rawInput));
            $isSecret = $key === 'password_hash' || $key === 'password'
                || str_ends_with($key, '_hash') || str_contains($key, 'password') || str_contains($key, 'secret');
            if (($val === null && ($isSecret || $isMasked)) || $isMasked) { unset($data[$key]); }
        }
    }
}
