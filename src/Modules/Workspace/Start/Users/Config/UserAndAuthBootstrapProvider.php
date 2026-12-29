<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapWorkflowFactory;
use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Bootstrap\Support\LazyServiceProxyFactory as LazyProxy;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Engine\Infrastructure\Settings\EngineSettings;
use App\Core\Event\RecordEventListenerRegistry;
use App\Core\Event\SystemEventDispatcher;
use App\Core\Security\Sso\Application\SsoBootstrapAssembler;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository;
use App\Core\Tier\Application\Service\Contract\TierPrefixResolverInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Time\Infrastructure\Service\NtpTimeSyncService;
use App\Modules\Panel\Automation\Workflows\Application\Listener\WorkflowRecordLifecycleListener;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowDagEngine;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowRepository;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderService;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountUnlockService;
use App\Modules\Panel\Security\AccountLockouts\Infrastructure\Repository\SqlAccountLockoutRepository;
use App\Modules\Panel\Security\AccountLockouts\Infrastructure\Repository\SqlAccountUnlockTokenRepository;
use App\Modules\Workspace\Start\Users\Application\Service\PasswordResetService;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceService;
use App\Modules\Workspace\Start\Users\Infrastructure\Listener\UserSessionRevocationListener;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserSessionRepository;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\UserIdentityRepository;
use App\Modules\Workspace\Start\Users\Presentation\Api\AuthApiController;
use App\Modules\Workspace\Start\Users\Presentation\Api\AuthMfaTicketManager;
use App\Modules\Workspace\Start\Users\Presentation\Api\MfaApiController;
use App\Modules\Workspace\Start\Users\Presentation\Web\AuthController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Access\AccessCheckerInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Modular Bootstrap provider encapsulating user repositories, authentication, MFA, and event dispatchers.
 *
 * @package App\Modules\Workspace\Start\Users\User\Config
 */
