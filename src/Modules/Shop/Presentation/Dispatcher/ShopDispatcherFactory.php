<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Cms\Application\Service\CmsRichMediaParser;
use App\Core\Cms\Infrastructure\Repository\SqlRichMediaIntegrationRepository;
use App\Core\Security\Sso\Application\SsoBootstrapAssembler;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Template\Infrastructure\Repository\SqlViewTemplateRepository;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierSearchIndexingPolicy;
use App\Core\Translation\Infrastructure\Repository\SqlLanguageRepository;
use App\Modules\Shop\Application\Security\StorefrontCapabilityGateService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Application\Service\StorefrontCurrencyService;
use App\Modules\Shop\Application\Service\StorefrontIntegrationAvailabilityService;
use App\Modules\Shop\Application\Service\StorefrontTokenResolver;
use App\Modules\Shop\Cart\Application\Service\ShopAbandonedCartRecoveryService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Cart\Application\Service\ShopCartSyncCoordinator;
use App\Modules\Shop\Cart\Application\Service\ShopItemPricingCascadeService;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopCartRepository;
use App\Modules\Shop\Cart\Presentation\Web\ShopCartWebController;
use App\Modules\Shop\Catalog\Application\Service\SchemaOrgAndHreflangBuilder;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogListingEnricher;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Application\Service\ShopOmnibusPriceService;
use App\Modules\Shop\Catalog\Application\Service\SmartSearchFinderService;
use App\Modules\Shop\Catalog\Domain\Repository\ShopCatalogRepositoryInterface;
use App\Modules\Shop\Catalog\Infrastructure\Repository\{SqlShopCatalogRepository, SqlShopCatalogTranslationRepository};
use App\Modules\Shop\Catalog\Presentation\Api\{ShopCatalogApiController, ShopCatalogTranslationApiController};
use App\Modules\Shop\Catalog\Presentation\Web\ShopCatalogWebController;
use App\Modules\Shop\Catalog\Presentation\Web\ShopSeoWebController;
use App\Modules\Shop\Chat\Application\Service\ShopCustomerInquiriesService;
use App\Modules\Shop\Chat\Application\Service\ShopProductChatService;
use App\Modules\Shop\Chat\Presentation\Api\ShopProductChatApiController;
use App\Modules\Shop\Checkout\Application\Service\ShopCheckoutService;
use App\Modules\Shop\Checkout\Application\Service\ShopCrmOrderSyncService;
use App\Modules\Shop\Checkout\Application\Service\ShopShippingMatrixAndPaymentService;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use App\Modules\Shop\Checkout\Presentation\Api\ShopCartCheckoutApiController;
use App\Modules\Shop\Checkout\Presentation\Web\ShopCheckoutWebController;
use App\Modules\Shop\Coupons\Application\Service\ShopCouponValidationService;
use App\Modules\Shop\Coupons\Application\Service\ShopDiscountEngineService;
use App\Modules\Shop\Coupons\Infrastructure\Repository\SqlShopCouponRepository;
use App\Modules\Shop\Customer\Application\Service\ShopComplaintService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerRegistrationMailerService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Customer\Application\Service\ShopOrderPdfService;
use App\Modules\Shop\Customer\Application\Service\ShopPortalAftersalesThreadService;
use App\Modules\Shop\Customer\Application\Service\ShopReturnPdfService;
use App\Modules\Shop\Customer\Application\Service\ShopReturnService;
use App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopCustomerRepository;
use App\Modules\Shop\Customer\Presentation\Api\ShopCustomerAccountApiController;
use App\Modules\Shop\Customer\Presentation\Api\ShopCustomerAuthApiController;
use App\Modules\Shop\Customer\Presentation\Api\ShopOrderPdfApiController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerAccountWebController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerAftersalesWebController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerAuthWebController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerInquiriesWebController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerPasswordResetWebController;
use App\Modules\Shop\Infrastructure\Adapter\ShopCmsCatalogAdapter;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterCustomerPreferenceService;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterService;
use App\Modules\Shop\Pages\Application\Service\CmsContentPluginProcessor;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Pages\Application\Service\UrlRedirectService;
use App\Modules\Shop\Pages\Infrastructure\Repository\SqlShopPageRepository;
use App\Modules\Shop\Pages\Presentation\Api\ShopPagesApiController;
use App\Modules\Shop\Pages\Presentation\Web\ShopContactAndLegalWebController;
use App\Modules\Shop\Pages\Presentation\Web\ShopPageWebController;
use App\Modules\Shop\Presentation\Service\StorefrontLayoutWidgetService;
use App\Modules\Shop\Presentation\Service\StorefrontMenuRouterService;
use App\Modules\Shop\Presentation\Service\StorefrontRequestContextSynchronizer;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Reviews\Application\Service\ShopProductReviewService;
use App\Modules\Shop\Tax\Application\Service\ShopTaxDeterminationService;
use App\Modules\Shop\Tax\Presentation\Api\ShopTaxApiController;
use App\Modules\User\Application\Service\PasswordResetServiceInterface;
use App\Modules\User\Application\Service\UserMfaDeviceService;
use App\Modules\User\Application\Service\UserMfaDeviceServiceInterface;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use LogicException;
use PDO;
use Yiisoft\Translator\TranslatorInterface;

