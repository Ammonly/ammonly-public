<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\ModuleBuilder\Domain\Repository\ModuleBuilderCatalogRepositoryInterface;
use App\Core\ModuleBuilder\Domain\Service\UiTypeMetadataCatalog;
use App\Core\ModuleBuilder\Infrastructure\Repository\SqlModuleBuilderCatalogRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Provides dictionary metadata, picklists, and profiles for the module wizard.
 *
 * @package App\Core\ModuleBuilder\Application\Service
 */
final readonly class ModuleBuilderMetadataCatalog
{
    private string $tablePrefix;
    private ModuleBuilderCatalogRepositoryInterface $repository;

    public function __construct(
        PDO|ModuleBuilderCatalogRepositoryInterface $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = $pdo instanceof ModuleBuilderCatalogRepositoryInterface
            ? $pdo
            : new SqlModuleBuilderCatalogRepository($pdo, $this->tablePrefix);
    }

    /**
     * @return array<string, mixed>
     */
    public function getBuilderMetadata(): array
    {
        $allUiTypes = $this->repository->loadHydratedUiTypes();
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
        return $this->repository->fetchActiveModules();
    }

    /**
     * @return list<array{id: int, name: string, label: string}>
     */
    public function fetchPicklistsForMetadata(): array
    {
        return $this->repository->fetchPicklists();
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function fetchProfilesForMetadata(): array
    {
        return $this->repository->fetchProfiles();
    }
}
