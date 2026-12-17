<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Service\HierarchyService;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Transformer\PolymorphicRelationTransformer;
use App\Core\Engine\Application\Transformer\VirtualRelationOmniboxTransformer;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Multi-module CBAC-enforced relation options searcher for `UIType 7011` (`virtual_relation_omnibox`)
 * and `target_module=all` polymorphic lookups, with context-aware priority sorting.
 */
final readonly class OmniboxRelationOptionsSearcher
{
    private const array PARENT_COLUMN_BY_MODULE = [
        'companies'     => 'company_id',
        'partners'      => 'partner_id',
        'contacts'      => 'contact_id',
        'opportunities' => 'opportunity_id',
        'contracts'     => 'contract_id',
        'projects'      => 'project_id',
        'quotes'        => 'quote_id',
        'orders'        => 'order_id',
    ];

    public function __construct(
        private UniversalCrudService $crudService,
        private ?HierarchyService $hierarchyService,
    ) {
    }

    /**
     * Searches across all authorized target modules bound to `$omniboxOrPolyField` (or its `7008` slots).
     *
     * @param array<int, FieldMetadata> $allModuleFields
     * @param array<string, mixed>      $params
     * @return array{items: list<array<string, mixed>>, total: int, target_module: string, target_label: string}
     */
    public function searchAcrossAuthorizedModules(
        ModuleMetadata $sourceModule,
        FieldMetadata $targetField,
        array $allModuleFields,
        array $params,
        ?string $level,
        PermissionContext $context,
    ): array {
        $slots = $targetField->isVirtualRelationOmnibox()
            ? VirtualRelationOmniboxTransformer::resolveConstituentFields($targetField, $allModuleFields)
            : [$targetField];
        $query = trim((string) ($params['q'] ?? ''));
        $totalLimit = max(1, min(60, (int) ($params['limit'] ?? 24)));
        $contextFilters = $this->extractContextParentIds($params);
        $filterMod = strtolower(trim((string) ($params['filter_module'] ?? '')));
        $slotEntries = $this->collectAuthorizedSlotEntries($sourceModule, $slots, $filterMod, $context);
        if ($slotEntries === []) {
            return ['items' => [], 'total' => 0, 'target_module' => 'multi', 'target_label' => $targetField->label];
        }

        $perModuleLimit = max(3, min(15, (int) ceil(($totalLimit * 1.5) / max(1, count($slotEntries)))));
        $collected = [];
        foreach ($slotEntries as $targetModName => $slotMeta) {
            array_push(
                $collected,
                ...$this->searchSingleTargetModule(
                    $targetModName,
                    $slotMeta,
                    $query,
                    $perModuleLimit,
                    $level,
                    $contextFilters,
                    $context
                )
            );
        }

        usort($collected, static fn(array $a, array $b): int => $b['contextual_match'] <=> $a['contextual_match']);
        $sliced = array_slice($collected, 0, $totalLimit);

        return [
            'items'         => $sliced,
            'total'         => count($sliced),
            'target_module' => 'multi',
            'target_label'  => $targetField->label,
        ];
    }

    /**
     * @param array<int, FieldMetadata> $slots
     * @return array<string, array{slot_field: string, slot_label: string, icon: string}>
     */
    private function collectAuthorizedSlotEntries(
        ModuleMetadata $sourceModule,
        array $slots,
        string $filterMod,
        PermissionContext $context,
    ): array {
        $guard = $this->crudService->getGuard();
        $slotEntries = [];
        foreach ($slots as $slotField) {
            if (!$guard->canField($context, $sourceModule->name, $slotField->fieldKey, 'read')) {
                continue;
            }
            foreach ($slotField->getAllowedRelationModuleCatalog() as $modSpec) {
                $tModName = $modSpec['name'];
                $matchesFilter = $filterMod === '' || $filterMod === 'all' || $tModName === $filterMod;
                if ($matchesFilter && !isset($slotEntries[$tModName])) {
                    $slotEntries[$tModName] = [
                        'slot_field' => $slotField->fieldKey,
                        'slot_label' => $slotField->label,
                        'icon'       => $modSpec['icon'],
                    ];
                }
            }
        }

        return $slotEntries;
    }

    /**
     * @param array{slot_field: string, slot_label: string, icon: string} $slotMeta
     * @param array<string, int>                                          $contextFilters
     * @return list<array<string, mixed>>
     */
    private function searchSingleTargetModule(
        string $targetModName,
        array $slotMeta,
        string $query,
        int $perModuleLimit,
        ?string $level,
        array $contextFilters,
        PermissionContext $context,
    ): array {
        $guard = $this->crudService->getGuard();
        $meta = $this->crudService->getMetadataRepository();
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($targetModName, $context);
            $targetModule = $meta->findModule($targetModName);
            if (!$guard->canView($context, 'module', $targetModName)) {
                return [];
            }
        } catch (ModuleNotFoundException | PermissionDeniedException) {
            return [];
        }

        $rows = $this->hierarchyService !== null
            ? $this->hierarchyService->searchRelationOptions(
                $this->resolveScopedTable($targetModule, $targetModName, $level),
                $meta->findFields($targetModule->id),
                $query,
                [],
                $perModuleLimit,
                $context,
                $targetModule
            )
            : [];

        $out = [];
        foreach ($rows as $opt) {
            $recId = (int) ($opt['id'] ?? 0);
            if ($recId <= 0) {
                continue;
            }
            $labelText = (string) ($opt['label'] ?? $opt['text'] ?? ('#' . $recId));
            $out[] = [
                'id'               => $recId,
                'record_id'        => $recId,
                'composite_value'  => $targetModName . ':' . $recId,
                'label'            => $labelText,
                'text'             => $labelText,
                'sublabel'         => (string) ($opt['sublabel'] ?? ''),
                'target_module'    => $targetModName,
                'module_label'     => $targetModule->label,
                'target_label'     => $targetModule->label,
                'module_icon'      => $slotMeta['icon'],
                'target_icon'      => $slotMeta['icon'],
                'slot_field_key'   => $slotMeta['slot_field'],
                'slot_field'       => $slotMeta['slot_field'],
                'slot_label'       => $slotMeta['slot_label'],
                'contextual_match' => $this->matchesContextFilter($opt['row'] ?? [], $contextFilters),
            ];
        }

        return $out;
    }

    private function resolveScopedTable(ModuleMetadata $targetModule, string $targetModName, ?string $level): string
    {
        $resolver = $this->crudService->getSystemLevelResolver();

        return ($targetModule->isPanelManaged() || $resolver->isLevelScopedModule($targetModName))
            ? $resolver->resolveTableName($targetModule, $level ?? '')
            : $targetModule->tableName;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, int>
     */
    private function extractContextParentIds(array $params): array
    {
        $filters = [];
        foreach (['context_party', 'context_contact', 'context_process'] as $ctxKey) {
            $parsed = PolymorphicRelationTransformer::parse($params[$ctxKey] ?? null);
            if ($parsed !== null && isset(self::PARENT_COLUMN_BY_MODULE[$parsed['module']])) {
                $filters[self::PARENT_COLUMN_BY_MODULE[$parsed['module']]] = $parsed['id'];
            }
        }

        return $filters;
    }

    /**
     * @param mixed              $row
     * @param array<string, int> $contextFilters
     */
    private function matchesContextFilter(mixed $row, array $contextFilters): bool
    {
        if (!is_array($row) || $contextFilters === []) {
            return false;
        }
        foreach ($contextFilters as $col => $expectedId) {
            if (isset($row[$col]) && (int) $row[$col] === $expectedId) {
                return true;
            }
        }

        return false;
    }
}
