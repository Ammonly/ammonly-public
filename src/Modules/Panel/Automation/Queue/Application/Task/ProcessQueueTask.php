<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\MultiDbRouter;
use App\Core\DataExchange\Application\Handler\ImportQueueJobHandler;
use App\Core\DataExchange\Application\Service\DataImportService;
use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Application\Query\RelationResolver;
use App\Core\Engine\Application\Query\UniversalQueryBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Application\Service\UniversalCrudCollaborators;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Transformer\DefaultTransformersFactory;
use App\Core\Engine\Application\Validator\UniversalValidationEngine;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Engine\Infrastructure\Repository\SqlPrefixRepository;
use App\Core\Memory\Application\Service\RuntimeMemoryCleaner;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Queue\Application\Handler\BulkActionJobHandler;
use App\Modules\Panel\Automation\Queue\Application\Handler\PicklistValueReassignHandler;
use App\Modules\Panel\Automation\Queue\Application\Service\QueueManager;
use App\Modules\Panel\Automation\Queue\Application\Service\UserTaskNotificationBridgeService;
use App\Modules\Panel\Automation\Queue\Infrastructure\Repository\SqlQueueRepository;
use App\Modules\Workspace\Desk\Dav\Application\Handler\DavCalendarPushJobHandler;
use App\Modules\Workspace\Desk\Dav\Application\Handler\DavContactPushJobHandler;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavAccountResolver;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavCalendarSyncService;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavContactSyncService;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Client\CurlDavClient;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Converter\ICalendarConverter;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Converter\VCardConverter;
use App\Modules\Panel\System\Pdf\Application\Handler\PdfBatchExportJobHandler;
use App\Core\Event\SystemEventDispatcherFactory;
use App\Core\Exception\DatabaseConnectionException;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use DateTimeImmutable;
use Exception;
use PDO;

/**
 * Background Task Queue Worker CRON Task.
 *
 * Processes asynchronous queue jobs, tracks heartbeats, unblocks zombie jobs,
 * guarantees `ImportQueueJobHandler` registration in CLI, and reclaims PHP heap per job.
 */
