<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Workflow Engine Contract.
 *
 * Defines the interface for invoking workflow lifecycle hooks
 * during CRUD operations in UniversalCrudService.
 *
 * @package App\Core\Engine\Domain\Service
 */
interface WorkflowEngineInterface
{
    /**
     * Executes synchronous before-save/delete workflow hooks.
     *
     * @param string                    $moduleName  Machine module name.
     * @param string                    $triggerType Stage: 'before_create' | 'before_update' | 'before_delete'.
     * @param array<string, mixed>      $data        Active payload to be saved or modified.
     * @param array<string, mixed>|null $snapshot    Previous database snapshot (for update/delete).
     * @param PermissionContext         $context     Security context of the executing user.
     * @return array<string, mixed> Potentially modified data payload.
     */
    public function executeBeforeHook(
        string            $moduleName,
        string            $triggerType,
        array             $data,
        ?array            $snapshot,
        PermissionContext $context
    ): array;
}
