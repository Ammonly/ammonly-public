<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Api\Application\Security\ControlPlaneMutationObserver;
use App\Core\Audit\Application\Service\ActionAuditHashChainService;
use App\Core\Bootstrap\Provider\SystemApiInspectorBootstrapProvider;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Application\Action\EngineRecordLifecycleActionHandler;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Presentation\Api\CentralEngineActionApiController;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Sharing\Application\Service\SharingFieldPolicyService;
use App\Core\Sharing\Presentation\Api\SharingPolicyApiController;
use App\Core\Sync\Application\Service\LocalTierSyncOutboxInboxService;
use App\Core\Sync\Presentation\Api\SystemSyncOutboxInboxApiController;
use App\Core\Sync\Vault\Application\Service\PersistentTierVaultQueryService;
use App\Core\Sync\Vault\Presentation\Api\SystemVaultApiController;
use App\Core\Template\Application\Importer\ShellTemplatePackageImporter;
use App\Core\Template\Presentation\Api\ViewTemplateImportApiController;
use App\Modules\Panel\Identity\SystemApi\Presentation\Api\SystemApiAuditAndRollbackController;
use App\Modules\Panel\Server\Updates\Application\Service\SystemUpdatesApplicationService;
use App\Modules\Panel\Server\Updates\Presentation\Api\SystemOfflineModeApiController;
use App\Modules\Panel\Server\Updates\Presentation\Api\SystemUpdatesApiController;
use App\Core\Updater\Service\OfflineModeService;
use App\Modules\Panel\Automation\Integrations\Application\Service\IntegrationConnectionTestService;
use App\Modules\Panel\Automation\Integrations\Presentation\Api\IntegrationsDiagnosticApiController;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use Exception;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use ReflectionObject;

/**
 * Infrastructure composition factory assembling PDO-backed Control-Plane, Sync, Sharing,
 * Mutation Observer, and Template Import services outside Presentation classes.
 *
 * Never instantiates bare `new PermissionGuard()` without backing repositories and fails
 * closed on profile MFA repository errors during Template Import wiring.
 *
 * @package App\Core\Api\Factory
 */