final readonly class UserAndAuthBootstrapProvider
{
    public function __construct(
        private Psr17Factory $psr17Factory,
        private SessionInterface $session,
        private ?TierPrefixResolverInterface $tierResolver = null,
        private ?RecordEventListenerRegistry $extensionRegistry = null,
    ) {
    }

    /**
     * Initializes user repository, authentication, MFA, and system event dispatchers.
     *
     * @return array{
     *     0: AuthApiController,
     *     1: ?MfaApiController,
     *     2: AuthController,
     *     3: SystemEventDispatcher,
     *     4: SqlAuditRepository,
     *     5: CurrentUser,
     *     6: SqlUserRepository
     * }
     */
    public function initialize(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        ?AccessCheckerInterface $accessChecker = null
    ): array {
        $tierResolver = $this->tierResolver ?? new TierPrefixResolver();
        $tierContext = defined('AMMONLY_APP_PROFILE')
            ? (string) AMMONLY_APP_PROFILE
            : (string) ($_SERVER['REQUEST_URI'] ?? '');
        $userPrefix = $tierResolver->resolvePrefix($tierContext);
        $repoPdo = $pdo ?? new PDO('sqlite::memory:');
        $userRepository = new SqlUserRepository($repoPdo, $userPrefix);
        $identityRepository = new UserIdentityRepository($userRepository);

        $auditRepo = new SqlAuditRepository($repoPdo, $prefix);
        $eventDispatcher = $this->createSystemEventDispatcher($repoPdo, $pdo, $prefix, $userPrefix, $auditRepo);

        $currentUser = new CurrentUser($identityRepository, $eventDispatcher);
        if ($accessChecker !== null) {
            $currentUser = $currentUser->withAccessChecker($accessChecker);
        }

        /** @var \ArrayObject<string, array{api: AuthApiController, mfa: ?MfaApiController, web: AuthController}> */
        $memo = new \ArrayObject();
        $resolveAuth = fn(): array => $memo['bundle'] ??= $this->buildAuthControllersBundle(
            $pdo, $userPrefix, $userRepository, $currentUser, $sec, $tierContext
        );

        $authApiController = LazyProxy::proxy(
            AuthApiController::class, static fn(): AuthApiController => $resolveAuth()['api']
        );
        $mfaApiController = $pdo !== null
            ? LazyProxy::proxy(MfaApiController::class, static fn(): MfaApiController => $resolveAuth()['mfa'])
            : null;
        $authController = LazyProxy::proxy(
            AuthController::class, static fn(): AuthController => $resolveAuth()['web']
        );

        return [
            $authApiController,
            $mfaApiController,
            $authController,
            $eventDispatcher,
            $auditRepo,
            $currentUser,
            $userRepository,
        ];
    }

    /** @return array{api: AuthApiController, mfa: ?MfaApiController, web: AuthController} */
    private function buildAuthControllersBundle(
        ?PDO $pdo,
        string $userPrefix,
        SqlUserRepository $userRepository,
        CurrentUser $currentUser,
        SecurityAndTemplateConfigurator $sec,
        string $tierContext
    ): array {
        $mfaService = $pdo !== null ? new UserMfaDeviceService($pdo, $userRepository, null, null, $userPrefix) : null;
        $timeService = $pdo !== null ? new NtpTimeSyncService($pdo) : null;
        [$lockoutManager, $passwordResetService] = $this->buildLockoutAndResetServices(
            $pdo, $userPrefix, $userRepository, $timeService
        );
        $ssoAssembler = SsoBootstrapAssembler::create(
            $pdo, $userPrefix, $userRepository, $mfaService, null, $timeService
        );
        $ticketManager = $ssoAssembler !== null ? new AuthMfaTicketManager($ssoAssembler->stateRepository) : null;
        $authApi = new AuthApiController(
            responseFactory: $this->psr17Factory,
            userRepository: $userRepository,
            mfaService: $mfaService,
            passwordResetService: $passwordResetService,
            mfaTicketManager: $ticketManager,
            lockoutManager: $lockoutManager,
            session: $this->session,
            profileMfaChecker: $ssoAssembler?->profileMfaChecker,
            webAuthnRepository: $ssoAssembler?->webAuthnRepository,
            webAuthnCeremonyService: $ssoAssembler?->webAuthnService
        );
        $reAuthService = new ReAuthenticationService($userRepository, $mfaService, $lockoutManager);
        $mfaApi = $mfaService !== null
            ? new MfaApiController($this->psr17Factory, $mfaService, $currentUser, $this->session, $reAuthService)
            : null;
        $shellResolver = $pdo !== null
            ? new \App\Core\Template\Application\Service\TierShellTemplateResolver($pdo, null, $tierContext)
            : null;
        $ssoCatalog = $ssoAssembler?->providerRepository !== null
            ? new \App\Core\Security\Sso\Application\Service\SsoPublicProviderCatalogService(
                $ssoAssembler->providerRepository
            )
            : null;
        $authWeb = new AuthController(
            $this->psr17Factory, $sec->twig, $authApi, $currentUser, $this->session, $ssoCatalog, $shellResolver
        );

        return ['api' => $authApi, 'mfa' => $mfaApi, 'web' => $authWeb];
    }

    private function createSystemEventDispatcher(
        PDO $repoPdo,
        ?PDO $pdo,
        string $prefix,
        string $userPrefix,
        SqlAuditRepository $auditRepo
    ): SystemEventDispatcher {
        /** @var \ArrayObject<string, SystemEventDispatcher> $dispatcherRef */
        $dispatcherRef = new \ArrayObject();
        $engineSettings = new EngineSettings($repoPdo, $prefix);
        $workflowRepo = new SqlWorkflowRepository($repoPdo, $prefix);
        $crudResolver = BootstrapWorkflowFactory::createLazyCrudResolver(
            $repoPdo,
            $prefix,
            null,
            static fn(): ?\Psr\EventDispatcher\EventDispatcherInterface => $dispatcherRef['instance'] ?? null,
            $auditRepo
        );
        $workflowEngine = new WorkflowDagEngine(
            $workflowRepo,
            $repoPdo,
            $prefix,
            crudServiceResolver: $crudResolver
        );
        $workflowListener = new WorkflowRecordLifecycleListener($workflowEngine, $repoPdo);
        $sessionListener = $pdo !== null
            ? new UserSessionRevocationListener(new SqlUserSessionRepository($pdo, $userPrefix))
            : null;
        $davListener = $pdo !== null
            ? new \App\Modules\Workspace\Desk\Dav\Application\Listener\DavSyncRecordListener(
                new \App\Modules\Workspace\Desk\Dav\Application\Service\DavQueueDispatcher($pdo)
            )
            : null;

        $dispatcher = SystemEventDispatcher::createWithRegistry(
            $auditRepo,
            $engineSettings,
            [$davListener, $workflowListener],
            $sessionListener,
            $this->extensionRegistry
        );
        $dispatcherRef['instance'] = $dispatcher;

        return $dispatcher;
    }

    /**
     * @return array{0: ?AccountLockoutManager, 1: ?PasswordResetService}
     */
    private function buildLockoutAndResetServices(
        ?PDO $pdo,
        string $userPrefix,
        SqlUserRepository $userRepository,
        ?NtpTimeSyncService $timeService
    ): array {
        if ($pdo === null) {
            return [null, null];
        }

        $mailSender = new SystemMailSenderService($pdo, null, null, $userPrefix);
        $lockoutRepo = new SqlAccountLockoutRepository($pdo, $userPrefix);
        $tokenRepo = new SqlAccountUnlockTokenRepository($pdo, $userPrefix);
        $settingsRepo = new SqlSettingsRepository($pdo, $userPrefix);
        $lockoutManager = new AccountLockoutManager($lockoutRepo, $userRepository, $settingsRepo);
        $unlockService = new AccountUnlockService(
            $lockoutRepo,
            $tokenRepo,
            $userRepository,
            $lockoutManager,
            $mailSender
        );
        $passwordResetService = $timeService !== null
            ? new PasswordResetService(
                $pdo,
                $userRepository,
                $timeService,
                $mailSender,
                $userPrefix,
                null,
                null,
                null,
                $unlockService
            )
            : null;

        return [$lockoutManager, $passwordResetService];
    }
}
