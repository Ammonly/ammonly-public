<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Analytics\Application\Service\GoogleTagConfigResolver;
use App\Core\Analytics\Presentation\Block\GoogleTagPluginBlock;
use App\Core\Assistant\Application\Security\AiChatAvailabilityGate;
use App\Core\Assistant\Application\Service\AiRuntimeLimitsConfig;
use App\Core\Assistant\Infrastructure\Repository\SqlAiIntegrationRepository;
use App\Core\Assistant\Presentation\Block\AiCopilotLauncherPluginBlock;
use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Layout\Presentation\Twig\TwigPositionExtension;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Translation\Presentation\Twig\TwigTranslationExtension;
use App\Modules\Admin\Notifications\Application\Service\ActiveNotificationFeedService;
use App\Modules\Admin\Notifications\Infrastructure\Repository\SqlNotificationFeedRepository;
use App\Modules\Admin\Notifications\Presentation\Block\NotificationBannerPluginBlock;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Application\Service\StorefrontCurrencyService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Presentation\Block\AnnouncementBarWidgetBlock;
use App\Modules\Shop\Presentation\Block\ArticlePrevNextPluginBlock;
use App\Modules\Shop\Presentation\Block\ArticleTocPluginBlock;
use App\Modules\Shop\Presentation\Block\BrandMarqueeWidgetBlock;
use App\Modules\Shop\Presentation\Block\BreadcrumbsPluginBlock;
use App\Modules\Shop\Presentation\Block\CartIndicatorPluginBlock;
use App\Modules\Shop\Presentation\Block\CategoriesTreeWidgetBlock;
use App\Modules\Shop\Presentation\Block\CheckoutTrustAndCrossSellPluginBlock;
use App\Modules\Shop\Presentation\Block\ContactFormPluginBlock;
use App\Modules\Shop\Presentation\Block\CustomHtmlWidgetBlock;
use App\Modules\Shop\Presentation\Block\FaqAccordionWidgetBlock;
use App\Modules\Shop\Presentation\Block\FeaturedProductsWidgetBlock;
use App\Modules\Shop\Presentation\Block\FeaturePillarsWidgetBlock;
use App\Modules\Shop\Presentation\Block\FlashSaleCountdownWidgetBlock;
use App\Modules\Shop\Presentation\Block\HeroBannerWidgetBlock;
use App\Modules\Shop\Presentation\Block\HomeMerchandisingTabsWidgetBlock;
use App\Modules\Shop\Presentation\Block\LanguageSwitcherWidgetBlock;
use App\Modules\Shop\Presentation\Block\LatestArticlesWidgetBlock;
use App\Modules\Shop\Presentation\Block\LookbookHotspotsWidgetBlock;
use App\Modules\Shop\Presentation\Block\MediaTextSplitWidgetBlock;
use App\Modules\Shop\Presentation\Block\NavigationMenuPluginBlock;
use App\Modules\Shop\Presentation\Block\NewsletterPluginBlock;
use App\Modules\Shop\Presentation\Block\PricingComparisonWidgetBlock;
use App\Modules\Shop\Presentation\Block\PrivacyRetentionMatrixPluginBlock;
use App\Modules\Shop\Presentation\Block\ProductInquiryPluginBlock;
use App\Modules\Shop\Presentation\Block\PromoBannerWidgetBlock;
use App\Modules\Shop\Presentation\Block\RecentlyViewedWidgetBlock;
use App\Modules\Shop\Presentation\Block\ReleaseFeedWidgetBlock;
use App\Modules\Shop\Presentation\Block\SafeStorefrontUrlTwigExtension;
use App\Modules\Shop\Presentation\Block\SearchBoxPluginBlock;
use App\Modules\Shop\Presentation\Block\ShippingPaymentMatrixPluginBlock;
use App\Modules\Shop\Presentation\Block\StorefrontAccountMenuPluginBlock;
use App\Modules\Shop\Presentation\Block\StorefrontB2bControlsPluginBlock;
use App\Modules\Shop\Presentation\Block\StorefrontBrandPluginBlock;
use App\Modules\Shop\Presentation\Block\StoreIdentityWidgetBlock;
use App\Modules\Shop\Presentation\Block\TestimonialsWidgetBlock;
use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Modules\Shop\Infrastructure\Adapter\ShopCmsCatalogAdapter;
use App\Modules\Shop\Presentation\Block\UspBarWidgetBlock;
use App\Modules\Shop\Presentation\Service\StorefrontMenuRouterService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Registers storefront CMS shortcode blocks (`{{ plugin:... }}`) and `PositionManager` block instances.
 *
 * @package App\Modules\Shop\Presentation\Dispatcher
 */
