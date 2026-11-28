<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Modules\Automation\Checklist\Domain\Repository\ChecklistRepositoryInterface;
use App\Modules\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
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
        $module = $this->enrichModuleExtensionTabs($module, $mmRelations, $context);
        $rawFields = $meta->findFields($module->id);
        $levelResolver = new SystemLevelResolver();
        if ($module->isPanelManaged() || $levelResolver->isLevelScopedModule($moduleName)) {
            $effectiveLevel = $safeLevel ?? '';
            $module = $module->withTableName($levelResolver->resolveTableName($module, $effectiveLevel));
            $rawFields = $levelResolver->adaptFieldsForLevel($rawFields, $effectiveLevel);
        }

        $tablePrefix = preg_match('/^([ptcshau]_)/', $module->tableName, $matches) ? $matches[1] : 'p_';
        if ($module->workspacePartial === 'engine/partials/storefront_theme_studio_board.twig') {
            $module = $tablePrefix === 's_'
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

        return [
            'module'            => $module,
            'fields'            => $fields,
            'sections'          => $meta->findSections($module->id),
            'mm_relations'      => $mmRelations,
            'module_options'    => $meta->findAllModuleOptions(),
            'user_options'      => $isCrossTier ? [] : $meta->findAllUserOptions($tablePrefix),
            'structure_options' => $isCrossTier ? [] : $meta->findAllStructureOptions($tablePrefix),
            'picklist_options'  => $meta->findAllPicklistOptions(),
            'uitype_options'    => $meta->findAllUitypeOptions(),
            'can_create'        => $canCreate,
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
            $safePrefix = in_array($tablePrefix, ['p_', 'h_', 'c_', 's_'], true) ? $tablePrefix : null;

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

    /**
     * Asserts that current permission context allows accessing the requested module.
     *
     * @param ModuleMetadata $module Target module metadata.
     * @param PermissionContext $context Active security context.
     * @param bool $requireWritable Whether write access is required.
     * @throws PermissionDeniedException When access is denied.
     */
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

    /**
     * Resolves whether user can create records in module under current profile.
     *
     * @param ModuleMetadata $module Module metadata.
     * @param PermissionContext $context Security context.
     * @return bool
     */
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
     * Enriches module metadata with MM relations and specialized module extension tabs.
     *
     * @param ModuleMetadata       $module      Source module.
     * @param array<int, mixed>    $mmRelations Active MM relations.
     * @param PermissionContext    $context     Active security context.
     * @return ModuleMetadata Enriched module.
     */
    private function enrichModuleExtensionTabs(
        ModuleMetadata $module,
        array $mmRelations,
        PermissionContext $context,
    ): ModuleMetadata {
        $guard = $this->guard ?? new PermissionGuard(profileRepo: $this->profileRepo);
        $mmTabs = [];
        foreach ($mmRelations as $rel) {
            $targetName = trim((string) ($rel->targetModuleName ?? ''));
            if ($targetName === '' || !$guard->canView($context, 'module', $targetName)) {
                continue;
            }
            $icon = (!empty($rel->targetModuleIcon) && $rel->targetModuleIcon !== 'bi bi-handshake')
                ? $rel->targetModuleIcon
                : match ($targetName) {
                    'contacts'  => 'bi bi-person-vcard',
                    'companies' => 'bi bi-building',
                    'partners'  => 'bi bi-people',
                    default     => 'bi bi-folder-symlink',
                };
            $mmTabs[] = [
                'id'                 => 'relation_mm_' . $targetName,
                'label'              => $rel->label,
                'category'           => 'app',
                'icon'               => $icon,
                'partial'            => 'engine/partials/relation_mm_manager.twig',
                'has_add'            => false,
                'is_mm_relation'     => true,
                'target_module_name' => $targetName,
                'add_title'          => 'Link ' . $rel->label,
                'views'              => ['detail'],
                'limit'              => $rel->recordLimit,
            ];
        }
        if ($mmTabs !== []) {
            $module = $module->withMergedExtensionTabs($mmTabs);
        }

        if ($module->supportsEmailThread()) {
            $module = $module->withMergedExtensionTabs([[
                'id'       => 'ticket_email_preview',
                'label'    => 'Emails',
                'category' => 'app',
                'icon'     => 'bi bi-envelope-paper',
                'partial'  => 'engine/partials/ticket_linked_email_card.twig',
                'has_add'  => false,
                'views'    => ['detail'],
            ]]);
        }

        if ($module->isIdentityModule()) {
            $module = $module->withMergedExtensionTabs([
                [
                    'id'        => 'access_matrix',
                    'label'     => 'Access Permission Matrix',
                    'category'  => 'app',
                    'icon'      => 'bi bi-shield-check',
                    'partial'   => '@User/partials/user_access_matrix_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail'],
                ],
                [
                    'id'        => 'profile_matrix',
                    'label'     => 'Profile Permission Matrix',
                    'category'  => 'app',
                    'icon'      => 'bi bi-shield-lock',
                    'partial'   => '@User/partials/user_profile_matrix_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail'],
                ],
            ]);
        }

        return $this->enrichOneToManyTabCapabilities($module);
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
            if (empty($tab['is_mm_relation']) && !empty($tab['target_module_name'])) {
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
