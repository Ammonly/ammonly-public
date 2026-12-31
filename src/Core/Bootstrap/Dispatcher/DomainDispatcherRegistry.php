<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Infrastructure\Repository\SqlApiKeyRepository;
use App\Core\Api\Middleware\ApiTokenMiddleware;
use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Security\Sso\Application\SsoBootstrapAssembler;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderService;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountUnlockService;
use App\Modules\Panel\Security\AccountLockouts\Infrastructure\Repository\SqlAccountLockoutRepository;
use App\Modules\Panel\Security\AccountLockouts\Infrastructure\Repository\SqlAccountUnlockTokenRepository;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Api\AccountLockoutsApiController;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Htmx\AccountLockoutsHtmxController;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Web\AccountLockoutsWebController;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Web\AccountSelfUnlockController;
use App\Core\Portal\Account\Application\Service\CmsCustomerAccountService;
use App\Core\Portal\Account\Infrastructure\Repository\SqlTierCustomerRepository;
use App\Core\Content\Settings\Presentation\Dispatcher\CmsDispatcherFactory;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceService;
use App\Modules\Workspace\Start\Users\Presentation\Web\SsoWebController;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ServerRequestInterface;
use App\Modules\Panel\Server\Debugging\Presentation\Dispatcher\DebuggingDispatcherFactory;
use App\Modules\Panel\Server\Updates\Presentation\Dispatcher\SystemUpdatesDispatcherFactory;
use App\Modules\Panel\Automation\Queue\Application\Service\UserBackgroundTaskFeedService;
use App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutConsoleService;

/**
 * Factory creating the collection of registered domain module dispatchers.
 */
final class DomainDispatcherRegistry implements ResettableCacheInterface
{
    /** @var array<string, string>|null */
    private static ?array $routeAliases = null;

    public static function resetMemoryState(): void
    {
        self::$routeAliases = null;
    }
    /**
     * Resolves dispatchers directly from a BootstrapRouteDispatcher instance.
     *
     * @return list<ModuleRouteDispatcherInterface>
     */
    public static function createDispatchersFromRouteDispatcher(
        \App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher $d
    ): array {
        $dispatchers = [
            self::createSsoWebDispatcher($d),
            CmsDispatcherFactory::create($d),
            self::createCommerceDispatcher($d),
            ...\App\Core\Installer\Service\WorkspaceExtensionBridge::getRouteDispatchers($d),
            self::createDocumentDispatcher($d),
            self::createWebmailDispatcher($d),
            self::createCoreSystemDispatcher($d),
            self::createDashboardDispatcher($d),
            AnalyticalReportsRouteDispatcher::fromRouteDispatcher($d),
            LogisticsHtmxRouteDispatcher::fromRouteDispatcher($d),
            Record360HtmxRouteDispatcher::fromRouteDispatcher($d),
        ];
        if ($d->twig !== null) {
            $dispatchers[] = self::createSecurityLockoutsDispatcher($d);
            $vaultDisp = \App\Core\Sync\Vault\Presentation\Dispatcher\TierVaultAndSharedGrantRouteDispatcher
                ::fromRouteDispatcher($d);
            if ($vaultDisp !== null) {
                $dispatchers[] = $vaultDisp;
            }
            $dispatchers[] = \App\Core\Content\Presentation\Dispatcher\TierCmsRouteDispatcher::fromRouteDispatcher($d);
        }
        $dispatchers[] = DebuggingDispatcherFactory::create($d);
        $dispatchers[] = SystemUpdatesDispatcherFactory::create($d);
        $dispatchers[] = \App\Core\Sync\Presentation\Dispatcher\SyncDispatcherFactory::create($d);
        $dispatchers[] = \App\Core\Bootstrap\Provider\SalesWorkflowBootstrapProvider::createFromRouteDispatcher($d);

        return $dispatchers;
    }

    private static function createSsoWebDispatcher(
        \App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher $d
    ): SsoWebRouteDispatcher {
        $pdo = $d->centralEngineApiController->getCrudService()->getPersistenceManager()->getPdo();
        $prefix = (new TierPrefixResolver())->resolvePrefix($d->appProfile);
        $mfaService = new UserMfaDeviceService($pdo, $d->userRepository, null, null, $prefix);
        $assembler = SsoBootstrapAssembler::create($pdo, $prefix, $d->userRepository, $mfaService);
        $lockoutManager = new AccountLockoutManager(
            new SqlAccountLockoutRepository($pdo, $prefix),
            $d->userRepository,
            new SqlSettingsRepository($pdo, $prefix)
        );
        $reAuth = new ReAuthenticationService($d->userRepository, $mfaService, $lockoutManager);
        $cmsAccount = new CmsCustomerAccountService(new SqlTierCustomerRepository($pdo));
        $controller = $assembler !== null
            ? new SsoWebController(
                $d->psr17Factory, $assembler->orchestrator, $d->currentUser, $d->session,
                $reAuth, $cmsAccount, lockoutManager: $lockoutManager
            )
            : null;

        return new SsoWebRouteDispatcher($controller, $d->psr17Factory);
    }

