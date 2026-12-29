<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Queue\Application\Listener\UserTaskNotificationBridgeListener;
use App\Modules\Panel\Automation\Queue\Application\Service\UserBackgroundTaskFeedService;
use App\Modules\Panel\Automation\Queue\Application\Service\UserTaskNotificationBridgeService;
use App\Modules\Panel\Automation\Queue\Application\Task\DrainGatekeeperIngestTask;
use App\Modules\Panel\Automation\Queue\Application\Task\ProcessQueueTask;
use App\Modules\Panel\Automation\Queue\Domain\Repository\PicklistReassignmentRepositoryInterface;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueBulkMutationRepositoryInterface;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use App\Modules\Panel\Automation\Queue\Infrastructure\Repository\SqlPicklistReassignmentRepository;
use App\Modules\Panel\Automation\Queue\Infrastructure\Repository\SqlQueueBulkMutationRepository;
use App\Modules\Panel\Automation\Queue\Infrastructure\Repository\SqlQueueRepository;
use App\Modules\Panel\Automation\Workflows\Application\Listener\WorkflowRecordLifecycleListener;
use App\Modules\Panel\Automation\Workflows\Application\Service\GatekeeperIngestDrainService;
use App\Modules\Panel\Automation\Workflows\Application\Service\GatekeeperTokenService;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowDagEngine;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowManagementApplicationService;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRepositoryInterface;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowTicketSupportRepositoryInterface;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowRepository;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowTicketSupportRepository;
use PDO;
use Psr\Container\ContainerInterface;

/**
 * Yii3 Service provider for Automation & Unified Background Queue dependency injection bindings.
 */
final class AutomationModuleServiceProvider
{
    /**
     * @return array<string, mixed>
     */
    public static function getDefinitions(): array
    {
        return self::workflowDefinitions() + self::queueDefinitions();
    }

    /**
     * @return array<string, mixed>
     */
    private static function workflowDefinitions(): array
    {
        return [
            WorkflowRepositoryInterface::class => static fn(PDO $pdo): WorkflowRepositoryInterface
                => new SqlWorkflowRepository($pdo),

            SqlWorkflowRepository::class => static fn(PDO $pdo): SqlWorkflowRepository
                => new SqlWorkflowRepository($pdo),

            WorkflowTicketSupportRepositoryInterface::class => static fn(
                ContainerInterface $c,
            ): WorkflowTicketSupportRepositoryInterface => new SqlWorkflowTicketSupportRepository(
                $c->get(PDO::class),
                self::resolveTierPrefix($c)
            ),

            WorkflowManagementApplicationService::class => static fn(
                WorkflowRepositoryInterface $repo,
            ): WorkflowManagementApplicationService => new WorkflowManagementApplicationService($repo),

            WorkflowDagEngine::class => static fn(ContainerInterface $c): WorkflowDagEngine
                => new WorkflowDagEngine(
                    $c->get(SqlWorkflowRepository::class),
                    self::resolveOptionalPdo($c),
                    crudServiceResolver: static fn(): ?UniversalCrudServiceInterface
                        => self::resolveOptionalCrud($c)
                ),

            WorkflowRecordLifecycleListener::class => static fn(ContainerInterface $c): WorkflowRecordLifecycleListener
                => new WorkflowRecordLifecycleListener(
                    $c->get(WorkflowDagEngine::class),
                    self::resolveOptionalPdo($c)
                ),

            GatekeeperTokenService::class => static fn(): GatekeeperTokenService
                => new GatekeeperTokenService(),

            GatekeeperIngestDrainService::class => static fn(ContainerInterface $c): GatekeeperIngestDrainService
                => self::buildGatekeeperDrainService($c),

            DrainGatekeeperIngestTask::class => static fn(ContainerInterface $c): DrainGatekeeperIngestTask
                => new DrainGatekeeperIngestTask(
                    $c->get(GatekeeperIngestDrainService::class),
                    self::resolveOptionalPdo($c)
                ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function queueDefinitions(): array
    {
        return [
            QueueRepositoryInterface::class => static fn(ContainerInterface $c): QueueRepositoryInterface
                => new SqlQueueRepository($c->get(PDO::class), self::resolveTierPrefix($c)),

            QueueBulkMutationRepositoryInterface::class => static fn(
                ContainerInterface $c,
            ): QueueBulkMutationRepositoryInterface => new SqlQueueBulkMutationRepository(
                $c->get(PDO::class),
                self::resolveTierPrefix($c)
            ),

            PicklistReassignmentRepositoryInterface::class => static fn(
                ContainerInterface $c,
            ): PicklistReassignmentRepositoryInterface => new SqlPicklistReassignmentRepository(
                $c->get(PDO::class),
                self::resolveTierPrefix($c)
            ),

            UserBackgroundTaskFeedService::class => static fn(ContainerInterface $c): UserBackgroundTaskFeedService
                => new UserBackgroundTaskFeedService(self::resolveOptionalPdo($c), self::resolveOptionalTier($c)),

            UserTaskNotificationBridgeService::class => static fn(
                ContainerInterface $c,
            ): UserTaskNotificationBridgeService => new UserTaskNotificationBridgeService(
                $c->get(PDO::class),
                self::resolveOptionalTier($c)
            ),

            UserTaskNotificationBridgeListener::class => static fn(
                ContainerInterface $c,
            ): UserTaskNotificationBridgeListener => new UserTaskNotificationBridgeListener(
                $c->get(UserTaskNotificationBridgeService::class)
            ),

            ProcessQueueTask::class => static fn(ContainerInterface $c): ProcessQueueTask
                => new ProcessQueueTask($c->get(PDO::class), self::resolveTierPrefix($c)),
        ];
    }

    private static function buildGatekeeperDrainService(ContainerInterface $c): GatekeeperIngestDrainService
    {
        $hasPdo = $c->has(PDO::class);

        return new GatekeeperIngestDrainService(
            $hasPdo ? $c->get(WorkflowDagEngine::class) : null,
            null,
            $hasPdo ? $c->get(WorkflowRepositoryInterface::class) : null
        );
    }

    private static function resolveOptionalPdo(ContainerInterface $c): ?PDO
    {
        if (!$c->has(PDO::class)) {
            return null;
        }
        $pdo = $c->get(PDO::class);

        return $pdo instanceof PDO ? $pdo : null;
    }

    private static function resolveOptionalTier(ContainerInterface $c): ?AppTier
    {
        if (!$c->has(AppTier::class)) {
            return null;
        }
        $tier = $c->get(AppTier::class);

        return $tier instanceof AppTier ? $tier : null;
    }

    private static function resolveTierPrefix(ContainerInterface $c): ?string
    {
        return self::resolveOptionalTier($c)?->prefix();
    }

    private static function resolveOptionalCrud(ContainerInterface $c): ?UniversalCrudServiceInterface
    {
        if (!$c->has(UniversalCrudServiceInterface::class)) {
            return null;
        }
        $crud = $c->get(UniversalCrudServiceInterface::class);

        return $crud instanceof UniversalCrudServiceInterface ? $crud : null;
    }
}
