<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Navigation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RecordNavigationResult;
use App\Core\Grid\GridRequest;

/**
 * Record Navigation Service Contract.
 *
 * Defines methods for calculating previous and next record transitions and pagination positions.
 *
 * @package App\Core\Engine\Application\Navigation
 */
interface RecordNavigationServiceInterface
{
    /**
     * Resolves previous and next record IDs and list position for the given record.
     *
     * @param string            $moduleName Module machine name.
     * @param int               $recordId   Current record primary key.
     * @param GridRequest       $request    Active list filter/sort/page state.
     * @param PermissionContext $context    Security context.
     * @param int|null          $filterId   Optional active filter ID.
     * @return RecordNavigationResult Computed navigation result.
     */
    public function resolveNavigation(
        string            $moduleName,
        int               $recordId,
        GridRequest       $request,
        PermissionContext $context,
        ?int              $filterId = null,
    ): RecordNavigationResult;

    /**
     * Invalidates cached navigation ID windows for a mutated module and/or physical table.
     */
    public function invalidateModule(string $moduleName, string $tableName = ''): void;
}
