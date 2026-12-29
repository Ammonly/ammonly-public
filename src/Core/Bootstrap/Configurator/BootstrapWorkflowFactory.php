<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Application\Query\RelationResolver;
use App\Core\Engine\Application\Query\UniversalQueryBuilder;
use App\Core\Engine\Application\Registry\UiTypeRegistryFactory;
use App\Core\Engine\Application\Security\ModuleAccessAuthorizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Application\Service\UniversalCrudCollaborators;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Application\Transformer\DefaultTransformersFactory;
use App\Core\Engine\Application\Validator\UiTypeValidator;
use App\Core\Engine\Application\Validator\UniversalValidationEngine;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Engine\Infrastructure\Repository\SqlPrefixRepository;
use App\Core\Event\SystemEventDispatcherFactory;
use App\Core\Sharing\Application\Service\SharingFieldPolicyService;
use App\Core\Sync\Application\Service\WorkflowCrossTierSyncExecutor;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowDagEngine;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowExecutionControlService;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowRepository;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowRunLifecycleRepository;
use App\Modules\Panel\Automation\Workflows\Presentation\Api\WorkflowApiController;
use App\Modules\Panel\Automation\Workflows\Presentation\Api\WorkflowExecutionApiController;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use ArrayObject;
use Closure;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Factory assembling the Workflow DAG engine, run-lifecycle repository, and REST API controllers.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class BootstrapWorkflowFactory
{
    /**
     * @param (Closure(): ?UniversalCrudServiceInterface)|null $crudServiceResolver
     * @return array{0: SqlWorkflowRepository, 1: WorkflowDagEngine}
     */
    public function createEngine(BootstrapEngineContext $context, ?Closure $crudServiceResolver = null): array
    {
        /** @var ArrayObject<string, UniversalCrudServiceInterface> $fallbackMemo */
        $fallbackMemo = new ArrayObject();
        $effectiveResolver = static function () use (
            $crudServiceResolver,
            $context,
            $fallbackMemo
        ): UniversalCrudServiceInterface {
            $resolved = $crudServiceResolver !== null ? $crudServiceResolver() : null;
            if ($resolved instanceof UniversalCrudServiceInterface) {
                return $resolved;
            }

            return $fallbackMemo['crud'] ??= self::buildTierScopedCrudService(
                $context->pdo,
                $context->prefix,
                $context->eventDispatcher,
                $context->metadataRepo,
                $context->permissionGuard,
                $context->auditRepo
            );
        };

        $workflowRepo = new SqlWorkflowRepository($context->pdo, $context->prefix);
        $workflowEngine = new WorkflowDagEngine(
            $workflowRepo,
            $context->pdo,
            $context->prefix,
            crudServiceResolver: $effectiveResolver
        );

        return [$workflowRepo, $workflowEngine];
    }

    /**
     * Builds a memoized lazy resolver returning a container-managed or tier-scoped `UniversalCrudServiceInterface`
     * backed by `SqlAccessRepository`, `SqlProfilePermissionRepository`, `PermissionGuard`, and `SqlAuditRepository`.
     *
     * @param (Closure(): ?EventDispatcherInterface)|EventDispatcherInterface|null $eventDispatcher
     * @return Closure(): UniversalCrudServiceInterface
     */
    public static function createLazyCrudResolver(
        PDO $pdo,
        string $tablePrefix,
        ?ContainerInterface $container = null,
        Closure|EventDispatcherInterface|null $eventDispatcher = null,
        ?SqlAuditRepository $auditRepo = null,
    ): Closure {
        /** @var ArrayObject<string, UniversalCrudServiceInterface> $memo */
        $memo = new ArrayObject();

        return static function () use (
            $pdo,
            $tablePrefix,
            $container,
            $eventDispatcher,
            $auditRepo,
            $memo
        ): UniversalCrudServiceInterface {
            if ($container !== null && $container->has(UniversalCrudServiceInterface::class)) {
                $fromContainer = $container->get(UniversalCrudServiceInterface::class);
                if ($fromContainer instanceof UniversalCrudServiceInterface) {
                    return $fromContainer;
                }
            }
            if (isset($memo['crud'])) {
                return $memo['crud'];
            }
            $resolvedDispatcher = $eventDispatcher instanceof Closure ? $eventDispatcher() : $eventDispatcher;
            $dispatcher = $resolvedDispatcher instanceof EventDispatcherInterface ? $resolvedDispatcher : null;
            $memo['crud'] = self::buildTierScopedCrudService($pdo, $tablePrefix, $dispatcher, null, null, $auditRepo);

            return $memo['crud'];
        };
    }

    public static function buildTierScopedCrudService(
        PDO $pdo,
        string $tablePrefix,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?MetadataRepositoryInterface $metadataRepo = null,
        ?PermissionGuard $permissionGuard = null,
        ?SqlAuditRepository $auditRepo = null,
    ): UniversalCrudServiceInterface {
        $metaRepo = $metadataRepo ?? new SqlMetadataRepository(pdo: $pdo, tablePrefix: $tablePrefix);
        $accessRepo = new SqlAccessRepository(pdo: $pdo, tablePrefix: $tablePrefix);
        $profileRepo = new SqlProfilePermissionRepository(pdo: $pdo, tablePrefix: $tablePrefix);
        $guard = $permissionGuard ?? new PermissionGuard(
            accessRepo: $accessRepo,
            profileRepo: $profileRepo,
            sharingPolicyService: SharingFieldPolicyService::fromPdo($pdo),
        );
        $filterBuilder = new UniversalFilterClauseBuilder(pdo: $pdo, guard: $guard);
        $queryBuilder = new UniversalQueryBuilder($pdo, new RelationResolver($pdo), $filterBuilder);
        $persistenceManager = new UniversalPersistenceManager($pdo, null, $tablePrefix);
        $tierProfile = AppTier::tryFromPrefix($tablePrefix)?->value;
        $uiTypeRegistry = UiTypeRegistryFactory::fromBasePath(dirname(__DIR__, 4), $tierProfile, null, $guard);
        $transformers = DefaultTransformersFactory::createPipeline(null, $uiTypeRegistry->transformers());
        $uiTypeVal = new UiTypeValidator(null, $guard, $uiTypeRegistry);
        $validator = new UniversalValidationEngine($pdo, uiTypeValidator: $uiTypeVal, guard: $guard);
        $audit = $auditRepo ?? new SqlAuditRepository($pdo, $tablePrefix);
        $dispatcher = $eventDispatcher ?? SystemEventDispatcherFactory::createForPdo($pdo, $tablePrefix);
        $lockService = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql'
            ? DistributedLockService::createMysql($pdo)
            : null;
        $prefixGen = new PrefixGeneratorService(new SqlPrefixRepository($pdo, $tablePrefix), $lockService);
        $collaborators = (new UniversalCrudCollaborators($dispatcher, null, $audit, null, $prefixGen))
            ->withProfileRepo($profileRepo);

        return new UniversalCrudService(
            $metaRepo,
            $guard,
            $queryBuilder,
            $persistenceManager,
            $transformers,
            $validator,
            $collaborators
        );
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
        $driverName = strtolower((string) $context->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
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
