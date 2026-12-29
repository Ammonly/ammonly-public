<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');
use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Cms\Application\Service\{CategoryHierarchyRouter, CmsRichMediaParser};
use App\Core\Cms\Infrastructure\Repository\SqlRichMediaIntegrationRepository;
use App\Core\Security\Sso\Application\SsoBootstrapAssembler;
use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Core\Storage\Application\Service\TierFileStorageService;
use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Template\Infrastructure\Repository\SqlViewTemplateRepository;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\{Application\Service\TierPrefixResolver, Application\Service\TierSearchIndexingPolicy};
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Core\Translation\Infrastructure\Repository\SqlLanguageRepository;
use App\Modules\Cms\Start\Settings\Application\Security\CmsCapabilityGateService;
use App\Modules\Cms\Start\Settings\Application\Service\{CmsConfigService, CmsCurrencyService};
use App\Modules\Cms\Start\Settings\Application\Service\CmsIntegrationAvailabilityService;
use App\Modules\Cms\Start\Settings\Application\Service\{CmsTokenResolver, CmsMagicByteUploadValidator};
use App\Modules\Cms\Ecommerce\Cart\Application\Service\{CmsAbandonedCartRecoveryService, CmsCartService};
use App\Modules\Cms\Ecommerce\Cart\Application\Service\{CmsCartSyncCoordinator, CmsItemPricingCascadeService};
use App\Modules\Cms\Ecommerce\Cart\Infrastructure\Repository\SqlCmsCartRepository;
use App\Modules\Cms\Ecommerce\Cart\Presentation\Web\CmsCartWebController;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\{SchemaOrgAndHreflangBuilder, CmsCatalogListingEnricher};
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\{CmsCatalogService, CmsOmnibusPriceService};
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\SmartSearchFinderService;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Repository\CmsCatalogRepositoryInterface;
use App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository\SqlCmsCatalogRepository;
use App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository\SqlCmsCatalogTranslationRepository;
use App\Modules\Cms\Ecommerce\Catalog\Presentation\Api\{CmsCatalogApiController, CmsCatalogTranslationApiController};
use App\Modules\Cms\Ecommerce\Catalog\Presentation\Web\{CmsCatalogWebController, CmsSeoWebController};
use App\Modules\Cms\Ecommerce\Inquiries\Application\Service\{CmsCustomerInquiriesService, CmsProductChatService};
use App\Modules\Cms\Ecommerce\Inquiries\Presentation\Api\CmsProductChatApiController;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\{CmsCheckoutService, CmsOrderSyncService};
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsShippingMatrixAndPaymentService;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsShippingAndPaymentMethodRepository;
use App\Modules\Cms\Ecommerce\Checkout\Presentation\Api\{CmsCartCheckoutApiController, CmsGuestCheckoutApiController};
use App\Modules\Cms\Ecommerce\Checkout\Presentation\Web\CmsCheckoutWebController;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\{CmsComplaintService, CmsCustomerAccountService};
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerRegistrationMailerService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\{CmsCustomerSessionManager, CmsOrderPdfService};
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsPortalAftersalesThreadService;
use App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\SqlCmsCustomerRepository;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Api\CmsCustomerAccountApiController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Api\{CmsCustomerAuthApiController, CmsOrderPdfApiController};
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerAccountWebController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerAftersalesWebController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerAuthWebController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerInquiriesWebController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerPasswordResetWebController;
use App\Modules\Cms\Start\Settings\Infrastructure\Adapter\CmsCatalogAdapter;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsLayoutRepository;
use App\Modules\Cms\Start\Forms\Application\Service\{CmsNewsletterCustomerPreferenceService, CmsNewsletterService};
use App\Modules\Cms\Start\Pages\Application\Service\{CmsContentPluginProcessor, CmsPageService, UrlRedirectService};
use App\Modules\Cms\Start\Pages\Infrastructure\Repository\SqlCmsPageRepository;
use App\Modules\Cms\Start\Pages\Presentation\Api\CmsPagesApiController;
use App\Modules\Cms\Start\Pages\Presentation\Web\{CmsContactAndLegalWebController, CmsPageWebController};
use App\Modules\Cms\Start\Settings\Presentation\Service\{CmsLayoutWidgetService, CmsMenuRouterService};
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsRequestContextSynchronizer;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Modules\Cms\Ecommerce\Reviews\Application\Service\CmsProductReviewService;
use App\Modules\Cms\Ecommerce\Tax\Application\Service\CmsTaxDeterminationService;
use App\Modules\Cms\Ecommerce\Tax\Presentation\Api\CmsTaxApiController;
use App\Modules\Workspace\Start\Users\Application\Service\{PasswordResetServiceInterface, UserMfaDeviceService};
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceServiceInterface;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use LogicException;
use PDO;
use Yiisoft\Translator\TranslatorInterface;