    private static function createCommerceDispatcher(
        \App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher $d
    ): CommerceRouteDispatcher {
        return new CommerceRouteDispatcher(
            $d->taxSettingsWebController, $d->taxHtmxController, $d->discountSettingsWebController,
            $d->discountHtmxController, $d->inventorySettingsWebController, $d->inventorySettingsHtmxController,
            $d->inventoryItemsHtmxController, $d->dataMappingWebController, $d->dataMappingHtmxController,
            $d->quoteConversionWebController, $d->authMiddleware, $d->psr17Factory, $d->currenciesWebController,
            null, $d->csrfMiddleware
        );
    }

    private static function createDocumentDispatcher(
        \App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher $d
    ): DocumentAndPdfRouteDispatcher {
        return new DocumentAndPdfRouteDispatcher(
            $d->pdfHtmxController, $d->pdfSignatureHtmxController, $d->pdfQueueHtmxController, $d->pdfWebController,
            $d->documentDownloadWebController, $d->commentAttachmentDownloadWebController, $d->contextFactory,
            $d->authMiddleware, $d->psr17Factory, $d->csrfMiddleware, $d->resolvePermissionGuard()
        );
    }

    private static function createWebmailDispatcher(
        \App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher $d
    ): WebmailRouteDispatcher {
        return new WebmailRouteDispatcher(
            $d->webmailWebController, $d->mailTemplateWebController, $d->webmailHtmxController,
            $d->authMiddleware, $d->csrfMiddleware, $d->psr17Factory,
            $d->resolvePermissionGuard(), $d->contextFactory
        );
    }

    private static function createCoreSystemDispatcher(
        \App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher $d
    ): CoreSystemRouteDispatcher {
        $pdo = $d->centralEngineApiController->getCrudService()->getPersistenceManager()->getPdo();
        $shellResolver = new \App\Core\Template\Application\Service\TierShellTemplateResolver(
            $pdo,
            null,
            $d->appProfile ?? 'panel'
        );
        $authSubsystem = new AuthAndImpersonationRouteDispatcher(
            $d->impersonationWebController, $d->authController, $d->userRepository, $d->currentUser, $d->session,
            $d->authMiddleware, $d->guestMiddleware, $d->csrfMiddleware, $d->psr17Factory,
            $d->appProfile ?? 'panel', $shellResolver
        );

        $prefix = (new TierPrefixResolver())->resolvePrefix($d->appProfile);
        $taskFeed = new UserBackgroundTaskFeedService($pdo, $prefix);
        $userTasksCtrl = new \App\Modules\Panel\Automation\Queue\Presentation\Api\UserTasksApiController(
            $d->psr17Factory, $d->currentUser, $taskFeed, $d->twig
        );
        $notifRepo = new \App\Modules\Panel\Start\Notifications\Infrastructure\Repository\SqlNotificationFeedRepository(
            $pdo, $prefix
        );
        $notifFeed = new ActiveNotificationFeedService($notifRepo);
        $userNotifCtrl = new \App\Modules\Panel\Start\Notifications\Presentation\Api\UserNotificationsApiController(
            $d->psr17Factory, $d->currentUser, $notifFeed, $d->twig
        );

        return new CoreSystemRouteDispatcher(
            $d->mentionsWebController, $d->accessWebController, $d->davSetupWebController,
            $d->contextFactory, $d->authMiddleware, $d->psr17Factory, $authSubsystem,
            $userTasksCtrl, $userNotifCtrl, $d->csrfMiddleware
        );
    }

    private static function createDashboardDispatcher(
        \App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher $d
    ): DashboardAndAnalyticsRouteDispatcher {
        return new DashboardAndAnalyticsRouteDispatcher(
            $d->dashboardWebController, $d->dashboardHtmxController, $d->mapWebController, $d->mapHtmxController,
            $d->commentsHtmxController, $d->mentionsHtmxController, $d->contextFactory,
            $d->authMiddleware, $d->csrfMiddleware, $d->psr17Factory
        );
    }

