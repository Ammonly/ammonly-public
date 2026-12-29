<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Core\Storage\Application\Service\TierFileStorageService;
use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\{
    CmsB2bCorporatePolicyService, CmsB2bQuotesAndSharedCartsService,
    CmsCartExtendedService, CmsCartService, CmsEwalletService
};
use App\Modules\Cms\Ecommerce\Cart\Infrastructure\Repository\SqlCmsCartRepository;
use App\Modules\Cms\Ecommerce\Cart\Presentation\Web\{CmsB2bSelfServiceWebController, CmsCartExtendedWebController};
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\{
    CmsCatalogQueryFilterService, CmsCatalogService, CmsGpsrComplianceService,
    CmsPdpMerchandisingService, CmsProductComparisonService
};
use App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository\SqlCmsCatalogFacetRepository;
use App\Modules\Cms\Ecommerce\Catalog\Presentation\Web\{
    CmsAiAndComparisonFeedWebController, CmsCatalogComparisonWebController, CmsCatalogPdpActionWebController
};
use App\Modules\Cms\Ecommerce\Checkout\{
    Application\Service\CmsOrderGraceWindowService, Presentation\Web\CmsOrderTrackingAndGraceWebController
};
use App\Modules\Cms\Ecommerce\Customer\Application\Service\{
    CmsCustomerAccountService, CmsCustomerAddressBookService, CmsCustomerSessionManager,
    CmsPortalAftersalesThreadService, CmsPortalErpBridgeService, CmsReturnService
};
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerPortalErpWebController;
use App\Modules\Cms\Ecommerce\Tax\{
    Application\Service\CmsTaxDeterminationService, Application\Service\ViesVatValidator,
    Infrastructure\Client\ConfigurableViesVerifier
};
use App\Modules\Cms\Start\Pages\{
    Application\Service\CmsPageService, Infrastructure\Repository\SqlCmsPageRepository,
    Presentation\Web\CmsLegalComplianceWebController
};
use App\Modules\Cms\Start\Settings\Application\Security\CmsCapabilityGateService;
use App\Modules\Cms\Start\Settings\Application\Service\{
    CmsTierContext, CmsMagicByteUploadValidator, CmsTransactionalMailerService,
    CmsConfigService, CmsCurrencyService, CmsIntegrationAvailabilityService
};
use App\Modules\Cms\Start\Settings\Presentation\Service\{CmsLayoutWidgetService, CmsMenuRouterService};
use PDO;
use Twig\Markup;

/**
 * Factory assembler for EU statutory compliance, VIES/OSS tax, GPSR, B2B Self-Service, and extended storefront routes.
 */
