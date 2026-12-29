<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Event;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapWorkflowFactory;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Engine\Infrastructure\Settings\EngineSettings;
use App\Core\Sync\Application\Listener\SyncRecordLifecycleListener;
use App\Modules\Panel\Automation\Workflows\Application\Listener\WorkflowRecordLifecycleListener;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowDagEngine;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowRepository;
use App\Modules\Workspace\Desk\Calendar\Application\Listener\CalendarInvitationRecordListener;
use App\Modules\Workspace\Desk\Dav\Application\Listener\DavSyncRecordListener;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavQueueDispatcher;
use App\Modules\Workspace\Start\Users\Infrastructure\Listener\UserSessionRevocationListener;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserSessionRepository;
use ArrayObject;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Unified factory constructing `SystemEventDispatcher` with the complete core + extension listener set
 * across HTTP, CLI, CRON, Background Queue, Inbound Mail, and Installer entry points.
 */
final readonly class SystemEventDispatcherFactory
{
    public static function createForPdo(
        PDO $pdo,
        string $tablePrefix,
        ?ContainerInterface $container = null,
        ?RecordEventListenerRegistry $extensionRegistry = null,
    ): SystemEventDispatcher {
        if ($container !== null && $container->has(SystemEventDispatcher::class)) {
            $resolved = $container->get(SystemEventDispatcher::class);
            if ($resolved instanceof SystemEventDispatcher) {
                return $resolved;
            }
        }

        /** @var ArrayObject<string, SystemEventDispatcher> $dispatcherRef */
        $dispatcherRef = new ArrayObject();
        $auditRepo = new SqlAuditRepository($pdo, $tablePrefix);
        $settings = new EngineSettings($pdo, $tablePrefix);
        $davListener = self::resolveOrNull($container, DavSyncRecordListener::class)
            ?? new DavSyncRecordListener(new DavQueueDispatcher($pdo, $tablePrefix));
        $workflowListener = self::resolveOrNull($container, WorkflowRecordLifecycleListener::class);
        if (
            $workflowListener === null
            && SqlTableSchemaHelper::getTableColumns($pdo, $tablePrefix . 'mod_workflows_records') !== []
        ) {
            $crudResolver = BootstrapWorkflowFactory::createLazyCrudResolver(
                $pdo,
                $tablePrefix,
                $container,
                static fn(): ?EventDispatcherInterface => $dispatcherRef['instance'] ?? null,
                $auditRepo
            );
            $workflowListener = new WorkflowRecordLifecycleListener(
                new WorkflowDagEngine(
                    new SqlWorkflowRepository($pdo, $tablePrefix),
                    $pdo,
                    $tablePrefix,
                    crudServiceResolver: $crudResolver
                ),
                $pdo
            );
        }
        $calendarListener = self::resolveOrNull($container, CalendarInvitationRecordListener::class);
        $syncListener = self::resolveOrNull($container, SyncRecordLifecycleListener::class)
            ?? new SyncRecordLifecycleListener(pdo: $pdo);
        $sessionListener = new UserSessionRevocationListener(new SqlUserSessionRepository($pdo, $tablePrefix));
        $registry = $extensionRegistry ?? self::resolveRegistry($container);

        $dispatcher = SystemEventDispatcher::createWithRegistry(
            $auditRepo,
            $settings,
            [$davListener, $workflowListener, $calendarListener, $syncListener],
            $sessionListener,
            $registry
        );
        $dispatcherRef['instance'] = $dispatcher;

        return $dispatcher;
    }

    private static function resolveOrNull(?ContainerInterface $container, string $serviceId): ?object
    {
        if ($container === null || !$container->has($serviceId)) {
            return null;
        }
        $instance = $container->get($serviceId);

        return is_object($instance) ? $instance : null;
    }

    private static function resolveRegistry(?ContainerInterface $container): ?RecordEventListenerRegistry
    {
        $resolved = self::resolveOrNull($container, RecordEventListenerRegistry::class);

        return $resolved instanceof RecordEventListenerRegistry ? $resolved : null;
    }
}