/**
 * @phpstan-type SharedDeps array{
 *     pdo: PDO, d: BootstrapRouteDispatcher, catalog: CmsCatalogService, cart: CmsCartService,
 *     sessionMgr: CmsCustomerSessionManager, account: CmsCustomerAccountService,
 *     config: CmsConfigService, newsletter?: ?CmsNewsletterService, pages: CmsPageService,
 *     policy: CmsViewAccessPolicy, outbox?: ?CmsSyncOutboxService, isShopCtx?: bool,
 *     hierarchyRouter?: CategoryHierarchyRouter
 * }
 * @phpstan-type AuthDeps array{
 *     newsletter?: ?CmsNewsletterService, newsletterPrefs?: ?CmsNewsletterCustomerPreferenceService,
 *     mfa?: ?UserMfaDeviceServiceInterface, sso?: ?SsoBootstrapAssembler, translator?: ?TranslatorInterface,
 *     regMailer?: ?CmsCustomerRegistrationMailerService, passwordReset?: ?PasswordResetServiceInterface
 * }
 */
final readonly class CmsDispatcherFactory
{
    public static function create(BootstrapRouteDispatcher $d): CmsRouteDispatcher
    {
        $shopPrefix = CmsTierContext::prefix();
        $pdo = $d->centralEngineApiController->getCrudService()->getPersistenceManager()->getPdo();
        if ($d->twig === null) {
            throw new LogicException('TwigEnvironment is required to instantiate CmsRouteDispatcher.');
        }
        $catalogRepo = new SqlCmsCatalogRepository($pdo);
        $catalogService = new CmsCatalogService($catalogRepo, new SqlCmsCatalogTranslationRepository($pdo));
        $cartRepo = new SqlCmsCartRepository($pdo);
        $outboxService = new CmsSyncOutboxService(null, $pdo);
        $cartService = new CmsCartService(
            $cartRepo, $catalogRepo, null, new CmsCartSyncCoordinator($pdo, $outboxService),
            new CmsItemPricingCascadeService($pdo)
        );
        $pageService = new CmsPageService(new SqlCmsPageRepository($pdo));
        $customerRepo = new SqlCmsCustomerRepository($pdo);
        $sessionManager = CmsVaultAssembler::createSessionManager($pdo);
        $layoutRepo = new SqlCmsLayoutRepository($pdo);
        $configService = new CmsConfigService(
            $layoutRepo, [], new SqlCmsShippingAndPaymentMethodRepository($pdo)
        );
        $authSec = CmsCustomerAuthSecurityAssembler::create($pdo)[0];
        $accountService = new CmsCustomerAccountService($customerRepo, $configService, $outboxService, $authSec);
        $pdfService = new CmsOrderPdfService($customerRepo, $d->twig, null, [], $configService);
        $isShopCtx = self::isShopContext($pdo, $d);
        $taxService = CmsExtendedServicesAssembler::createTaxService($pdo, $configService, $isShopCtx);
        $templateResolver = new ViewTemplateResolverService(new SqlViewTemplateRepository($pdo, $shopPrefix));
        $viewAccessPolicy = new CmsViewAccessPolicy();
        $translator = CmsPluginBlockRegistrar::resolveTranslator($d->twig);
        $baseServices = [
            'catalog' => $catalogService, 'cart' => $cartService, 'account' => $accountService,
            'sessionManager' => $sessionManager, 'config' => $configService, 'pages' => $pageService,
        ];
        $newsletter = CmsNewsletterAssembler::create($pdo, $d, $baseServices, $translator, $outboxService, $isShopCtx);
        $languageRepo = new SqlLanguageRepository($pdo, CmsTierContext::prefix());
        [$regMailer, $passwordReset] = $isShopCtx
            ? CmsCustomerAuthSecurityAssembler::createMailAndPasswordResetServices($pdo, $configService, $translator)
            : [null, null];
        $chatService = CmsChatAssembler::createChatService($pdo, $customerRepo, $regMailer);
        $inquiriesService = new CmsCustomerInquiriesService(
            $pdo, $outboxService, null, null, new OnDemandVaultReadService($pdo), $d->session
        );
        $langs = $isShopCtx ? array_values(array_map('strval', array_keys($languageRepo->getActiveLanguages()))) : [];
        $activeLang = $isShopCtx
            ? CmsThemeModeResolver::resolveLanguageCode(null, $configService->defaultLocale(), $langs)
            : 'en';
        $menuRouter = new CmsMenuRouterService($pdo, $viewAccessPolicy);
        $cmsCatalogAdapter = new CmsCatalogAdapter($catalogService, $pageService, $viewAccessPolicy);
        $hierarchyRouter = new CategoryHierarchyRouter($menuRouter, $cmsCatalogAdapter, '/cms');
        $layoutWidgetService = new CmsLayoutWidgetService(
            $layoutRepo, $catalogService, $pageService, $viewAccessPolicy,
            $shopPrefix . 'core_layout_widgets', null, $configService, $d->twig, $translator, $hierarchyRouter
        );
        $customWidgets = CmsPluginBlockRegistrar::buildAndRegister(
            $d->twig, $configService, $catalogService, $pageService, $translator, $newsletter['powService'], $pdo
        );
        $hasPosExt = $d->twig->hasExtension(\App\Core\Layout\Presentation\Twig\TwigPositionExtension::class);
        $richMediaParser = new CmsRichMediaParser(new SqlRichMediaIntegrationRepository($pdo, $shopPrefix));
        $redirectService = new UrlRedirectService($pdo);
        $indexingPolicy = new TierSearchIndexingPolicy($pdo);
        $seoBuilder = CmsPluginBlockRegistrar::seedInitialStorefrontContext(
            $d->twig, $menuRouter, $layoutWidgetService, $configService, $activeLang, $isShopCtx, $pdo
        );
        $privacy = CmsPrivacyAssembler::create(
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
        $contentPluginProcessor = CmsExtendedServicesAssembler::createContentPluginProcessor(
            $shared, $customWidgets, $layoutWidgetService, $richMediaParser, $activeLang
        );
        $tickets = CmsExtendedServicesAssembler::createTicketsBundle($shared);
        $contextSynchronizer = new CmsRequestContextSynchronizer(
            $d->twig, $menuRouter, $hasPosExt ? null : $layoutWidgetService, $sessionManager, $d->session,
            $configService, $translator, $languageRepo, $privacy['privacyService'], $inquiriesService,
            $templateResolver, null, null, $tickets['service'], new CmsCurrencyService($pdo, $configService),
            $hierarchyRouter, $indexingPolicy
        );
        $catalogWeb = self::buildCatalogWeb(
            $shared, $chatService, $templateResolver, $seoBuilder, $viewAccessPolicy, $redirectService, $hierarchyRouter
        );
        $cartWeb = new CmsCartWebController(
            $cartService, $catalogService, $d->twig, $d->psr17Factory, null,
            new CmsAbandonedCartRecoveryService($pdo, $cartRepo), $sessionManager, $d->session, $accountService,
            $templateResolver, null, CmsExtendedServicesAssembler::createCartExtendedService($pdo, $cartService)
        );
        [$checkoutSvc, $checkoutWeb] = self::buildCheckoutWeb(
            $shared, $taxService, $templateResolver, $catalogRepo, $regMailer
        );
        $pageWeb = new CmsPageWebController(
            $pageService, $catalogService, $cartService, $d->twig, $d->psr17Factory, $sessionManager, $d->session,
            $accountService, $templateResolver, $viewAccessPolicy, $contentPluginProcessor,
            new SmartSearchFinderService($pdo, $viewAccessPolicy), $seoBuilder,
            CmsExtendedServicesAssembler::createCatalogFilterService($pdo, $catalogService),
            new CmsOmnibusPriceService($pdo), new CmsCatalogListingEnricher($pdo), $hierarchyRouter
        );
        $contactLegalWeb = new CmsContactAndLegalWebController(
            $pageService, $chatService, $d->twig, $d->psr17Factory, $viewAccessPolicy, $contentPluginProcessor,
            $sessionManager, $d->session, $configService, catalogService: $catalogService,
            residencyPolicy: new TierResidencyPolicy($pdo),
            powChallengeService: $newsletter['powService'], enforcePow: $newsletter['powService'] !== null
        );
        $shopMfa = new UserMfaDeviceService($pdo, new SqlUserRepository($pdo, $shopPrefix), null, null, $shopPrefix);
        $authDeps = [
            'newsletter' => $newsletter['newsletterService'], 'mfa' => $shopMfa,
            'sso' => SsoBootstrapAssembler::create($pdo, CmsTierContext::prefix(), null, $shopMfa),
            'newsletterPrefs' => $newsletter['customerPreferenceService'], 'regMailer' => $regMailer,
            'passwordReset' => $passwordReset, 'translator' => $translator,
        ];
        $custAuthArgs = $authDeps + ['inquiries' => $inquiriesService, 'templateResolver' => $templateResolver];
        [$custAuthWeb, $custAccountWeb, $custAftersalesWeb, $custResetWeb, $custInquiriesWeb] = self::buildCustomerWeb(
            $shared, $pdfService, $custAuthArgs
        );
        $wishlist = CmsWishlistAssembler::create($shared);
        $apiDispatcher = self::buildApiDispatcher(
            $shared, $taxService, $pdfService, $chatService, $checkoutSvc, $authDeps
        )->withNewsletterApiController($newsletter['apiController'])
            ->withLeadApiController($newsletter['leadApiController'])
            ->withCmsFormApiController($newsletter['cmsFormApiController'] ?? null)
            ->withTicketsApiController($tickets['api'])->withWishlistApiController($wishlist['api']);
        $activeProfile = defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : '';
        $seoWeb = self::buildSeoWebController($shared, $activeProfile, $translator, $indexingPolicy, $richMediaParser);
        $odGuard = CmsVaultAssembler::createInterceptor(
            $pdo, $d, $d->twig, $sessionManager, $newsletter['powService']
        );
        $emailVerWeb = CmsCustomerAuthSecurityAssembler::createEmailVerificationWebController($shared, $authDeps);
        return new CmsRouteDispatcher($catalogWeb, $cartWeb, $checkoutWeb, $pageWeb, $pageService, $d->psr17Factory, [
            'activeProfile' => $activeProfile, 'csrfMiddleware' => $d->csrfMiddleware,
            'newsletterRouteDispatcher' => $newsletter['routeDispatcher'], 'customerAuthWebController' => $custAuthWeb,
            'customerAccountWebController' => $custAccountWeb, 'customerAftersalesWebController' => $custAftersalesWeb,
            'customerInquiriesWebController' => $custInquiriesWeb, 'customerTicketsWebController' => $tickets['web'],
            'customerPasswordResetWebController' => $custResetWeb, 'apiDispatcher' => $apiDispatcher,
            'customerEmailVerificationWebController' => $emailVerWeb, 'seoWebController' => $seoWeb,
            'menuRouter' => $menuRouter, 'hierarchyRouter' => $hierarchyRouter,
            'cmsCatalogProvider' => $cmsCatalogAdapter, 'catalogService' => $catalogService,
            'redirectService' => $redirectService, 'contextSynchronizer' => $contextSynchronizer,
            'contactAndLegalController' => $contactLegalWeb, 'privacyRouteDispatcher' => $privacy['routeDispatcher'],
            'customerPrivacyWebController' => $privacy['customerController'],
            'wishlistWebController' => $wishlist['web'],
            'extendedRouteDispatcher' => CmsExtendedServicesAssembler::createExtendedDispatcher($shared),
            'onDemandInterceptor' => $odGuard,
        ]);
    }

    /** @param SharedDeps $s */
    private static function buildSeoWebController(
        array $s, string $activeProfile, ?TranslatorInterface $translator,
        TierSearchIndexingPolicy $indexingPolicy, CmsRichMediaParser $richMediaParser
    ): CmsSeoWebController {
        return new CmsSeoWebController(
            $s['catalog'], $s['pages'], $s['d']->psr17Factory, $activeProfile,
            viewAccessPolicy: $s['policy'], configService: $s['config'], translator: $translator,
            integrations: CmsIntegrationAvailabilityService::fromPdo($s['pdo']),
            indexingPolicy: $indexingPolicy, hierarchyRouter: $s['hierarchyRouter'] ?? null,
            richMediaParser: $richMediaParser
        );
    }

    /** @param SharedDeps $s */
    private static function buildCatalogWeb(
        array $s, CmsProductChatService $chat, ViewTemplateResolverService $tplResolver,
        ?SchemaOrgAndHreflangBuilder $seoBuilder = null, ?CmsViewAccessPolicy $viewAccessPolicy = null,
        ?UrlRedirectService $redirectService = null, ?CategoryHierarchyRouter $hierarchyRouter = null,
    ): CmsCatalogWebController {
        $d = $s['d'];
        $gpsr = CmsExtendedServicesAssembler::createGpsrService($s['pdo'], $s['config']);
        return new CmsCatalogWebController(
            $s['catalog'], $s['cart'], $d->twig, $d->psr17Factory, new CmsOmnibusPriceService($s['pdo']),
            new CmsProductReviewService($s['pdo'], null, $s['outbox'] ?? null), $s['sessionMgr'], $d->session,
            $chat, $s['account'], $tplResolver,
            $seoBuilder, CmsExtendedServicesAssembler::createCatalogFilterService($s['pdo'], $s['catalog']),
            $viewAccessPolicy, $redirectService, $gpsr,
            CmsExtendedServicesAssembler::createPdpMerchandisingService($s['pdo'], $s['catalog']), $s['pages'],
            null, new CmsCatalogListingEnricher($s['pdo']), $hierarchyRouter
        );
    }

    /** @param SharedDeps $s @return array{0: CmsCheckoutService, 1: CmsCheckoutWebController} */
    private static function buildCheckoutWeb(
        array $s, CmsTaxDeterminationService $tax, ?ViewTemplateResolverService $tplResolver = null,
        ?CmsCatalogRepositoryInterface $catalogRepo = null,
        ?CmsCustomerRegistrationMailerService $regMailer = null
    ): array {
        $checkoutSvc = new CmsCheckoutService(
            $s['pdo'], $s['cart'], new CmsOrderSyncService($s['pdo'], $s['outbox'] ?? null), null, $tax, null,
            $s['config'], $catalogRepo
        );
        $d = $s['d'];
        $gate = !empty($s['isShopCtx']) ? CmsCapabilityGateService::fromPdo($s['pdo']) : null;
        return [$checkoutSvc, new CmsCheckoutWebController(
            $checkoutSvc, $s['cart'], $s['catalog'], $d->twig, $d->psr17Factory, $s['sessionMgr'], $s['account'],
            $d->session, $tax, null, null, $tplResolver, $s['config'], $s['newsletter'] ?? null,
            $regMailer, $gate
        )];
    }

    /** @param SharedDeps $s @param array<string, mixed> $auth */
    private static function buildCustomerWeb(array $s, CmsOrderPdfService $pdf, array $auth = []): array
    {
        $d = $s['d'];
        $authWeb = CmsCustomerAuthSecurityAssembler::createAuthWebController($s, $auth);
        $resetWeb = isset($auth['passwordReset']) ? new CmsCustomerPasswordResetWebController(
            $auth['passwordReset'], $s['catalog'], $s['cart'], $d->twig, $d->psr17Factory,
            $s['sessionMgr'], $d->session, translator: $auth['translator'] ?? null, customerService: $s['account']
        ) : null;
        $gate = !empty($s['isShopCtx']) ? CmsCapabilityGateService::fromPdo($s['pdo']) : null;
        $tplRes = ($auth['templateResolver'] ?? null) instanceof ViewTemplateResolverService
            ? $auth['templateResolver'] : null;
        $accountWeb = new CmsCustomerAccountWebController(
            $s['account'], $pdf, $s['catalog'], $s['cart'], $d->twig, $d->psr17Factory,
            $s['sessionMgr'], $d->session, newsletterPrefService: $auth['newsletterPrefs'] ?? null,
            ksefService: CmsExtendedServicesAssembler::createKsefService($s['pdo'], $s['config']),
            configService: $s['config'], capabilityGate: $gate, templateResolver: $tplRes
        );
        $outbox = $s['outbox'] ?? null;
        $uploads = new CmsMagicByteUploadValidator(new TierFileStorageService($s['pdo']));
        $aftersalesWeb = new CmsCustomerAftersalesWebController(
            new CmsComplaintService($s['pdo'], null, $outbox),
            $s['account'], $s['catalog'], $s['cart'],
            $d->twig, $d->psr17Factory, $s['sessionMgr'], $d->session,
            new CmsPortalAftersalesThreadService($s['pdo'], $uploads, null, null, null, $outbox), $gate
        );
        $inquiriesWeb = ($auth['inquiries'] ?? null) instanceof CmsCustomerInquiriesService
            ? new CmsCustomerInquiriesWebController(
                $auth['inquiries'], $s['account'], $s['catalog'], $s['cart'],
                $d->twig, $d->psr17Factory, $s['sessionMgr'], $d->session, capabilityGate: $gate
            ) : null;
        return [$authWeb, $accountWeb, $aftersalesWeb, $resetWeb, $inquiriesWeb];
    }

    /** @param SharedDeps $s @param AuthDeps $auth */
    private static function buildApiDispatcher(
        array $s, CmsTaxDeterminationService $tax, CmsOrderPdfService $pdf,
        CmsProductChatService $chat, CmsCheckoutService $checkout, array $auth = []
    ): CmsApiRouteDispatcher {
        $d = $s['d'];
        $taxCtrl = new CmsTaxApiController(
            $d->psr17Factory, $tax, CmsExtendedServicesAssembler::createViesValidator($s['pdo'])
        );
        $chatCtrl = new CmsProductChatApiController(
            $d->psr17Factory, $chat, $s['sessionMgr'], $d->session, customerService: $s['account'],
            catalogService: $s['catalog'], viewAccessPolicy: $s['policy'],
            residencyPolicy: new \App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy($s['pdo'])
        );
        $gate = !empty($s['isShopCtx']) ? CmsCapabilityGateService::fromPdo($s['pdo']) : null;
        $checkoutCtrl = new CmsCartCheckoutApiController(
            $s['cart'], $checkout, $d->psr17Factory, $s['sessionMgr'], $d->session, configService: $s['config'],
            paymentService: new CmsShippingMatrixAndPaymentService($s['pdo'], '', null, $s['outbox'] ?? null),
            capabilityGate: $gate, customerService: $s['account']
        );
        $guestCheckoutCtrl = new CmsGuestCheckoutApiController(
            $s['cart'], $checkout, $d->psr17Factory, configService: $s['config'], capabilityGate: $gate
        );
        $ctxFactory = isset(get_object_vars($d)['contextFactory']) ? $d->contextFactory : null;
        $transCtrl = $s['catalog']->translations() !== null ? new CmsCatalogTranslationApiController(
            $s['catalog']->translations(), $d->psr17Factory, $d->resolvePermissionGuard(), $ctxFactory
        ) : null;
        return (new CmsApiRouteDispatcher(
            $d->psr17Factory, $taxCtrl, CmsCustomerAuthSecurityAssembler::createAuthApiController($s, $auth),
            new CmsCustomerAccountApiController(
                $d->psr17Factory, $s['account'], $s['sessionMgr'], $d->session, capabilityGate: $gate
            ),
            new CmsOrderPdfApiController($d->psr17Factory, $pdf, $s['sessionMgr'], $d->session, $s['account'], $gate),
            $chatCtrl, $d->csrfMiddleware, null,
            new CmsCatalogApiController($s['catalog'], $d->psr17Factory, $s['policy'], $s['sessionMgr'], $d->session),
            $checkoutCtrl,
            new CmsPagesApiController(
                $s['pages'], $d->psr17Factory, $s['policy'], $s['sessionMgr'], $d->session, $s['catalog']
            )
        ))->withCatalogTranslationApiController($transCtrl)->withGuestCheckoutApiController($guestCheckoutCtrl);
    }

    private static function isShopContext(PDO $pdo, BootstrapRouteDispatcher $d): bool
    {
        $hint = $d->appProfile ?? (defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : '');
        $activeTier = AppTier::tryFromProfile(trim((string) $hint)) ?? (new TierPrefixResolver())->resolveTier();

        return CmsTierContext::isCmsCapable($activeTier) || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }
}
