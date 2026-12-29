<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Access\Infrastructure\{Cache\CachedAccessRepository, Repository\SqlAccessRepository};
use App\Core\Audit\Application\Service\{
    AuditDataSanitizer, AuditIntegrityService, AuditRetentionService, SecurityAuditLogger
};
use App\Core\Audit\{Infrastructure\Repository\SqlSecurityAuditRepository, Presentation\Api\AuditApiController};
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\{PermissionContextFactory, PermissionGuard};
use App\Core\Installer\Service\InstallerReleaseVersionResolver;
use App\Core\Memory\Domain\{Contract\ResettableCacheInterface, Support\BoundedLruMap, Support\RuntimeMemoryRegistry};
use App\Core\Profile\{
    Application\Service\ProfileManager, Domain\Model\Profile, Infrastructure\Repository\FilesystemProfileRegistry
};
use App\Core\Security\Csrf\{CsrfTokenManagerInterface, TwigCsrfExtension, YiiSessionCsrfTokenManager};
use App\Core\Security\Middleware\{
    CsrfMiddleware, InputSanitizerMiddleware, QueryParameterGuardMiddleware, SecurityHeadersMiddleware
};
use App\Core\Settings\Domain\Service\TierPriceDisplayModeResolver;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Session\Infrastructure\Handler\SqlSessionHandler;
use App\Core\Sharing\Application\Service\SharingFieldPolicyService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Infrastructure\Repository\SqlSystemVersionRepository;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\CachedProfilePermissionRepository;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use App\Core\Security\Tier\Service\TierOriginIsolationPolicyEvaluator;
use App\Modules\Panel\Identity\Structure\Infrastructure\Repository\SqlStructureRepository;
use App\Modules\Workspace\Start\Users\Application\Service\UserImpersonationService;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserImpersonationRepository;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Core\Security\Twig\{TwigPermissionExtension, TwigUserExtension};
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Assets\{AssetLoader, AssetManager};
use Yiisoft\Cache\CacheInterface;
use App\Core\Security\Middleware\HostOnlySessionMiddleware;
use Yiisoft\Session\{Session, SessionInterface};

/**
 * Initializes session management, CSRF protection, security headers, audit services, and Twig environment.
 */
final class SecurityAndTemplateConfigurator implements ResettableCacheInterface
{
    private const string PUBLIC_DIR_SUFFIX = '/public';

    /** @var array<string, ?string> */
    private static array $logoCache = [];
    /** @var array<string, string> */
    private static array $darkLogoCache = [];
    /** @var array<string, string> */
    private static array $systemVersionCache = [];
    /** @var array<string, array{appName: string, recordSectionsDisplayMode: string, mailSyncInterval: int}> */
    private static array $coreSettingsCache = [];
    private static ?SessionInterface $activeSession = null;

    public static function getActiveSession(): ?SessionInterface { return self::$activeSession; }
    public static function resetMemoryState(): void { self::clearRuntimeCache(); }

    public readonly SessionInterface $session;
    public readonly HostOnlySessionMiddleware $sessionMiddleware;
    public readonly SecurityHeadersMiddleware $securityHeadersMiddleware;
    public readonly InputSanitizerMiddleware $inputSanitizerMiddleware;
    public readonly QueryParameterGuardMiddleware $queryParameterGuardMiddleware;
    public readonly CsrfTokenManagerInterface $csrfTokenManager;
    public readonly CsrfMiddleware $csrfMiddleware;
    public readonly TwigCsrfExtension $twigCsrfExtension;
    public readonly \App\Core\Security\Csp\TwigCspExtension $twigCspExtension;
    public readonly SqlSecurityAuditRepository $securityAuditRepo;
    public readonly SecurityAuditLogger $securityAuditLogger;
    public readonly AuditIntegrityService $auditIntegrityService;
    public readonly AuditRetentionService $auditRetentionService;
    public readonly AuditApiController $auditApiController;
    public readonly ProfileManager $profileManager;
    public readonly Profile $activeProfile;
    public readonly TwigEnvironment $twig;
    public readonly TwigUserExtension $twigUserExtension;
    public readonly TwigPermissionExtension $twigPermissionExtension;
    public readonly UserImpersonationService $impersonationService;
    public readonly SqlUserRepository $userRepository;
    public readonly ?CacheInterface $cache;
    public readonly AccessRepositoryInterface $accessRepo;
    public readonly ProfilePermissionRepositoryInterface $profileRepo;
    public readonly PermissionGuard $permissionGuard;
    public readonly bool $sessionStrictUa;