final readonly class ApiControlPlaneServiceFactory
{
    /**
     * Resolves the repository-backed PermissionGuard from CentralEngineApiController when initialized.
     */
    public static function resolvePermissionGuard(?CentralEngineApiController $engineApi): ?PermissionGuard
    {
        if (!self::hasInitializedCrudService($engineApi)) {
            return null;
        }

        try {
            return $engineApi->getCrudService()->getPermissionGuard();
        } catch (Exception $e) {
            error_log('[ApiControlPlaneServiceFactory] Guard lookup error: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Assembles CentralEngineActionApiController with hash-chained audit logging when guard & CRUD exist.
     */
    public static function createDomainActionApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): ?CentralEngineActionApiController {
        if ($guard === null || !self::hasInitializedCrudService($engineApi)) {
            return null;
        }
        $pdo = self::extractPdo($engineApi);
        $crud = $engineApi->getCrudService();
        $prefix = (new \App\Core\Tier\Application\Service\TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        $hashChain = $pdo !== null ? new ActionAuditHashChainService($pdo) : null;
        $extHandlers = \App\Core\Installer\Service\WorkspaceExtensionBridge::getDomainActionHandlers(
            $pdo,
            $prefix,
            $crud,
            $guard
        );

        return new CentralEngineActionApiController(
            $factory,
            $guard,
            [
                ...$extHandlers,
                new EngineRecordLifecycleActionHandler(
                    $crud,
                    $guard,
                    new BusinessRecordStateLockGuard($pdo, $prefix),
                    $hashChain
                ),
            ]
        );
    }

    /**
     * Assembles SystemSyncOutboxInboxApiController when PDO is available.
     */
    public static function createSyncOutboxInboxApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
    ): ?SystemSyncOutboxInboxApiController {
        $pdo = self::extractPdo($engineApi);
        if ($pdo === null) {
            return null;
        }
        $crud = self::hasInitializedCrudService($engineApi) ? $engineApi->getCrudService() : null;

        return new SystemSyncOutboxInboxApiController(
            $factory,
            new LocalTierSyncOutboxInboxService($pdo, $crud),
            null,
            new \App\Core\Sync\Application\Service\PanelMailServerSyncService($pdo),
            new \App\Core\Sync\Application\Service\NewsletterSystemSyncEndpointService($pdo),
            new \App\Core\Sync\Application\Service\CommerceSystemSyncEndpointService($pdo),
            new \App\Core\RecordView\Application\Service\ModuleViewDefaultsManagementService($pdo)
        );
    }

    public static function createModuleViewDefaultsApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): ?\App\Core\RecordView\Presentation\Api\ModuleViewDefaultsApiController {
        $pdo = self::extractPdo($engineApi);
        if ($pdo === null || $guard === null) {
            return null;
        }

        return new \App\Core\RecordView\Presentation\Api\ModuleViewDefaultsApiController(
            new \App\Core\RecordView\Application\Service\ModuleViewDefaultsManagementService($pdo, $guard),
            $factory
        );
    }

    /**
     * Assembles SystemVaultApiController when PDO is available.
     */
    public static function createSystemVaultApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
    ): ?SystemVaultApiController {
        $pdo = self::extractPdo($engineApi);

        return $pdo !== null
            ? new SystemVaultApiController($factory, new PersistentTierVaultQueryService($pdo))
            : null;
    }

    /**
     * Assembles SystemApiAuditAndRollbackController when PDO and repository-backed guard are available.
     */
    public static function createAuditAndRollbackApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): ?SystemApiAuditAndRollbackController {
        $pdo = self::extractPdo($engineApi);
        if ($pdo === null || $guard === null) {
            return null;
        }

        return SystemApiInspectorBootstrapProvider::createAuditAndRollback($factory, $pdo, $guard);
    }

    /**
     * Assembles SharingPolicyApiController when PDO and repository-backed guard are available.
     */
    public static function createSharingPolicyApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): ?SharingPolicyApiController {
        $pdo = self::extractPdo($engineApi);
        $service = SharingFieldPolicyService::fromPdo($pdo);
        if ($service === null || $guard === null) {
            return null;
        }

        return new SharingPolicyApiController($service, null, $guard, $factory);
    }

    /**
     * Assembles ControlPlaneMutationObserver when PDO is available.
     */
    public static function createMutationObserver(
        ?CentralEngineApiController $engineApi,
        ?PermissionGuard $guard,
    ): ?ControlPlaneMutationObserver {
        $pdo = self::extractPdo($engineApi);

        return $pdo !== null ? ControlPlaneMutationObserver::fromPdo($pdo, $guard) : null;
    }

    /**
     * Assembles ViewTemplateImportApiController failing closed if profile MFA repository lookup throws.
     */
    public static function createViewTemplateImportApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
        ?SudoModeMiddleware $sudoMiddleware,
    ): ?ViewTemplateImportApiController {
        $pdo = self::extractPdo($engineApi);
        $importer = ShellTemplatePackageImporter::fromPdo($pdo);
        if ($importer === null || $guard === null) {
            return null;
        }
        $mfaRepo = null;
        if (self::hasInitializedCrudService($engineApi)) {
            try {
                $rawRepo = $engineApi->getCrudService()->getProfileRepository();
                $mfaRepo = $rawRepo instanceof ProfileMfaPermissionRepositoryInterface ? $rawRepo : null;
            } catch (Exception | \Error $e) {
                error_log('[ApiControlPlaneServiceFactory] Profile MFA repository failed closed: ' . $e->getMessage());

                return null;
            }
        }

        return new ViewTemplateImportApiController(
            $importer,
            $guard,
            $factory,
            dirname(__DIR__, 4),
            null,
            $mfaRepo,
            $sudoMiddleware
        );
    }

    /**
     * Assembles SystemUpdatesApiController failing closed when guard or profile MFA repository is unavailable.
     */
    public static function createSystemUpdatesApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
        ?SudoModeMiddleware $sudoMiddleware,
        ?PDO $fallbackPdo = null,
    ): ?SystemUpdatesApiController {
        if ($guard === null) {
            return null;
        }
        $pdo = $fallbackPdo ?? self::extractPdo($engineApi);
        $schemaAdminPdo = FallbackPdoResolver::resolveSchemaAdminConnection($pdo);
        $mfaRepo = null;
        if (self::hasInitializedCrudService($engineApi)) {
            try {
                $rawRepo = $engineApi->getCrudService()->getProfileRepository();
                $mfaRepo = $rawRepo instanceof ProfileMfaPermissionRepositoryInterface ? $rawRepo : null;
            } catch (Exception | \Error $e) {
                error_log('[ApiControlPlaneServiceFactory] Updates MFA repo error: ' . $e->getMessage());

                return null;
            }
        }
        $rootDir = dirname(__DIR__, 4);

        return new SystemUpdatesApiController(
            new SystemUpdatesApplicationService($rootDir, $pdo, $schemaAdminPdo),
            $guard,
            $factory,
            $rootDir,
            null,
            $mfaRepo,
            $sudoMiddleware
        );
    }

    public static function createSystemOfflineModeApi(
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
        ?SudoModeMiddleware $sudoMiddleware,
    ): ?SystemOfflineModeApiController {
        if ($guard === null) {
            return null;
        }
        $rootDir = dirname(__DIR__, 4);

        return new SystemOfflineModeApiController(
            new OfflineModeService($rootDir),
            $guard,
            $factory,
            null,
            $sudoMiddleware
        );
    }

    public static function createIntegrationsDiagnosticApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
    ): ?IntegrationsDiagnosticApiController {
        if ($guard === null) {
            return null;
        }
        $pdo = self::extractPdo($engineApi) ?? FallbackPdoResolver::resolveDefaultConnection();

        return new IntegrationsDiagnosticApiController(
            new IntegrationConnectionTestService($pdo),
            $factory,
            $guard
        );
    }

    public static function createUserTasksApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?\Yiisoft\User\CurrentUser $currentUser = null,
    ): \App\Modules\Panel\Automation\Queue\Presentation\Api\UserTasksApiController {
        $pdo = self::extractPdo($engineApi) ?? FallbackPdoResolver::resolveDefaultConnection();

        return new \App\Modules\Panel\Automation\Queue\Presentation\Api\UserTasksApiController(
            $factory,
            $currentUser,
            new \App\Modules\Panel\Automation\Queue\Application\Service\UserBackgroundTaskFeedService($pdo)
        );
    }

    public static function createUserNotificationsApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?\Yiisoft\User\CurrentUser $currentUser = null,
    ): \App\Modules\Panel\Start\Notifications\Presentation\Api\UserNotificationsApiController {
        $pdo = self::extractPdo($engineApi) ?? FallbackPdoResolver::resolveDefaultConnection();
        $prefix = (new \App\Core\Tier\Application\Service\TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        $repo = $pdo !== null
            ? new \App\Modules\Panel\Start\Notifications\Infrastructure\Repository\SqlNotificationFeedRepository(
                $pdo,
                $prefix
            )
            : new class implements
                \App\Modules\Panel\Start\Notifications\Domain\Repository\NotificationFeedRepositoryInterface {
                public function fetchActiveRows(string $languageCode = '*'): array
                {
                    return [];
                }
            };

        return new \App\Modules\Panel\Start\Notifications\Presentation\Api\UserNotificationsApiController(
            $factory,
            $currentUser,
            new \App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService($repo)
        );
    }

    /** @phpstan-assert-if-true CentralEngineApiController $engineApi */
    private static function hasInitializedCrudService(?CentralEngineApiController $engineApi): bool
    {
        if ($engineApi === null) {
            return false;
        }
        $ref = new ReflectionObject($engineApi);

        return $ref->hasProperty('crudService')
            && $ref->getProperty('crudService')->isInitialized($engineApi);
    }

    private static function extractPdo(?CentralEngineApiController $engineApi): ?PDO
    {
        if (!self::hasInitializedCrudService($engineApi)) {
            return null;
        }

        try {
            return $engineApi->getPdo();
        } catch (Exception $e) {
            error_log('[ApiControlPlaneServiceFactory] PDO extraction error: ' . $e->getMessage());

            return null;
        }
    }
}
