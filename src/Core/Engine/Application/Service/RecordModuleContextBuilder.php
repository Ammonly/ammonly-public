<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Modules\Panel\Automation\Checklist\Domain\Repository\ChecklistRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use PDOException;

/**
 * Builds module context including extension tabs, MM relations, and lookup options for UI rendering.
 */
final readonly class RecordModuleContextBuilder
{
    public function __construct(
        private MetadataRepositoryInterface           $metadataRepository,
        private ?ProfilePermissionRepositoryInterface $profileRepo = null,
        private ?PermissionGuard                      $guard = null,
        private ?ChecklistRepositoryInterface         $checklistRepo = null,
    ) {
    }

    /**
     * Builds full context array for a module.
     *
     * @param string            $moduleName      Module machine name or numeric ID.
     * @param PermissionContext $context         Security context.
     * @param bool              $requireWritable If write access is required.
     * @return array<string, mixed> Module context payload.
     */
    public function buildModuleContext(
        string $moduleName,
        PermissionContext $context,
        bool $requireWritable = false,
        ?string $level = null
    ): array {
        $panelPrefix = AppTier::controlPlane()->prefix();
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $safeLevel = \App\Core\Engine\Presentation\Api\Support\RemoteCrudAccessGuard::normalizeEffectiveModuleLevel(
            $moduleName,
            $level,
            CrossTierBoundaryGuard::assertAndResolveLevel($level, $context)
        );
        $meta = $this->metadataRepository;
        $lookupName = $this->resolveLookupModuleName($meta, $moduleName, $safeLevel);
        $module = ctype_digit($lookupName)
            ? $meta->findModuleById((int) $lookupName)
            : $meta->findModule($lookupName);

        $this->assertModuleAccess($module, $context, $requireWritable);

        $mmRelations = $meta->findMmRelationsBySourceModule($module->id);
        $rel1mList = $meta->findRelationsBySourceModule($module->id);
        $module = $this->enrichModuleExtensionTabs($module, $mmRelations, $context, $rel1mList);
        $rawFields = $meta->findFields($module->id);
        $levelResolver = new SystemLevelResolver();
        if ($module->isPanelManaged() || $levelResolver->isLevelScopedModule($moduleName)) {
            $effectiveLevel = $safeLevel ?? ($context->actorTierId > 1
                ? (AppTier::tryFromTierId($context->actorTierId)?->folderName() ?? '') : '');
            $module = $module->withTableName($levelResolver->resolveTableName($module, $effectiveLevel));
            $rawFields = $levelResolver->adaptFieldsForLevel($rawFields, $effectiveLevel);
        }

        $tablePrefix = TierRegistry::extractTablePrefix($module->tableName) ?? $panelPrefix;
        if ($module->workspacePartial === 'engine/partials/storefront_theme_studio_board.twig') {
            $targetTier = AppTier::tryFromPrefix($tablePrefix);
            $module = ($targetTier !== null && $targetTier->descriptor()->exposesGuestPlane())
                ? $module->withTreeViewState(true, 'tree')
                : $module->withTreeViewState(false, 'list');
        }
        $isCrossTier = SystemLevelResolver::resolveCrossTierInstance($safeLevel) !== null;
        $hasChecklist = !$isCrossTier && $this->resolveHasActiveChecklist($module->name, $tablePrefix);
        if ($hasChecklist) {
            $module = $module->withMergedExtensionTabs([[
                'id'       => 'related_checklist',
                'label'    => 'Checklist',
                'category' => 'app',
                'icon'     => 'bi bi-list-check',
                'partial'  => 'engine/partials/related_checklist_tab.twig',
                'has_add'  => false,
                'views'    => ['detail'],
            ]]);
        }
        $fields = $this->filterFieldsByPermission($rawFields, $module, $context);
        $canCreate = $this->resolveCanCreate($module, $context);
        $canAddWidget = ($this->guard ?? new PermissionGuard(profileRepo: $this->profileRepo))
            ->canAction($context, 'add_widget', $module->name);

        return [
            'module'            => $module,
            'fields'            => $fields,
            'sections'          => $meta->findSections($module->id),
            'mm_relations'      => $mmRelations,
            'module_options'    => $meta->findAllModuleOptions(),
            'user_options'      => $isCrossTier ? [] : $meta->findAllUserOptions($tablePrefix, $context),
            'structure_options' => $isCrossTier ? [] : $meta->findAllStructureOptions($tablePrefix, $context),
            'picklist_options'  => $meta->findAllPicklistOptions(),
            'uitype_options'    => $meta->findAllUitypeOptions(),
            'can_create'        => $canCreate,
            'can_add_widget'    => $canAddWidget,
            'has_checklist'     => $hasChecklist,
        ];
    }

    private function resolveHasActiveChecklist(string $moduleName, string $tablePrefix): bool
    {
        $isChecklist = ModuleMetadata::matchesBootstrapCapability($moduleName, 'checklist_definition');
        if ($this->checklistRepo === null || $isChecklist) {
            return false;
        }
        try {
            $safePrefix = TierRegistry::isValidPrefix((string) ($tablePrefix)) ? $tablePrefix : null;

            return $this->checklistRepo->hasActiveItemsForModule($moduleName, $safePrefix);
        } catch (PDOException $e) {
            $msg = strtolower($e->getMessage());
            $ignorable = $e->getCode() === '42S02' || $e->getCode() === '42000'
                || str_contains($msg, 'no such table') || str_contains($msg, "doesn't exist")
                || str_contains($msg, 'command denied');
            if (!$ignorable) {
                throw $e;
            }
            return false;
        }
    }

    private function assertModuleAccess(
        ModuleMetadata $module,
        PermissionContext $context,
        bool $requireWritable
    ): void {
        $guard = $this->guard ?? new PermissionGuard(profileRepo: $this->profileRepo);

        $view = $module->requiresSuperuserAccess() ? 'superuser_module' : 'module';
        if (!$guard->canView($context, $view, $module->name)) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }

        if ($requireWritable && !$module->isWritable()) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }

        if (
            $requireWritable
            && $context->actorProfileId !== null
            && !$guard->canAction($context, 'create', $module->name)
            && !$guard->canAction($context, 'edit', $module->name)
        ) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
    }

    /**
     * Filters and enriches module fields according to active profile permissions.
     *
     * @param array<int, FieldMetadata> $fields Raw fields metadata list.
     * @param ModuleMetadata $module Target module.
     * @param PermissionContext $context Security context.
     * @return array<int, FieldMetadata> Filtered fields list.
     */
    private function filterFieldsByPermission(
        array $fields,
        ModuleMetadata $module,
        PermissionContext $context
    ): array {
        $guard = $this->guard ?? new PermissionGuard(profileRepo: $this->profileRepo);

        $filteredFields = [];
        foreach ($fields as $field) {
            if (!$guard->canField($context, $module->name, $field->fieldKey, 'read')) {
                continue;
            }
            if (!$guard->canField($context, $module->name, $field->fieldKey, 'write')) {
                $field = $field->withReadonly(true);
            }
            $filteredFields[] = $field;
        }

        return $filteredFields;
    }

    private function resolveCanCreate(ModuleMetadata $module, PermissionContext $context): bool
    {
        $guard = $this->guard ?? new PermissionGuard(profileRepo: $this->profileRepo);
        return $guard->canAction($context, 'create', $module->name);
    }

    private function resolveLookupModuleName(
        MetadataRepositoryInterface $meta,
        string $moduleName,
        ?string $level
    ): string {
        return SystemLevelResolver::resolveModuleLookupName($moduleName, $level, $meta);
    }

    /**
     * @param array<int, mixed> $mmRelations
     * @param array<int, mixed> $rel1mList
     */
    private function enrichModuleExtensionTabs(
        ModuleMetadata $module, array $mmRelations, PermissionContext $context, array $rel1mList = []
    ): ModuleMetadata {
        $guard = $this->guard ?? new PermissionGuard(profileRepo: $this->profileRepo);
        $rel1mTabs = $this->buildRelation1mTabs($module, $rel1mList, $guard, $context);
        if ($rel1mTabs !== []) {
            $module = $module->withMergedExtensionTabs($rel1mTabs);
        }
        $mmTabs = $this->buildRelationMmTabs($mmRelations, $guard, $context);
        if ($mmTabs !== []) {
            $module = $module->withMergedExtensionTabs($mmTabs);
        }
        if ($module->supportsTicketEmailPreview()) {
            $module = $module->withMergedExtensionTabs([[
                'id' => 'ticket_email_preview', 'label' => 'Emails', 'category' => 'app',
                'icon' => 'bi bi-envelope-paper', 'partial' => 'engine/partials/ticket_linked_email_card.twig',
                'has_add' => false, 'views' => ['detail'],
            ]]);
        }

        if ($module->isIdentityModule()) {
            $module = $this->appendAuthorizedIdentityMatrixTabs($module, $guard, $context);
        }

        return $this->enrichOneToManyTabCapabilities($module);
    }

    /**
     * @param array<int, mixed> $rel1mList
     * @return list<array<string, mixed>>
     */
    private function buildRelation1mTabs(
        ModuleMetadata $module,
        array $rel1mList,
        PermissionGuard $guard,
        PermissionContext $context,
    ): array {
        $seen = $this->collectExistingRelationTargets($module);
        $tabs = [];
        foreach ($rel1mList as $rel1m) {
            $tName = trim((string) ($rel1m->targetModuleName ?? ''));
            $fkKey = trim((string) ($rel1m->targetFieldKey ?? ''));
            $skip = $tName === '' || $fkKey === '' || $tName === $module->name
                || isset($seen[strtolower($tName)]) || !$guard->canView($context, 'module', $tName);
            if ($skip) {
                continue;
            }
            $seen[strtolower($tName)] = true;
            $icon = !empty($rel1m->targetModuleIcon) ? (string) $rel1m->targetModuleIcon : 'bi bi-diagram-3';
            $tabDef = [
                'id' => 'relation_1m_' . (int) $rel1m->id . '_' . $tName, 'label' => (string) $rel1m->label,
                'category' => 'app', 'icon' => $icon, 'partial' => 'engine/partials/relation_1m_manager.twig',
                'has_add' => $rel1m->hasAction('create') && $guard->canAction($context, 'create', $tName),
                'is_1m_relation' => true, 'relation_1m_id' => (int) $rel1m->id,
                'target_field_key' => $fkKey, 'target_module_name' => $tName, 'views' => ['detail'],
            ];
            if (($rel1m->targetModuleHasKanban ?? null) !== null) {
                $tabDef['supports_kanban'] = (bool) $rel1m->targetModuleHasKanban;
            }
            if (($rel1m->targetModuleHasCalendar ?? null) !== null) {
                $tabDef['supports_calendar'] = (bool) $rel1m->targetModuleHasCalendar;
            }
            $tabs[] = $tabDef;
        }

        return $tabs;
    }

    /** @return array<string, bool> */
    private function collectExistingRelationTargets(ModuleMetadata $module): array
    {
        $seen = [];
        foreach ($module->getExtensionTabs() as $tab) {
            $target = strtolower(trim((string) ($tab['target_module_name'] ?? '')));
            if ($target !== '') {
                $seen[$target] = true;
            }
        }

        return $seen;
    }

    /**
     * @param array<int, mixed> $mmRelations
     * @return list<array<string, mixed>>
     */
    private function buildRelationMmTabs(array $mmRelations, PermissionGuard $guard, PermissionContext $context): array
    {
        $tabs = [];
        foreach ($mmRelations as $rel) {
            $targetName = trim((string) ($rel->targetModuleName ?? ''));
            if ($targetName === '' || !$guard->canView($context, 'module', $targetName)) {
                continue;
            }
            $tabs[] = [
                'id'                 => 'relation_mm_' . $targetName,
                'label'              => $rel->label,
                'category'           => 'app',
                'icon'               => $this->resolveMmTabIcon($rel, $targetName),
                'partial'            => 'engine/partials/relation_mm_manager.twig',
                'has_add'            => false,
                'is_mm_relation'     => true,
                'target_module_name' => $targetName,
                'add_title'          => 'Link ' . $rel->label,
                'views'              => ['detail'],
                'limit'              => $rel->recordLimit,
            ];
        }

        return $tabs;
    }

    private function resolveMmTabIcon(object $rel, string $targetName): string
    {
        if (!empty($rel->targetModuleIcon) && $rel->targetModuleIcon !== 'bi bi-handshake') {
            return (string) $rel->targetModuleIcon;
        }
        return match ($targetName) {
            'contacts' => 'bi bi-person-vcard', 'companies' => 'bi bi-building',
            'partners' => 'bi bi-people', default => 'bi bi-folder-symlink',
        };
    }

    private function appendAuthorizedIdentityMatrixTabs(
        ModuleMetadata $module, PermissionGuard $guard, PermissionContext $context
    ): ModuleMetadata {
        $canManage = $guard->canAction($context, 'manage_permissions', 'users');
        $defs = [
            ['id' => 'access_matrix', 'label' => 'Access Permission Matrix', 'icon' => 'bi bi-shield-check',
             'partial' => '@Users/partials/user_access_matrix_tab.twig', 'mod' => 'system_access'],
            ['id' => 'profile_matrix', 'label' => 'Profile Permission Matrix', 'icon' => 'bi bi-shield-lock',
             'partial' => '@Users/partials/user_profile_matrix_tab.twig', 'mod' => 'system_profiles'],
        ];
        $tabs = [];
        foreach ($defs as $d) {
            if ($canManage || $guard->canView($context, $d['mod'])) {
                $tabs[] = [
                    'id' => $d['id'], 'label' => $d['label'], 'category' => 'app', 'icon' => $d['icon'],
                    'partial' => $d['partial'], 'has_add' => false, 'add_title' => '', 'views' => ['detail'],
                ];
            }
        }
        return $tabs !== [] ? $module->withMergedExtensionTabs($tabs) : $module;
    }

    private function enrichOneToManyTabCapabilities(ModuleMetadata $module): ModuleMetadata
    {
        $tabs = $module->getExtensionTabs();
        if ($tabs === []) {
            return $module;
        }
        $updated = [];
        $changed = false;
        foreach ($tabs as $tab) {
            $needsLookup = empty($tab['is_mm_relation'])
                && !empty($tab['target_module_name'])
                && (!array_key_exists('supports_kanban', $tab) || !array_key_exists('supports_calendar', $tab));
            if ($needsLookup) {
                $tName = (string) $tab['target_module_name'];
                try {
                    $tMeta = $this->metadataRepository->findModule($tName);
                    $tab['supports_kanban'] = $tMeta->hasKanban;
                    $tab['supports_calendar'] = $tMeta->hasCalendar;
                    $changed = true;
                } catch (\RuntimeException) {
                    $tab['supports_kanban'] ??= false;
                    $tab['supports_calendar'] ??= false;
                }
            }
            $updated[] = $tab;
        }

        return $changed ? $module->withMergedExtensionTabs($updated) : $module;
    }
}