/**
 * @phpstan-type SharedDeps array{
 *     pdo: PDO, d: BootstrapRouteDispatcher, catalog: ShopCatalogService, cart: ShopCartService,
 *     sessionMgr: ShopCustomerSessionManager, account: ShopCustomerAccountService,
 *     config: StorefrontConfigService, newsletter?: ?ShopNewsletterService, pages: ShopPageService,
 *     policy: StorefrontViewAccessPolicy, outbox?: ?ShopSyncOutboxService, isShopCtx?: bool
 * }
 * @phpstan-type AuthDeps array{
 *     newsletter?: ?ShopNewsletterService, newsletterPrefs?: ?ShopNewsletterCustomerPreferenceService,
 *     mfa?: ?UserMfaDeviceServiceInterface, sso?: ?SsoBootstrapAssembler, translator?: ?TranslatorInterface,
 *     regMailer?: ?ShopCustomerRegistrationMailerService, passwordReset?: ?PasswordResetServiceInterface
 * }
 */
final readonly class ShopDispatcherFactory
{
    public static function create(BootstrapRouteDispatcher $d): ShopRouteDispatcher
    {
        $pdo = $d->centralEngineApiController->getCrudService()->getPersistenceManager()->getPdo();
        if ($d->twig === null) {
            throw new LogicException('TwigEnvironment is required to instantiate ShopRouteDispatcher.');
        }
        $catalogRepo = new SqlShopCatalogRepository($pdo);
        $catalogService = new ShopCatalogService($catalogRepo, new SqlShopCatalogTranslationRepository($pdo));
        $cartRepo = new SqlShopCartRepository($pdo);
        $outboxService = new ShopSyncOutboxService(new SqlShopSyncOutboxRepository($pdo), $pdo);
        $cartService = new ShopCartService(
            $cartRepo, $catalogRepo, null, new ShopCartSyncCoordinator($pdo, $outboxService),
            new ShopItemPricingCascadeService($pdo)
        );
        $pageService = new ShopPageService(new SqlShopPageRepository($pdo));
        $customerRepo = new SqlShopCustomerRepository($pdo);
        $sessionManager = new ShopCustomerSessionManager(ShopCustomerAuthSecurityAssembler::createAuditService($pdo));
        $layoutRepo = new SqlStorefrontLayoutRepository($pdo);
        $configService = new StorefrontConfigService(
            $layoutRepo, [], new SqlShopShippingAndPaymentMethodRepository($pdo)
        );
        $accountService = new ShopCustomerAccountService($customerRepo, $configService, $outboxService);
        $pdfService = new ShopOrderPdfService($customerRepo, $d->twig, null, [], $configService);
        $isShopCtx = self::isShopContext($pdo, $d);
        $taxService = ShopExtendedServicesAssembler::createTaxService($pdo, $configService, $isShopCtx);
        $templateResolver = new ViewTemplateResolverService(new SqlViewTemplateRepository($pdo, 's_'));
        $viewAccessPolicy = new StorefrontViewAccessPolicy();
        $translator = ShopPluginBlockRegistrar::resolveTranslator($d->twig);
        $baseServices = [
            'catalog' => $catalogService, 'cart' => $cartService, 'account' => $accountService,
            'sessionManager' => $sessionManager, 'config' => $configService,
        ];
        $newsletter = ShopNewsletterAssembler::create($pdo, $d, $baseServices, $translator, $outboxService);
        $languageRepo = new SqlLanguageRepository($pdo, 's_');
        [$regMailer, $passwordReset] = $isShopCtx
            ? ShopCustomerAuthSecurityAssembler::createMailAndPasswordResetServices($pdo, $configService, $translator)
            : [null, null];
        $chatService = ShopChatAssembler::createChatService($pdo, $customerRepo, $regMailer);
        $inquiriesService = new ShopCustomerInquiriesService($pdo, $outboxService);
        $allowedLangs = $isShopCtx ? array_keys($languageRepo->getActiveLanguages()) : [];
        $allowedList = $allowedLangs !== [] ? array_values(array_map('strval', $allowedLangs)) : null;
        $activeLang = $isShopCtx
            ? StorefrontThemeModeResolver::resolveLanguageCode(null, $configService->defaultLocale(), $allowedList)
            : 'en';
        $menuRouter = new StorefrontMenuRouterService($pdo, $viewAccessPolicy);
        $cmsCatalogAdapter = new ShopCmsCatalogAdapter($catalogService, $pageService, $viewAccessPolicy);
        $hierarchyRouter = new CategoryHierarchyRouter($menuRouter, $cmsCatalogAdapter, '/shop');
        $layoutWidgetService = new StorefrontLayoutWidgetService(
            $layoutRepo, $catalogService, $pageService, $viewAccessPolicy,
            's_core_layout_widgets', null, $configService, $d->twig, $translator, $hierarchyRouter
        );
        $customWidgets = ShopPluginBlockRegistrar::buildAndRegister(
            $d->twig, $configService, $catalogService, $pageService, $translator, $newsletter['powService'], $pdo
        );
        $renderPosition = static fn(string $pos, array $ctx): string => $layoutWidgetService->renderPosition(
            $pos, (string) ($ctx['language_code'] ?? $activeLang),
            isset($ctx['active_menu_id']) && is_int($ctx['active_menu_id']) ? $ctx['active_menu_id'] : null,
            is_array($ctx['visitor_context'] ?? null) ? $ctx['visitor_context'] : []
        );
        $richMediaParser = new CmsRichMediaParser(new SqlRichMediaIntegrationRepository($pdo, 's_'));
        $contentPluginProcessor = new CmsContentPluginProcessor(
            $pageService, $catalogService, null, $customWidgets, $renderPosition,
            new StorefrontTokenResolver($configService), $viewAccessPolicy, $richMediaParser
        );
        $redirectService = new UrlRedirectService($pdo);
        $indexingPolicy = new TierSearchIndexingPolicy($pdo);
        $seoBuilder = ShopPluginBlockRegistrar::seedInitialStorefrontContext(
            $d->twig, $menuRouter, $layoutWidgetService, $configService, $activeLang, $isShopCtx, $pdo
        );
        $privacy = ShopPrivacyAssembler::create(
            $pdo, $d, $baseServices, $isShopCtx ? $configService->allowedLocales() : ['en', 'pl'],
            $newsletter['customerPreferenceService']
        );
        $shared = [
            'pdo' => $pdo, 'd' => $d, 'catalog' => $catalogService, 'cart' => $cartService,
            'sessionMgr' => $sessionManager, 'account' => $accountService, 'config' => $configService,
            'newsletter' => $newsletter['newsletterService'], 'pages' => $pageService,
            'policy' => $viewAccessPolicy, 'outbox' => $outboxService, 'isShopCtx' => $isShopCtx,
            'hierarchyRouter' => $hierarchyRouter,
        ];
        $tickets = ShopExtendedServicesAssembler::createTicketsBundle($shared);
        $contextSynchronizer = new StorefrontRequestContextSynchronizer(
            $d->twig, $menuRouter, $layoutWidgetService, $sessionManager, $d->session,
            $configService, $translator, $languageRepo, $privacy['privacyService'], $inquiriesService,
            $templateResolver, null, null, $tickets['service'], new StorefrontCurrencyService($pdo, $configService),
            $hierarchyRouter, $indexingPolicy
        );
        $catalogWeb = self::buildCatalogWeb(
            $shared, $chatService, $templateResolver, $seoBuilder, $viewAccessPolicy, $redirectService, $hierarchyRouter
        );
        $cartWeb = new ShopCartWebController(
            $cartService, $catalogService, $d->twig, $d->psr17Factory, null,
            new ShopAbandonedCartRecoveryService($pdo, $cartRepo), $sessionManager, $d->session, $accountService,
            $templateResolver, null, ShopExtendedServicesAssembler::createCartExtendedService($pdo, $cartService)
        );
        [$checkoutSvc, $checkoutWeb] = self::buildCheckoutWeb($shared, $taxService, $templateResolver, $catalogRepo);
        $pageWeb = new ShopPageWebController(
            $pageService, $catalogService, $cartService, $d->twig, $d->psr17Factory, $sessionManager, $d->session,
            $accountService, $templateResolver, $viewAccessPolicy, $contentPluginProcessor,
            new SmartSearchFinderService($pdo, $viewAccessPolicy), $seoBuilder,
            ShopExtendedServicesAssembler::createCatalogFilterService($pdo, $catalogService),
            new ShopOmnibusPriceService($pdo), new ShopCatalogListingEnricher($pdo), $hierarchyRouter
        );
        $contactLegalWeb = new ShopContactAndLegalWebController(
            $pageService, $chatService, $d->twig, $d->psr17Factory, $viewAccessPolicy,
            $contentPluginProcessor, $sessionManager, $d->session, $configService
        );
        $shopMfa = new UserMfaDeviceService($pdo, new SqlUserRepository($pdo, 's_'), null, null, 's_');
        $authDeps = [
            'newsletter' => $newsletter['newsletterService'], 'mfa' => $shopMfa,
            'sso' => SsoBootstrapAssembler::create($pdo, 's_', null, $shopMfa),
            'newsletterPrefs' => $newsletter['customerPreferenceService'], 'regMailer' => $regMailer,
            'passwordReset' => $passwordReset, 'translator' => $translator,
        ];
        [$custAuthWeb, $custAccountWeb, $custAftersalesWeb, $custResetWeb, $custInquiriesWeb] = self::buildCustomerWeb(
            $shared, $pdfService, array_merge($authDeps, ['inquiries' => $inquiriesService])
        );
        $wishlist = ShopWishlistAssembler::create($shared);
        $apiDispatcher = self::buildApiDispatcher(
            $shared, $taxService, $pdfService, $chatService, $checkoutSvc, $authDeps
        )->withNewsletterApiController($newsletter['apiController'])
            ->withTicketsApiController($tickets['api'])
            ->withWishlistApiController($wishlist['api']);
        $activeProfile = defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : '';
        $seoWeb = new ShopSeoWebController(
            $catalogService, $pageService, $d->psr17Factory, $activeProfile,
            viewAccessPolicy: $viewAccessPolicy, configService: $configService, translator: $translator,
            integrations: StorefrontIntegrationAvailabilityService::fromPdo($pdo),
            indexingPolicy: $indexingPolicy, hierarchyRouter: $hierarchyRouter, richMediaParser: $richMediaParser
        );
        return new ShopRouteDispatcher($catalogWeb, $cartWeb, $checkoutWeb, $pageWeb, $pageService, $d->psr17Factory, [
            'activeProfile' => $activeProfile, 'csrfMiddleware' => $d->csrfMiddleware,
            'newsletterRouteDispatcher' => $newsletter['routeDispatcher'],
            'customerAuthWebController' => $custAuthWeb, 'customerAccountWebController' => $custAccountWeb,
            'customerAftersalesWebController' => $custAftersalesWeb,
            'customerInquiriesWebController' => $custInquiriesWeb, 'customerTicketsWebController' => $tickets['web'],
            'customerPasswordResetWebController' => $custResetWeb, 'apiDispatcher' => $apiDispatcher,
            'seoWebController' => $seoWeb, 'menuRouter' => $menuRouter, 'hierarchyRouter' => $hierarchyRouter,
            'cmsCatalogProvider' => $cmsCatalogAdapter, 'catalogService' => $catalogService,
            'redirectService' => $redirectService,
            'contextSynchronizer' => $contextSynchronizer, 'contactAndLegalController' => $contactLegalWeb,
            'privacyRouteDispatcher' => $privacy['routeDispatcher'],
            'customerPrivacyWebController' => $privacy['customerController'],
            'wishlistWebController' => $wishlist['web'],
            'extendedRouteDispatcher' => ShopExtendedServicesAssembler::createExtendedDispatcher($shared),
        ]);
    }

    /** @param SharedDeps $s */
    private static function buildCatalogWeb(
        array $s, ShopProductChatService $chat, ViewTemplateResolverService $tplResolver,
        ?SchemaOrgAndHreflangBuilder $seoBuilder = null, ?StorefrontViewAccessPolicy $viewAccessPolicy = null,
        ?UrlRedirectService $redirectService = null, ?CategoryHierarchyRouter $hierarchyRouter = null,
    ): ShopCatalogWebController {
        $d = $s['d'];
        $gpsr = ShopExtendedServicesAssembler::createGpsrService($s['pdo'], $s['config']);
        return new ShopCatalogWebController(
            $s['catalog'], $s['cart'], $d->twig, $d->psr17Factory, new ShopOmnibusPriceService($s['pdo']),
            new ShopProductReviewService($s['pdo']), $s['sessionMgr'], $d->session, $chat, $s['account'], $tplResolver,
            $seoBuilder, ShopExtendedServicesAssembler::createCatalogFilterService($s['pdo'], $s['catalog']),
            $viewAccessPolicy, $redirectService, $gpsr,
            ShopExtendedServicesAssembler::createPdpMerchandisingService($s['pdo'], $s['catalog']), $s['pages'],
            null, new ShopCatalogListingEnricher($s['pdo']), $hierarchyRouter
        );
    }

    /** @param SharedDeps $s @return array{0: ShopCheckoutService, 1: ShopCheckoutWebController} */
    private static function buildCheckoutWeb(
        array $s, ShopTaxDeterminationService $tax, ?ViewTemplateResolverService $tplResolver = null,
        ?ShopCatalogRepositoryInterface $catalogRepo = null
    ): array {
        $couponRepo = new SqlShopCouponRepository($s['pdo']);
        $discountEngine = new ShopDiscountEngineService(new ShopCouponValidationService($couponRepo), $couponRepo);
        $checkoutSvc = new ShopCheckoutService(
            $s['pdo'], $s['cart'], new ShopCrmOrderSyncService($s['pdo'], $s['outbox'] ?? null), null, $tax, null,
            $discountEngine, $s['config'], $catalogRepo
        );
        $d = $s['d'];
        return [$checkoutSvc, new ShopCheckoutWebController(
            $checkoutSvc, $s['cart'], $s['catalog'], $d->twig, $d->psr17Factory, $s['sessionMgr'], $s['account'],
            $d->session, $tax, null, $discountEngine, null, $tplResolver, $s['config'], $s['newsletter'] ?? null
        )];
    }

    /**
     * @param SharedDeps $s @param array<string, mixed> $auth
     * @return array{0: ShopCustomerAuthWebController, 1: ShopCustomerAccountWebController,
     *     2: ShopCustomerAftersalesWebController, 3: ?ShopCustomerPasswordResetWebController,
     *     4: ?ShopCustomerInquiriesWebController}
     */
    private static function buildCustomerWeb(array $s, ShopOrderPdfService $pdf, array $auth = []): array
    {
        $d = $s['d'];
        $authWeb = ShopCustomerAuthSecurityAssembler::createAuthWebController($s, $auth);
        $resetWeb = isset($auth['passwordReset']) ? new ShopCustomerPasswordResetWebController(
            $auth['passwordReset'], $s['catalog'], $s['cart'], $d->twig, $d->psr17Factory,
            $s['sessionMgr'], $d->session, translator: $auth['translator'] ?? null, customerService: $s['account']
        ) : null;
        $accountWeb = new ShopCustomerAccountWebController(
            $s['account'], $pdf, $s['catalog'], $s['cart'], $d->twig, $d->psr17Factory,
            $s['sessionMgr'], $d->session, newsletterPrefService: $auth['newsletterPrefs'] ?? null,
            ksefService: ShopExtendedServicesAssembler::createKsefService($s['pdo'], $s['config']),
            configService: $s['config']
        );
        $returnSvc = new ShopReturnService($s['pdo'], $s['config']);
        $outbox = $s['outbox'] ?? null;
        $aftersalesWeb = new ShopCustomerAftersalesWebController(
            $returnSvc, new ShopComplaintService($s['pdo'], null, $outbox),
            new ShopReturnPdfService($returnSvc, $d->twig), $s['account'], $s['catalog'], $s['cart'],
            $d->twig, $d->psr17Factory, $s['sessionMgr'], $d->session,
            new ShopPortalAftersalesThreadService($s['pdo'], null, null, null, null, $outbox)
        );
        $inquiriesWeb = ($auth['inquiries'] ?? null) instanceof ShopCustomerInquiriesService
            ? new ShopCustomerInquiriesWebController(
                $auth['inquiries'], $s['account'], $s['catalog'], $s['cart'],
                $d->twig, $d->psr17Factory, $s['sessionMgr'], $d->session
            ) : null;
        return [$authWeb, $accountWeb, $aftersalesWeb, $resetWeb, $inquiriesWeb];
    }

    /** @param SharedDeps $s @param AuthDeps $auth */
    private static function buildApiDispatcher(
        array $s, ShopTaxDeterminationService $tax, ShopOrderPdfService $pdf,
        ShopProductChatService $chat, ShopCheckoutService $checkout, array $auth = []
    ): ShopApiRouteDispatcher {
        $d = $s['d'];
        $taxCtrl = new ShopTaxApiController(
            $d->psr17Factory, $tax, ShopExtendedServicesAssembler::createViesValidator($s['pdo'])
        );
        $chatCtrl = new ShopProductChatApiController(
            $d->psr17Factory, $chat, $s['sessionMgr'], $d->session, customerService: $s['account']
        );
        $gate = !empty($s['isShopCtx']) ? StorefrontCapabilityGateService::fromPdo($s['pdo']) : null;
        $checkoutCtrl = new ShopCartCheckoutApiController(
            $s['cart'], $checkout, $d->psr17Factory, $s['sessionMgr'], $d->session, configService: $s['config'],
            paymentService: new ShopShippingMatrixAndPaymentService($s['pdo'], '', null, $s['outbox'] ?? null),
            capabilityGate: $gate
        );
        $ctxFactory = isset(get_object_vars($d)['contextFactory']) ? $d->contextFactory : null;
        $transCtrl = $s['catalog']->translations() !== null ? new ShopCatalogTranslationApiController(
            $s['catalog']->translations(), $d->psr17Factory, $d->resolvePermissionGuard(), $ctxFactory
        ) : null;
        return (new ShopApiRouteDispatcher(
            $d->psr17Factory, $taxCtrl, ShopCustomerAuthSecurityAssembler::createAuthApiController($s, $auth),
            new ShopCustomerAccountApiController($d->psr17Factory, $s['account'], $s['sessionMgr'], $d->session),
            new ShopOrderPdfApiController($d->psr17Factory, $pdf, $s['sessionMgr'], $d->session),
            $chatCtrl, $d->csrfMiddleware, null,
            new ShopCatalogApiController($s['catalog'], $d->psr17Factory, $s['policy'], $s['sessionMgr'], $d->session),
            $checkoutCtrl,
            new ShopPagesApiController(
                $s['pages'], $d->psr17Factory, $s['policy'], $s['sessionMgr'], $d->session, $s['catalog']
            )
        ))->withCatalogTranslationApiController($transCtrl);
    }

    private static function isShopContext(PDO $pdo, BootstrapRouteDispatcher $d): bool
    {
        $hint = $d->appProfile ?? (defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : '');
        return $hint === UiPreferencesContract::ALLOWED_TIERS[3]
            || (new TierPrefixResolver())->resolvePrefix() === 's_'
            || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }
}
