<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Action\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Action\Domain\Model\ActionMetadata;
use App\Core\Action\Domain\Repository\ActionRepositoryInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;

/**
 * Action Registry Application Service.
 *
 * Central service for querying available actions for DataGrid bulk operations,
 * record actions, and custom toolbar extensions.
 *
 * @package App\Core\Action\Application\Service
 */
final readonly class ActionRegistryService
{
    /**
     * ActionRegistryService constructor.
     *
     * @param ActionRepositoryInterface   $actionRepository   Action repository contract.
     * @param MetadataRepositoryInterface $metadataRepository Module metadata repository.
     */
    public function __construct(
        private ActionRepositoryInterface $actionRepository,
        private MetadataRepositoryInterface $metadataRepository
    ) {
    }

    /**
     * Returns all active bulk actions configured for the given module.
     *
     * @param string $moduleName Module machine name.
     * @return array<int, ActionMetadata> Ordered list of active bulk actions.
     */
    public function getBulkActions(string $moduleName): array
    {
        $moduleId = null;
        try {
            $module = $this->metadataRepository->findModule($moduleName);
            $moduleId = $module->id;
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }

        return $this->actionRepository->findByCategory('grid_bulk', $moduleId);
    }

    /**
     * Returns all active record detail actions configured for the given module.
     *
     * @param string $moduleName Module machine name.
     * @return array<int, ActionMetadata> Ordered list of active record detail actions.
     */
    public function getRecordDetailActions(string $moduleName): array
    {
        $moduleId = null;
        try {
            $module = $this->metadataRepository->findModule($moduleName);
            $moduleId = $module->id;
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }

        return $this->actionRepository->findByCategory('record_detail', $moduleId);
    }

    /**
     * Returns all active toolbar actions configured for the given module.
     *
     * @param string $moduleName Module machine name.
     * @return array<int, ActionMetadata> Ordered list of active toolbar actions.
     */
    public function getToolbarActions(string $moduleName): array
    {
        $moduleId = null;
        try {
            $module = $this->metadataRepository->findModule($moduleName);
            $moduleId = $module->id;
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }

        return $this->actionRepository->findByCategory('grid_toolbar', $moduleId);
    }
}
