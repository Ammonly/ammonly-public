<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Action\Application\Service\ActionRegistryService;
use App\Core\Action\Infrastructure\Repository\SqlActionRepository;
use App\Core\Api\Application\Service\EngineModuleTierGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\BulkActionService;
use App\Core\Engine\Application\Service\Calendar\UniversalScopedCalendarQueryService;
use App\Core\Engine\Application\Service\HtmxEngineExtendedActionGateway;
use App\Core\Engine\Application\Service\Kanban\KanbanProcessBoardEnricher;
use App\Core\Engine\Application\Service\Kanban\KanbanProcessMoveService;
use App\Core\Engine\Application\Service\KanbanBoardQueryService;
use App\Core\Engine\Application\Service\KanbanStatusTransitionService;
use App\Core\Engine\Application\Service\ModuleFieldCreationService;
use App\Core\Engine\Application\Service\ModuleFieldReorderService;
use App\Core\Engine\Application\Service\PicklistLockPolicyAuditService;
use App\Core\Engine\Application\Service\PicklistValuePersistenceHelper;
use App\Core\Engine\Application\Service\RecordEmailLinkService;
use App\Core\Engine\Application\Service\RecordFavoriteService;
use App\Core\Engine\Application\Service\RecordPinService;
use App\Core\Engine\Application\Service\TagCatalogService;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Repository\ModuleFieldsRepositoryInterface;
use App\Core\Engine\Domain\Repository\ModuleRelationsRepositoryInterface;
use App\Core\Engine\Domain\Repository\PicklistValueRepositoryInterface;
use App\Core\Engine\Domain\Repository\RecordPasswordRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Engine\Infrastructure\Repository\SqlModuleFieldsRepository;
use App\Core\Engine\Infrastructure\Repository\SqlModuleRelationsRepository;
use App\Core\Engine\Infrastructure\Repository\SqlPicklistValueRepository;
use App\Core\Engine\Infrastructure\Repository\SqlRecordPasswordRepository;
use App\Core\Grid\Widget\Application\Service\GridTabsQueryService;
use App\Core\Grid\Widget\Application\Service\GridTabsQueryServiceInterface;
use App\Core\Grid\Widget\Application\Service\GridWidgetLayoutManager;
use App\Core\Grid\Widget\WidgetRegistry;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\RecordView\Application\Service\RecordViewDetailStateResolver;
use App\Core\Security\Password\CompromisedPasswordValidatorInterface;
use App\Core\Security\Password\HibpCompromisedPasswordValidator;
use App\Core\Sync\Application\Service\TicketEmailSyncBridgeService;
use App\Modules\Automation\Checklist\Application\Service\ChecklistDetailViewResolver;
use App\Modules\Automation\Checklist\Domain\Repository\ChecklistRepositoryInterface;
use App\Modules\Automation\Checklist\Infrastructure\Repository\SqlChecklistRepository;
use App\Modules\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use App\Modules\Automation\Queue\Infrastructure\Repository\SqlQueueRepository;
use App\Modules\User\Domain\Repository\UserPasswordTargetInspectorInterface;
use App\Modules\User\Infrastructure\Repository\SqlUserPasswordTargetInspector;
use InvalidArgumentException;
use PDO;
use Yiisoft\Session\SessionInterface;

/**
 * Infrastructure Wiring Factory isolating legacy PDO / concrete SQL repository instantiation
 * strictly inside the Infrastructure layer so Presentation controllers hold zero PDO or Sql*Repository imports.
 *
 * @package App\Core\Engine\Infrastructure\Factory
 */
