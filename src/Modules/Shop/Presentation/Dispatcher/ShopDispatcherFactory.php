<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Cms\Application\Service\{CategoryHierarchyRouter, CmsRichMediaParser};
use App\Core\Cms\Infrastructure\Repository\SqlRichMediaIntegrationRepository;
use App\Core\Security\Sso\Application\SsoBootstrapAssembler;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Storage\Application\Service\TierFileStorageService;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Template\Infrastructure\Repository\SqlViewTemplateRepository;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\{Application\Service\TierPrefixResolver, Application\Service\TierSearchIndexingPolicy};
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Translation\Infrastructure\Repository\SqlLanguageRepository;
use App\Modules\Shop\Application\Security\StorefrontCapabilityGateService;
use App\Modules\Shop\Application\Service\{
    StorefrontConfigService, StorefrontCurrencyService, StorefrontIntegrationAvailabilityService,
    StorefrontTokenResolver
};
use App\Modules\Shop\Cart\Application\Service\{
    ShopAbandonedCartRecoveryService, ShopCartService, ShopCartSyncCoordinator, ShopItemPricingCascadeService
};
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopCartRepository;
use App\Modules\Shop\Cart\Presentation\Web\ShopCartWebController;
use App\Modules\Shop\Catalog\Application\Service\{
    SchemaOrgAndHreflangBuilder, ShopCatalogListingEnricher, ShopCatalogService, ShopOmnibusPriceService,
    SmartSearchFinderService
};
use App\Modules\Shop\Catalog\Domain\Repository\ShopCatalogRepositoryInterface;
use App\Modules\Shop\Catalog\Infrastructure\Repository\{SqlShopCatalogRepository, SqlShopCatalogTranslationRepository};
use App\Modules\Shop\Catalog\Presentation\Api\{ShopCatalogApiController, ShopCatalogTranslationApiController};
use App\Modules\Shop\Catalog\Presentation\Web\{ShopCatalogWebController, ShopSeoWebController};
use App\Modules\Shop\Chat\Application\Service\{ShopCustomerInquiriesService, ShopProductChatService};
use App\Modules\Shop\Chat\Presentation\Api\ShopProductChatApiController;
use App\Modules\Shop\Checkout\Application\Service\{
    ShopCheckoutService, ShopCrmOrderSyncService, ShopShippingMatrixAndPaymentService
};
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use App\Modules\Shop\Checkout\Presentation\Api\{ShopCartCheckoutApiController, ShopGuestCheckoutApiController};
use App\Modules\Shop\Checkout\Presentation\Web\ShopCheckoutWebController;
use App\Modules\Shop\Customer\Application\Service\{
    ShopComplaintService, ShopCustomerAccountService, ShopCustomerRegistrationMailerService,
    ShopCustomerSessionManager, ShopOrderPdfService, ShopPortalAftersalesThreadService
};
use App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopCustomerRepository;
use App\Modules\Shop\Customer\Presentation\Api\{
    ShopCustomerAccountApiController, ShopCustomerAuthApiController, ShopOrderPdfApiController
};
use App\Modules\Shop\Customer\Presentation\Web\{
    ShopCustomerAccountWebController, ShopCustomerAftersalesWebController, ShopCustomerAuthWebController,
    ShopCustomerInquiriesWebController, ShopCustomerPasswordResetWebController
};
use App\Modules\Shop\Infrastructure\Adapter\ShopCmsCatalogAdapter;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use App\Modules\Shop\Newsletter\Application\Service\{ShopNewsletterCustomerPreferenceService, ShopNewsletterService};
use App\Modules\Shop\Pages\Application\Service\{CmsContentPluginProcessor, ShopPageService, UrlRedirectService};
use App\Modules\Shop\Pages\Infrastructure\Repository\SqlShopPageRepository;
use App\Modules\Shop\Pages\Presentation\Api\ShopPagesApiController;
use App\Modules\Shop\Pages\Presentation\Web\{ShopContactAndLegalWebController, ShopPageWebController};
use App\Modules\Shop\Presentation\Service\{
    StorefrontLayoutWidgetService, StorefrontMenuRouterService, StorefrontRequestContextSynchronizer,
    StorefrontThemeModeResolver
};
use App\Modules\Shop\Reviews\Application\Service\ShopProductReviewService;
use App\Modules\Shop\Shared\Application\Service\ShopMagicByteUploadValidator;
use App\Modules\Shop\Tax\Application\Service\ShopTaxDeterminationService;
use App\Modules\Shop\Tax\Presentation\Api\ShopTaxApiController;
use App\Modules\User\Application\Service\{
    PasswordResetServiceInterface, UserMfaDeviceService, UserMfaDeviceServiceInterface
};
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use LogicException;
use PDO;
use Yiisoft\Translator\TranslatorInterface;

