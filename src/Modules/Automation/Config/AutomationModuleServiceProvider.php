<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Modules\Automation\Application\Listener\WorkflowRecordLifecycleListener;
use App\Modules\Automation\Application\Service\GatekeeperIngestDrainService;
use App\Modules\Automation\Application\Service\GatekeeperTokenService;
use App\Modules\Automation\Application\Service\WorkflowDagEngine;
use App\Modules\Automation\Domain\Repository\WorkflowRepositoryInterface;
use App\Modules\Automation\Infrastructure\Repository\SqlWorkflowRepository;
use App\Modules\Automation\Queue\Application\Task\DrainGatekeeperIngestTask;
use PDO;
use Psr\Container\ContainerInterface;

/**
 * Service provider for Automation domain module dependency injection bindings.
 *
 * @package App\Modules\Automation\Config
 */
final class AutomationModuleServiceProvider
{
    /**
     * @return array<string, mixed>
     */
    public static function getDefinitions(): array
    {
        return [
            WorkflowRepositoryInterface::class => static fn(PDO $pdo): WorkflowRepositoryInterface
                => new SqlWorkflowRepository($pdo),

            SqlWorkflowRepository::class => static fn(PDO $pdo): SqlWorkflowRepository
                => new SqlWorkflowRepository($pdo),

            WorkflowDagEngine::class => static fn(ContainerInterface $c): WorkflowDagEngine
                => new WorkflowDagEngine(
                    $c->get(SqlWorkflowRepository::class),
                    $c->has(PDO::class) ? $c->get(PDO::class) : null,
                    crudServiceResolver: static fn(): ?UniversalCrudServiceInterface
                        => $c->has(UniversalCrudServiceInterface::class)
                            ? $c->get(UniversalCrudServiceInterface::class)
                            : null
                ),

            WorkflowRecordLifecycleListener::class => static fn(ContainerInterface $c): WorkflowRecordLifecycleListener
                => new WorkflowRecordLifecycleListener(
                    $c->get(WorkflowDagEngine::class),
                    $c->has(PDO::class) ? $c->get(PDO::class) : null
                ),

            GatekeeperTokenService::class => static fn(): GatekeeperTokenService
                => new GatekeeperTokenService(),

            GatekeeperIngestDrainService::class => static fn(ContainerInterface $c): GatekeeperIngestDrainService
                => new GatekeeperIngestDrainService(
                    $c->has(PDO::class) ? $c->get(WorkflowDagEngine::class) : null,
                    null,
                    $c->has(PDO::class) ? $c->get(WorkflowRepositoryInterface::class) : null
                ),

            DrainGatekeeperIngestTask::class => static fn(ContainerInterface $c): DrainGatekeeperIngestTask
                => new DrainGatekeeperIngestTask(
                    $c->get(GatekeeperIngestDrainService::class),
                    $c->has(PDO::class) ? $c->get(PDO::class) : null
                ),
        ];
    }
}