final readonly class EnginePresentationWiringFactory
{
    public static function resolveModuleFieldsRepository(
        object $repoOrPdo, string $prefix
    ): ModuleFieldsRepositoryInterface {
        return $repoOrPdo instanceof ModuleFieldsRepositoryInterface
            ? $repoOrPdo
            : new SqlModuleFieldsRepository(self::assertPdo($repoOrPdo), $prefix);
    }

    public static function createModuleFieldReorderService(
        ?object $repoOrPdo, string $prefix, ?PermissionGuard $guard = null
    ): ModuleFieldReorderService {
        return new ModuleFieldReorderService($repoOrPdo instanceof PDO ? $repoOrPdo : null, $prefix, $guard);
    }

    public static function createModuleFieldCreationService(
        ?object $repoOrPdo, string $prefix
    ): ModuleFieldCreationService {
        return new ModuleFieldCreationService($repoOrPdo instanceof PDO ? $repoOrPdo : null, $prefix);
    }

    public static function resolveModuleRelationsRepository(
        object $repoOrPdo, string $prefix
    ): ModuleRelationsRepositoryInterface {
        return $repoOrPdo instanceof ModuleRelationsRepositoryInterface
            ? $repoOrPdo
            : new SqlModuleRelationsRepository(self::assertPdo($repoOrPdo), $prefix);
    }

    public static function resolvePicklistValueRepository(
        object $repoOrPdo, string $prefix
    ): PicklistValueRepositoryInterface {
        return $repoOrPdo instanceof PicklistValueRepositoryInterface
            ? $repoOrPdo
            : new SqlPicklistValueRepository(self::assertPdo($repoOrPdo), $prefix);
    }

    public static function createPicklistValuePersistenceHelper(
        ?object $repoOrPdo, string $prefix
    ): PicklistValuePersistenceHelper {
        return new PicklistValuePersistenceHelper($repoOrPdo instanceof PDO ? $repoOrPdo : null, $prefix);
    }

    public static function createPicklistLockPolicyAuditService(
        object $repoOrPdo,
        string $prefix,
        PicklistValueRepositoryInterface $valueRepo,
        ?AuditRepositoryInterface $auditRepo = null,
    ): PicklistLockPolicyAuditService {
        $isRealPdo = $repoOrPdo instanceof PDO && SqlModuleCatalogReader::isRealDriver($repoOrPdo);
        $isCustomRepo = $repoOrPdo instanceof PicklistValueRepositoryInterface;
        $resolvedAudit = $auditRepo ?? ($isRealPdo ? new SqlAuditRepository($repoOrPdo, $prefix) : null);

        return new PicklistLockPolicyAuditService($valueRepo, $resolvedAudit, $isRealPdo || $isCustomRepo);
    }

    public static function resolveQueueRepository(?object $repoOrPdo): ?QueueRepositoryInterface
    {
        if ($repoOrPdo instanceof QueueRepositoryInterface) {
            return $repoOrPdo;
        }

        return $repoOrPdo instanceof PDO ? new SqlQueueRepository($repoOrPdo) : null;
    }

    public static function resolveTagCatalogService(
        object $serviceOrPdo,
        string $prefix,
        ?PermissionGuard $guard = null
    ): TagCatalogService {
        if ($serviceOrPdo instanceof TagCatalogService) {
            return $serviceOrPdo;
        }

        return new TagCatalogService(self::assertPdo($serviceOrPdo), $prefix, permissionGuard: $guard);
    }

    public static function createKanbanBoardQueryService(
        object $connection,
        ?PermissionGuard $guard
    ): KanbanBoardQueryService {
        return new KanbanBoardQueryService(self::assertPdo($connection), null, null, null, null, $guard);
    }

    public static function createKanbanStatusTransitionService(
        object $connection,
        ?object $calculatorOrRollup,
        ?PermissionGuard $guard
    ): KanbanStatusTransitionService {
        return new KanbanStatusTransitionService(self::assertPdo($connection), $calculatorOrRollup, $guard);
    }

    public static function createKanbanProcessBoardEnricher(object $connection): KanbanProcessBoardEnricher
    {
        return new KanbanProcessBoardEnricher(self::assertPdo($connection));
    }

    public static function createKanbanProcessMoveService(object $connection): KanbanProcessMoveService
    {
        return new KanbanProcessMoveService(self::assertPdo($connection));
    }

    public static function resolveRecordPasswordRepository(
        ?object $repoOrPdo
    ): ?RecordPasswordRepositoryInterface {
        if ($repoOrPdo instanceof RecordPasswordRepositoryInterface) {
            return $repoOrPdo;
        }

        return $repoOrPdo instanceof PDO ? new SqlRecordPasswordRepository($repoOrPdo) : null;
    }

    public static function createHibpValidator(?object $repoOrPdo): CompromisedPasswordValidatorInterface
    {
        return new HibpCompromisedPasswordValidator(pdo: $repoOrPdo instanceof PDO ? $repoOrPdo : null);
    }

    public static function resolveUserPasswordTargetInspector(?object $repoOrPdo): ?UserPasswordTargetInspectorInterface
    {
        if ($repoOrPdo instanceof UserPasswordTargetInspectorInterface) {
            return $repoOrPdo;
        }

        return $repoOrPdo instanceof PDO ? new SqlUserPasswordTargetInspector($repoOrPdo) : null;
    }

    public static function createActionRegistryService(UniversalCrudService $crudService): ActionRegistryService
    {
        return new ActionRegistryService(
            new SqlActionRepository($crudService->getPersistenceManager()->getPdo()),
            $crudService->getMetadataRepository()
        );
    }

    public static function createBulkActionService(UniversalCrudService $crudService): BulkActionService
    {
        $pdo = $crudService->getPersistenceManager()->getPdo();

        return new BulkActionService(
            new SqlQueueRepository($pdo),
            $crudService->getMetadataRepository(),
            $pdo,
            null,
            null,
            $crudService->getPermissionGuard(),
            $crudService->getEventDispatcher(),
            $crudService->getWorkflowEngine()
        );
    }

    public static function createChecklistRepository(
        ?object $connection,
        string $tablePrefix
    ): ?ChecklistRepositoryInterface {
        if (!($connection instanceof PDO) || !TierRegistry::isValidPrefix((string) ($tablePrefix))) {
            return null;
        }

        return new SqlChecklistRepository($connection, $tablePrefix);
    }

    public static function createRecordEmailLinkService(
        ?object $connection,
        string $tablePrefix,
        PermissionGuard $guard
    ): RecordEmailLinkService {
        return new RecordEmailLinkService($connection instanceof PDO ? $connection : null, $tablePrefix, null, $guard);
    }

    public static function createChecklistDetailViewResolver(
        ?object $connection,
        PermissionGuard $guard
    ): ChecklistDetailViewResolver {
        return new ChecklistDetailViewResolver($connection instanceof PDO ? $connection : null, $guard);
    }

    public static function createRecordViewDetailStateResolver(
        ?object $connection,
        PermissionGuard $guard,
        ?SessionInterface $session
    ): RecordViewDetailStateResolver {
        return new RecordViewDetailStateResolver($connection instanceof PDO ? $connection : null, $guard, $session);
    }

    public static function createExtendedActionGateway(
        ?object $connection,
        UniversalCrudService $crudService,
        ?string $tablePrefix = null,
    ): HtmxEngineExtendedActionGateway {
        $pdo = self::extractPdoOrNull($connection, $crudService);
        $guard = $crudService->getPermissionGuard();
        $profile = $tablePrefix !== null && $tablePrefix !== ''
            ? \App\Core\Tier\Domain\Model\AppTier::tryFromPrefix($tablePrefix)?->value
            : null;
        $factories = \App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator::resolveMapFromBasePath(
            dirname(__DIR__, 5),
            $profile,
            \App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator::EXTENDED_ACTION_FACTORIES_KEY,
            [
                PDO::class => $pdo,
                MetadataRepositoryInterface::class => $crudService->getMetadataRepository(),
                PermissionGuard::class => $guard,
            ]
        );

        return new HtmxEngineExtendedActionGateway($pdo, $guard, $factories);
    }

    public static function createModuleTierGuard(
        ?object $connection,
        UniversalCrudService $crudService
    ): EngineModuleTierGuard {
        return new EngineModuleTierGuard(self::extractPdoOrNull($connection, $crudService));
    }

    public static function createTicketEmailSyncBridge(
        ?object $connection,
        UniversalCrudService $crudService
    ): ?TicketEmailSyncBridgeService {
        $pdo = self::extractPdoOrNull($connection, $crudService);

        return $pdo !== null ? new TicketEmailSyncBridgeService($pdo) : null;
    }

    public static function createTagCatalogServiceFromConnection(
        ?object $connection,
        string $tablePrefix
    ): ?TagCatalogService {
        return $connection instanceof PDO ? new TagCatalogService($connection, $tablePrefix) : null;
    }

    public static function createGridTabsQueryServiceFromCrud(
        UniversalCrudService $crudService
    ): GridTabsQueryServiceInterface {
        return new GridTabsQueryService(
            $crudService->getMetadataRepository(),
            $crudService->getPersistenceManager()->getPdo(),
            null,
            $crudService->getPermissionGuard()
        );
    }

    public static function createGridTabsQueryService(
        MetadataRepositoryInterface $metadataRepository,
        object $connection,
        ?PermissionGuard $guard = null
    ): GridTabsQueryServiceInterface {
        return new GridTabsQueryService($metadataRepository, self::assertPdo($connection), null, $guard);
    }

    public static function createGridWidgetLayoutManager(
        WidgetRegistry $widgetRegistry,
        object $connection,
        ?UserPreferenceRepositoryInterface $userPreferencesRepo
    ): GridWidgetLayoutManager {
        return new GridWidgetLayoutManager($widgetRegistry, $connection, $userPreferencesRepo);
    }

    public static function createScopedCalendarQueryService(
        UniversalCrudService $crudService
    ): UniversalScopedCalendarQueryService {
        return new UniversalScopedCalendarQueryService(
            $crudService->getPersistenceManager()->getPdo(),
            $crudService->getPermissionGuard()
        );
    }

    public static function createFavoriteService(?object $connection): ?RecordFavoriteService
    {
        return $connection instanceof PDO ? new RecordFavoriteService($connection) : null;
    }

    public static function createPinService(
        ?object $connection,
        ?PermissionGuard $guard = null
    ): ?RecordPinService {
        return $connection instanceof PDO ? new RecordPinService($connection, $guard) : null;
    }

    public static function resolveAccountLockoutManager(
        ?object $repoOrPdo
    ): ?\App\Modules\Security\Application\Service\AccountLockoutManager {
        if ($repoOrPdo instanceof \App\Modules\Security\Application\Service\AccountLockoutManager) {
            return $repoOrPdo;
        }
        $prefix = (new \App\Core\Tier\Application\Service\TierPrefixResolver())->resolvePrefix();
        if (
            !$repoOrPdo instanceof PDO
            || !\App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::tableExists(
                $repoOrPdo,
                $prefix . 'sys_account_lockouts'
            )
        ) {
            return null;
        }

        return new \App\Modules\Security\Application\Service\AccountLockoutManager(
            new \App\Modules\Security\Infrastructure\Repository\SqlAccountLockoutRepository($repoOrPdo, $prefix),
            new \App\Modules\User\Infrastructure\Repository\SqlUserRepository($repoOrPdo, $prefix),
            new \App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository($repoOrPdo, $prefix)
        );
    }

    private static function extractPdoOrNull(?object $connection, UniversalCrudService $crudService): ?PDO
    {
        if ($connection instanceof PDO) {
            return $connection;
        }
        try {
            return $crudService->getPersistenceManager()->getPdo();
        } catch (\Exception $e) {
            error_log('[EnginePresentationWiringFactory::extractPdoOrNull] ' . $e->getMessage());

            return null;
        }
    }

    private static function assertPdo(object $candidate): PDO
    {
        if (!$candidate instanceof PDO) {
            throw new InvalidArgumentException('Expected a valid repository contract or PDO connection.');
        }

        return $candidate;
    }
}