    private static function createSecurityLockoutsDispatcher(
        \App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher $d
    ): SecurityLockoutsRouteDispatcher {
        $pdo = $d->centralEngineApiController->getCrudService()->getPersistenceManager()->getPdo();
        $prefix = (new TierPrefixResolver())->resolvePrefix($d->appProfile);
        $lockoutRepo = new SqlAccountLockoutRepository($pdo, $prefix);
        $tokenRepo = new SqlAccountUnlockTokenRepository($pdo, $prefix);
        $settingsRepo = new SqlSettingsRepository($pdo, $prefix);
        $mailSender = new SystemMailSenderService($pdo);
        $lockoutManager = new AccountLockoutManager($lockoutRepo, $d->userRepository, $settingsRepo);
        $unlockService = new AccountUnlockService(
            $lockoutRepo, $tokenRepo, $d->userRepository, $lockoutManager, $mailSender
        );
        $twig = $d->twig ?? throw new \InvalidArgumentException('TwigEnvironment is required.');
        $guard = $d->resolvePermissionGuard();
        $tierScopeFactory = static function (AppTier $tier) use ($lockoutRepo, $d, $pdo): array {
            $scopedRepo = $lockoutRepo->forTier($tier);
            $scopedSettings = new SqlSettingsRepository($pdo, $tier->prefix());
            $userRepo = $d->userRepository->forTier($tier);

            return [$scopedRepo, new AccountLockoutManager($scopedRepo, $userRepo, $scopedSettings)];
        };
        $lockoutConsole = new AccountLockoutConsoleService(
            $lockoutRepo, $d->userRepository, $lockoutManager, $tierScopeFactory
        );
        $webController = new AccountLockoutsWebController($twig, $d->psr17Factory, $lockoutConsole, $guard);
        $htmxController = new AccountLockoutsHtmxController(
            $twig, $d->psr17Factory, $lockoutConsole, $d->currentUser, $guard
        );
        $apiController = new AccountLockoutsApiController(
            $d->psr17Factory, $lockoutRepo, $lockoutManager, $d->currentUser,
            $guard, new RequestValidationService(), $tierScopeFactory
        );
        $selfUnlockController = new AccountSelfUnlockController($d->psr17Factory, $unlockService, $twig);
        $tokenMiddleware = new ApiTokenMiddleware(
            $d->psr17Factory, $settingsRepo, new SqlApiKeyRepository($pdo, $prefix),
            null, $d->currentUser, $d->session
        );

        return new SecurityLockoutsRouteDispatcher(
            $webController, $htmxController, $apiController, $unlockService,
            $d->authMiddleware, $d->csrfMiddleware, $d->psr17Factory, $d->contextFactory,
            $selfUnlockController, $tokenMiddleware
        );
    }

    /** Resolves canonical route path for known alias and alternative URIs. */
    public static function resolveAliasedPath(string $path): ?string
    {
        if (self::$routeAliases === null) {
            $aliasFile = dirname(__DIR__, 4) . '/config/routes/route_aliases.php';
            $loaded = is_file($aliasFile) ? include $aliasFile : [];
            self::$routeAliases = is_array($loaded) ? $loaded : [];
            RuntimeMemoryRegistry::register(self::class);
        }

        return self::$routeAliases[$path] ?? null;
    }

    /** Dispatches module builder web endpoints if matched. */
    public static function dispatchModuleBuilderRoutes(
        string $path,
        ServerRequestInterface $request,
        PermissionContextFactory $contextFactory,
        Psr17Factory $psr17Factory,
        ?\App\Core\ModuleBuilder\Presentation\Web\BuildersHubWebController $buildersHubController,
        ?\App\Core\ModuleBuilder\Presentation\Web\ModuleBuilderWebController $moduleBuilderController,
        ?\App\Core\Engine\Application\Security\PermissionGuard $permissionGuard = null
    ): ?\Psr\Http\Message\ResponseInterface {
        if ($request->getMethod() !== 'GET' || !self::isModuleBuilderRoute($path)) {
            return null;
        }
        $ctx = $contextFactory->createFromRequest($request);
        $denied = self::guardModuleBuilderAccess($request, $ctx, $contextFactory, $psr17Factory, $permissionGuard);
        if ($denied !== null) {
            return $denied;
        }

        return match (true) {
            in_array($path, self::BUILDERS_HUB_PATHS, true)
                => $buildersHubController?->actionIndex($ctx) ?? $psr17Factory->createResponse(404),
            in_array($path, self::BUILDER_NEW_PATHS, true)
                => $moduleBuilderController?->actionNew($ctx) ?? $psr17Factory->createResponse(404),
            (bool) preg_match('#^/(?:panel/)?system/modules/(\d+)/builder$#', $path, $m)
                => $moduleBuilderController?->actionEdit((int) $m[1], $ctx) ?? $psr17Factory->createResponse(404),
            default => null,
        };
    }

