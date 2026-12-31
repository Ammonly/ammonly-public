<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Analytics\Application\Service\GoogleTagConfigResolver;
use App\Core\Asset\TwigAssetExtension;
use App\Core\Content\Application\Service\CategoryHierarchyRouter;
use App\Core\Content\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Content\Infrastructure\Repository\SqlTierFormSubmissionRepository;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Layout\Presentation\Twig\TwigPositionExtension;
use App\Core\Plugin\Application\Service\UnifiedPluginRegistry;
use App\Core\Plugin\Infrastructure\Container\PluginBlockContainer;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Translation\Presentation\Twig\TwigTranslationExtension;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Application\Service\SchemaOrgAndHreflangBuilder;
use App\Core\Commerce\Checkout\Infrastructure\Repository\SqlTierShippingAndPaymentMethodRepository;
use App\Core\Content\Pages\Application\Service\CmsPageService;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Content\Settings\Application\Service\CmsCurrencyService;
use App\Core\Content\Settings\Application\Service\CmsShippingPaymentMatrixService;
use App\Core\Content\Settings\Application\Service\ReleaseFeedFetcherService;
use App\Core\Content\Settings\Infrastructure\Adapter\CmsCatalogAdapter;
use App\Core\Content\Settings\Infrastructure\Repository\SqlTierIntegrationConfigRepository;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlTwigExtension;
use App\Core\Content\Settings\Presentation\Service\CmsLayoutWidgetService;
use App\Core\Content\Settings\Presentation\Service\CmsMenuRouterService;
use App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService;
use App\Modules\Panel\Start\Notifications\Infrastructure\Repository\SqlNotificationFeedRepository;
use App\Modules\Panel\System\LayoutWidgets\Domain\Service\PluginArchetypeRegistry;
use App\Plugins\Shell\{
    AccessibilityControls\Presentation\Block\AccessibilityControlsPluginBlock,
    BrandIdentity\Presentation\Block\BrandIdentityPluginBlock,
    GlobalSearch\Presentation\Block\GlobalSearchPluginBlock,
    GuestTemplateSwitcher\Presentation\Block\GuestTemplateSwitcherPluginBlock,
    LanguageSwitcher\Presentation\Block\LanguageSwitcherPluginBlock,
};
use LogicException;
use PDO;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Registers storefront CMS shortcode blocks (`{{ plugin:... }}`) and `PositionManager` block instances
 * exclusively from auto-discovered `src/Plugins` and `extensions/custom` manifests (`UnifiedPluginRegistry`).
 */
