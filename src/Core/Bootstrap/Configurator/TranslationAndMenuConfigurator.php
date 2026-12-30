<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Asset\TwigAssetExtension;
use App\Core\Assistant\Application\Security\AiChatAvailabilityGate;
use App\Core\Assistant\Application\Service\AiRuntimeLimitsConfig;
use App\Core\Assistant\Infrastructure\Repository\SqlAiIntegrationRepository;
use App\Plugins\Shell\AiCopilotLauncher\Presentation\Block\AiCopilotLauncherPluginBlock;
use App\Core\Cron\Presentation\Api\CronApiController;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Layout\Application\Service\ModuleChromeRenderer;
use App\Core\Layout\Application\Service\PositionManager;
use App\Core\Layout\Presentation\Api\LayoutApiController;
use App\Core\Layout\Presentation\Twig\TwigPositionExtension;
use App\Core\Plugin\Application\Service\UnifiedPluginRegistry;
use App\Core\Plugin\Infrastructure\Container\PluginBlockContainer;
use App\Core\Settings\Presentation\Api\SettingsApiController;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Presentation\Twig\TwigTierModuleExtension;
use App\Core\Translation\Application\Context\LocaleContext;
use App\Core\Translation\Infrastructure\Source\ModularPhpMessageSource;
use App\Core\Translation\Infrastructure\Source\TranslationSourceStamp;
use App\Core\Translation\Presentation\Api\TranslationApiController;
use App\Core\Translation\Presentation\Twig\TwigTranslationExtension;
use App\Modules\Panel\System\Menu\Infrastructure\Repository\SqlMenuRepository;
use App\Modules\Panel\System\Menu\Presentation\Api\MenuApiController;
use App\Modules\Panel\System\Menu\Presentation\Twig\TwigMenuExtension;
use App\Plugins\Navigation\NavigationMenu\Presentation\Block\NavigationMenuBlock;
use App\Plugins\Navigation\SidebarMenu\Presentation\Block\SidebarMenuBlock;
use App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService;
use App\Modules\Panel\Start\Notifications\Infrastructure\Repository\SqlNotificationFeedRepository;
use App\Modules\Panel\Automation\Queue\Application\Service\UserBackgroundTaskFeedService;
use App\Plugins\Shell\NotificationBanner\Presentation\Block\NotificationBannerPluginBlock;
use App\Plugins\Shell\NotificationsBell\Presentation\Block\NotificationsBellPluginBlock;
use App\Plugins\Shell\TaskQueue\Presentation\Block\TaskQueuePluginBlock;
use App\Modules\Panel\System\LayoutWidgets\Domain\Service\PluginArchetypeRegistry;
use App\Modules\Panel\System\LayoutWidgets\Presentation\Twig\CmsStudioTwigExtension;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlTwigExtension;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\CategorySource;
use Yiisoft\Translator\IntlMessageFormatter;
use Yiisoft\Translator\Translator;
use Yiisoft\Translator\TranslatorInterface;

