<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\ModuleBuilder\Domain\Service\UiTypeMetadataCatalog;
use App\Core\ModuleBuilder\Infrastructure\Repository\SqlUiTypeCatalogLoader;
use PDO;
use Exception;

/**
 * Provides dictionary metadata, picklists, and profiles for the module wizard.
 *
 * @package App\Core\ModuleBuilder\Application\Service
 */
final readonly class ModuleBuilderMetadataCatalog
{
    private const string DEFAULT_MODULE_ICON = 'bi bi-box-seam';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public function getBuilderMetadata(): array
    {
        $allUiTypes = SqlUiTypeCatalogLoader::loadAndHydrate($this->pdo, $this->tablePrefix);
        $groupedUiTypes = UiTypeMetadataCatalog::getGroupedByCategory();

        return [
            'categories' => UiTypeMetadataCatalog::getAllCategories(),
            'grouped_uitypes' => $groupedUiTypes,
            'uitypes' => $allUiTypes,
            'uitype_categories' => $groupedUiTypes,
            'modules' => $this->fetchActiveModulesForMetadata(),
            'picklists' => $this->fetchPicklistsForMetadata(),
            'profiles' => $this->fetchProfilesForMetadata(),
            'icons' => UiTypeMetadataCatalog::getAvailableIcons(),
            'view_options' => ['list', 'grid', 'calendar', 'kanban', 'gantt'],
            'create_modes' => ['standard', 'quick'],
            'presentation_modes' => ['drawer', 'modal', 'popup'],
        ];
    }

    /**
     * @return list<array{id: int, name: string, label: string, icon: string}>
     */
    public function fetchActiveModulesForMetadata(): array
    {
        $mStmt = $this->pdo->query(
            "SELECT id, name, label, icon_class FROM {$this->tablePrefix}core_module_records " .
            'WHERE is_active = 1 ORDER BY label ASC'
        );
        $modules = [];
        if ($mStmt !== false) {
            while ($row = $mStmt->fetch(PDO::FETCH_ASSOC)) {
                $modules[] = [
                    'id' => (int) $row['id'],
                    'name' => (string) $row['name'],
                    'label' => (string) $row['label'],
                    'icon' => (string) ($row['icon_class'] ?? self::DEFAULT_MODULE_ICON),
                ];
            }
        }

        return $modules;
    }

    /**
     * @return list<array{id: int, name: string, label: string}>
     */
    public function fetchPicklistsForMetadata(): array
    {
        $picklists = [];
        try {
            $pStmt = $this->pdo->query(
                "SELECT id, name, label FROM {$this->tablePrefix}core_picklist_records ORDER BY label ASC"
            );
            if ($pStmt !== false) {
                while ($pRow = $pStmt->fetch(PDO::FETCH_ASSOC)) {
                    $picklists[] = [
                        'id' => (int) $pRow['id'],
                        'name' => (string) $pRow['name'],
                        'label' => (string) $pRow['label'],
                    ];
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $picklists;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function fetchProfilesForMetadata(): array
    {
        $profiles = [];
        try {
            $pStmt = $this->pdo->query(
                "SELECT id, name FROM {$this->tablePrefix}mod_profiles_records ORDER BY id ASC"
            );
            if ($pStmt !== false) {
                while ($p = $pStmt->fetch(PDO::FETCH_ASSOC)) {
                    $profiles[] = [
                        'id' => (int) $p['id'],
                        'name' => (string) $p['name'],
                    ];
                }
            }
        } catch (Exception) {
            try {
                $pStmt = $this->pdo->query(
                    "SELECT id, name FROM {$this->tablePrefix}core_profile_records ORDER BY id ASC"
                );
                if ($pStmt !== false) {
                    while ($p = $pStmt->fetch(PDO::FETCH_ASSOC)) {
                        $profiles[] = [
                            'id' => (int) $p['id'],
                            'name' => (string) $p['name'],
                        ];
                    }
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        return $profiles;
    }
}
