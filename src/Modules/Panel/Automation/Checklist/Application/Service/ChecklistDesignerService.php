<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClientInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistEnforcementMode;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistItemDefinition;
use App\Modules\Panel\Automation\Checklist\Domain\Repository\ChecklistRepositoryInterface;
use App\Modules\Panel\Automation\Checklist\Infrastructure\Repository\SqlChecklistModuleCatalogQuery;
use Closure;

/**
 * Application service backing the visual Checklist Designer (`?view_mode=tree`),
 * providing stage discovery, fast Enter-to-add item creation, and bulk stage/item reordering.
 *
 * @package App\Modules\Panel\Automation\Checklist\Application\Service
 */
final readonly class ChecklistDesignerService
{
    private const string MODULE_NAME = 'checklist';
    private const string OPTIONAL_MODE = 'optional';
    private const string DEFAULT_STAGE_FIELD = 'status';

    private ?PermissionGuard $guard;
    private ChecklistDependencyGuard $dependencyGuard;
    private ?Closure $remoteInstanceResolver;

    public function __construct(
        private ChecklistRepositoryInterface $checklistRepo,
        private SqlChecklistModuleCatalogQuery $catalogQuery,
        private UniversalCrudServiceInterface $crudService,
        ?PermissionGuard $guard = null,
        ?ChecklistDependencyGuard $dependencyGuard = null,
        private ?RemoteInstanceApiClientInterface $remoteClient = null,
        ?callable $remoteInstanceResolver = null,
    ) {
        $this->guard = $guard;
        $this->dependencyGuard = $dependencyGuard ?? new ChecklistDependencyGuard($this->checklistRepo);
        $this->remoteInstanceResolver = $remoteInstanceResolver !== null
            ? Closure::fromCallable($remoteInstanceResolver)
            : null;
    }

    /** @return array<string, mixed> */
    public function getDesignerPayload(
        ?string $targetModule, ?string $stageField, ?int $focusRecordId,
        PermissionContext $context, ?string $requestedTier = null
    ): array {
        $this->assertCanView($context);
        [$tier, $prefix] = $this->resolveEffectiveTierAndPrefix($context, $requestedTier);
        $remote = $this->tryFetchRemoteDesigner($tier, $targetModule, $stageField, $focusRecordId, $context);

        return $remote
            ?? $this->buildLocalDesignerPayload($tier, $prefix, $targetModule, $stageField, $focusRecordId, $context);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function quickCreateItem(
        array $input, PermissionContext $context, ?string $requestedTier = null
    ): array {
        if ($this->guard === null || !$this->guard->canAction($context, 'create', self::MODULE_NAME)) {
            throw new PermissionDeniedException('You do not have permission to create checklist items.');
        }
        [$tier, $prefix] = $this->resolveEffectiveTierAndPrefix($context, $requestedTier);
        $remote = $this->tryRemotePost(
            $tier, '/engine/checklist/quick-create', [...$input, 'tier' => $tier->value], $context
        );

        return $remote ?? $this->createLocalItem($input, $tier, $prefix, $context);
    }

    /**
     * @param list<array{id: int, sort_order: int, stage_value?: string, parent_id?: ?int}> $items
     * @return array<string, mixed>
     */
    public function reorderItems(
        string $targetModule, array $items, PermissionContext $context, ?string $requestedTier = null
    ): array {
        if ($this->guard === null || !$this->guard->canAction($context, 'update', self::MODULE_NAME)) {
            throw new PermissionDeniedException('You do not have permission to reorder checklist items.');
        }
        [$tier, $prefix] = $this->resolveEffectiveTierAndPrefix($context, $requestedTier);
        $remote = $this->tryRemotePost($tier, '/engine/checklist/reorder', [
            'target_module' => $targetModule, 'items' => $items, 'tier' => $tier->value,
        ], $context);
        if ($remote !== null) {
            return $remote;
        }
        $this->assertValidParentHierarchy($targetModule, $items, $prefix);
        $this->checklistRepo->reorderItems($items, $prefix, $targetModule);

        return $this->getDesignerPayload($targetModule, null, null, $context, $tier->value);
    }

    /** @return array<string, mixed> */
    private function buildLocalDesignerPayload(
        AppTier $tier, string $prefix, ?string $targetModule,
        ?string $stageField, ?int $focusRecordId, PermissionContext $context
    ): array {
        $focusedItem = ($focusRecordId !== null && $focusRecordId > 0)
            ? $this->checklistRepo->findItemById($focusRecordId, $prefix) : null;
        $modules = $this->catalogQuery->listTargetModules($tier->value, $prefix);
        $selectedModule = $this->pickSelectedModule($targetModule, $focusedItem, $modules);
        $items = $selectedModule !== ''
            ? $this->checklistRepo->findItemsByModule($selectedModule, false, $prefix) : [];
        $picklistFields = $selectedModule !== ''
            ? $this->checklistRepo->findPicklistFieldsForModule($selectedModule, $prefix) : [];
        $selectedStageField = $this->pickStageField($stageField, $focusedItem, $items, $picklistFields);
        $stages = ($selectedModule !== '' && $selectedStageField !== '')
            ? $this->checklistRepo->findStageOptionsForModuleField($selectedModule, $selectedStageField, $prefix) : [];
        $conditionFields = $selectedModule !== ''
            ? $this->catalogQuery->listConditionFieldsForModule($selectedModule, $prefix) : [];

        return [
            'tier' => $tier->value, 'modules' => $modules, 'selected_module' => $selectedModule,
            'picklist_fields' => $picklistFields, 'selected_stage_field' => $selectedStageField,
            'stages' => $stages, 'condition_fields' => $conditionFields, 'focused_record_id' => $focusedItem?->id,
            'items' => array_map(static fn(ChecklistItemDefinition $item): array => $item->toArray(), $items),
            'permissions' => $this->buildPermissionsMap($context),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function createLocalItem(
        array $input,
        AppTier $tier,
        string $prefix,
        PermissionContext $context
    ): array {
        $targetModule = trim((string) ($input['target_module'] ?? ''));
        $stageField = trim((string) ($input['stage_field'] ?? self::DEFAULT_STAGE_FIELD));
        $stageValue = trim((string) ($input['stage_value'] ?? ''));
        $name = trim((string) ($input['name'] ?? ''));
        $existing = $this->checklistRepo->findItemsByModule($targetModule, false, $prefix);
        $mode = ChecklistEnforcementMode::fromString((string) ($input['enforcement_mode'] ?? self::OPTIONAL_MODE));

        $newId = $this->crudService->create(self::MODULE_NAME, [
            '_level'                => $tier->value,
            'task_code'             => $this->generateTaskCode($targetModule, $stageValue),
            'name'                  => $name,
            'target_module'         => $targetModule,
            'stage_field'           => $stageField,
            'stage_value'           => $stageValue,
            'enforcement_mode'      => $mode->value,
            'weight'                => max(0, min(100, (int) ($input['weight'] ?? 10))),
            'sort_order'            => $this->calculateNextSortOrder($existing, $stageValue),
            'is_active'             => 1,
            'parent_id'             => $input['parent_id'] ?? null,
            'depends_on_id'         => $input['depends_on_id'] ?? null,
            'hint_text'             => $input['hint_text'] ?? null,
            'stage_hint_text'       => $input['stage_hint_text'] ?? null,
            'visibility_conditions' => $input['visibility_conditions'] ?? null,
            'completion_conditions' => $input['completion_conditions'] ?? null,
        ], $context);
        $created = $this->checklistRepo->findItemById($newId, $prefix);

        return [
            'created_id' => $newId,
            'item'       => $created?->toArray(),
            'designer'   => $this->getDesignerPayload($targetModule, $stageField, $newId, $context, $tier->value),
        ];
    }

    /**
     * @param list<array{id: int, sort_order: int, stage_value?: string, parent_id?: ?int}> $items
     */
    private function assertValidParentHierarchy(string $targetModule, array $items, string $prefix): void
    {
        $nextParentMap = [];
        foreach ($this->checklistRepo->findItemsByModule($targetModule, false, $prefix) as $existing) {
            $nextParentMap[$existing->id] = $existing->parentId;
        }
        foreach ($items as $entry) {
            $id = (int) ($entry['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $parentRaw = $entry['parent_id'] ?? null;
            $parentId = is_numeric($parentRaw) && (int) $parentRaw > 0 ? (int) $parentRaw : null;
            $nextParentMap[$id] = $parentId;
            if ($parentId === null) {
                continue;
            }
            $errors = $this->dependencyGuard->validateChecklistPayload(
                ['target_module' => $targetModule, 'parent_id' => $parentId],
                $id,
                $prefix
            );
            if ($errors !== []) {
                throw new ValidationException($errors);
            }
        }
        $this->assertNoParentCycles($nextParentMap);
    }

    /** @param array<int, ?int> $parentMap */
    private function assertNoParentCycles(array $parentMap): void
    {
        foreach (array_keys($parentMap) as $startId) {
            $visited = [$startId => true];
            $curr = $parentMap[$startId] ?? null;
            while ($curr !== null && $curr > 0) {
                if (isset($visited[$curr])) {
                    throw new ValidationException(['parent_id' => 'Circular parent hierarchy detected.']);
                }
                $visited[$curr] = true;
                $curr = $parentMap[$curr] ?? null;
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function tryFetchRemoteDesigner(
        AppTier $tier, ?string $targetModule, ?string $stageField, ?int $focusRecordId, PermissionContext $context
    ): ?array {
        $instance = $this->resolveCrossTierInstance($tier);
        if ($instance === null) {
            return null;
        }
        $query = array_filter([
            'tier' => $tier->value, 'target_module' => $targetModule,
            'stage_field' => $stageField, 'record_id' => $focusRecordId,
        ], static fn(mixed $val): bool => $val !== null && $val !== '');

        $base = $this->remoteClient ?? new RemoteInstanceApiClient();
        $client = $base instanceof RemoteInstanceApiClient ? $base->withActorContext($context) : $base;
        $res = $client->get($instance, '/engine/checklist/designer', $query);
        $data = is_array($res['data'] ?? null) ? $res['data'] : $res;
        $data['permissions'] = $this->buildPermissionsMap($context);

        return $data;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed>|null */
    private function tryRemotePost(
        AppTier $tier,
        string $endpoint,
        array $payload,
        ?PermissionContext $context = null,
    ): ?array {
        $instance = $this->resolveCrossTierInstance($tier);
        if ($instance === null) {
            return null;
        }
        $base = $this->remoteClient ?? new RemoteInstanceApiClient();
        $client = $base instanceof RemoteInstanceApiClient ? $base->withActorContext($context) : $base;
        $res = $client->post($instance, $endpoint, $payload);

        return is_array($res['data'] ?? null) ? $res['data'] : $res;
    }

    private function resolveCrossTierInstance(AppTier $tier): ?UserInstance
    {
        if ($this->remoteInstanceResolver !== null) {
            $resolved = ($this->remoteInstanceResolver)($tier->value);
            return $resolved instanceof UserInstance ? $resolved : null;
        }

        return SystemLevelResolver::resolveCrossTierInstance($tier->value);
    }

    /** @return array{can_create: bool, can_update: bool, can_delete: bool} */
    private function buildPermissionsMap(PermissionContext $context): array
    {
        if ($this->guard === null) {
            return ['can_create' => false, 'can_update' => false, 'can_delete' => false];
        }

        return [
            'can_create' => $this->guard->canAction($context, 'create', self::MODULE_NAME),
            'can_update' => $this->guard->canAction($context, 'update', self::MODULE_NAME),
            'can_delete' => $this->guard->canAction($context, 'delete', self::MODULE_NAME),
        ];
    }

    private function assertCanView(PermissionContext $context): void
    {
        if ($this->guard === null || !$this->guard->canView($context, self::MODULE_NAME)) {
            throw new PermissionDeniedException('You do not have permission to view Checklist configuration.');
        }
    }

    /** @return array{0: AppTier, 1: string} */
    private function resolveEffectiveTierAndPrefix(PermissionContext $context, ?string $requestedTier): array
    {
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($requestedTier, $context);
        $hostTier = (new TierPrefixResolver())->resolveTier();
        if (!$hostTier->isControlPlane()) {
            return [$hostTier, $hostTier->prefix()];
        }
        if ($safeLevel === null && $context->actorTierId === AppTier::from('panel')->tierId()) {
            $sessionLevel = SystemLevelResolver::resolveSessionLevel(AppTier::PREFIX_PANEL);
            $safeLevel = ($sessionLevel !== null && $sessionLevel !== 'panel' && $sessionLevel !== 'admin')
                ? $sessionLevel
                : AppTier::from('workspace')->value;
        }
        $tier = ($safeLevel !== null ? AppTier::tryFromProfile($safeLevel) : null)
            ?? AppTier::tryFromTierId($context->actorTierId)
            ?? AppTier::from('workspace');

        return [$tier, $tier->prefix()];
    }

    /**
     * @param list<array{name: string, label: string, tier: string, icon_class: string, checklist_count: int}> $modules
     */
    private function pickSelectedModule(
        ?string $requestedModule,
        ?ChecklistItemDefinition $focusedItem,
        array $modules
    ): string {
        $clean = trim((string) $requestedModule);
        if (($focusedItem !== null && $focusedItem->targetModule !== '') || $clean !== '') {
            return ($focusedItem !== null && $focusedItem->targetModule !== '') ? $focusedItem->targetModule : $clean;
        }
        foreach ($modules as $mod) {
            if ($mod['checklist_count'] > 0) {
                return $mod['name'];
            }
        }

        return $modules[0]['name'] ?? 'opportunities';
    }

    /**
     * @param list<ChecklistItemDefinition>                                   $items
     * @param list<array{field_key: string, label: string, picklist_id: int}> $picklistFields
     */
    private function pickStageField(
        ?string $requestedField,
        ?ChecklistItemDefinition $focusedItem,
        array $items,
        array $picklistFields
    ): string {
        $clean = trim((string) $requestedField);
        if ($clean !== '') {
            return $clean;
        }
        if ($focusedItem !== null && $focusedItem->stageField !== '') {
            return $focusedItem->stageField;
        }

        return $items[0]->stageField ?? ($picklistFields[0]['field_key'] ?? self::DEFAULT_STAGE_FIELD);
    }

    /**
     * @param list<ChecklistItemDefinition> $existing
     */
    private function calculateNextSortOrder(array $existing, string $stageValue): int
    {
        $maxSort = 0;
        foreach ($existing as $item) {
            if ($item->stageValue === $stageValue && $item->sortOrder > $maxSort) {
                $maxSort = $item->sortOrder;
            }
        }

        return $maxSort + 10;
    }

    private function generateTaskCode(string $targetModule, string $stageValue): string
    {
        $modSlug = strtoupper(substr((string) preg_replace('/[^a-zA-Z0-9]/', '', $targetModule), 0, 6)) ?: 'CHK';
        $stgSlug = strtoupper(substr((string) preg_replace('/[^a-zA-Z0-9]/', '', $stageValue), 0, 6)) ?: 'STG';

        return sprintf('%s_%s_%s', $modSlug, $stgSlug, strtoupper(bin2hex(random_bytes(3))));
    }
}
