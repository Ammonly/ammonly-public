<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Module\Application\Service\ModuleAutoRegistrar;
use App\Core\Module\Application\Service\ModuleManifestLoader;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use Exception;
use PDO;

/**
 * Declarative tier-compatibility filter for module metadata SQL files and canonical menu template binder.
 */
final readonly class WorkloadCompatibleModuleMetaFilter
{
    /**
     * @param list<string> $metas
     * @return list<string>
     */
    public static function filterCompatibleModuleMetas(
        array $metas,
        string $root,
        string $profile,
        bool $enforceManifest,
    ): array {
        $loader = $enforceManifest ? new ModuleManifestLoader() : null;
        $accepted = [];
        foreach ($metas as $metaFile) {
            if (!is_file($metaFile) || preg_match('/^07_(?:data|seed)/i', basename($metaFile)) === 1) {
                continue;
            }
            if ($loader === null || self::isMetaManifestCompatible($metaFile, $root, $profile, $loader)) {
                $accepted[] = $metaFile;
            }
        }

        return $accepted;
    }

    /** Assigns canonical view template IDs and target types across a tier's `core_menu_records` table. */
    public static function assignDefaultMenuTemplates(PDO $pdo, string $tbl): void
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tbl, 'menu_table');
        $qTbl = SqlIdentifierValidator::quote($safeTable);
        $modViews4 = "'system_menu', 'system_structure', 'structure', 'system_profiles', 'profiles', "
            . "'system_access', 'access', 'system_sharing'";
        $unassigned = "(`target_type` IS NULL OR `target_type` = '' OR `target_type` = 'view')";
        TierCatalogTableSyncHelper::execBatch($pdo, [
            "UPDATE {$qTbl} SET `target_type` = `type`, `template_id` = NULL "
                . "WHERE `type` IN ('header', 'group', 'divider')",
            "UPDATE {$qTbl} SET `target_type` = 'module_view', `template_id` = COALESCE(`template_id`, 5) "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` IN ('dashboard', 'shop_catalog')",
            "UPDATE {$qTbl} SET `target_type` = 'module_view', `template_id` = COALESCE(`template_id`, 4) "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` IN ({$modViews4})",
            "UPDATE {$qTbl} SET `target_type` = 'category_view', `template_id` = COALESCE(`template_id`, 6) "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` = 'categories'",
            "UPDATE {$qTbl} SET `target_type` = 'shop_categories' "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` = 'shop_categories'",
            "UPDATE {$qTbl} SET `target_type` = 'page_view', `template_id` = COALESCE(`template_id`, 7) "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` IN ('shop_pages', 'pages')",
            "UPDATE {$qTbl} SET `target_type` = 'custom_url', `template_id` = COALESCE(`template_id`, 7) "
                . "WHERE `type` = 'link'",
            "UPDATE {$qTbl} SET `target_type` = COALESCE(NULLIF(`target_type`, ''), 'module_view'), "
                . "`template_id` = COALESCE(`template_id`, 1) WHERE `type` = 'view'",
        ]);
    }

    private static function isMetaManifestCompatible(
        string $metaFile,
        string $root,
        string $profile,
        ModuleManifestLoader $loader,
    ): bool {
        $modDir = dirname($metaFile, 3);
        $manifestFile = $modDir . '/Config/module.php';
        if (!is_file($manifestFile)) {
            return true;
        }
        try {
            $manifest = $loader->loadFromFile($manifestFile);
            if ($manifest instanceof CrudModuleManifestInterface) {
                return ModuleAutoRegistrar::isCompatibleWithProfile($manifest, $modDir, $root, $profile);
            }
        } catch (Exception $e) {
            error_log('WorkloadCompatibleModuleMetaFilter manifest notice: ' . $e->getMessage());
        }

        return true;
    }
}
