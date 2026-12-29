<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Layout\Presentation\Twig\TwigPositionExtension;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Core\Translation\Presentation\Twig\TwigTranslationExtension;
use App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService;
use App\Modules\Panel\Start\Notifications\Infrastructure\Repository\SqlNotificationFeedRepository;
use App\Modules\Panel\Start\Notifications\Presentation\Block\NotificationBannerPluginBlock;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsCurrencyService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsShippingAndPaymentMethodRepository;
use App\Modules\Cms\Start\Pages\Application\Service\CmsPageService;
use App\Modules\Cms\Start\Banners\Presentation\Block\AnnouncementBarWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\ArticlePrevNextPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\ArticleTocPluginBlock;
use App\Modules\Cms\Start\Forms\Presentation\Block\B2bLeadModalPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\BrandMarqueeWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\BreadcrumbsPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\CartIndicatorPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\CategoriesTreeWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\CheckoutTrustAndCrossSellPluginBlock;
use App\Modules\Cms\Start\Forms\Presentation\Block\CmsFormPluginBlock;
use App\Modules\Cms\Start\Forms\Presentation\Block\ContactFormPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\CustomHtmlWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\FaqAccordionWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\FeaturedProductsWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\FeaturePillarsWidgetBlock;
use App\Modules\Cms\Start\Banners\Presentation\Block\FlashSaleCountdownWidgetBlock;
use App\Modules\Cms\Start\Banners\Presentation\Block\HeroBannerWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\HomeMerchandisingTabsWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\LanguageSwitcherWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\LatestArticlesWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\LookbookHotspotsWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\MediaTextSplitWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\NavigationMenuPluginBlock;
use App\Modules\Cms\Start\Forms\Presentation\Block\NewsletterPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\PricingComparisonWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\PrivacyRetentionMatrixPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\ProductInquiryPluginBlock;
use App\Modules\Cms\Start\Banners\Presentation\Block\PromoBannerWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\RecentlyViewedWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\ReleaseFeedWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\SafeCmsUrlTwigExtension;
use App\Modules\Cms\Start\Settings\Presentation\Block\SearchBoxPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\ShippingPaymentMatrixPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\CmsAccountMenuPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\CmsB2bControlsPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\CmsBrandPluginBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\StoreIdentityWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Block\TestimonialsWidgetBlock;
use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Modules\Cms\Start\Settings\Infrastructure\Adapter\CmsCatalogAdapter;
use App\Modules\Cms\Start\Banners\Presentation\Block\UspBarWidgetBlock;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsMenuRouterService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Registers storefront CMS shortcode blocks (`{{ plugin:... }}`) and `PositionManager` block instances.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Dispatcher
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
        ?\PDO $pdo = null
    ): array {
        self::ensureStorefrontTwigExtension($twig, $powChallengeService);
        $policy = new CmsViewAccessPolicy();
        $hierarchyRouter = $pdo !== null
            ? new CategoryHierarchyRouter(
                new CmsMenuRouterService($pdo, $policy),
                new CmsCatalogAdapter($catalogService, $pageService, $policy),
                '/cms'
            )
            : null;
        $contactForm = new ContactFormPluginBlock($twig, $configService, $translator);
        $storeIdentity = new StoreIdentityWidgetBlock($configService, $translator);
        $methodRepo = $pdo !== null ? new SqlCmsShippingAndPaymentMethodRepository($pdo) : null;
        $shippingMatrix = new ShippingPaymentMatrixPluginBlock(
            $configService,
            $translator,
            new \App\Modules\Cms\Start\Settings\Application\Service\CmsShippingPaymentMatrixService($methodRepo)
        );
        $privacyMatrix = new PrivacyRetentionMatrixPluginBlock($configService, $translator);
        $productInquiry = new ProductInquiryPluginBlock($twig, $configService, $translator);
        $newsletter = new NewsletterPluginBlock($twig, $configService, $powChallengeService, $translator);
        $b2bLeadModal = new B2bLeadModalPluginBlock($twig, $configService, $powChallengeService, $translator);
        $cmsFormIntake = $pdo !== null
            ? new \App\Core\Cms\Application\Service\CmsFormSubmissionIntakeService(
                new \App\Core\Cms\Infrastructure\Repository\SqlCmsFormSubmissionRepository($pdo)
            )
            : null;
        $cmsFormBlock = new CmsFormPluginBlock(
            $pageService, $twig, $configService, $powChallengeService,
            $translator, $policy, $catalogService, $cmsFormIntake
        );
        $categoriesTree = new CategoriesTreeWidgetBlock(
            $catalogService, $policy, $twig, $pageService, $hierarchyRouter
        );
        $latestArticles = new LatestArticlesWidgetBlock(
            $pageService, $catalogService, $policy, $twig, $hierarchyRouter
        );
        $releaseFeed = self::createReleaseFeedBlock($pdo, $twig, $translator);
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

        if ($twig->hasExtension(TwigPositionExtension::class)) {
            self::registerPositionBlocks($twig, [
                AnnouncementBarWidgetBlock::class       => new AnnouncementBarWidgetBlock(
                    $twig, $translator, $configService
                ),
                HeroBannerWidgetBlock::class            => new HeroBannerWidgetBlock(
                    $catalogService, $policy, null, $twig, $translator
                ),
                FeaturePillarsWidgetBlock::class        => new FeaturePillarsWidgetBlock($twig),
                PromoBannerWidgetBlock::class           => new PromoBannerWidgetBlock($twig),
                UspBarWidgetBlock::class                => $uspBar,
                BrandMarqueeWidgetBlock::class          => $brandMarquee,
                TestimonialsWidgetBlock::class          => $testimonials,
                RecentlyViewedWidgetBlock::class        => $recentlyViewed,
                FlashSaleCountdownWidgetBlock::class    => $flashSale,
                FaqAccordionWidgetBlock::class          => $faqAccordion,
                MediaTextSplitWidgetBlock::class        => $mediaTextSplit,
                LookbookHotspotsWidgetBlock::class      => $lookbookHotspots,
                HomeMerchandisingTabsWidgetBlock::class => $homeMerchTabs,
                CategoriesTreeWidgetBlock::class        => $categoriesTree,
                PricingComparisonWidgetBlock::class     => new PricingComparisonWidgetBlock(
                    new CmsCurrencyService($pdo, $configService), $twig, $translator
                ),
                LatestArticlesWidgetBlock::class        => $latestArticles,
                ReleaseFeedWidgetBlock::class           => $releaseFeed,
                FeaturedProductsWidgetBlock::class      => $featuredProducts,
                LanguageSwitcherWidgetBlock::class      => new LanguageSwitcherWidgetBlock(),
                CustomHtmlWidgetBlock::class            => $customHtml,
                ContactFormPluginBlock::class           => $contactForm,
                StoreIdentityWidgetBlock::class         => $storeIdentity,
                CmsBrandPluginBlock::class       =>
                    new CmsBrandPluginBlock($configService, $twig, $translator),
                CmsB2bControlsPluginBlock::class => new CmsB2bControlsPluginBlock($twig, $translator),
                CmsAccountMenuPluginBlock::class => new CmsAccountMenuPluginBlock($twig, $translator),
                ShippingPaymentMatrixPluginBlock::class => $shippingMatrix,
                PrivacyRetentionMatrixPluginBlock::class => $privacyMatrix,
                ProductInquiryPluginBlock::class        => $productInquiry,
                NewsletterPluginBlock::class            => $newsletter,
                B2bLeadModalPluginBlock::class          => $b2bLeadModal,
                CmsFormPluginBlock::class               => $cmsFormBlock,
                ArticleTocPluginBlock::class            => new ArticleTocPluginBlock($translator),
                ArticlePrevNextPluginBlock::class       => new ArticlePrevNextPluginBlock($translator),
                BreadcrumbsPluginBlock::class           => new BreadcrumbsPluginBlock(),
                CartIndicatorPluginBlock::class         => new CartIndicatorPluginBlock($twig, $translator),
                NavigationMenuPluginBlock::class        => new NavigationMenuPluginBlock(),
                SearchBoxPluginBlock::class             => new SearchBoxPluginBlock(),
                CheckoutTrustAndCrossSellPluginBlock::class =>
                    new CheckoutTrustAndCrossSellPluginBlock(
                        $configService, $translator, $twig, $catalogService, $policy
                    ),
            ], $twig, $translator);
        }

        return [
            'contact_form'             => $contactForm,
            'store_identity'           => $storeIdentity,
            'shipping_payment_matrix'  => $shippingMatrix,
            'privacy_retention_matrix' => $privacyMatrix,
            'product_inquiry'          => $productInquiry,
            'newsletter'               => $newsletter,
            'b2b_lead_modal'           => $b2bLeadModal,
            'cms_form'                 => $cmsFormBlock,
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

    /** @param array<class-string<BlockInterface>, BlockInterface> $blocks */
    private static function registerPositionBlocks(
        TwigEnvironment $twig,
        array $blocks,
        TwigEnvironment $sharedTwig,
        ?TranslatorInterface $translator,
    ): void {
        $pm = $twig->getExtension(TwigPositionExtension::class)->getPositionManager();
        $shared = [
            \App\Core\Translation\Presentation\Block\LanguageSwitcherPluginBlock::class =>
                new \App\Core\Translation\Presentation\Block\LanguageSwitcherPluginBlock($sharedTwig, $translator),
            \App\Modules\Panel\System\ViewTemplates\Presentation\Block\AccessibilityControlsPluginBlock::class =>
                new \App\Modules\Panel\System\ViewTemplates\Presentation\Block\AccessibilityControlsPluginBlock(
                    $sharedTwig, $translator
                ),
            \App\Modules\Panel\System\ViewTemplates\Presentation\Block\GuestTemplateSwitcherPluginBlock::class =>
                new \App\Modules\Panel\System\ViewTemplates\Presentation\Block\GuestTemplateSwitcherPluginBlock(
                    $sharedTwig, $translator
                ),
            \App\Modules\Panel\System\ViewTemplates\Presentation\Block\BrandIdentityPluginBlock::class =>
                new \App\Modules\Panel\System\ViewTemplates\Presentation\Block\BrandIdentityPluginBlock(
                    $sharedTwig, $translator
                ),
            \App\Core\Search\Presentation\Block\GlobalSearchPluginBlock::class =>
                new \App\Core\Search\Presentation\Block\GlobalSearchPluginBlock($sharedTwig, $translator),
        ];
        foreach ($blocks + $shared as $fqcn => $instance) {
            $pm->registerBlockInstance($fqcn, $instance);
        }
    }

    private static function ensureStorefrontTwigExtension(
        TwigEnvironment $twig,
        ?PowChallengeService $powChallengeService,
    ): void {
        if (!$twig->hasExtension(SafeCmsUrlTwigExtension::class)) {
            try {
                $twig->addExtension(new SafeCmsUrlTwigExtension(powChallengeService: $powChallengeService));
            } catch (\LogicException $e) {
                error_log('[CmsPluginBlockRegistrar] Twig extensions locked: ' . $e->getMessage());
            }
            return;
        }
        $twig->getExtension(SafeCmsUrlTwigExtension::class)->setPowChallengeService($powChallengeService);
    }

    private static function createNotificationBannerBlock(
        ?\PDO $pdo,
        TwigEnvironment $twig,
        ?TranslatorInterface $translator,
    ): NotificationBannerPluginBlock {
        $feed = $pdo !== null
            ? new ActiveNotificationFeedService(
                new SqlNotificationFeedRepository($pdo, TierPrefixResolver::explicitOrActive(null))
            )
            : null;

        return new NotificationBannerPluginBlock($feed, $twig, $translator);
    }

    private static function createReleaseFeedBlock(
        ?\PDO $pdo,
        TwigEnvironment $twig,
        ?TranslatorInterface $translator,
    ): ReleaseFeedWidgetBlock {
        $repo = $pdo !== null
            ? new \App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsIntegrationConfigRepository($pdo)
            : null;

        return new ReleaseFeedWidgetBlock(
            new \App\Modules\Cms\Start\Settings\Application\Service\ReleaseFeedFetcherService($repo),
            $twig,
            $translator
        );
    }

    public static function seedInitialStorefrontContext(
        ?\Twig\Environment $twig,
        \App\Modules\Cms\Start\Settings\Presentation\Service\CmsMenuRouterService $menuRouter,
        \App\Modules\Cms\Start\Settings\Presentation\Service\CmsLayoutWidgetService $layoutWidgetService,
        CmsConfigService $configService,
        string $activeLang = 'en',
        bool $isShopContext = false,
        ?\PDO $pdo = null,
    ): \App\Modules\Cms\Ecommerce\Catalog\Application\Service\SchemaOrgAndHreflangBuilder {
        if ($twig !== null) {
            if ($isShopContext && $twig->hasExtension(TwigTranslationExtension::class)) {
                $twig->getExtension(TwigTranslationExtension::class)->syncLocale($activeLang);
            }
            try {
                $globals = CmsExtendedServicesAssembler::resolveStorefrontGlobals(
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
                error_log('[CmsPluginBlockRegistrar] Twig globals already locked: ' . $e->getMessage());
            }
        }
        if (!$isShopContext) {
            return new \App\Modules\Cms\Ecommerce\Catalog\Application\Service\SchemaOrgAndHreflangBuilder('');
        }
        $country = $configService->companyCountry() ?: $configService->defaultCountry();

        return new \App\Modules\Cms\Ecommerce\Catalog\Application\Service\SchemaOrgAndHreflangBuilder(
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
