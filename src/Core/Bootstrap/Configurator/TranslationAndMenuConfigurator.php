<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Security\AiChatAvailabilityGate;
use App\Core\Assistant\Application\Service\AiRuntimeLimitsConfig;
use App\Core\Assistant\Infrastructure\Repository\SqlAiIntegrationRepository;
use App\Core\Assistant\Presentation\Block\AiCopilotLauncherPluginBlock;
use App\Core\Cron\Presentation\Api\CronApiController;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Layout\Application\Service\ModuleChromeRenderer;
use App\Core\Layout\Application\Service\PositionManager;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Layout\Presentation\Api\LayoutApiController;
use App\Core\Layout\Presentation\Twig\TwigPositionExtension;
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
use App\Modules\Panel\System\Menu\Presentation\Block\NavigationMenuBlock;
use App\Modules\Panel\System\Menu\Presentation\Block\SidebarMenuBlock;
use App\Modules\Panel\System\Menu\Presentation\Twig\TwigMenuExtension;
use App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService;
use App\Modules\Panel\Start\Notifications\Infrastructure\Repository\SqlNotificationFeedRepository;
use App\Modules\Panel\Start\Notifications\Presentation\Block\NotificationBannerPluginBlock;
use App\Modules\Panel\Start\Notifications\Presentation\Block\NotificationsBellPluginBlock;
use App\Modules\Panel\Automation\Queue\Application\Service\UserBackgroundTaskFeedService;
use App\Modules\Panel\Automation\Queue\Presentation\Block\TaskQueuePluginBlock;
use App\Modules\Panel\System\LayoutWidgets\Presentation\Twig\CmsStudioTwigExtension;
use App\Modules\Cms\Start\Settings\Presentation\Block\SafeCmsUrlTwigExtension;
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

        $trans = $this->translator;
        $container = $this->createContainer([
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
                self::createAiCopilotBlock(
                    $pdo, $permissionGuard, $permissionContextFactory, $activeTier, $twig, $trans
                ),
            \App\Core\Analytics\Presentation\Block\GoogleTagPluginBlock::class =>
                static fn(): \App\Core\Analytics\Presentation\Block\GoogleTagPluginBlock =>
                    self::createGoogleTagBlock($pdo, $activeTier, $prefix, $twig),
        ], $twig, $trans);

        $this->registerPositionAndCmsExtensions($twig, $tierApiClient, $container, $prefix);
    }

    private static function createGoogleTagBlock(
        \PDO $pdo,
        \App\Core\Tier\Domain\Model\AppTier $activeTier,
        string $prefix,
        TwigEnvironment $twig,
    ): \App\Core\Analytics\Presentation\Block\GoogleTagPluginBlock {
        return new \App\Core\Analytics\Presentation\Block\GoogleTagPluginBlock(
            new \App\Core\Analytics\Application\Service\GoogleTagConfigResolver(
                new \App\Core\Analytics\Infrastructure\Repository\SqlTierGoogleTagSettingsProvider(
                    $pdo,
                    $activeTier,
                    $prefix
                ),
                new \App\Core\Cms\Infrastructure\Repository\SqlRichMediaIntegrationRepository($pdo, $prefix)
            ),
            $twig
        );
    }

    private function registerPositionAndCmsExtensions(
        TwigEnvironment $twig,
        ?\App\Core\Api\Client\TierApiClientInterface $tierApiClient,
        \Psr\Container\ContainerInterface $container,
        string $prefix,
    ): void {
        $positionManager = new PositionManager(
            $tierApiClient ?? $this->layoutApiController,
            $container,
            $prefix,
            chromeRenderer: new ModuleChromeRenderer($twig),
            pluginProvider: $this->layoutApiController
        );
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

    /**
     * @param array<string, object|\Closure> $services
     */
    private function createContainer(
        array $services,
        TwigEnvironment $twig,
        TranslatorInterface $translator,
    ): ContainerInterface {
        $resolver = fn(string $id): ?object => $this->instantiateBlock($id, $twig, $translator);
        $checker = fn(string $id): bool => $this->canInstantiateZeroArgBlock($id);

        return new class($services, $resolver, $checker) implements ContainerInterface {
            /**
             * @param array<string, object|\Closure> $services
             * @param \Closure(string): ?object      $resolver
             * @param \Closure(string): bool         $checker
             */
            public function __construct(
                private array $services,
                private readonly \Closure $resolver,
                private readonly \Closure $checker,
            ) {
            }

            public function get(string $id): mixed
            {
                if (isset($this->services[$id])) {
                    if ($this->services[$id] instanceof \Closure) {
                        $this->services[$id] = ($this->services[$id])();
                    }

                    return $this->services[$id];
                }
                $instance = ($this->resolver)($id);
                if ($instance !== null) {
                    $this->services[$id] = $instance;
                    return $instance;
                }
                throw new class("Service not found: {$id}") extends \InvalidArgumentException
                    implements \Psr\Container\NotFoundExceptionInterface {};
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]) || ($this->checker)($id);
            }
        };
    }

    private function canInstantiateZeroArgBlock(string $id): bool
    {
        if (!class_exists($id) || !is_subclass_of($id, BlockInterface::class)) {
            return false;
        }
        $ref = new \ReflectionClass($id);

        return ($ref->getConstructor()?->getNumberOfRequiredParameters() ?? 0) === 0;
    }

    private function instantiateBlock(
        string $id,
        TwigEnvironment $twig,
        TranslatorInterface $translator,
    ): ?object {
        if (!$this->canInstantiateZeroArgBlock($id)) {
            return null;
        }
        $ref = new \ReflectionClass($id);
        $ctor = $ref->getConstructor();

        return $ref->newInstanceArgs($ctor !== null ? $this->resolveBlockArgs($ctor, $twig, $translator) : []);
    }

    /** @return list<mixed> */
    private function resolveBlockArgs(
        \ReflectionMethod $ctor,
        TwigEnvironment $twig,
        TranslatorInterface $translator,
    ): array {
        $args = [];
        foreach ($ctor->getParameters() as $param) {
            $type = $param->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : '';
            if ($typeName === TwigEnvironment::class) {
                $args[] = $twig;
            } elseif ($typeName === TranslatorInterface::class) {
                $args[] = $translator;
            } elseif ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } else {
                break;
            }
        }

        return $args;
    }
}
