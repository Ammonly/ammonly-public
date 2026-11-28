<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Security\Sso\Application\SsoBootstrapAssembler;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Template\Infrastructure\Repository\SqlViewTemplateRepository;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Translation\Infrastructure\Repository\SqlLanguageRepository;
use App\Core\Translation\Presentation\Twig\TwigTranslationExtension;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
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
use App\Modules\Shop\Catalog\Infrastructure\Repository\SqlShopCatalogRepository;
use App\Modules\Shop\Catalog\Presentation\Api\ShopCatalogApiController;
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
use App\Modules\Shop\Application\Security\StorefrontCapabilityGateService;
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
        $catalogService = new ShopCatalogService($catalogRepo);
        $cartRepo = new SqlShopCartRepository($pdo);
        $outboxService = new ShopSyncOutboxService(
            new SqlShopSyncOutboxRepository($pdo),
            \App\Core\Sync\Application\Service\StorefrontControlPlaneRelay::fromEnvironment()
        );
        $cartSyncCoordinator = new ShopCartSyncCoordinator($pdo, $outboxService);
        $cartService = new ShopCartService(
            $cartRepo, $catalogRepo, null, $cartSyncCoordinator, new ShopItemPricingCascadeService($pdo)
        );
        $pageService = new ShopPageService(new SqlShopPageRepository($pdo));
        $customerRepo = new SqlShopCustomerRepository($pdo);
        $sessionManager = new ShopCustomerSessionManager(ShopCustomerAuthSecurityAssembler::createAuditService($pdo));
        $layoutRepo = new SqlStorefrontLayoutRepository($pdo);
        $methodRepo = new SqlShopShippingAndPaymentMethodRepository($pdo);
        $configService = new StorefrontConfigService($layoutRepo, [], $methodRepo);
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
        $newsletter = ShopNewsletterAssembler::create($pdo, $d, $baseServices, $translator);
        $languageRepo = new SqlLanguageRepository($pdo, 's_');
        [$regMailer, $passwordReset] = $isShopCtx
            ? ShopCustomerAuthSecurityAssembler::createMailAndPasswordResetServices($pdo, $configService, $translator)
            : [null, null];
        $chatService = ShopChatAssembler::createChatService($pdo, $customerRepo, $regMailer);
        $inquiriesService = new ShopCustomerInquiriesService($pdo, $outboxService);
        $allowedLangs = $isShopCtx ? array_keys($languageRepo->getActiveLanguages()) : [];
        $activeLang = StorefrontThemeModeResolver::resolveLanguageCode(
            null, 'pl', $allowedLangs !== [] ? array_values(array_map('strval', $allowedLangs)) : null
        );
        $layoutWidgetService = new StorefrontLayoutWidgetService(
            $layoutRepo, $catalogService, $pageService, $viewAccessPolicy,
            's_core_layout_widgets', null, $configService, $d->twig, $translator
        );
        $customWidgets = ShopPluginBlockRegistrar::buildAndRegister(
            $d->twig, $configService, $catalogService, $pageService, $translator, $newsletter['powService'], $pdo
        );
        $renderPosition = static fn(string $pos, array $ctx): string => $layoutWidgetService->renderPosition(
            $pos, (string) ($ctx['language_code'] ?? $activeLang),
            isset($ctx['active_menu_id']) && is_int($ctx['active_menu_id']) ? $ctx['active_menu_id'] : null,
            is_array($ctx['visitor_context'] ?? null) ? $ctx['visitor_context'] : []
        );
        $contentPluginProcessor = new CmsContentPluginProcessor(
            $pageService, $catalogService, null, $customWidgets, $renderPosition,
            new \App\Modules\Shop\Application\Service\StorefrontTokenResolver($configService)
        );
        $searchFinder = new SmartSearchFinderService($pdo, $viewAccessPolicy);
        $menuRouter = new StorefrontMenuRouterService($pdo, $viewAccessPolicy);
        $redirectService = new UrlRedirectService($pdo);
        $seoBuilder = self::seedInitialStorefrontContext(
            $d, $menuRouter, $layoutWidgetService, $configService, $activeLang, $isShopCtx, $pdo
        );
        $allowedLangs = $isShopCtx ? $configService->allowedLocales() : ['pl', 'en'];
        $privacy = ShopPrivacyAssembler::create(
            $pdo, $d, $baseServices, $allowedLangs, $newsletter['customerPreferenceService']
        );
        $shared = [
            'pdo' => $pdo, 'd' => $d, 'catalog' => $catalogService, 'cart' => $cartService,
            'sessionMgr' => $sessionManager, 'account' => $accountService, 'config' => $configService,
            'newsletter' => $newsletter['newsletterService'], 'pages' => $pageService,
            'policy' => $viewAccessPolicy, 'outbox' => $outboxService, 'isShopCtx' => $isShopCtx,
        ];
        $tickets = ShopExtendedServicesAssembler::createTicketsBundle($shared);
        $contextSynchronizer = new StorefrontRequestContextSynchronizer(
            $d->twig, $menuRouter, $layoutWidgetService, $sessionManager, $d->session,
            $configService, $translator, $languageRepo, $privacy['privacyService'], $inquiriesService,
            $templateResolver, null, null, $tickets['service']
        );
        $catalogWeb = self::buildCatalogWeb(
            $shared, $chatService, $templateResolver, $seoBuilder, $viewAccessPolicy, $redirectService
        );
        $cartWeb = new ShopCartWebController(
            $cartService, $catalogService, $d->twig, $d->psr17Factory, null,
            new ShopAbandonedCartRecoveryService($pdo, $cartRepo), $sessionManager, $d->session, $accountService,
            $templateResolver, null, ShopExtendedServicesAssembler::createCartExtendedService($pdo, $cartService)
        );
        [$checkoutSvc, $checkoutWeb] = self::buildCheckoutWeb($shared, $taxService, $templateResolver, $catalogRepo);
        $pageWeb = new ShopPageWebController(
            $pageService, $catalogService, $cartService, $d->twig, $d->psr17Factory, $sessionManager, $d->session,
            $accountService, $templateResolver, $viewAccessPolicy, $contentPluginProcessor, $searchFinder, $seoBuilder,
            ShopExtendedServicesAssembler::createCatalogFilterService($pdo, $catalogService),
            new ShopOmnibusPriceService($pdo), new ShopCatalogListingEnricher($pdo)
        );
        $contactLegalWeb = new ShopContactAndLegalWebController(
            $pageService, $chatService, $d->twig, $d->psr17Factory, $viewAccessPolicy,
            $contentPluginProcessor, $sessionManager, $d->session, $configService
        );
        $shopMfa = new UserMfaDeviceService($pdo, new SqlUserRepository($pdo, 's_'), null, null, 's_');
        $ssoAssembler = SsoBootstrapAssembler::create($pdo, 's_', null, $shopMfa);
        $authDeps = [
            'newsletter' => $newsletter['newsletterService'], 'mfa' => $shopMfa, 'sso' => $ssoAssembler,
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
            viewAccessPolicy: $viewAccessPolicy, configService: $configService
        );
        return new ShopRouteDispatcher($catalogWeb, $cartWeb, $checkoutWeb, $pageWeb, $pageService, $d->psr17Factory, [
            'activeProfile' => $activeProfile, 'csrfMiddleware' => $d->csrfMiddleware,
            'newsletterRouteDispatcher' => $newsletter['routeDispatcher'],
            'customerAuthWebController' => $custAuthWeb, 'customerAccountWebController' => $custAccountWeb,
            'customerAftersalesWebController' => $custAftersalesWeb,
            'customerInquiriesWebController' => $custInquiriesWeb, 'customerTicketsWebController' => $tickets['web'],
            'customerPasswordResetWebController' => $custResetWeb, 'apiDispatcher' => $apiDispatcher,
            'seoWebController' => $seoWeb, 'menuRouter' => $menuRouter, 'redirectService' => $redirectService,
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
        ?UrlRedirectService $redirectService = null
    ): ShopCatalogWebController {
        $d = $s['d'];
        $gpsr = ShopExtendedServicesAssembler::createGpsrService($s['pdo'], $s['config']);
        $filterSvc = ShopExtendedServicesAssembler::createCatalogFilterService($s['pdo'], $s['catalog']);
        $pdpMerch = ShopExtendedServicesAssembler::createPdpMerchandisingService($s['pdo'], $s['catalog']);
        return new ShopCatalogWebController(
            $s['catalog'], $s['cart'], $d->twig, $d->psr17Factory, new ShopOmnibusPriceService($s['pdo']),
            new ShopProductReviewService($s['pdo']), $s['sessionMgr'], $d->session, $chat, $s['account'],
            $tplResolver, $seoBuilder, $filterSvc, $viewAccessPolicy, $redirectService, $gpsr, $pdpMerch, $s['pages'],
            null, new ShopCatalogListingEnricher($s['pdo'])
        );
    }

    /**
     * @param SharedDeps $s
     * @return array{0: ShopCheckoutService, 1: ShopCheckoutWebController}
     */
    private static function buildCheckoutWeb(
        array $s, ShopTaxDeterminationService $tax, ?ViewTemplateResolverService $tplResolver = null,
        ?ShopCatalogRepositoryInterface $catalogRepo = null
    ): array {
        $couponRepo = new SqlShopCouponRepository($s['pdo']);
        $discountEngine = new ShopDiscountEngineService(new ShopCouponValidationService($couponRepo), $couponRepo);
        $checkoutSvc = new ShopCheckoutService(
            $s['pdo'], $s['cart'], new ShopCrmOrderSyncService($s['pdo']), null, $tax, null,
            $discountEngine, $s['config'], $catalogRepo
        );
        $d = $s['d'];
        return [$checkoutSvc, new ShopCheckoutWebController(
            $checkoutSvc, $s['cart'], $s['catalog'], $d->twig, $d->psr17Factory, $s['sessionMgr'], $s['account'],
            $d->session, $tax, null, $discountEngine, null, $tplResolver, $s['config'], $s['newsletter'] ?? null
        )];
    }

    /**
     * @param SharedDeps $s
     * @param array<string, mixed> $auth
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
        $threadSvc = new \App\Modules\Shop\Customer\Application\Service\ShopPortalAftersalesThreadService(
            $s['pdo'], null, null, null, null, $outbox
        );
        $aftersalesWeb = new ShopCustomerAftersalesWebController(
            $returnSvc, new ShopComplaintService($s['pdo'], null, $outbox),
            new ShopReturnPdfService($returnSvc, $d->twig), $s['account'], $s['catalog'], $s['cart'],
            $d->twig, $d->psr17Factory, $s['sessionMgr'], $d->session, $threadSvc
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
        return new ShopApiRouteDispatcher(
            $d->psr17Factory,
            new ShopTaxApiController(
                $d->psr17Factory, $tax, ShopExtendedServicesAssembler::createViesValidator($s['config'])
            ),
            ShopCustomerAuthSecurityAssembler::createAuthApiController($s, $auth),
            new ShopCustomerAccountApiController($d->psr17Factory, $s['account'], $s['sessionMgr'], $d->session),
            new ShopOrderPdfApiController($d->psr17Factory, $pdf, $s['sessionMgr'], $d->session),
            new ShopProductChatApiController(
                $d->psr17Factory, $chat, $s['sessionMgr'], $d->session, customerService: $s['account']
            ),
            $d->csrfMiddleware, null,
            new ShopCatalogApiController($s['catalog'], $d->psr17Factory, $s['policy'], $s['sessionMgr'], $d->session),
            new ShopCartCheckoutApiController(
                $s['cart'], $checkout, $d->psr17Factory, $s['sessionMgr'], $d->session, configService: $s['config'],
                paymentService: new ShopShippingMatrixAndPaymentService($s['pdo'], '', null, $s['outbox'] ?? null),
                capabilityGate: !empty($s['isShopCtx']) ? StorefrontCapabilityGateService::fromPdo($s['pdo']) : null
            ),
            new ShopPagesApiController(
                $s['pages'], $d->psr17Factory, $s['policy'], $s['sessionMgr'], $d->session, $s['catalog']
            )
        );
    }

    private static function isShopContext(PDO $pdo, BootstrapRouteDispatcher $d): bool
    {
        $hint = $d->appProfile ?? (defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : '');
        return $hint === UiPreferencesContract::ALLOWED_TIERS[3]
            || (new TierPrefixResolver())->resolvePrefix() === 's_'
            || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }
    private static function seedInitialStorefrontContext(
        BootstrapRouteDispatcher $d, StorefrontMenuRouterService $menuRouter,
        StorefrontLayoutWidgetService $layoutWidgetService, StorefrontConfigService $configService,
        string $activeLang = 'pl', bool $isShopContext = false, ?PDO $pdo = null
    ): SchemaOrgAndHreflangBuilder {
        if ($d->twig !== null) {
            if ($isShopContext && $d->twig->hasExtension(TwigTranslationExtension::class)) {
                $d->twig->getExtension(TwigTranslationExtension::class)->syncLocale($activeLang);
            }
            try {
                $globals = ShopExtendedServicesAssembler::resolveStorefrontGlobals(
                    $menuRouter, $layoutWidgetService, $configService, $activeLang, $isShopContext, $pdo
                );
                foreach ($globals as $name => $value) {
                    $d->twig->addGlobal($name, $value);
                }
                if ($isShopContext) {
                    $d->twig->addGlobal(
                        'storefront_positions',
                        ShopExtendedServicesAssembler::renderStorefrontPositionsMarkup(
                            $layoutWidgetService, $activeLang
                        )
                    );
                }
            } catch (LogicException $e) {
                error_log('[ShopDispatcherFactory] Twig globals already locked: ' . $e->getMessage());
            }
        }
        return $isShopContext
            ? new SchemaOrgAndHreflangBuilder(
                $configService->seoSchemaContextUrl(), $configService->freeShippingThreshold(),
                $configService->shippingCourierPrice()
            ) : new SchemaOrgAndHreflangBuilder('');
    }
}