/**
 * @phpstan-type SharedDeps array{
 *     pdo: PDO, d: BootstrapRouteDispatcher, catalog: ShopCatalogService, cart: ShopCartService,
 *     sessionMgr: ShopCustomerSessionManager, account: ShopCustomerAccountService,
 *     config: StorefrontConfigService, newsletter?: ?ShopNewsletterService, pages: ShopPageService,
 *     policy: StorefrontViewAccessPolicy, outbox?: ?ShopSyncOutboxService, isShopCtx?: bool,
 *     hierarchyRouter?: CategoryHierarchyRouter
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
        $shopPrefix = AppTier::shop()->prefix();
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
        $sessionManager = ShopVaultAssembler::createSessionManager($pdo);
        $layoutRepo = new SqlStorefrontLayoutRepository($pdo);
        $configService = new StorefrontConfigService(
            $layoutRepo, [], new SqlShopShippingAndPaymentMethodRepository($pdo)
        );
        $authSec = ShopCustomerAuthSecurityAssembler::create($pdo)[0];
        $accountService = new ShopCustomerAccountService($customerRepo, $configService, $outboxService, $authSec);
        $pdfService = new ShopOrderPdfService($customerRepo, $d->twig, null, [], $configService);
        $isShopCtx = self::isShopContext($pdo, $d);
        $taxService = ShopExtendedServicesAssembler::createTaxService($pdo, $configService, $isShopCtx);
        $templateResolver = new ViewTemplateResolverService(new SqlViewTemplateRepository($pdo, $shopPrefix));
        $viewAccessPolicy = new StorefrontViewAccessPolicy();
        $translator = ShopPluginBlockRegistrar::resolveTranslator($d->twig);
        $baseServices = [
            'catalog' => $catalogService, 'cart' => $cartService, 'account' => $accountService,
            'sessionManager' => $sessionManager, 'config' => $configService, 'pages' => $pageService,
        ];
        $newsletter = ShopNewsletterAssembler::create($pdo, $d, $baseServices, $translator, $outboxService, $isShopCtx);
        $languageRepo = new SqlLanguageRepository($pdo, AppTier::shop()->prefix());
        [$regMailer, $passwordReset] = $isShopCtx
            ? ShopCustomerAuthSecurityAssembler::createMailAndPasswordResetServices($pdo, $configService, $translator)
            : [null, null];
        $chatService = ShopChatAssembler::createChatService($pdo, $customerRepo, $regMailer);
        $inquiriesService = new ShopCustomerInquiriesService(
            $pdo, $outboxService, null, null, new OnDemandVaultReadService($pdo), $d->session
        );
        $langs = $isShopCtx ? array_values(array_map('strval', array_keys($languageRepo->getActiveLanguages()))) : [];
        $activeLang = $isShopCtx
            ? StorefrontThemeModeResolver::resolveLanguageCode(null, $configService->defaultLocale(), $langs)
            : 'en';
        $menuRouter = new StorefrontMenuRouterService($pdo, $viewAccessPolicy);
        $cmsCatalogAdapter = new ShopCmsCatalogAdapter($catalogService, $pageService, $viewAccessPolicy);
        $hierarchyRouter = new CategoryHierarchyRouter($menuRouter, $cmsCatalogAdapter, '/shop');
        $layoutWidgetService = new StorefrontLayoutWidgetService(
            $layoutRepo, $catalogService, $pageService, $viewAccessPolicy,
            AppTier::shop()->coreTable('layout_widgets'), null, $configService, $d->twig, $translator, $hierarchyRouter
        );
        $customWidgets = ShopPluginBlockRegistrar::buildAndRegister(
            $d->twig, $configService, $catalogService, $pageService, $translator, $newsletter['powService'], $pdo
        );
        $hasPosExt = $d->twig->hasExtension(\App\Core\Layout\Presentation\Twig\TwigPositionExtension::class);
        $richMediaParser = new CmsRichMediaParser(new SqlRichMediaIntegrationRepository($pdo, $shopPrefix));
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
        $contentPluginProcessor = ShopExtendedServicesAssembler::createContentPluginProcessor(
            $shared, $customWidgets, $layoutWidgetService, $richMediaParser, $activeLang
        );
        $tickets = ShopExtendedServicesAssembler::createTicketsBundle($shared);
        $contextSynchronizer = new StorefrontRequestContextSynchronizer(
            $d->twig, $menuRouter, $hasPosExt ? null : $layoutWidgetService, $sessionManager, $d->session,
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
        [$checkoutSvc, $checkoutWeb] = self::buildCheckoutWeb(
            $shared, $taxService, $templateResolver, $catalogRepo, $regMailer
        );
        $pageWeb = new ShopPageWebController(
            $pageService, $catalogService, $cartService, $d->twig, $d->psr17Factory, $sessionManager, $d->session,
            $accountService, $templateResolver, $viewAccessPolicy, $contentPluginProcessor,
            new SmartSearchFinderService($pdo, $viewAccessPolicy), $seoBuilder,
            ShopExtendedServicesAssembler::createCatalogFilterService($pdo, $catalogService),
            new ShopOmnibusPriceService($pdo), new ShopCatalogListingEnricher($pdo), $hierarchyRouter
        );
        $contactLegalWeb = new ShopContactAndLegalWebController(
            $pageService, $chatService, $d->twig, $d->psr17Factory, $viewAccessPolicy, $contentPluginProcessor,
            $sessionManager, $d->session, $configService, catalogService: $catalogService,
            residencyPolicy: new TierResidencyPolicy($pdo),
            powChallengeService: $newsletter['powService'], enforcePow: $newsletter['powService'] !== null
        );
        $shopMfa = new UserMfaDeviceService($pdo, new SqlUserRepository($pdo, $shopPrefix), null, null, $shopPrefix);
        $authDeps = [
            'newsletter' => $newsletter['newsletterService'], 'mfa' => $shopMfa,
            'sso' => SsoBootstrapAssembler::create($pdo, AppTier::shop()->prefix(), null, $shopMfa),
            'newsletterPrefs' => $newsletter['customerPreferenceService'], 'regMailer' => $regMailer,
            'passwordReset' => $passwordReset, 'translator' => $translator,
        ];
        $custAuthArgs = $authDeps + ['inquiries' => $inquiriesService, 'templateResolver' => $templateResolver];
        [$custAuthWeb, $custAccountWeb, $custAftersalesWeb, $custResetWeb, $custInquiriesWeb] = self::buildCustomerWeb(
            $shared, $pdfService, $custAuthArgs
        );
        $wishlist = ShopWishlistAssembler::create($shared);
        $apiDispatcher = self::buildApiDispatcher(
            $shared, $taxService, $pdfService, $chatService, $checkoutSvc, $authDeps
        )->withNewsletterApiController($newsletter['apiController'])
            ->withLeadApiController($newsletter['leadApiController'])
            ->withCmsFormApiController($newsletter['cmsFormApiController'] ?? null)
            ->withTicketsApiController($tickets['api'])->withWishlistApiController($wishlist['api']);
        $activeProfile = defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : '';
        $seoWeb = self::buildSeoWebController($shared, $activeProfile, $translator, $indexingPolicy, $richMediaParser);
        $odGuard = ShopVaultAssembler::createInterceptor(
            $pdo, $d, $d->twig, $sessionManager, $newsletter['powService']
        );
        $emailVerWeb = ShopCustomerAuthSecurityAssembler::createEmailVerificationWebController($shared, $authDeps);
        return new ShopRouteDispatcher($catalogWeb, $cartWeb, $checkoutWeb, $pageWeb, $pageService, $d->psr17Factory, [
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
            'extendedRouteDispatcher' => ShopExtendedServicesAssembler::createExtendedDispatcher($shared),
            'onDemandInterceptor' => $odGuard,
        ]);
    }

    /** @param SharedDeps $s */
    private static function buildSeoWebController(
        array $s, string $activeProfile, ?TranslatorInterface $translator,
        TierSearchIndexingPolicy $indexingPolicy, CmsRichMediaParser $richMediaParser
    ): ShopSeoWebController {
        return new ShopSeoWebController(
            $s['catalog'], $s['pages'], $s['d']->psr17Factory, $activeProfile,
            viewAccessPolicy: $s['policy'], configService: $s['config'], translator: $translator,
            integrations: StorefrontIntegrationAvailabilityService::fromPdo($s['pdo']),
            indexingPolicy: $indexingPolicy, hierarchyRouter: $s['hierarchyRouter'] ?? null,
            richMediaParser: $richMediaParser
        );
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
            new ShopProductReviewService($s['pdo'], null, $s['outbox'] ?? null), $s['sessionMgr'], $d->session,
            $chat, $s['account'], $tplResolver,
            $seoBuilder, ShopExtendedServicesAssembler::createCatalogFilterService($s['pdo'], $s['catalog']),
            $viewAccessPolicy, $redirectService, $gpsr,
            ShopExtendedServicesAssembler::createPdpMerchandisingService($s['pdo'], $s['catalog']), $s['pages'],
            null, new ShopCatalogListingEnricher($s['pdo']), $hierarchyRouter
        );
    }

    /** @param SharedDeps $s @return array{0: ShopCheckoutService, 1: ShopCheckoutWebController} */
    private static function buildCheckoutWeb(
        array $s, ShopTaxDeterminationService $tax, ?ViewTemplateResolverService $tplResolver = null,
        ?ShopCatalogRepositoryInterface $catalogRepo = null,
        ?ShopCustomerRegistrationMailerService $regMailer = null
    ): array {
        $checkoutSvc = new ShopCheckoutService(
            $s['pdo'], $s['cart'], new ShopCrmOrderSyncService($s['pdo'], $s['outbox'] ?? null), null, $tax, null,
            $s['config'], $catalogRepo
        );
        $d = $s['d'];
        $gate = !empty($s['isShopCtx']) ? StorefrontCapabilityGateService::fromPdo($s['pdo']) : null;
        return [$checkoutSvc, new ShopCheckoutWebController(
            $checkoutSvc, $s['cart'], $s['catalog'], $d->twig, $d->psr17Factory, $s['sessionMgr'], $s['account'],
            $d->session, $tax, null, null, $tplResolver, $s['config'], $s['newsletter'] ?? null,
            $regMailer, $gate
        )];
    }

    /** @param SharedDeps $s @param array<string, mixed> $auth */
    private static function buildCustomerWeb(array $s, ShopOrderPdfService $pdf, array $auth = []): array
    {
        $d = $s['d'];
        $authWeb = ShopCustomerAuthSecurityAssembler::createAuthWebController($s, $auth);
        $resetWeb = isset($auth['passwordReset']) ? new ShopCustomerPasswordResetWebController(
            $auth['passwordReset'], $s['catalog'], $s['cart'], $d->twig, $d->psr17Factory,
            $s['sessionMgr'], $d->session, translator: $auth['translator'] ?? null, customerService: $s['account']
        ) : null;
        $gate = !empty($s['isShopCtx']) ? StorefrontCapabilityGateService::fromPdo($s['pdo']) : null;
        $tplRes = ($auth['templateResolver'] ?? null) instanceof ViewTemplateResolverService
            ? $auth['templateResolver'] : null;
        $accountWeb = new ShopCustomerAccountWebController(
            $s['account'], $pdf, $s['catalog'], $s['cart'], $d->twig, $d->psr17Factory,
            $s['sessionMgr'], $d->session, newsletterPrefService: $auth['newsletterPrefs'] ?? null,
            ksefService: ShopExtendedServicesAssembler::createKsefService($s['pdo'], $s['config']),
            configService: $s['config'], capabilityGate: $gate, templateResolver: $tplRes
        );
        $outbox = $s['outbox'] ?? null;
        $uploads = new ShopMagicByteUploadValidator(new TierFileStorageService($s['pdo']));
        $aftersalesWeb = new ShopCustomerAftersalesWebController(
            new ShopComplaintService($s['pdo'], null, $outbox),
            $s['account'], $s['catalog'], $s['cart'],
            $d->twig, $d->psr17Factory, $s['sessionMgr'], $d->session,
            new ShopPortalAftersalesThreadService($s['pdo'], $uploads, null, null, null, $outbox), $gate
        );
        $inquiriesWeb = ($auth['inquiries'] ?? null) instanceof ShopCustomerInquiriesService
            ? new ShopCustomerInquiriesWebController(
                $auth['inquiries'], $s['account'], $s['catalog'], $s['cart'],
                $d->twig, $d->psr17Factory, $s['sessionMgr'], $d->session, capabilityGate: $gate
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
            $d->psr17Factory, $chat, $s['sessionMgr'], $d->session, customerService: $s['account'],
            catalogService: $s['catalog'], viewAccessPolicy: $s['policy'],
            residencyPolicy: new \App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy($s['pdo'])
        );
        $gate = !empty($s['isShopCtx']) ? StorefrontCapabilityGateService::fromPdo($s['pdo']) : null;
        $checkoutCtrl = new ShopCartCheckoutApiController(
            $s['cart'], $checkout, $d->psr17Factory, $s['sessionMgr'], $d->session, configService: $s['config'],
            paymentService: new ShopShippingMatrixAndPaymentService($s['pdo'], '', null, $s['outbox'] ?? null),
            capabilityGate: $gate, customerService: $s['account']
        );
        $guestCheckoutCtrl = new ShopGuestCheckoutApiController(
            $s['cart'], $checkout, $d->psr17Factory, configService: $s['config'], capabilityGate: $gate
        );
        $ctxFactory = isset(get_object_vars($d)['contextFactory']) ? $d->contextFactory : null;
        $transCtrl = $s['catalog']->translations() !== null ? new ShopCatalogTranslationApiController(
            $s['catalog']->translations(), $d->psr17Factory, $d->resolvePermissionGuard(), $ctxFactory
        ) : null;
        return (new ShopApiRouteDispatcher(
            $d->psr17Factory, $taxCtrl, ShopCustomerAuthSecurityAssembler::createAuthApiController($s, $auth),
            new ShopCustomerAccountApiController(
                $d->psr17Factory, $s['account'], $s['sessionMgr'], $d->session, capabilityGate: $gate
            ),
            new ShopOrderPdfApiController($d->psr17Factory, $pdf, $s['sessionMgr'], $d->session, $s['account'], $gate),
            $chatCtrl, $d->csrfMiddleware, null,
            new ShopCatalogApiController($s['catalog'], $d->psr17Factory, $s['policy'], $s['sessionMgr'], $d->session),
            $checkoutCtrl,
            new ShopPagesApiController(
                $s['pages'], $d->psr17Factory, $s['policy'], $s['sessionMgr'], $d->session, $s['catalog']
            )
        ))->withCatalogTranslationApiController($transCtrl)->withGuestCheckoutApiController($guestCheckoutCtrl);
    }

    private static function isShopContext(PDO $pdo, BootstrapRouteDispatcher $d): bool
    {
        $hint = $d->appProfile ?? (defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : '');
        return $hint === UiPreferencesContract::ALLOWED_TIERS[3]
            || (new TierPrefixResolver())->resolvePrefix() === AppTier::shop()->prefix()
            || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }
}