final readonly class CmsPluginBlockRegistrar
{
    public static function resolveTranslator(TwigEnvironment $twig): ?TranslatorInterface
    {
        if (!$twig->hasExtension(TwigTranslationExtension::class)) {
            return null;
        }

        return $twig->getExtension(TwigTranslationExtension::class)->getTranslator();
    }

    /**
     * Builds shortcode alias map for `CmsContentPluginProcessor` and registers instances in `PositionManager`.
     *
     * @return array<string, BlockInterface>
     */
    public static function buildAndRegister(
        TwigEnvironment $twig,
        CmsConfigService $configService,
        CmsCatalogService $catalogService,
        CmsPageService $pageService,
        ?TranslatorInterface $translator = null,
        ?PowChallengeService $powChallengeService = null,
        ?PDO $pdo = null,
    ): array {
        self::ensureStorefrontTwigExtension($twig, $powChallengeService);
        $policy = new TierVisibilityAccessPolicy();
        $hierarchyRouter = $pdo !== null
            ? new CategoryHierarchyRouter(
                new CmsMenuRouterService($pdo, $policy),
                new CmsCatalogAdapter($catalogService, $pageService, $policy),
                \App\Core\Tier\Application\Service\ActiveTierContext::tier()->route(),
            )
            : null;

        if ($twig->hasExtension(TwigPositionExtension::class)) {
            self::registerSharedShellBlocks($twig, $translator);
        }

        return self::discoverAndRegisterPlugins($twig, self::buildCmsPluginServices(
            $twig,
            $configService,
            $catalogService,
            $pageService,
            $policy,
            $translator,
            $powChallengeService,
            $pdo,
            $hierarchyRouter,
        ));
    }

    private static function registerSharedShellBlocks(TwigEnvironment $twig, ?TranslatorInterface $translator): void
    {
        $pm = $twig->getExtension(TwigPositionExtension::class)->getPositionManager();
        $shared = [
            LanguageSwitcherPluginBlock::class      => new LanguageSwitcherPluginBlock($twig, $translator),
            AccessibilityControlsPluginBlock::class => new AccessibilityControlsPluginBlock($twig, $translator),
            GuestTemplateSwitcherPluginBlock::class => new GuestTemplateSwitcherPluginBlock($twig, $translator),
            BrandIdentityPluginBlock::class         => new BrandIdentityPluginBlock($twig, $translator),
            GlobalSearchPluginBlock::class          => new GlobalSearchPluginBlock($twig, $translator),
        ];
        foreach ($shared as $fqcn => $instance) {
            $pm->registerBlockInstance($fqcn, $instance);
        }
    }

    /**
     * @param array<string, mixed> $runtimeServices
     * @return array<string, BlockInterface>
     */
    private static function discoverAndRegisterPlugins(TwigEnvironment $twig, array $runtimeServices): array
    {
        $rootDir = TierRegistry::getRootDir();
        $registry = UnifiedPluginRegistry::forProject($rootDir, 'cms');
        $isWebTier = self::isWebFeatureTierContext($twig->getGlobals());
        if ($isWebTier) {
            PluginArchetypeRegistry::setDefaultCatalog($registry);
        }
        $container = PluginBlockContainer::forTier($rootDir, 'cms', $runtimeServices);
        $pm = $twig->hasExtension(TwigPositionExtension::class)
            ? $twig->getExtension(TwigPositionExtension::class)->getPositionManager()
            : null;
        self::bindCmsCatalogIfEligible($twig, $pm, $registry, $isWebTier);

        $shortcodes = [];
        foreach ($registry->all() as $manifest) {
            $block = $registry->resolveBlockInstance($manifest->key, $container);
            if ($block === null) {
                continue;
            }
            if ($manifest->profiles === ['cms'] || $manifest->key === 'custom_html') {
                $pm?->registerBlockInstance($manifest->blockClass, $block);
            }
            foreach ($manifest->allShortcodeTags() as $tag) {
                $shortcodes[$tag] = $block;
            }
        }

        return $shortcodes;
    }

    /** @param array<string, mixed> $existingGlobals */
    private static function isWebFeatureTierContext(array $existingGlobals): bool
    {
        $slug = is_string($existingGlobals['active_tier'] ?? null) ? trim($existingGlobals['active_tier']) : '';
        if ($slug === '') {
            return true;
        }
        $tier = \App\Core\Tier\Domain\Model\AppTier::tryFromProfile($slug);

        return $tier === null || \App\Core\Tier\Application\Service\ActiveTierContext::isFeatureCapable($tier);
    }

    private static function bindCmsCatalogIfEligible(
        TwigEnvironment $twig,
        ?\App\Core\Layout\Application\Service\PositionManager $pm,
        UnifiedPluginRegistry $registry,
        bool $isWebTier,
    ): void {
        if ($pm === null || (!$isWebTier && $pm->getPluginRegistry() !== null)) {
            return;
        }
        $pm->setPluginRegistry($registry);
        if ($twig->hasExtension(TwigAssetExtension::class)) {
            $collector = $twig->getExtension(TwigAssetExtension::class)->getCollector();
            $collector->setPluginRegistry($registry);
            $pm->setAssetCollector($collector);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildCmsPluginServices(mixed ...$deps): array
    {
        [$twig, $cfg, $cat, $pages, $policy, $trans, $pow, $pdo, $router] = $deps;
        $intRepo = $pdo !== null ? new SqlTierIntegrationConfigRepository($pdo) : null;
        $methodRepo = $pdo !== null ? new SqlTierShippingAndPaymentMethodRepository($pdo) : null;

        $services = [
            TwigEnvironment::class                  => $twig,
            CmsConfigService::class                 => $cfg,
            CmsCatalogService::class                => $cat,
            CmsPageService::class                   => $pages,
            TierVisibilityAccessPolicy::class              => $policy,
            CmsCurrencyService::class               => new CmsCurrencyService($pdo, $cfg),
            CmsShippingPaymentMatrixService::class  => new CmsShippingPaymentMatrixService($methodRepo),
            ReleaseFeedFetcherService::class        => new ReleaseFeedFetcherService($intRepo),
            GoogleTagConfigResolver::class          => new GoogleTagConfigResolver($cfg, $intRepo),
        ];
        if ($pdo !== null) {
            $prefix = TierPrefixResolver::explicitOrActive(null);
            $services[PDO::class] = $pdo;
            $services[CmsFormSubmissionIntakeService::class] = new CmsFormSubmissionIntakeService(
                new SqlTierFormSubmissionRepository($pdo),
            );
            $services[ActiveNotificationFeedService::class] = new ActiveNotificationFeedService(
                new SqlNotificationFeedRepository($pdo, $prefix),
            );
        }
        foreach ([
            TranslatorInterface::class     => $trans,
            PowChallengeService::class     => $pow,
            CategoryHierarchyRouter::class => $router,
        ] as $type => $obj) {
            if ($obj !== null) {
                $services[$type] = $obj;
            }
        }

        return $services;
    }

    private static function ensureStorefrontTwigExtension(
        TwigEnvironment $twig,
        ?PowChallengeService $powChallengeService,
    ): void {
        if (!$twig->hasExtension(SafeCmsUrlTwigExtension::class)) {
            try {
                $twig->addExtension(new SafeCmsUrlTwigExtension(powChallengeService: $powChallengeService));
            } catch (LogicException $e) {
                error_log('[CmsPluginBlockRegistrar] Twig extensions locked: ' . $e->getMessage());
            }
            return;
        }
        $twig->getExtension(SafeCmsUrlTwigExtension::class)->setPowChallengeService($powChallengeService);
    }

    public static function seedInitialStorefrontContext(
        ?TwigEnvironment $twig,
        CmsMenuRouterService $menuRouter,
        CmsLayoutWidgetService $layoutWidgetService,
        CmsConfigService $configService,
        string $activeLang = 'en',
        bool $isShopContext = false,
        ?PDO $pdo = null,
    ): SchemaOrgAndHreflangBuilder {
        if ($twig !== null) {
            if ($isShopContext && $twig->hasExtension(TwigTranslationExtension::class)) {
                $twig->getExtension(TwigTranslationExtension::class)->syncLocale($activeLang);
            }
            try {
                $globals = CmsExtendedServicesAssembler::resolveStorefrontGlobals(
                    $menuRouter,
                    $layoutWidgetService,
                    $configService,
                    $activeLang,
                    $isShopContext,
                    $pdo,
                );
                self::mergeStorefrontTwigGlobals($twig, $globals, $isShopContext);
            } catch (LogicException $e) {
                error_log('[CmsPluginBlockRegistrar] Twig globals already locked: ' . $e->getMessage());
            }
        }
        if (!$isShopContext) {
            return new SchemaOrgAndHreflangBuilder('');
        }
        $country = $configService->companyCountry() ?: $configService->defaultCountry();

        return new SchemaOrgAndHreflangBuilder(
            $configService->seoSchemaContextUrl(),
            $configService->freeShippingThreshold(),
            $configService->shippingCourierPrice(),
            $country,
            $activeLang,
            $configService->brandName(),
            $configService->logoUrl(),
            $configService->priceDisplayMode(),
        );
    }

    /** @param array<string, mixed> $globals */
    private static function mergeStorefrontTwigGlobals(
        TwigEnvironment $twig,
        array $globals,
        bool $isShopContext,
    ): void {
        $existing = $twig->getGlobals();
        $preserveAllExisting = !$isShopContext || !self::isWebFeatureTierContext($existing);
        $preserveIfSet = [
            'active_shell_template', 'available_shell_templates',
            'base_path', 'tier_search_indexable', 'offline_mode_banner',
        ];
        foreach ($globals as $name => $value) {
            $shouldKeep = ($preserveAllExisting || in_array($name, $preserveIfSet, true))
                && array_key_exists($name, $existing);
            if (!$shouldKeep) {
                $twig->addGlobal($name, $value);
            }
        }
    }
}
