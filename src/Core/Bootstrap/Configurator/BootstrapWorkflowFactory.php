<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Engine\Application\Security\ModuleAccessAuthorizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Sync\Application\Service\WorkflowCrossTierSyncExecutor;
use App\Modules\Automation\Application\Service\WorkflowDagEngine;
use App\Modules\Automation\Application\Service\WorkflowExecutionControlService;
use App\Modules\Automation\Infrastructure\Repository\SqlWorkflowRepository;
use App\Modules\Automation\Infrastructure\Repository\SqlWorkflowRunLifecycleRepository;
use App\Modules\Automation\Presentation\Api\WorkflowApiController;
use App\Modules\Automation\Presentation\Api\WorkflowExecutionApiController;

/**
 * Factory assembling the Workflow DAG engine, run-lifecycle repository, and REST API controllers.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class BootstrapWorkflowFactory
{
    /**
     * @return array{0: SqlWorkflowRepository, 1: WorkflowDagEngine}
     */
    public function createEngine(BootstrapEngineContext $context): array
    {
        $workflowRepo = new SqlWorkflowRepository($context->pdo, $context->prefix);
        $workflowEngine = new WorkflowDagEngine($workflowRepo, $context->pdo, $context->prefix);

        return [$workflowRepo, $workflowEngine];
    }

    public function createApiController(
        BootstrapEngineContext $context,
        SqlWorkflowRepository $workflowRepo,
        WorkflowDagEngine $workflowEngine,
        PermissionGuard $permissionGuard,
        UniversalCrudServiceInterface $crudService
    ): WorkflowApiController {
        $authorizer = new ModuleAccessAuthorizer($context->metadataRepo, $permissionGuard);
        $lifecycleRepo = new SqlWorkflowRunLifecycleRepository($context->pdo, $context->prefix);
        $syncExecutor = new WorkflowCrossTierSyncExecutor($context->pdo);
        $driverName = strtolower((string) $context->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
        $lockService = $driverName === 'mysql'
            ? DistributedLockService::createMysql($context->pdo)
            : null;

        $controlService = new WorkflowExecutionControlService(
            $workflowRepo,
            $lifecycleRepo,
            $workflowEngine,
            $permissionGuard,
            $crudService,
            $syncExecutor,
            $lockService
        );
        $executionApi = new WorkflowExecutionApiController(
            $workflowRepo,
            $controlService,
            $authorizer,
            $context->psr17Factory,
            null,
            $permissionGuard
        );

        return new WorkflowApiController(
            $workflowRepo,
            $workflowEngine,
            $context->psr17Factory,
            $authorizer,
            $crudService,
            null,
            $executionApi,
            $permissionGuard
        );
    }
}