/**
 * TranslationAndMenuConfigurator.
 *
 * Configures translations, i18n message sources, system settings, layout positions, and sidebar menus.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class TranslationAndMenuConfigurator
{
    public TranslationApiController $translationApiController;
    public SettingsApiController $settingsApiController;
    public LayoutApiController $layoutApiController;
    public CronApiController $cronApiController;
    public LocaleContext $localeContext;
    public TranslatorInterface $translator;
    public MenuApiController $menuApiController;

    /**
     * @param array{
     *     metadataRepo?: ?MetadataRepositoryInterface,
     *     instanceContextManager?: ?InstanceContextManagerInterface,
     *     appProfile?: string,
     *     permissionGuard?: ?PermissionGuard,
     *     permissionContextFactory?: ?PermissionContextFactory,
     *     profileRepo?: ?\App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface,
     *     session?: ?\Yiisoft\Session\SessionInterface,
     *     tierApiClient?: ?\App\Core\Api\Client\TierApiClientInterface
     * } $menuOptions Optional menu configuration parameters.
     */
    public function __construct(
        string $basePath,
        PDO $pdo,
        string $prefix,
        TwigEnvironment $twig,
        Psr17Factory $psr17Factory,
        array $menuOptions = []
    ) {
        $metadataRepo = $menuOptions['metadataRepo'] ?? null;
        $instanceContextManager = $menuOptions['instanceContextManager'] ?? null;
        $appProfile = (string) ($menuOptions['appProfile'] ?? 'panel');
        $activeTier = AppTier::fromProfile($appProfile);
        $session = ($menuOptions['session'] ?? null) instanceof \Yiisoft\Session\SessionInterface
            ? $menuOptions['session']
            : SecurityAndTemplateConfigurator::getActiveSession();
        $tierPrefix = AppTier::tryFromPrefix($prefix)?->prefix();
        $profileRepo = ($menuOptions['profileRepo'] ?? null)
            instanceof \App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface
            ? $menuOptions['profileRepo']
            : new \App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository(
                $pdo,
                tablePrefix: $tierPrefix
            );
        $permissionGuard = ($menuOptions['permissionGuard'] ?? null) instanceof PermissionGuard
            ? $menuOptions['permissionGuard']
            : new PermissionGuard(
                accessRepo: new \App\Core\Access\Infrastructure\Repository\SqlAccessRepository(
                    $pdo,
                    tablePrefix: $tierPrefix
                ),
                profileRepo: $profileRepo,
                sharingPolicyService: \App\Core\Sharing\Application\Service\SharingFieldPolicyService::fromPdo($pdo),
            );
        $permissionContextFactory = ($menuOptions['permissionContextFactory'] ?? null)
            instanceof PermissionContextFactory
            ? $menuOptions['permissionContextFactory']
            : new PermissionContextFactory($session, $pdo, $activeTier->value);
        $this->translationApiController = new TranslationApiController($psr17Factory, $pdo, $prefix);
        $this->settingsApiController = new SettingsApiController(
            $psr17Factory, new \App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository($pdo, $prefix),
            $prefix, permissionGuard: $permissionGuard, contextFactory: $permissionContextFactory,
            catalogRepository: new \App\Core\Settings\Infrastructure\Repository\SqlSettingsCatalogRepository($pdo)
        );
        $this->layoutApiController = new LayoutApiController($psr17Factory, $pdo, $prefix);
        $this->cronApiController = new CronApiController(
            $psr17Factory, $pdo, $prefix, permissionGuard: $permissionGuard, contextFactory: $permissionContextFactory
        );

        $this->localeContext = new LocaleContext($this->translationApiController);
        $globalTransDir = $basePath . '/resources/translations';
        $tierPathResolver = new \App\Core\Tier\Application\Service\TierStoragePathResolver();
        $overridesDir = $tierPathResolver->getTranslationOverridesPath($basePath, $activeTier);
        $modulesDir = $basePath . '/src/Modules';
        $compiledDir = (new TranslationSourceStamp($globalTransDir, $overridesDir, $modulesDir))
            ->compiledCatalogDir($tierPathResolver->getTranslationsCachePath($basePath, $activeTier));
        $messageSource = new ModularPhpMessageSource(
            $globalTransDir, $overridesDir, $modulesDir, compiledCacheDir: $compiledDir
        );
        $msgFmt = new IntlMessageFormatter();
        $categories = array_map(
            static fn(string $cat): CategorySource => new CategorySource($cat, $messageSource, $msgFmt),
            $this->translationApiController->getDistinctCategories()
        );
        $this->translator = new Translator('en', 'en', 'app', null, new IntlMessageFormatter());
        $this->translator->addCategorySources(...$categories);
        $translator = $this->translator;
        \App\Core\Engine\Application\Formatter\DateTimeFormatter::setTranslator(
            static fn(string $k, array $p, string $l): string => $translator->translate($k, $p, 'app', $l)
        );

        $twig->addExtension(new TwigTranslationExtension(
            $this->translator,
            $this->localeContext,
            new \App\Core\Translation\Infrastructure\Source\ExactCatalogMessageLookup($messageSource)
        ));
        \App\Core\Template\Infrastructure\Twig\LazyTwigRuntimeLoader::registerLazyExtension(
            $twig,
            TwigTierModuleExtension::class,
            static fn(): TwigTierModuleExtension => new TwigTierModuleExtension(
                $metadataRepo,
                $activeTier,
                new \App\Core\Tier\Application\Service\AdminTierContextService(
                    $session,
                    null,
                    new \App\Core\Tier\Application\Service\TierTopologyService($pdo)
                )
            )
        );
        $twig->addExtension(new \App\Modules\Workspace\Desk\Emails\Presentation\Twig\TwigMailSanitizerExtension());

        $menuRepository = new SqlMenuRepository($pdo, $prefix, $appProfile);
        $this->menuApiController = new MenuApiController(
            responseFactory: $psr17Factory,
            menuRepository: $menuRepository,
            pdo: $pdo,
            twig: $twig,
            tablePrefix: $prefix,
            metadataRepo: $metadataRepo,
            instanceContextManager: $instanceContextManager,
            appProfile: $appProfile,
            profileRepo: $profileRepo,
            permissionGuard: $permissionGuard,
            session: $session,
        );
        $tierApiClient = ($menuOptions['tierApiClient'] ?? null) instanceof \App\Core\Api\Client\TierApiClientInterface
            ? $menuOptions['tierApiClient']
            : null;
        $menuSource = $tierApiClient ?? $this->menuApiController;
        $feed = null;
        $resolveFeed = static function () use (&$feed, $pdo, $prefix): ActiveNotificationFeedService {
            return $feed ??= new ActiveNotificationFeedService(new SqlNotificationFeedRepository($pdo, $prefix));
        };
        $menuController = $this->menuApiController;
        \App\Core\Template\Infrastructure\Twig\LazyTwigRuntimeLoader::registerLazyExtension(
            $twig,
            TwigMenuExtension::class,
            static fn(): TwigMenuExtension => new TwigMenuExtension($menuController)
        );

        $container = $this->buildShellPluginContainer($basePath, $appProfile, [
            'pdo'         => $pdo,
            'prefix'      => $prefix,
            'twig'        => $twig,
            'trans'       => $this->translator,
            'guard'       => $permissionGuard,
            'ctxFactory'  => $permissionContextFactory,
            'tier'        => $activeTier,
            'menuSource'  => $menuSource,
            'resolveFeed' => $resolveFeed,
        ]);
        $pluginRegistry = UnifiedPluginRegistry::forProject($basePath, $appProfile);
        PluginArchetypeRegistry::setDefaultCatalog(
            $appProfile === 'panel' ? UnifiedPluginRegistry::forProject($basePath, null) : $pluginRegistry
        );

        $this->registerPositionAndCmsExtensions($twig, $tierApiClient, $container, $prefix, $pluginRegistry);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function buildShellPluginContainer(string $basePath, string $appProfile, array $ctx): ContainerInterface
    {
        /** @var PDO $pdo */
        $pdo = $ctx['pdo'];
        $prefix = (string) $ctx['prefix'];
        /** @var TwigEnvironment $twig */
        $twig = $ctx['twig'];
        /** @var TranslatorInterface $trans */
        $trans = $ctx['trans'];
        /** @var PermissionGuard $guard */
        $guard = $ctx['guard'];
        /** @var PermissionContextFactory $ctxFactory */
        $ctxFactory = $ctx['ctxFactory'];
        /** @var AppTier $activeTier */
        $activeTier = $ctx['tier'];
        $menuSource = $ctx['menuSource'];
        /** @var \Closure(): ActiveNotificationFeedService $resolveFeed */
        $resolveFeed = $ctx['resolveFeed'];

        return PluginBlockContainer::forTier($basePath, $appProfile, [
            PDO::class                           => $pdo,
            TwigEnvironment::class               => $twig,
            TranslatorInterface::class           => $trans,
            PermissionGuard::class               => $guard,
            PermissionContextFactory::class      => $ctxFactory,
            AppTier::class                       => $activeTier,
            SidebarMenuBlock::class              => static fn(): SidebarMenuBlock =>
                new SidebarMenuBlock($menuSource, $twig),
            NavigationMenuBlock::class           => static fn(): NavigationMenuBlock =>
                new NavigationMenuBlock($menuSource, $twig),
            NotificationBannerPluginBlock::class => static fn(): NotificationBannerPluginBlock =>
                new NotificationBannerPluginBlock($resolveFeed(), $twig, $trans),
            NotificationsBellPluginBlock::class  => static fn(): NotificationsBellPluginBlock =>
                new NotificationsBellPluginBlock($resolveFeed(), $twig, $trans),
            TaskQueuePluginBlock::class          => static fn(): TaskQueuePluginBlock =>
                new TaskQueuePluginBlock(new UserBackgroundTaskFeedService($pdo, $prefix), $twig, $trans),
            AiCopilotLauncherPluginBlock::class  => static fn(): AiCopilotLauncherPluginBlock =>
                self::createAiCopilotBlock($pdo, $guard, $ctxFactory, $activeTier, $twig, $trans),
            \App\Plugins\Seo\GoogleTag\Presentation\Block\GoogleTagPluginBlock::class =>
                static fn(): \App\Plugins\Seo\GoogleTag\Presentation\Block\GoogleTagPluginBlock =>
                    self::createGoogleTagBlock($pdo, $activeTier, $prefix, $twig),
        ]);
    }

    private static function createGoogleTagBlock(
        \PDO $pdo,
        \App\Core\Tier\Domain\Model\AppTier $activeTier,
        string $prefix,
        TwigEnvironment $twig,
    ): \App\Plugins\Seo\GoogleTag\Presentation\Block\GoogleTagPluginBlock {
        return new \App\Plugins\Seo\GoogleTag\Presentation\Block\GoogleTagPluginBlock(
            new \App\Core\Analytics\Application\Service\GoogleTagConfigResolver(
                new \App\Core\Analytics\Infrastructure\Repository\SqlTierGoogleTagSettingsProvider(
                    $pdo,
                    $activeTier,
                    $prefix
                ),
                new \App\Core\Content\Infrastructure\Repository\SqlRichMediaIntegrationRepository($pdo, $prefix)
            ),
            $twig
        );
    }

    private function registerPositionAndCmsExtensions(
        TwigEnvironment $twig,
        ?\App\Core\Api\Client\TierApiClientInterface $tierApiClient,
        \Psr\Container\ContainerInterface $container,
        string $prefix,
        ?UnifiedPluginRegistry $pluginRegistry = null,
    ): void {
        $assetCollector = $twig->hasExtension(TwigAssetExtension::class)
            ? $twig->getExtension(TwigAssetExtension::class)->getCollector()
            : null;
        $assetCollector?->setPluginRegistry($pluginRegistry);
        $positionManager = (new PositionManager(
            $tierApiClient ?? $this->layoutApiController,
            $container,
            $prefix,
            chromeRenderer: new ModuleChromeRenderer($twig),
            pluginProvider: $this->layoutApiController,
        ))->setPluginRegistry($pluginRegistry)->setAssetCollector($assetCollector);
        $permExt = $twig->hasExtension(\App\Core\Security\Twig\TwigPermissionExtension::class)
            ? $twig->getExtension(\App\Core\Security\Twig\TwigPermissionExtension::class)
            : null;
        $twig->addExtension(new TwigPositionExtension(
            $positionManager,
            $permExt instanceof \App\Core\Security\Twig\TwigPermissionExtension ? $permExt : null
        ));
        if (!$twig->hasExtension(SafeCmsUrlTwigExtension::class)) {
            $twig->addExtension(new SafeCmsUrlTwigExtension());
        }
        if (!$twig->hasExtension(CmsStudioTwigExtension::class)) {
            $twig->addExtension(new CmsStudioTwigExtension());
        }
    }

    private static function createAiCopilotBlock(
        PDO $pdo,
        PermissionGuard $permissionGuard,
        PermissionContextFactory $permissionContextFactory,
        AppTier $activeTier,
        TwigEnvironment $twig,
        TranslatorInterface $translator,
    ): AiCopilotLauncherPluginBlock {
        $aiLimits = new AiRuntimeLimitsConfig($pdo);
        $aiAvailGate = new AiChatAvailabilityGate(
            $pdo,
            new SqlAiIntegrationRepository($pdo),
            $permissionGuard,
            $aiLimits
        );

        return new AiCopilotLauncherPluginBlock(
            $aiAvailGate,
            $permissionContextFactory,
            $activeTier,
            $aiLimits,
            $twig,
            $translator
        );
    }
}