    public function __construct(
        string $basePath, PDO $pdo, string $prefix,
        string $appEnv, bool $appDebug, Psr17Factory $psr17Factory, ?CacheInterface $cache = null
    ) {
        $this->cache = $cache;
        $this->sessionStrictUa = filter_var($_ENV['AMMONLY_SESSION_STRICT_UA'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $this->session = self::$activeSession = $this->initSession($pdo, $prefix);
        RuntimeMemoryRegistry::register(self::class);

        $registry = new FilesystemProfileRegistry($basePath);
        $this->profileManager = new ProfileManager($registry, $pdo, $prefix);
        $this->activeProfile = $this->profileManager->resolveActiveProfile();
        $appProfile = $this->activeProfile->name;

        $this->securityAuditRepo = new SqlSecurityAuditRepository($pdo, $prefix);
        $this->securityAuditLogger = new SecurityAuditLogger($this->securityAuditRepo, new AuditDataSanitizer());
        $this->auditIntegrityService = new AuditIntegrityService($pdo, prefix: $prefix);
        $this->auditRetentionService = new AuditRetentionService($pdo, $prefix);
        $contextFactory = new PermissionContextFactory($this->session, $pdo, $appProfile);
        $tierPrefix = AppTier::tryFromPrefix($prefix)?->prefix();
        $this->accessRepo = new CachedAccessRepository(
            new SqlAccessRepository($pdo, tablePrefix: $tierPrefix),
            $cache
        );
        $this->profileRepo = new CachedProfilePermissionRepository(
            new SqlProfilePermissionRepository($pdo, tablePrefix: $tierPrefix),
            null,
            $cache
        );
        $this->permissionGuard = $guard = new PermissionGuard(
            accessRepo: $this->accessRepo,
            profileRepo: $this->profileRepo,
            sharingPolicyService: SharingFieldPolicyService::fromPdo($pdo),
        );
        $this->auditApiController = new AuditApiController(
            $psr17Factory, $this->auditIntegrityService, $this->securityAuditRepo, $this->auditRetentionService,
            $contextFactory, $guard, new \App\Core\Audit\Application\Service\ActionAuditHashChainService($pdo)
        );
        $this->sessionMiddleware = new HostOnlySessionMiddleware($this->session);
        $cspNonceManager = new \App\Core\Security\Csp\CspNonceManager();
        $indexingPolicy = new \App\Core\Tier\Application\Service\TierSearchIndexingPolicy($pdo);
        $this->securityHeadersMiddleware = new SecurityHeadersMiddleware(true, $cspNonceManager, $indexingPolicy);
        $this->inputSanitizerMiddleware = new InputSanitizerMiddleware();
        $this->queryParameterGuardMiddleware = new QueryParameterGuardMiddleware($psr17Factory);
        $this->csrfTokenManager = new YiiSessionCsrfTokenManager($this->session);
        $this->csrfMiddleware = new CsrfMiddleware($this->csrfTokenManager, $psr17Factory, $this->securityAuditLogger);
        $this->twigCsrfExtension = new TwigCsrfExtension($this->csrfTokenManager);
        $this->twigCspExtension = new \App\Core\Security\Csp\TwigCspExtension($cspNonceManager);

        $tierContext = defined('AMMONLY_APP_PROFILE')
            ? (string) AMMONLY_APP_PROFILE : (string) ($_SERVER['REQUEST_URI'] ?? '');
        $activeTier = (new TierPrefixResolver())->resolveTier($tierContext);
        $userPrefix = $activeTier->prefix();
        $settings = $this->loadCoreSettings($pdo, $prefix, $activeTier);
        $shellResolver = new \App\Core\Template\Application\Service\TierShellTemplateResolver($pdo, null, $activeTier);
        $reqUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $isJsonApiUri = str_contains($reqUri, '/api/v1/');
        $isHtmxPartialUri = !$isJsonApiUri
            && str_contains($reqUri, '/htmx/')
            && (string) ($_SERVER['HTTP_HX_BOOSTED'] ?? '') !== 'true';
        if (!$isJsonApiUri) {
            \App\Core\Theme\Domain\Contract\UiPreferencesContract::registerTierAllowedThemes(
                $activeTier->value,
                $shellResolver->resolveAllowedThemeSlugs()
            );
        }
        $this->twig = TwigLoaderPathRegistrar::createEnvironment(
            $basePath, $this->activeProfile, $activeTier, $appDebug, $this->session
        );
        $publicPath = $basePath . self::PUBLIC_DIR_SUFFIX;
        $assetManager = new \App\Core\Asset\YiiAssetManager($publicPath);
        $aliases = new Aliases(['@root' => $publicPath]);
        $yiiAssetManager = new AssetManager($aliases, new AssetLoader($aliases));
        $this->twig->addExtension(
            new \App\Core\Asset\TwigAssetExtension($assetManager, $yiiAssetManager, $cspNonceManager)
        );
        if (!$this->twig->hasExtension(\App\Core\Asset\TwigViewAssetExtension::class)) {
            $this->twig->addExtension(new \App\Core\Asset\TwigViewAssetExtension());
        }
        $this->twig->addExtension($this->twigCsrfExtension);
        $this->twig->addExtension($this->twigCspExtension);
        if (!$this->twig->hasExtension(\App\Core\Translation\Presentation\Twig\LocaleCollateTwigExtension::class)) {
            $this->twig->addExtension(new \App\Core\Translation\Presentation\Twig\LocaleCollateTwigExtension());
        }
        if (!$this->twig->hasExtension(\App\Core\Template\Infrastructure\Twig\FlagTwigExtension::class)) {
            $this->twig->addExtension(new \App\Core\Template\Infrastructure\Twig\FlagTwigExtension());
        }
        $this->userRepository = new SqlUserRepository($pdo, $userPrefix);
        $impersonationRepo = new SqlUserImpersonationRepository($pdo, $userPrefix);
        $this->impersonationService = new UserImpersonationService(
            $impersonationRepo, $this->userRepository, null, null, null, $guard, $activeTier
        );
        $this->twigUserExtension = new TwigUserExtension(
            $this->session, $this->userRepository, $this->impersonationService
        );
        $this->twig->addExtension($this->twigUserExtension);
        $this->twigPermissionExtension = new TwigPermissionExtension($guard, $this->session);
        $this->twig->addExtension($this->twigPermissionExtension);
        $userRepo = $this->userRepository;
        $sessionRef = $this->session;
        \App\Core\Template\Infrastructure\Twig\LazyTwigRuntimeLoader::registerLazyExtension(
            $this->twig,
            \App\Core\Security\StepUp\Presentation\Twig\TwigSudoExtension::class,
            static function () use ($pdo, $userRepo, $userPrefix, $sessionRef): object {
                $mfa = new \App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceService(
                    $pdo, $userRepo, null, null, $userPrefix
                );
                return new \App\Core\Security\StepUp\Presentation\Twig\TwigSudoExtension(
                    new \App\Core\Security\StepUp\ReAuthenticationService($userRepo, $mfa), $sessionRef
                );
            }
        );
        $this->twig->addGlobal('app_env', $appEnv);
        $this->twig->addGlobal('app_debug', $appDebug);
        $this->twig->addGlobal('app_profile', $appProfile);
        $this->twig->addGlobal('app_name', $settings['appName']);
        $ep = $_SERVER['AMMONLY_APP_PROFILE'] ?? ($_ENV['AMMONLY_APP_PROFILE'] ?? getenv('AMMONLY_APP_PROFILE'));
        $configuredProf = defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : (string) $ep;
        $isStandaloneNode = AppTier::tryFromProfile($configuredProf) === $activeTier;
        foreach ([
            'active_tier' => $activeTier->value, 'active_tier_capabilities' => $activeTier->capabilities(),
            'active_tier_display_name' => $activeTier->displayName(), 'active_tier_icon' => $activeTier->iconClass(),
            'is_storefront_tier' => $activeTier->hasCapability('cms'),
            'is_control_plane_tier' => $activeTier->isControlPlane(),
        ] as $gk => $gv) {
            $this->twig->addGlobal($gk, $gv);
        }
        $this->twig->addGlobal(
            'base_path',
            \App\Core\Tier\Application\Service\TierMountPrefixResolver::resolve($activeTier, $reqUri, $isStandaloneNode)
        );
        $isTierIndexable = !$isJsonApiUri && $indexingPolicy->isTierIndexable($activeTier);
        $this->twig->addGlobal('tier_search_indexable', $isTierIndexable);
        $this->seedLayoutTwigGlobals($pdo, $activeTier, $shellResolver, $publicPath, $isJsonApiUri, $isHtmxPartialUri);
        $this->twig->addGlobal('record_sections_display_mode', $settings['recordSectionsDisplayMode']);
        $this->twig->addGlobal('price_display_mode', $settings['priceDisplayMode']);
        $this->twig->addGlobal('mail_sync_interval', $settings['mailSyncInterval']);
        $this->twig->addGlobal('offline_mode_banner', false);
        $this->twig->addGlobal('execution_time_ms', new \App\Core\Template\Presentation\Twig\ExecutionTimeTracker());
    }

    private function initSession(PDO $pdo, string $prefix = ''): Session
    {
        $isHttps = \App\Core\Security\Http\ClientIpResolver::isServerHttps($_SERVER);

        $uriPath = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $tier = AppTier::fromPath($uriPath);
        $envProfile = $_SERVER['AMMONLY_APP_PROFILE']
            ?? ($_ENV['AMMONLY_APP_PROFILE'] ?? (getenv('AMMONLY_APP_PROFILE') ?: null));
        if (defined('AMMONLY_APP_PROFILE')) {
            $tier = AppTier::requireFromProfile((string) AMMONLY_APP_PROFILE);
        } elseif (is_string($envProfile) && trim($envProfile) !== '') {
            $tier = AppTier::requireFromProfile(trim($envProfile));
        } elseif ($uriPath === '' && $prefix !== '') {
            $tier = AppTier::requireFromPrefix($prefix);
        }

        $useHost = $isHttps && TierOriginIsolationPolicyEvaluator::shouldUseHostCookiePrefix($pdo, $tier->prefix());
        $cookieName = $tier->effectiveSessionCookieName($isHttps, $useHost);
        $idle = \App\Core\Session\Application\Service\SessionLifetimePolicyResolver::resolveIdleTimeout(
            $pdo, $tier->prefix()
        );
        $abs = \App\Core\Session\Application\Service\SessionLifetimePolicyResolver::resolveAbsoluteLifetime(
            $pdo, $tier->prefix()
        );
        $sessionHandler = new SqlSessionHandler($pdo, $tier->prefix(), $idle, $abs, $this->sessionStrictUa);
        return new Session([
            'name' => $cookieName, 'cookie_path' => '/', 'cookie_domain' => '',
            'cookie_secure' => $isHttps ? 1 : 0, 'cookie_httponly' => 1,
            'cookie_samesite' => 'Lax', 'use_strict_mode' => 1,
        ], $sessionHandler);
    }

    private function resolveAppLogo(SqlStructureRepository $repo, string $publicPath, string $cacheKey): ?string
    {
        if (!array_key_exists($cacheKey, self::$logoCache)) {
            $logo = $repo->findHighestHierarchyLogo();
            $rel = ($logo !== null && $logo !== '') ? \App\Shared\Http\SafeUriParser::extractPath($logo, '') : '';
            $fs = $rel !== '' ? SafeStoragePathResolver::resolve($publicPath, $rel) : null;
            BoundedLruMap::put(
                self::$logoCache, $cacheKey, $fs !== null ? $logo . '?v=' . filemtime($fs) : null, 16, self::class
            );
        }
        return self::$logoCache[$cacheKey];
    }

    private function loadCoreSettings(PDO $pdo, string $prefix, AppTier $activeTier): array
    {
        $cacheKey = spl_object_id($pdo) . ':' . $prefix . ':' . $activeTier->value;
        if (isset(self::$coreSettingsCache[$cacheKey])) {
            return self::$coreSettingsCache[$cacheKey];
        }

        $defaultAppName = 'Ammonly ' . $activeTier->displayName();
        $settings = [
            'appName' => $defaultAppName, 'recordSectionsDisplayMode' => 'icons_only',
            'priceDisplayMode' => 'gross', 'mailSyncInterval' => 120,
        ];
        try {
            if ($prefix !== '') {
                SqlIdentifierValidator::assertIdentifier($prefix);
            }
            $settingsTable = SqlIdentifierValidator::quote($prefix . 'core_settings_records');
            $tierKey = 'app_name_' . $activeTier->value;
            $stmt = $pdo->prepare(
                "SELECT `setting_key`, `setting_value` FROM {$settingsTable} WHERE `setting_key` IN "
                . "(:tierKey, 'app_name', 'record_sections_display_mode', 'price_display_mode', 'mail_sync_interval')"
            );
            $stmt->execute([':tierKey' => $tierKey]);
            $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            $stmt->closeCursor();
            $candName = $rows[$tierKey] ?? ($rows['app_name'] ?? null);
            if (is_string($candName) && $candName !== '') {
                $settings['appName'] = $candName;
            }
            if (isset($rows['record_sections_display_mode']) && is_string($rows['record_sections_display_mode'])) {
                $settings['recordSectionsDisplayMode'] = $rows['record_sections_display_mode'];
            }
            if (isset($rows['price_display_mode']) && is_string($rows['price_display_mode'])) {
                $settings['priceDisplayMode'] = TierPriceDisplayModeResolver::normalizeSetting(
                    $rows['price_display_mode']
                );
            }
            if (isset($rows['mail_sync_interval']) && is_numeric($rows['mail_sync_interval'])) {
                $settings['mailSyncInterval'] = max(15, (int) $rows['mail_sync_interval']);
            }
            unset($rows);
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }

        BoundedLruMap::put(self::$coreSettingsCache, $cacheKey, $settings, 16, self::class);
        return $settings;
    }

    private function seedLayoutTwigGlobals(
        PDO $pdo, AppTier $activeTier,
        \App\Core\Template\Application\Service\TierShellTemplateResolver $shellResolver,
        string $publicPath, bool $isJsonApiUri, bool $isHtmxPartialUri,
    ): void {
        $defaultDarkLogo = '/assets/images/brand/ammonly-logo-white.svg';
        $fallbackVer = InstallerReleaseVersionResolver::resolveVersion(dirname($publicPath));
        if ($isJsonApiUri) {
            $emptyGlobals = ['app_logo' => null, 'active_shell_template' => null, 'available_shell_templates' => []];
            foreach ($emptyGlobals as $k => $v) {
                $this->twig->addGlobal($k, $v);
            }
            $this->twig->addGlobal('app_logo_dark', $defaultDarkLogo . '?v=1');
            $this->twig->addGlobal('system_version', $fallbackVer);
            return;
        }
        $structureRepo = new SqlStructureRepository($pdo, null, $activeTier->prefix());
        $logoKey = spl_object_id($pdo) . ':' . $activeTier->prefix() . ':' . $publicPath;
        $this->twig->addGlobal('app_logo', $this->resolveAppLogo($structureRepo, $publicPath, $logoKey));
        $this->syncActiveShellTwigGlobals($shellResolver, $isHtmxPartialUri);
        if (!isset(self::$darkLogoCache[$publicPath])) {
            $darkFsPath = $publicPath . $defaultDarkLogo;
            $darkVer = file_exists($darkFsPath) ? (string) filemtime($darkFsPath) : '1';
            BoundedLruMap::put(self::$darkLogoCache, $publicPath, $defaultDarkLogo . '?v=' . $darkVer, 8, self::class);
        }
        $this->twig->addGlobal('app_logo_dark', self::$darkLogoCache[$publicPath]);
        $verKey = spl_object_id($pdo) . ':' . $activeTier->prefix();
        if (!$isHtmxPartialUri && !isset(self::$systemVersionCache[$verKey])) {
            $ver = (new SqlSystemVersionRepository($pdo, $activeTier->prefix()))->findCurrentVersion() ?? $fallbackVer;
            BoundedLruMap::put(self::$systemVersionCache, $verKey, $ver, 16, self::class);
        }
        $this->twig->addGlobal('system_version', self::$systemVersionCache[$verKey] ?? $fallbackVer);
    }

    private function syncActiveShellTwigGlobals(
        \App\Core\Template\Application\Service\TierShellTemplateResolver $shellResolver, bool $isHtmxPartialUri,
    ): void {
        $explicitTheme = $this->twigUserExtension->getExplicitActiveTheme();
        if ($explicitTheme === null && $this->session->has('user_id')) {
            $uid = (int) $this->session->get('user_id');
            $explicitTheme = $uid > 0 ? $shellResolver->loadUserPreferredTemplate($uid) : null;
        }
        $resolvedShell = $shellResolver->resolveActiveShell($explicitTheme);
        $loader = $this->twig->getLoader();
        if ($loader instanceof \App\Core\Theme\Infrastructure\Twig\ThemeAwareFilesystemLoader) {
            $pkg = strtolower((string) ($resolvedShell['package_code'] ?? ''));
            $slug = (string) ($resolvedShell['theme_slug'] ?? 'tabler');
            $loader->getThemeContext()->setActiveTheme($slug);
            $loader->setShellSlugOverride(str_starts_with($pkg, 'imported_') ? $slug : null);
        }
        $this->twig->addGlobal('active_shell_template', $resolvedShell);
        $this->twig->addGlobal('available_shell_templates',
            $isHtmxPartialUri ? [] : $shellResolver->listSwitchableTemplates());
    }
    public static function clearRuntimeCache(): void {
        TwigLoaderPathRegistrar::resetMemoryState();
        \App\Core\Translation\Presentation\Twig\TwigTranslationExtension::resetMemoryState();
        self::$logoCache = []; self::$darkLogoCache = []; self::$systemVersionCache = [];
        self::$coreSettingsCache = []; self::$activeSession = null;
        \App\Core\Engine\Application\Service\ReleasedSessionValueReader::reset();
    }
}