final readonly class ProcessQueueTask implements CronTaskInterface
{
    private string $tablePrefix;

    public function __construct(
        private QueueManager|PDO|null $queueSource = null,
        ?string $tablePrefix = null,
        private ?int $maxJobsPerRun = null,
        private ?int $zombieTimeoutSeconds = null,
        private ?DataImportService $dataImportService = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /** {@inheritdoc} */
    public function run(): string
    {
        $queueManager = $this->resolveQueueManager();
        $pdo = $this->queueSource instanceof PDO ? $this->queueSource : null;
        $batchLimit = $this->maxJobsPerRun
            ?? RuntimeSettingResolver::getInt('queue.worker_batch_size', $pdo, $this->tablePrefix, 500);
        $zombieTimeout = $this->zombieTimeoutSeconds
            ?? RuntimeSettingResolver::getInt('queue.zombie_timeout_seconds', $pdo, $this->tablePrefix, 86400);
        $now = new DateTimeImmutable();

        $recoveredZombies = $queueManager->recoverZombies($zombieTimeout, $now);

        $processedCount = 0;
        for ($i = 0; $i < $batchLimit; $i++) {
            $jobNow = new DateTimeImmutable();
            $hasJob = $queueManager->processNext($jobNow);
            if (!$hasJob) {
                break;
            }
            $processedCount++;
            \App\Core\Database\Transaction\SqlTransactionManager::clearPendingCallbacks($pdo);
            RuntimeMemoryCleaner::collectAndReset();
        }

        return sprintf(
            'Queue worker processed %d jobs. Recovered %d stale zombie tasks.',
            $processedCount,
            $recoveredZombies
        );
    }

    private function resolveQueueManager(): QueueManager
    {
        if ($this->queueSource instanceof QueueManager) {
            return $this->queueSource;
        }

        $pdo = $this->resolvePdo();
        $repo = new SqlQueueRepository($pdo, $this->tablePrefix);
        $accessRepo = new SqlAccessRepository(pdo: $pdo, tablePrefix: $this->tablePrefix);
        $profileRepo = new SqlProfilePermissionRepository(pdo: $pdo, tablePrefix: $this->tablePrefix);
        $guard = new PermissionGuard($accessRepo, $profileRepo);
        $reassignHandler = new PicklistValueReassignHandler($pdo, $this->tablePrefix, $guard);
        $bulkActionHandler = new BulkActionJobHandler($pdo, $this->tablePrefix, $guard);

        $davClient = new CurlDavClient();
        $davCalSync = new DavCalendarSyncService(
            $pdo,
            $davClient,
            new ICalendarConverter(),
            $this->tablePrefix
        );
        $davConSync = new DavContactSyncService(
            $pdo,
            $davClient,
            new VCardConverter(),
            $this->tablePrefix
        );
        $davResolver = new DavAccountResolver($pdo, $this->tablePrefix);

        $importService = $this->dataImportService ?? $this->createFallbackImportService($pdo);
        $lockService = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql'
            ? DistributedLockService::createMysql($pdo)
            : null;
        $eventDispatcher = SystemEventDispatcherFactory::createForPdo($pdo, $this->tablePrefix);

        $handlers = [
            $reassignHandler,
            $bulkActionHandler,
            new DavCalendarPushJobHandler($davCalSync, $davResolver),
            new DavContactPushJobHandler($davConSync, $davResolver),
            new ImportQueueJobHandler($importService, $pdo, $this->tablePrefix),
            new PdfBatchExportJobHandler($pdo, $this->tablePrefix, permissionGuard: $guard),
        ];

        return new QueueManager(
            $repo,
            $handlers,
            new UserTaskNotificationBridgeService($pdo, $this->tablePrefix),
            $lockService,
            $eventDispatcher
        );
    }

    private function createFallbackImportService(PDO $pdo): DataImportService
    {
        $metaRepo = new SqlMetadataRepository(pdo: $pdo, tablePrefix: $this->tablePrefix);
        $accessRepo = new SqlAccessRepository(pdo: $pdo, tablePrefix: $this->tablePrefix);
        $profileRepo = new SqlProfilePermissionRepository(pdo: $pdo, tablePrefix: $this->tablePrefix);
        $guard = new PermissionGuard($accessRepo, $profileRepo);
        $filterBuilder = new UniversalFilterClauseBuilder(pdo: $pdo, guard: $guard);
        $queryBuilder = new UniversalQueryBuilder($pdo, new RelationResolver($pdo), $filterBuilder);
        $persistenceManager = new UniversalPersistenceManager($pdo, null, $this->tablePrefix);
        $tierProfile = \App\Core\Tier\Domain\Model\AppTier::tryFromPrefix($this->tablePrefix)?->value;
        $uiTypeRegistry = \App\Core\Engine\Application\Registry\UiTypeRegistryFactory::fromBasePath(
            dirname(__DIR__, 7), $tierProfile, null, $guard
        );
        $transformers = DefaultTransformersFactory::createPipeline(null, $uiTypeRegistry->transformers());
        $uiTypeVal = new \App\Core\Engine\Application\Validator\UiTypeValidator(null, $guard, $uiTypeRegistry);
        $validator = new UniversalValidationEngine($pdo, uiTypeValidator: $uiTypeVal, guard: $guard);
        $dispatcher = SystemEventDispatcherFactory::createForPdo($pdo, $this->tablePrefix);
        $auditRepo = new SqlAuditRepository($pdo, $this->tablePrefix);
        $lockService = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql'
            ? DistributedLockService::createMysql($pdo)
            : null;
        $prefixGen = new PrefixGeneratorService(new SqlPrefixRepository($pdo, $this->tablePrefix), $lockService);
        $basePath = dirname(__DIR__, 7);
        $hookDeps = [
            PDO::class => $pdo,
            \App\Core\Engine\Domain\Repository\MetadataRepositoryInterface::class => $metaRepo,
            PermissionGuard::class => $guard,
        ];
        $lifecycleHooks = new \App\Core\Engine\Application\Service\RecordLifecycleHookRegistry(
            metadata: $metaRepo,
            permissionGuard: $guard,
            initialHooks: ModuleDiKeyAggregator::resolveListFromBasePath(
                $basePath, $tierProfile, ModuleDiKeyAggregator::RECORD_LIFECYCLE_HOOKS_KEY, $hookDeps
            )
        );
        $postPersistRegistry = new \App\Core\Engine\Application\Service\PostPersistActionRegistry(
            ModuleDiKeyAggregator::resolveMapFromBasePath(
                $basePath, $tierProfile, ModuleDiKeyAggregator::POST_PERSIST_ACTIONS_KEY, $hookDeps
            )
        );
        $collaborators = (new UniversalCrudCollaborators(
            $dispatcher,
            null,
            $auditRepo,
            null,
            $prefixGen,
            $lifecycleHooks
        ))->withProfileRepo($profileRepo)->withLifecycleHookRegistry($lifecycleHooks);
        $postPersist = new \App\Core\Engine\Application\Service\CrudPostPersistHookDispatcher(
            $pdo, $dispatcher, null, $lifecycleHooks, $postPersistRegistry
        );
        $components = \App\Core\Engine\Application\Service\UniversalCrudSubcomponents::createDefault(
            $metaRepo, $guard, $persistenceManager, $transformers, $dispatcher, $collaborators,
            ['postPersistDispatcher' => $postPersist]
        );

        $crudService = new UniversalCrudService(
            $metaRepo,
            $guard,
            $queryBuilder,
            $persistenceManager,
            $transformers,
            $validator,
            $collaborators->withComponents($components)
        );

        $rowNormalizer = new \App\Core\DataExchange\Domain\Service\ImportRowNormalizer(
            new \App\Core\DataExchange\Domain\Service\UiTypeImportValidator(null, $uiTypeRegistry)
        );

        return new DataImportService(
            $crudService, $pdo, $this->tablePrefix, $guard,
            DataImportService::MAX_SYNC_ROWS, DataImportService::MAX_BACKGROUND_ROWS, [], $rowNormalizer
        );
    }

    private function resolvePdo(): PDO
    {
        if ($this->queueSource instanceof PDO) {
            return $this->queueSource;
        }

        try {
            $config = InstallerConfigLoader::load();
            $dbParams = (array) ($config['db'] ?? []);
            $router = new MultiDbRouter(['default' => $dbParams]);

            return $router->getConnection('default');
        } catch (Exception $e) {
            error_log('[ProcessQueueTask] Database connection failed: ' . $e->getMessage());
            throw new DatabaseConnectionException('Database connection failed: ' . $e->getMessage(), 0, $e);
        }
    }
}