    private static function guardModuleBuilderAccess(
        ServerRequestInterface $request,
        \App\Core\Engine\Domain\Model\PermissionContext $ctx,
        PermissionContextFactory $contextFactory,
        Psr17Factory $psr17Factory,
        ?\App\Core\Engine\Application\Security\PermissionGuard $permissionGuard
    ): ?\Psr\Http\Message\ResponseInterface {
        $activeTier = self::resolveActiveTier($request, $ctx->actorTierId);

        return match (true) {
            !$activeTier->isControlPlane() => $psr17Factory->createResponse(403),
            !$ctx->isAuthenticated() => $psr17Factory->createResponse(302)->withHeader('Location', '/auth/login'),
            self::isMfaEnrollmentRequired($request, $contextFactory)
                => self::buildMfaEnrollmentGateResponse($request, $activeTier, $psr17Factory),
            $permissionGuard === null
                || (!$permissionGuard->canView($ctx, 'system_modules', 'system_modules')
                    && !$permissionGuard->canAction($ctx, 'read', 'system_modules'))
                => $psr17Factory->createResponse(403),
            default => null,
        };
    }

    private static function isMfaEnrollmentRequired(
        ServerRequestInterface $request,
        PermissionContextFactory $contextFactory
    ): bool {
        $reqUser = $request->getAttribute('user');
        if (
            (bool) ($request->getAttribute('mfa_enrollment_required') ?? false)
            || (is_array($reqUser) && !empty($reqUser['mfa_enrollment_required']))
            || $contextFactory->isSessionMfaEnrollmentRequired()
        ) {
            return true;
        }
        $session = SecurityAndTemplateConfigurator::getActiveSession();

        return $session instanceof \Yiisoft\Session\SessionInterface
            && (bool) ($session->get('mfa_enrollment_required') ?? false);
    }

    private static function buildMfaEnrollmentGateResponse(
        ServerRequestInterface $request,
        AppTier $tier,
        Psr17Factory $psr17Factory
    ): \Psr\Http\Message\ResponseInterface {
        $baseAttr = $request->getAttribute('base_path');
        $basePath = is_string($baseAttr)
            ? rtrim($baseAttr, '/')
            : rtrim($tier->baseUri($request->getUri()->getHost()), '/');
        $enrollmentUrl = $basePath . '/profile?mfa_setup=1';
        if ($request->hasHeader('HX-Request')) {
            return $psr17Factory->createResponse(403)
                ->withHeader('HX-Redirect', $enrollmentUrl)
                ->withHeader('Content-Type', 'text/plain');
        }
        $isJson = str_contains($request->getHeaderLine('Accept'), 'application/json')
            || strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest';
        if ($isJson) {
            $res = $psr17Factory->createResponse(403)->withHeader('Content-Type', 'application/json; charset=UTF-8');
            $res->getBody()->write((string) json_encode([
                'status' => false, 'success' => false, 'mfa_enrollment_required' => true,
                'mfa_enrollment_url' => $enrollmentUrl,
                'error' => 'Mandatory MFA enrollment required before accessing resources.',
            ], JSON_UNESCAPED_SLASHES));
            return $res;
        }

        return $psr17Factory->createResponse(302)->withHeader('Location', $enrollmentUrl);
    }

    private const array BUILDERS_HUB_PATHS = [
        '/system/builders', '/panel/system/builders',
    ];

    private const array BUILDER_NEW_PATHS = [
        '/system/modules/builder/new', '/panel/system/modules/builder/new',
    ];

    private static function isModuleBuilderRoute(string $path): bool
    {
        return in_array($path, self::BUILDERS_HUB_PATHS, true)
            || in_array($path, self::BUILDER_NEW_PATHS, true)
            || (bool) preg_match('#^/(?:panel/)?system/modules/(\d+)/builder$#', $path);
    }

    private static function resolveActiveTier(ServerRequestInterface $request, int $actorTierId): AppTier
    {
        return ActiveTierRequestResolver::resolve($request, null, $actorTierId);
    }
}