final readonly class CmsExtendedServicesAssembler
{
    public static function createViesValidator(?PDO $pdo = null): ViesVatValidator
    {
        $repo = $pdo !== null
            ? new \App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsIntegrationConfigRepository($pdo)
            : null;

        return new ViesVatValidator(null, new ConfigurableViesVerifier($repo));
    }

    public static function createTaxService(
        PDO $pdo, CmsConfigService $configService, bool $isShopContext = true
    ): CmsTaxDeterminationService {
        return new CmsTaxDeterminationService(
            self::createViesValidator($pdo), $pdo, $isShopContext && $configService->euOssEnabled()
        );
    }

    public static function createGpsrService(PDO $pdo, CmsConfigService $cfg): CmsGpsrComplianceService
    {
        return new CmsGpsrComplianceService($pdo, $cfg);
    }

    public static function createCatalogFilterService(
        PDO $pdo, CmsCatalogService $catalogService
    ): CmsCatalogQueryFilterService {
        return new CmsCatalogQueryFilterService($catalogService, new SqlCmsCatalogFacetRepository($pdo));
    }

    public static function createPdpMerchandisingService(
        PDO $pdo, CmsCatalogService $catalogService
    ): CmsPdpMerchandisingService {
        return new CmsPdpMerchandisingService($pdo, $catalogService);
    }

    public static function createKsefService(
        PDO $pdo, ?CmsConfigService $configService = null
    ): \App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsOrderKsefService {
        return new \App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsOrderKsefService(
            new \App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\SqlCmsCustomerRepository($pdo),
            $pdo, $configService
        );
    }

    public static function createReturnService(PDO $pdo, ?CmsConfigService $cfg = null): CmsReturnService
    {
        return new CmsReturnService($pdo, $cfg);
    }

    public static function createCartExtendedService(PDO $pdo, CmsCartService $cart): CmsCartExtendedService
    {
        return new CmsCartExtendedService($pdo, $cart, new CmsEwalletService($pdo));
    }

    /**
     * @param array<string, mixed>                                          $shared
     * @param array<string, \App\Core\Layout\Domain\Contract\BlockInterface> $customWidgets
     */
    public static function createContentPluginProcessor(
        array $shared,
        array $customWidgets,
        CmsLayoutWidgetService $layoutWidgetService,
        \App\Core\Cms\Application\Service\CmsRichMediaParser $richMediaParser,
        string $activeLang
    ): \App\Modules\Cms\Start\Pages\Application\Service\CmsContentPluginProcessor {
        /** @var BootstrapRouteDispatcher $d */
        $d = $shared['d'];
        $posMgr = $d->twig !== null
            && $d->twig->hasExtension(\App\Core\Layout\Presentation\Twig\TwigPositionExtension::class)
            ? $d->twig->getExtension(\App\Core\Layout\Presentation\Twig\TwigPositionExtension::class)
                ->getPositionManager() : null;
        $renderPos = static function (string $pos, array $ctx) use (
            $posMgr, $layoutWidgetService, $activeLang
        ): string {
            $lang = (string) ($ctx['language_code'] ?? $activeLang);
            $menuId = isset($ctx['active_menu_id']) && is_int($ctx['active_menu_id']) ? $ctx['active_menu_id'] : null;
            $vCtx = is_array($ctx['visitor_context'] ?? null) ? $ctx['visitor_context'] : [];
            return $posMgr !== null
                ? $posMgr->renderPosition($pos, 'cms', $vCtx + [
                    'language_code' => $lang, 'current_locale' => $lang, 'menu_item_id' => $menuId ?? 0,
                ])
                : $layoutWidgetService->renderPosition($pos, $lang, $menuId, $vCtx);
        };
        return new \App\Modules\Cms\Start\Pages\Application\Service\CmsContentPluginProcessor(
            $shared['pages'], $shared['catalog'], null, $customWidgets, $renderPos,
            new \App\Modules\Cms\Start\Settings\Application\Service\CmsTokenResolver($shared['config']),
            $shared['policy'], $richMediaParser
        );
    }

    /**
     * @param array<string, mixed> $shared
     * @return array{
     *     service: \App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerTicketsService,
     *     web: \App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerTicketsWebController,
     *     api: \App\Modules\Cms\Ecommerce\Customer\Presentation\Api\CmsCustomerTicketsApiController
     * }
     */
    public static function createTicketsBundle(array $shared): array
    {
        /** @var PDO $pdo */
        $pdo = $shared['pdo'];
        /** @var BootstrapRouteDispatcher $d */
        $d = $shared['d'];
        $outbox = $shared['outbox'] ?? null;
        $service = new \App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerTicketsService(
            new \App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\SqlCmsCustomerTicketsRepository($pdo),
            new \App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\SqlCmsCustomerRepository($pdo),
            $outbox
        );

        $gate = !empty($shared['isShopCtx'])
            ? \App\Modules\Cms\Start\Settings\Application\Security\CmsCapabilityGateService::fromPdo($pdo)
            : null;

        return [
            'service' => $service,
            'web'     => new \App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerTicketsWebController(
                $service, $shared['account'], $shared['catalog'], $shared['cart'],
                $d->twig, $d->psr17Factory, $shared['sessionMgr'], $d->session, capabilityGate: $gate
            ),
            'api'     => new \App\Modules\Cms\Ecommerce\Customer\Presentation\Api\CmsCustomerTicketsApiController(
                $d->psr17Factory, $service, $shared['sessionMgr'], $d->session
            ),
        ];
    }

    /**
     * @param array{
     *     pdo: PDO,
     *     d: BootstrapRouteDispatcher,
     *     catalog: CmsCatalogService,
     *     cart: CmsCartService,
     *     sessionMgr: CmsCustomerSessionManager,
     *     account: CmsCustomerAccountService,
     *     config: CmsConfigService,
     *     pages?: CmsPageService,
     *     policy?: CmsViewAccessPolicy,
     *     outbox?: ?CmsSyncOutboxService,
     *     isShopCtx?: bool,
     *     hierarchyRouter?: ?\App\Core\Cms\Application\Service\CategoryHierarchyRouter
     * } $shared
     */
    public static function createExtendedDispatcher(array $shared): CmsExtendedWebRouteDispatcher
    {
        $pdo = $shared['pdo'];
        $d = $shared['d'];
        $outbox = $shared['outbox'] ?? new CmsSyncOutboxService(null, $pdo);
        $legalWeb = new CmsLegalComplianceWebController(
            $d->twig, $d->psr17Factory, $shared['config'], $shared['catalog'],
            $shared['cart'], $shared['sessionMgr'], $d->session, $shared['account']
        );
        $compareWeb = new CmsCatalogComparisonWebController(
            new CmsProductComparisonService($shared['catalog'], $pdo), $shared['catalog'],
            $d->twig, $d->psr17Factory, $shared['cart'], $shared['sessionMgr'], $d->session, $shared['account']
        );
        $mailer = new CmsTransactionalMailerService($pdo, null, null, $shared['config']);
        $pdpMerchSvc = new CmsPdpMerchandisingService(
            $pdo,
            $shared['catalog'],
            null,
            static function (string $email, int $productId, string $token, string $lang) use ($mailer, $shared): void {
                $prod = $shared['catalog']->getProduct($productId);
                $mailer->sendTemplate('CMS_STOCK_ALERT_CONFIRM', $email, '', [
                    'product_name' => $prod !== null ? $prod->productName : ('#' . $productId),
                    'confirm_url'  => '/cms/stock-alert/confirm?token=' . rawurlencode($token),
                ], $lang);
            }
        );
        $shopUploadValidator = new CmsMagicByteUploadValidator(new TierFileStorageService($pdo));
        $pdpActionWeb = new CmsCatalogPdpActionWebController(
            $pdpMerchSvc, $d->psr17Factory,
            uploadValidator: $shopUploadValidator,
            catalogService: $shared['catalog'],
            viewAccessPolicy: $shared['policy'] ?? new CmsViewAccessPolicy(),
            sessionManager: $shared['sessionMgr'], session: $d->session,
            customerService: $shared['account'], twig: $d->twig
        );
        $cartExtWeb = new CmsCartExtendedWebController(
            $shared['cart'], self::createCartExtendedService($pdo, $shared['cart']),
            $d->psr17Factory, $shared['sessionMgr'], $d->session
        );
        $gate = ($shared['isShopCtx'] ?? true)
            ? CmsCapabilityGateService::fromPdo($pdo) : null;
        $trackingWeb = new CmsOrderTrackingAndGraceWebController(
            new CmsOrderGraceWindowService($pdo, '', null, $outbox), new CmsCustomerAddressBookService($pdo),
            $shared['catalog'], $d->twig, $d->psr17Factory, $shared['cart'],
            $shared['sessionMgr'], $d->session, $shared['account'], capabilityGate: $gate
        );
        $b2bWeb = new CmsB2bSelfServiceWebController(
            new CmsB2bQuotesAndSharedCartsService(
                $pdo, $shared['cart'], new SqlCmsCartRepository($pdo), null, $outbox
            ),
            new CmsB2bCorporatePolicyService($pdo), $shared['cart'], $shared['catalog'],
            $d->twig, $d->psr17Factory, $shared['sessionMgr'], $d->session, $shared['account']
        );
        $portalErpWeb = new CmsCustomerPortalErpWebController(
            new CmsPortalErpBridgeService($pdo, null, $outbox),
            new CmsPortalAftersalesThreadService(
                $pdo, $shopUploadValidator, new CmsEwalletService($pdo), null, null, $outbox
            ),
            $shared['cart'], $shared['catalog'], $d->twig, $d->psr17Factory,
            $shared['sessionMgr'], $d->session, $shared['account'],
            ksefService: self::createKsefService($pdo, $shared['config']),
            capabilityGate: $gate
        );

        $activeProfile = defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : '';
        $aiFeedWeb = new CmsAiAndComparisonFeedWebController(
            $shared['catalog'],
            $shared['pages'] ?? new CmsPageService(new SqlCmsPageRepository($pdo)),
            $d->psr17Factory,
            viewAccessPolicy: $shared['policy'] ?? new CmsViewAccessPolicy(),
            configService: $shared['config'],
            activeProfile: $activeProfile,
            integrations: CmsIntegrationAvailabilityService::fromPdo($pdo),
            hierarchyRouter: $shared['hierarchyRouter'] ?? null
        );
        $tplResolver = new \App\Core\Template\Application\Service\ViewTemplateResolverService(
            new \App\Core\Template\Infrastructure\Repository\SqlViewTemplateRepository($pdo, CmsTierContext::prefix())
        );
        $themeAssetCtrl = new \App\Modules\Cms\Start\Settings\Presentation\Web\CmsThemeAssetController(
            $d->psr17Factory, $tplResolver, null, dirname(__DIR__, 7) . '/public/assets/theme-tokens'
        );
        $quickViewCtrl = $d->twig !== null
            ? new \App\Modules\Cms\Ecommerce\Catalog\Presentation\Htmx\CmsQuickViewHtmxController(
                $shared['catalog'], $d->twig, $d->psr17Factory,
                new \App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsOmnibusPriceService($pdo),
                $shared['policy'] ?? new CmsViewAccessPolicy(), $shared['sessionMgr'], $d->session
            ) : null;

        $themeSwitchCtrl = new \App\Core\Theme\Presentation\Web\ThemeSwitchWebController(
            $d->psr17Factory,
            $d->session,
            new \App\Core\Template\Application\Service\TierShellTemplateResolver($pdo, null, CmsTierContext::tier())
        );

        return new CmsExtendedWebRouteDispatcher(
            $d->psr17Factory, $legalWeb, $d->csrfMiddleware, $compareWeb, $pdpActionWeb,
            $cartExtWeb, $trackingWeb, $b2bWeb, $portalErpWeb, $aiFeedWeb,
            ['themeAsset' => $themeAssetCtrl, 'quickView' => $quickViewCtrl, 'themeSwitch' => $themeSwitchCtrl]
        );
    }

    /** @return array<string, mixed> */
    public static function resolveStorefrontGlobals(
        CmsMenuRouterService $menuRouter, CmsLayoutWidgetService $layoutWidgetService,
        CmsConfigService $configService, string $activeLang, bool $isShopContext, ?PDO $pdo = null
    ): array {
        unset($layoutWidgetService);
        $priceCtx = \App\Core\Settings\Domain\Service\TierPriceDisplayModeResolver::fromCookies(
            $isShopContext ? $configService->priceDisplayMode() : 'gross'
        );
        $defaultShopPath = '/cms';
        $syncDefaults = [
            'current_path' => $isShopContext ? $defaultShopPath : '', 'shop_theme_mode' => 'light',
            'active_menu_id' => 0, 'menu_route' => null, 'shop_ui_theme' => 'tabler',
            'shop_preset' => $isShopContext ? $configService->themePreset() : 'clean-retail',
            'price_display_mode' => $priceCtx['setting'], 'price_display_default' => $priceCtx['default_mode'],
            'effective_price_mode' => $priceCtx['effective_mode'], 'price_display_locked' => $priceCtx['is_locked'],
            'active_storefront_theme' => null, 'available_storefront_themes' => [],
            'storefront_theme_preview' => false, 'storefront_preview_pv_token' => null,
            'storefront_tokens_query' => 'v=1', 'storefront_base_style' => [], 'cms_privacy' => [],
            // Every key CmsRequestContextSynchronizer publishes must exist before Twig locks its globals.
            'language_switcher_urls' => [], 'hreflang_tags' => [],
            'customer_inquiries_count' => 0, 'customer_tickets_count' => 0,
            'active_currency' => $isShopContext ? $configService->defaultCurrency() : '',
            'default_country' => $isShopContext ? $configService->defaultCountry() : '',
            'app_base_url' => '', 'shop_path_prefix' => $defaultShopPath,
        ];
        if (!$isShopContext) {
            return $syncDefaults + [
                'base_currency' => '', 'storefront_config' => [], 'storefront_header_menu' => [],
                'storefront_footer_menu' => [], 'storefront_user_menu' => [], 'mobile_bottom_menu' => [],
                'storefront_positions' => [], 'storefront_currencies' => [],
            ];
        }
        $syncDefaults['current_locale'] = $activeLang;
        $syncDefaults['active_shell_template'] = null;
        $syncDefaults['available_shell_templates'] = [];
        $syncDefaults['tier_search_indexable'] = true;
        $syncDefaults['base_path'] = $defaultShopPath;
        $syncDefaults['offline_mode_banner'] = false;
        $syncDefaults['i18n_js_asset_path'] = \App\Core\Translation\Application\Service\JsTranslationCatalogBuilder
            ::ensureStaticBundle($activeLang, false, 'cms')
            ?? \App\Core\Translation\Application\Service\JsTranslationCatalogBuilder::ensureStaticBundle($activeLang);
        $currencySvc = new CmsCurrencyService($pdo, $configService);
        $currencies = $pdo !== null ? (new CmsB2bCorporatePolicyService($pdo))->listActiveCurrencies() : array_map(
            static fn(array $c): array => [
                'code' => $c['code'], 'symbol' => $c['symbol'], 'exchange_rate' => $c['rate'], 'rate_table_no' => null,
            ],
            $currencySvc->listActiveCurrencies()
        );

        return $syncDefaults + [
            'base_currency' => $currencySvc->resolveBaseCurrencyCode(),
            'storefront_config' => $configService->toTwigArray($activeLang),
            'storefront_header_menu' => $menuRouter->getNavigationTree('cms_header', $activeLang),
            'storefront_footer_menu' => $menuRouter->getNavigationTree('cms_footer', $activeLang),
            'storefront_user_menu'   => $menuRouter->getNavigationTree('cms_user', $activeLang),
            'mobile_bottom_menu'     => $menuRouter->getNavigationTree('mobile_bottom', $activeLang),
            'storefront_currencies'  => $currencies,
            'storefront_positions'   => [],
        ];
    }

    /** @return array<string, Markup> */
    public static function renderStorefrontPositionsMarkup(
        CmsLayoutWidgetService $layoutWidgetService, string $activeLang
    ): array {
        return array_map(
            static fn(string $h): Markup => new Markup($h, 'UTF-8'),
            $layoutWidgetService->renderAllPositions($activeLang)
        );
    }
}