final readonly class ShopPluginBlockRegistrar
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
        StorefrontConfigService $configService,
        ShopCatalogService $catalogService,
        ShopPageService $pageService,
        ?TranslatorInterface $translator = null,
        ?PowChallengeService $powChallengeService = null,
        ?\PDO $pdo = null
    ): array {
        if (!$twig->hasExtension(SafeStorefrontUrlTwigExtension::class)) {
            try {
                $twig->addExtension(new SafeStorefrontUrlTwigExtension());
            } catch (\LogicException $e) {
                error_log('[ShopPluginBlockRegistrar] Twig extensions locked: ' . $e->getMessage());
            }
        }
        $policy = new StorefrontViewAccessPolicy();
        $hierarchyRouter = $pdo !== null
            ? new CategoryHierarchyRouter(
                new StorefrontMenuRouterService($pdo, $policy),
                new ShopCmsCatalogAdapter($catalogService, $pageService, $policy),
                '/shop'
            )
            : null;
        $contactForm = new ContactFormPluginBlock($twig, $configService, $translator);
        $storeIdentity = new StoreIdentityWidgetBlock($configService, $translator);
        $methodRepo = $pdo !== null ? new SqlShopShippingAndPaymentMethodRepository($pdo) : null;
        $shippingMatrix = new ShippingPaymentMatrixPluginBlock($configService, $translator, $methodRepo);
        $privacyMatrix = new PrivacyRetentionMatrixPluginBlock($configService, $translator);
        $productInquiry = new ProductInquiryPluginBlock($twig, $configService, $translator);
        $newsletter = new NewsletterPluginBlock($twig, $configService, $powChallengeService, $translator);
        $categoriesTree = new CategoriesTreeWidgetBlock(
            $catalogService, $policy, $twig, $pageService, $hierarchyRouter
        );
        $latestArticles = new LatestArticlesWidgetBlock(
            $pageService, $catalogService, $policy, $twig, $hierarchyRouter
        );
        $releaseFeed = self::createReleaseFeedBlock($pdo, $twig, $translator);
        $googleTag = self::createGoogleTagBlock($pdo, $configService, $twig);
        $featuredProducts = new FeaturedProductsWidgetBlock($catalogService, $policy, $twig);
        $customHtml = new CustomHtmlWidgetBlock($configService);
        $uspBar = new UspBarWidgetBlock($twig);
        $brandMarquee = new BrandMarqueeWidgetBlock($catalogService, $twig, $translator);
        $testimonials = new TestimonialsWidgetBlock($twig, $translator);
        $recentlyViewed = new RecentlyViewedWidgetBlock($catalogService, $policy, $twig, $translator);
        $flashSale = new FlashSaleCountdownWidgetBlock($catalogService, $policy, $twig, $translator);
        $faqAccordion = new FaqAccordionWidgetBlock($twig, $translator);
        $mediaTextSplit = new MediaTextSplitWidgetBlock($twig);
        $lookbookHotspots = new LookbookHotspotsWidgetBlock($catalogService, $policy, $twig, $translator);
        $homeMerchTabs = new HomeMerchandisingTabsWidgetBlock($catalogService, $policy, $twig, $translator);
        $notificationBanner = self::createNotificationBannerBlock($pdo, $twig, $translator);
        $aiCopilotLauncher = self::createShopAiCopilotLauncher($pdo, $twig, $translator);

        if ($twig->hasExtension(TwigPositionExtension::class)) {
            $pm = $twig->getExtension(TwigPositionExtension::class)->getPositionManager();
            $blocks = [
                NotificationBannerPluginBlock::class        => $notificationBanner,
                AiCopilotLauncherPluginBlock::class         => $aiCopilotLauncher,
                AnnouncementBarWidgetBlock::class           => new AnnouncementBarWidgetBlock($twig, $translator),
                HeroBannerWidgetBlock::class                => new HeroBannerWidgetBlock(
                    $catalogService, $policy, null, $twig, $translator
                ),
                FeaturePillarsWidgetBlock::class            => new FeaturePillarsWidgetBlock($twig),
                PromoBannerWidgetBlock::class               => new PromoBannerWidgetBlock($twig),
                UspBarWidgetBlock::class                    => $uspBar,
                BrandMarqueeWidgetBlock::class              => $brandMarquee,
                TestimonialsWidgetBlock::class              => $testimonials,
                RecentlyViewedWidgetBlock::class            => $recentlyViewed,
                FlashSaleCountdownWidgetBlock::class        => $flashSale,
                FaqAccordionWidgetBlock::class              => $faqAccordion,
                MediaTextSplitWidgetBlock::class            => $mediaTextSplit,
                LookbookHotspotsWidgetBlock::class          => $lookbookHotspots,
                HomeMerchandisingTabsWidgetBlock::class     => $homeMerchTabs,
                CategoriesTreeWidgetBlock::class            => $categoriesTree,
                PricingComparisonWidgetBlock::class         => new PricingComparisonWidgetBlock(
                    new StorefrontCurrencyService($pdo, $configService), $twig, $translator
                ),
                LatestArticlesWidgetBlock::class            => $latestArticles,
                ReleaseFeedWidgetBlock::class               => $releaseFeed,
                GoogleTagPluginBlock::class                 => $googleTag,
                FeaturedProductsWidgetBlock::class          => $featuredProducts,
                LanguageSwitcherWidgetBlock::class          => new LanguageSwitcherWidgetBlock(),
                CustomHtmlWidgetBlock::class                => $customHtml,
                ContactFormPluginBlock::class               => $contactForm,
                StoreIdentityWidgetBlock::class             => $storeIdentity,
                StorefrontBrandPluginBlock::class           =>
                    new StorefrontBrandPluginBlock($configService, $twig, $translator),
                StorefrontB2bControlsPluginBlock::class     => new StorefrontB2bControlsPluginBlock($twig, $translator),
                StorefrontAccountMenuPluginBlock::class     => new StorefrontAccountMenuPluginBlock($twig, $translator),
                ShippingPaymentMatrixPluginBlock::class     => $shippingMatrix,
                PrivacyRetentionMatrixPluginBlock::class    => $privacyMatrix,
                ProductInquiryPluginBlock::class            => $productInquiry,
                NewsletterPluginBlock::class                => $newsletter,
                ArticleTocPluginBlock::class                => new ArticleTocPluginBlock($translator),
                ArticlePrevNextPluginBlock::class           => new ArticlePrevNextPluginBlock($translator),
                BreadcrumbsPluginBlock::class               => new BreadcrumbsPluginBlock(),
                CartIndicatorPluginBlock::class             => new CartIndicatorPluginBlock($twig, $translator),
                NavigationMenuPluginBlock::class            => new NavigationMenuPluginBlock(),
                SearchBoxPluginBlock::class                 => new SearchBoxPluginBlock(),
                CheckoutTrustAndCrossSellPluginBlock::class =>
                    new CheckoutTrustAndCrossSellPluginBlock($configService, $translator, $twig),
                \App\Core\Translation\Presentation\Block\LanguageSwitcherPluginBlock::class =>
                    new \App\Core\Translation\Presentation\Block\LanguageSwitcherPluginBlock($twig, $translator),
                \App\Modules\Admin\ViewTemplates\Presentation\Block\AccessibilityControlsPluginBlock::class =>
                    new \App\Modules\Admin\ViewTemplates\Presentation\Block\AccessibilityControlsPluginBlock(
                        $twig, $translator
                    ),
                \App\Modules\Admin\ViewTemplates\Presentation\Block\GuestTemplateSwitcherPluginBlock::class =>
                    new \App\Modules\Admin\ViewTemplates\Presentation\Block\GuestTemplateSwitcherPluginBlock(
                        $twig, $translator
                    ),
                \App\Modules\Admin\ViewTemplates\Presentation\Block\BrandIdentityPluginBlock::class =>
                    new \App\Modules\Admin\ViewTemplates\Presentation\Block\BrandIdentityPluginBlock(
                        $twig, $translator
                    ),
                \App\Core\Search\Presentation\Block\GlobalSearchPluginBlock::class =>
                    new \App\Core\Search\Presentation\Block\GlobalSearchPluginBlock($twig, $translator),
            ];
            foreach ($blocks as $fqcn => $instance) {
                $pm->registerBlockInstance($fqcn, $instance);
            }
        }

        return [
            'contact_form'             => $contactForm,
            'store_identity'           => $storeIdentity,
            'shipping_payment_matrix'  => $shippingMatrix,
            'privacy_retention_matrix' => $privacyMatrix,
            'product_inquiry'          => $productInquiry,
            'newsletter'               => $newsletter,
            'categories_tree'          => $categoriesTree,
            'latest_articles'          => $latestArticles,
            'release_feed'             => $releaseFeed,
            'featured_products'        => $featuredProducts,
            'custom_html'              => $customHtml,
            'notifications'            => $notificationBanner,
            'usp_bar'                  => $uspBar,
            'brand_marquee'            => $brandMarquee,
            'testimonials'             => $testimonials,
            'recently_viewed'          => $recentlyViewed,
            'flash_sale_countdown'     => $flashSale,
            'faq_accordion'            => $faqAccordion,
            'media_text_split'         => $mediaTextSplit,
            'lookbook_hotspots'        => $lookbookHotspots,
            'home_merchandising_tabs'  => $homeMerchTabs,
        ];
    }

    private static function createNotificationBannerBlock(
        ?\PDO $pdo,
        TwigEnvironment $twig,
        ?TranslatorInterface $translator,
    ): NotificationBannerPluginBlock {
        $feed = $pdo !== null
            ? new ActiveNotificationFeedService(new SqlNotificationFeedRepository($pdo, AppTier::shop()->prefix()))
            : null;

        return new NotificationBannerPluginBlock($feed, $twig, $translator);
    }

    private static function createGoogleTagBlock(
        ?\PDO $pdo,
        StorefrontConfigService $configService,
        TwigEnvironment $twig,
    ): GoogleTagPluginBlock {
        $repo = $pdo !== null
            ? new \App\Modules\Shop\Infrastructure\Repository\SqlShopIntegrationConfigRepository($pdo)
            : null;

        return new GoogleTagPluginBlock(
            new GoogleTagConfigResolver($configService, $repo),
            $twig
        );
    }

    private static function createReleaseFeedBlock(
        ?\PDO $pdo,
        TwigEnvironment $twig,
        ?TranslatorInterface $translator,
    ): ReleaseFeedWidgetBlock {
        $repo = $pdo !== null
            ? new \App\Modules\Shop\Infrastructure\Repository\SqlShopIntegrationConfigRepository($pdo)
            : null;

        return new ReleaseFeedWidgetBlock(
            new \App\Modules\Shop\Application\Service\ReleaseFeedFetcherService($repo),
            $twig,
            $translator
        );
    }

    private static function createShopAiCopilotLauncher(
        ?\PDO $pdo,
        TwigEnvironment $twig,
        ?TranslatorInterface $translator,
    ): AiCopilotLauncherPluginBlock {
        if ($pdo === null) {
            return new AiCopilotLauncherPluginBlock(twig: $twig, translator: $translator);
        }
        $shopPrefix = AppTier::shop()->prefix();
        $guard = new PermissionGuard(
            accessRepo: new \App\Core\Access\Infrastructure\Repository\SqlAccessRepository(
                $pdo,
                tablePrefix: $shopPrefix
            ),
            profileRepo: new \App\Modules\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository(
                $pdo,
                tablePrefix: $shopPrefix
            ),
        );
        $limits = new AiRuntimeLimitsConfig($pdo);
        $gate = new AiChatAvailabilityGate($pdo, new SqlAiIntegrationRepository($pdo), $guard, $limits);
        $ctxFactory = new PermissionContextFactory(
            SecurityAndTemplateConfigurator::getActiveSession(),
            $pdo,
            AppTier::shop()->value
        );

        return new AiCopilotLauncherPluginBlock($gate, $ctxFactory, AppTier::shop(), $limits, $twig, $translator);
    }

    public static function seedInitialStorefrontContext(
        ?\Twig\Environment $twig,
        \App\Modules\Shop\Presentation\Service\StorefrontMenuRouterService $menuRouter,
        \App\Modules\Shop\Presentation\Service\StorefrontLayoutWidgetService $layoutWidgetService,
        StorefrontConfigService $configService,
        string $activeLang = 'en',
        bool $isShopContext = false,
        ?\PDO $pdo = null,
    ): \App\Modules\Shop\Catalog\Application\Service\SchemaOrgAndHreflangBuilder {
        if ($twig !== null) {
            if ($isShopContext && $twig->hasExtension(TwigTranslationExtension::class)) {
                $twig->getExtension(TwigTranslationExtension::class)->syncLocale($activeLang);
            }
            try {
                $globals = ShopExtendedServicesAssembler::resolveStorefrontGlobals(
                    $menuRouter, $layoutWidgetService, $configService, $activeLang, $isShopContext, $pdo
                );
                $existing = $twig->getGlobals();
                $preserveIfSet = [
                    'active_shell_template', 'available_shell_templates',
                    'base_path', 'tier_search_indexable', 'offline_mode_banner',
                ];
                foreach ($globals as $name => $value) {
                    if (!in_array($name, $preserveIfSet, true) || !array_key_exists($name, $existing)) {
                        $twig->addGlobal($name, $value);
                    }
                }
            } catch (\LogicException $e) {
                error_log('[ShopPluginBlockRegistrar] Twig globals already locked: ' . $e->getMessage());
            }
        }
        if (!$isShopContext) {
            return new \App\Modules\Shop\Catalog\Application\Service\SchemaOrgAndHreflangBuilder('');
        }
        $country = $configService->companyCountry() ?: $configService->defaultCountry();

        return new \App\Modules\Shop\Catalog\Application\Service\SchemaOrgAndHreflangBuilder(
            $configService->seoSchemaContextUrl(),
            $configService->freeShippingThreshold(),
            $configService->shippingCourierPrice(),
            $country,
            $activeLang,
            $configService->brandName(),
            $configService->logoUrl(),
            $configService->priceDisplayMode()
        );
    }
}
