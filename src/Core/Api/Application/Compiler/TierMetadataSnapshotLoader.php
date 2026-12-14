<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\ApiFieldProjectionGuard;
use App\Core\Api\Domain\Repository\TierApiMetadataCatalogRepositoryInterface;
use App\Core\Api\Infrastructure\Repository\SqlTierApiMetadataCatalogRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Loads installed active module, capability, action, and field metadata for a single tier.
 *
 * Delegates persistence reads to {@see TierApiMetadataCatalogRepositoryInterface} and normalizes
 * active vs disabled module manifests, action mappings, readable field projections, and custom APIs.
 *
 * @package App\Core\Api\Application\Compiler
 */
final readonly class TierMetadataSnapshotLoader
{
    private TierApiMetadataCatalogRepositoryInterface $catalogRepository;

    public function __construct(
        PDO|TierApiMetadataCatalogRepositoryInterface $catalogSource,
        private ?string $projectRoot = null,
    ) {
        $this->catalogRepository = $catalogSource instanceof PDO
            ? new SqlTierApiMetadataCatalogRepository($catalogSource)
            : $catalogSource;
    }

    /**
     * Loads normalized metadata snapshot for the target tier.
     *
     * @return array{
     *     modules: list<array<string, mixed>>,
     *     disabled_modules: list<string>,
     *     actions_by_module: array<string, list<array<string, mixed>>>,
     *     global_actions: list<array<string, mixed>>,
     *     fields_by_module: array<string, list<string>>,
     *     custom_module_apis: array<string, list<array<string, mixed>>>
     * }
     */
    public function loadForTier(AppTier $tier): array
    {
        $prefix = $tier->prefix();
        [$modules, $disabledModules] = $this->loadActiveAndDisabledModules($tier, $prefix);
        $moduleNamesById = [];
        $activeNames = [];
        foreach ($modules as $mod) {
            $id = (int) ($mod['id'] ?? 0);
            $name = (string) ($mod['name'] ?? '');
            if ($name !== '') {
                $activeNames[$name] = true;
                if ($id > 0) {
                    $moduleNamesById[$id] = $name;
                }
            }
        }

        [$actionsByModule, $globalActions] = $this->loadActiveActions($tier, $prefix, $moduleNamesById);
        $fieldsByModule = $this->loadActiveFields($prefix, $moduleNamesById);
        $customApis = $this->loadCustomModuleApis($tier, array_keys($activeNames));

        return [
            'modules'            => $modules,
            'disabled_modules'   => $disabledModules,
            'actions_by_module'  => $actionsByModule,
            'global_actions'     => $globalActions,
            'fields_by_module'   => $fieldsByModule,
            'custom_module_apis' => $customApis,
        ];
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<string>} */
    private function loadActiveAndDisabledModules(AppTier $tier, string $prefix): array
    {
        $panelCoreModuleRecordsTable = AppTier::panel()->coreTable('module_records');
        $rows = $this->catalogRepository->queryModuleRows($prefix . 'core_module_records', $tier, false);
        if ($rows === [] && $prefix !== AppTier::panel()->prefix()) {
            $rows = $this->catalogRepository->queryModuleRows($panelCoreModuleRecordsTable, $tier, true);
        }

        $seen = [];
        $filtered = [];
        $disabled = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '' || isset($seen[$name]) || !$this->belongsToTier($row, $tier)) {
                continue;
            }
            $seen[$name] = true;
            $isActive = (!array_key_exists('is_active', $row) || (int) $row['is_active'] === 1)
                && (!array_key_exists('special_access', $row) || in_array((int) $row['special_access'], [0, 1], true));
            if ($isActive) {
                $filtered[] = $row;
            } else {
                $disabled[] = $name;
            }
        }

        return [$filtered, $disabled];
    }

    /** @param array<string, mixed> $row */
    private function belongsToTier(array $row, AppTier $tier): bool
    {
        if ($tier->isControlPlane()) {
            $rowTierId = isset($row['tier_id']) ? (int) $row['tier_id'] : 1;
            $isPanelManaged = !empty($row['is_panel_managed']);
            return $rowTierId === 1 || $isPanelManaged;
        }

        if (!isset($row['tier_id']) || (int) $row['tier_id'] === 0) {
            return true;
        }

        return (int) $row['tier_id'] === $tier->tierId();
    }

    /**
     * @param array<int, string> $moduleNamesById
     * @return array{0: array<string, list<array<string, mixed>>>, 1: list<array<string, mixed>>}
     */
    private function loadActiveActions(AppTier $tier, string $prefix, array $moduleNamesById): array
    {
        $byModule = [];
        $global = [];
        $rows = $this->catalogRepository->queryActiveActionRows($prefix);

        foreach ($rows as $row) {
            $this->indexActionRow($tier, $row, $moduleNamesById, $byModule, $global);
        }

        return [$byModule, $global];
    }

    /**
     * @param array<string, mixed>                        $row
     * @param array<int, string>                          $moduleNamesById
     * @param array<string, list<array<string, mixed>>>   $byModule
     * @param list<array<string, mixed>>                  $global
     */
    private function indexActionRow(
        AppTier $tier,
        array $row,
        array $moduleNamesById,
        array &$byModule,
        array &$global,
    ): void {
        $name = strtolower(trim((string) ($row['name'] ?? '')));
        $category = strtolower(trim((string) ($row['category'] ?? '')));
        $isStorefront = \App\Core\Tier\Application\Policy\TierAccessPolicy::hasCapability($tier, 'storefront');
        $isForeignShopAction = !$isStorefront
            && ($category === 'storefront' || str_starts_with($name, 'shop.'));
        if ($name === '' || $isForeignShopAction) {
            return;
        }
        $rawModuleId = $row['module_id'] ?? null;
        if (is_numeric($rawModuleId) && (int) $rawModuleId > 0) {
            $modKey = $moduleNamesById[(int) $rawModuleId] ?? null;
            if ($modKey !== null) {
                $byModule[$modKey][] = $row;
            }
            return;
        }

        if (!$this->appendTargetModuleActions($row, $moduleNamesById, $byModule)) {
            $global[] = $row;
        }
    }

    /**
     * @param array<string, mixed>                      $row
     * @param array<int, string>                        $moduleNamesById
     * @param array<string, list<array<string, mixed>>> $byModule
     */
    private function appendTargetModuleActions(
        array $row,
        array $moduleNamesById,
        array &$byModule,
    ): bool {
        $targets = isset($row['target_module_ids']) && is_string($row['target_module_ids'])
            ? json_decode($row['target_module_ids'], true)
            : null;
        if (!is_array($targets) || $targets === []) {
            return false;
        }
        foreach ($targets as $tid) {
            $modKey = is_numeric($tid) ? ($moduleNamesById[(int) $tid] ?? null) : null;
            if ($modKey !== null) {
                $byModule[$modKey][] = $row;
            }
        }

        return true;
    }

    /**
     * @param array<int, string> $moduleNamesById
     * @return array<string, list<string>>
     */
    private function loadActiveFields(string $prefix, array $moduleNamesById): array
    {
        if ($moduleNamesById === []) {
            return [];
        }
        $byModule = [];
        $rows = $this->catalogRepository->queryActiveFieldRows($prefix);

        foreach ($rows as $row) {
            $modId = isset($row['module_id']) ? (int) $row['module_id'] : 0;
            $fieldKey = trim((string) ($row['field_key'] ?? ''));
            if ($modId > 0 && $fieldKey !== '' && isset($moduleNamesById[$modId])) {
                $byModule[$moduleNamesById[$modId]][] = $fieldKey;
            }
        }

        foreach ($byModule as $modName => $fields) {
            $byModule[$modName] = ApiFieldProjectionGuard::sanitizeReadableFieldList($fields);
        }

        return $byModule;
    }

    /**
     * @param list<string> $activeModuleNames
     * @return array<string, list<array<string, mixed>>>
     */
    private function loadCustomModuleApis(AppTier $tier, array $activeModuleNames): array
    {
        if ($this->projectRoot === null || $activeModuleNames === []) {
            return [];
        }
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $tierDirs = \App\Core\Tier\Domain\Service\TierRegistry::extensionTierModuleDirs($root, $tier->value);
        $scanDirs = array_values(array_filter([$root . '/src/Modules', ...$tierDirs], 'is_dir'));
        $activeLookup = array_fill_keys($activeModuleNames, true);
        $custom = [];
        foreach ($scanDirs as $modulesDir) {
            $custom = array_merge($custom, $this->collectCustomModuleApisFromDir($modulesDir, $activeLookup));
        }

        return $custom;
    }

    /**
     * @param array<string, bool> $activeLookup
     * @return array<string, list<array<string, mixed>>>
     */
    private function collectCustomModuleApisFromDir(string $modulesDir, array $activeLookup): array
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($modulesDir, \FilesystemIterator::SKIP_DOTS)
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            $norm = str_replace('\\', '/', $file->getPathname());
            if (!str_ends_with($norm, '/Config/module.php')) {
                continue;
            }
            /** @var mixed $cfg */
            $cfg = include $file->getPathname();
            $modName = is_array($cfg) && is_string($cfg['name'] ?? null) ? $cfg['name'] : '';
            if ($modName !== '' && isset($activeLookup[$modName]) && is_array($cfg['api'] ?? null)) {
                /** @var list<array<string, mixed>> $apiDefs */
                $apiDefs = array_values(array_filter($cfg['api'], 'is_array'));
                $found[$modName] = $apiDefs;
            }
        }

        return $found;
    }
}
