<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Storage\Application\Service\TierFileStorageService;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Application\Service\ShopTransactionalMailerService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\ShopB2bCorporatePolicyService;
use App\Modules\Shop\Cart\Application\Service\ShopB2bQuotesAndSharedCartsService;
use App\Modules\Shop\Cart\Application\Service\ShopCartExtendedService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Cart\Application\Service\ShopEwalletService;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopCartRepository;
use App\Modules\Shop\Cart\Presentation\Web\ShopB2bSelfServiceWebController;
use App\Modules\Shop\Cart\Presentation\Web\ShopCartExtendedWebController;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogQueryFilterService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Application\Service\ShopGpsrComplianceService;
use App\Modules\Shop\Catalog\Application\Service\ShopPdpMerchandisingService;
use App\Modules\Shop\Catalog\Application\Service\ShopProductComparisonService;
use App\Modules\Shop\Catalog\Infrastructure\Repository\SqlShopCatalogFacetRepository;
use App\Modules\Shop\Catalog\Presentation\Web\ShopAiAndComparisonFeedWebController;
use App\Modules\Shop\Catalog\Presentation\Web\ShopCatalogComparisonWebController;
use App\Modules\Shop\Catalog\Presentation\Web\ShopCatalogPdpActionWebController;
use App\Modules\Shop\Checkout\Application\Service\ShopOrderGraceWindowService;
use App\Modules\Shop\Checkout\Presentation\Web\ShopOrderTrackingAndGraceWebController;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAddressBookService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Customer\Application\Service\ShopPortalAftersalesThreadService;
use App\Modules\Shop\Customer\Application\Service\ShopPortalErpBridgeService;
use App\Modules\Shop\Customer\Application\Service\ShopReturnService;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerPortalErpWebController;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Pages\Infrastructure\Repository\SqlShopPageRepository;
use App\Modules\Shop\Pages\Presentation\Web\ShopLegalComplianceWebController;
use App\Modules\Shop\Presentation\Service\StorefrontLayoutWidgetService;
use App\Modules\Shop\Presentation\Service\StorefrontMenuRouterService;
use App\Modules\Shop\Shared\Application\Service\ShopMagicByteUploadValidator;
use App\Modules\Shop\Tax\Application\Service\ShopTaxDeterminationService;
use App\Modules\Shop\Tax\Application\Service\ViesVatValidator;
use App\Modules\Shop\Tax\Infrastructure\Client\ConfigurableViesVerifier;
use PDO;
use Twig\Markup;

/**
 * Factory assembler for EU statutory compliance, VIES/OSS tax, GPSR, B2B Self-Service, and extended storefront routes.
 */
final readonly class ShopExtendedServicesAssembler
{
    public static function createViesValidator(?PDO $pdo = null): ViesVatValidator
    {
        $repo = $pdo !== null
            ? new \App\Modules\Shop\Infrastructure\Repository\SqlShopIntegrationConfigRepository($pdo)
            : null;

        return new ViesVatValidator(null, new ConfigurableViesVerifier($repo));
    }

    public static function createTaxService(
        PDO $pdo,
        StorefrontConfigService $configService,
        bool $isShopContext = true
    ): ShopTaxDeterminationService {
        return new ShopTaxDeterminationService(
            self::createViesValidator($pdo),
            $pdo,
            $isShopContext && $configService->euOssEnabled()
        );
    }

    public static function createGpsrService(
        PDO $pdo,
        StorefrontConfigService $configService
    ): ShopGpsrComplianceService {
        return new ShopGpsrComplianceService($pdo, $configService);
    }

    public static function createCatalogFilterService(
        PDO $pdo,
        ShopCatalogService $catalogService
    ): ShopCatalogQueryFilterService {
        return new ShopCatalogQueryFilterService($catalogService, new SqlShopCatalogFacetRepository($pdo));
    }

    public static function createPdpMerchandisingService(
        PDO $pdo,
        ShopCatalogService $catalogService
    ): ShopPdpMerchandisingService {
        return new ShopPdpMerchandisingService($pdo, $catalogService);
    }

    public static function createKsefService(
        PDO $pdo,
        ?StorefrontConfigService $configService = null
    ): \App\Modules\Shop\Customer\Application\Service\ShopOrderKsefService {
        return new \App\Modules\Shop\Customer\Application\Service\ShopOrderKsefService(
            new \App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopCustomerRepository($pdo),
            $pdo,
            $configService
        );
    }

    public static function createReturnService(
        PDO $pdo,
        ?StorefrontConfigService $configService = null
    ): ShopReturnService {
        return new ShopReturnService($pdo, $configService);
    }

    public static function createCartExtendedService(
        PDO $pdo,
        ShopCartService $cartService
    ): ShopCartExtendedService {
        return new ShopCartExtendedService($pdo, $cartService, new ShopEwalletService($pdo));
    }

    /**
     * @param array<string, mixed>                                          $shared
     * @param array<string, \App\Core\Layout\Domain\Contract\BlockInterface> $customWidgets
     */
    public static function createContentPluginProcessor(
        array $shared,
        array $customWidgets,
        StorefrontLayoutWidgetService $layoutWidgetService,
        \App\Core\Cms\Application\Service\CmsRichMediaParser $richMediaParser,
        string $activeLang
    ): \App\Modules\Shop\Pages\Application\Service\CmsContentPluginProcessor {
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
                ? $posMgr->renderPosition($pos, 'shop', $vCtx + [
                    'language_code' => $lang, 'current_locale' => $lang, 'menu_item_id' => $menuId ?? 0,
                ])
                : $layoutWidgetService->renderPosition($pos, $lang, $menuId, $vCtx);
        };
        return new \App\Modules\Shop\Pages\Application\Service\CmsContentPluginProcessor(
            $shared['pages'], $shared['catalog'], null, $customWidgets, $renderPos,
            new \App\Modules\Shop\Application\Service\StorefrontTokenResolver($shared['config']),
            $shared['policy'], $richMediaParser
        );
    }

    /**
     * @param array<string, mixed> $shared
     * @return array{
     *     service: \App\Modules\Shop\Customer\Application\Service\ShopCustomerTicketsService,
     *     web: \App\Modules\Shop\Customer\Presentation\Web\ShopCustomerTicketsWebController,
     *     api: \App\Modules\Shop\Customer\Presentation\Api\ShopCustomerTicketsApiController
     * }
     */
    public static function createTicketsBundle(array $shared): array
    {
        /** @var PDO $pdo */
        $pdo = $shared['pdo'];
        /** @var BootstrapRouteDispatcher $d */
        $d = $shared['d'];
        $outbox = $shared['outbox'] ?? null;
        $service = new \App\Modules\Shop\Customer\Application\Service\ShopCustomerTicketsService(
            new \App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopCustomerTicketsRepository($pdo),
            new \App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopCustomerRepository($pdo),
            $outbox
        );

        $gate = !empty($shared['isShopCtx'])
            ? \App\Modules\Shop\Application\Security\StorefrontCapabilityGateService::fromPdo($pdo)
            : null;

        return [
            'service' => $service,
            'web'     => new \App\Modules\Shop\Customer\Presentation\Web\ShopCustomerTicketsWebController(
                $service, $shared['account'], $shared['catalog'], $shared['cart'],
                $d->twig, $d->psr17Factory, $shared['sessionMgr'], $d->session, capabilityGate: $gate
            ),
            'api'     => new \App\Modules\Shop\Customer\Presentation\Api\ShopCustomerTicketsApiController(
                $d->psr17Factory, $service, $shared['sessionMgr'], $d->session
            ),
        ];
    }

    /**
     * @param array{
     *     pdo: PDO,
     *     d: BootstrapRouteDispatcher,
     *     catalog: ShopCatalogService,
     *     cart: ShopCartService,
     *     sessionMgr: ShopCustomerSessionManager,
     *     account: ShopCustomerAccountService,
     *     config: StorefrontConfigService,
     *     pages?: ShopPageService,
     *     policy?: StorefrontViewAccessPolicy,
     *     outbox?: ?ShopSyncOutboxService,
     *     isShopCtx?: bool,
     *     hierarchyRouter?: ?\App\Core\Cms\Application\Service\CategoryHierarchyRouter
     * } $shared
     */
    public static function createExtendedDispatcher(array $shared): ShopExtendedWebRouteDispatcher
    {
        $pdo = $shared['pdo'];
        $d = $shared['d'];
        $outbox = $shared['outbox'] ?? new ShopSyncOutboxService(new SqlShopSyncOutboxRepository($pdo), $pdo);
        $legalWeb = new ShopLegalComplianceWebController(
            $d->twig, $d->psr17Factory, $shared['config'], $shared['catalog'],
            $shared['cart'], $shared['sessionMgr'], $d->session, $shared['account']
        );
        $compareWeb = new ShopCatalogComparisonWebController(
            new ShopProductComparisonService($shared['catalog'], $pdo), $shared['catalog'],
            $d->twig, $d->psr17Factory, $shared['cart'], $shared['sessionMgr'], $d->session, $shared['account']
        );
        $mailer = new ShopTransactionalMailerService($pdo, null, null, $shared['config']);
        $pdpMerchSvc = new ShopPdpMerchandisingService(
            $pdo,
            $shared['catalog'],
            null,
            static function (string $email, int $productId, string $token, string $lang) use ($mailer, $shared): void {
                $prod = $shared['catalog']->getProduct($productId);
                $mailer->sendTemplate('SHOP_STOCK_ALERT_CONFIRM', $email, '', [
                    'product_name' => $prod !== null ? $prod->productName : ('#' . $productId),
                    'confirm_url'  => '/shop/stock-alert/confirm?token=' . rawurlencode($token),
                ], $lang);
            }
        );
        $shopUploadValidator = new ShopMagicByteUploadValidator(new TierFileStorageService($pdo));
        $pdpActionWeb = new ShopCatalogPdpActionWebController(
            $pdpMerchSvc, $d->psr17Factory,
            uploadValidator: $shopUploadValidator,
            catalogService: $shared['catalog'],
            viewAccessPolicy: $shared['policy'] ?? new StorefrontViewAccessPolicy(),
            sessionManager: $shared['sessionMgr'], session: $d->session,
            customerService: $shared['account'], twig: $d->twig
        );
        $cartExtWeb = new ShopCartExtendedWebController(
            $shared['cart'], self::createCartExtendedService($pdo, $shared['cart']),
            $d->psr17Factory, $shared['sessionMgr'], $d->session
        );
        $gate = ($shared['isShopCtx'] ?? true)
            ? \App\Modules\Shop\Application\Security\StorefrontCapabilityGateService::fromPdo($pdo) : null;
        $trackingWeb = new ShopOrderTrackingAndGraceWebController(
            new ShopOrderGraceWindowService($pdo, '', null, $outbox), new ShopCustomerAddressBookService($pdo),
            $shared['catalog'], $d->twig, $d->psr17Factory, $shared['cart'],
            $shared['sessionMgr'], $d->session, $shared['account'], capabilityGate: $gate
        );
        $b2bWeb = new ShopB2bSelfServiceWebController(
            new ShopB2bQuotesAndSharedCartsService(
                $pdo, $shared['cart'], new SqlShopCartRepository($pdo), null, $outbox
            ),
            new ShopB2bCorporatePolicyService($pdo), $shared['cart'], $shared['catalog'],
            $d->twig, $d->psr17Factory, $shared['sessionMgr'], $d->session, $shared['account']
        );
        $portalErpWeb = new ShopCustomerPortalErpWebController(
            new ShopPortalErpBridgeService($pdo, null, $outbox),
            new ShopPortalAftersalesThreadService(
                $pdo, $shopUploadValidator, new ShopEwalletService($pdo), null, null, $outbox
            ),
            $shared['cart'], $shared['catalog'], $d->twig, $d->psr17Factory,
            $shared['sessionMgr'], $d->session, $shared['account'],
            ksefService: self::createKsefService($pdo, $shared['config']),
            capabilityGate: $gate
        );

        $activeProfile = defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : '';
        $aiFeedWeb = new ShopAiAndComparisonFeedWebController(
            $shared['catalog'],
            $shared['pages'] ?? new ShopPageService(new SqlShopPageRepository($pdo)),
            $d->psr17Factory,
            viewAccessPolicy: $shared['policy'] ?? new StorefrontViewAccessPolicy(),
            configService: $shared['config'],
            activeProfile: $activeProfile,
            integrations: \App\Modules\Shop\Application\Service\StorefrontIntegrationAvailabilityService::fromPdo($pdo),
            hierarchyRouter: $shared['hierarchyRouter'] ?? null
        );
        $tplResolver = new \App\Core\Template\Application\Service\ViewTemplateResolverService(
            new \App\Core\Template\Infrastructure\Repository\SqlViewTemplateRepository($pdo, AppTier::shop()->prefix())
        );
        $themeAssetCtrl = new \App\Modules\Shop\Presentation\Web\StorefrontThemeAssetController(
            $d->psr17Factory, $tplResolver, null, dirname(__DIR__, 5) . '/public/assets/theme-tokens'
        );
        $quickViewCtrl = $d->twig !== null
            ? new \App\Modules\Shop\Catalog\Presentation\Htmx\ShopQuickViewHtmxController(
                $shared['catalog'], $d->twig, $d->psr17Factory,
                new \App\Modules\Shop\Catalog\Application\Service\ShopOmnibusPriceService($pdo),
                $shared['policy'] ?? new StorefrontViewAccessPolicy(), $shared['sessionMgr'], $d->session
            ) : null;

        $themeSwitchCtrl = new \App\Core\Theme\Presentation\Web\ThemeSwitchWebController(
            $d->psr17Factory,
            $d->session,
            new \App\Core\Template\Application\Service\TierShellTemplateResolver($pdo, null, AppTier::shop())
        );

        return new ShopExtendedWebRouteDispatcher(
            $d->psr17Factory, $legalWeb, $d->csrfMiddleware, $compareWeb, $pdpActionWeb,
            $cartExtWeb, $trackingWeb, $b2bWeb, $portalErpWeb, $aiFeedWeb,
            ['themeAsset' => $themeAssetCtrl, 'quickView' => $quickViewCtrl, 'themeSwitch' => $themeSwitchCtrl]
        );
    }

    /** @return array<string, mixed> */
    public static function resolveStorefrontGlobals(
        StorefrontMenuRouterService $menuRouter, StorefrontLayoutWidgetService $layoutWidgetService,
        StorefrontConfigService $configService, string $activeLang, bool $isShopContext, ?PDO $pdo = null
    ): array {
        unset($layoutWidgetService);
        $priceCtx = \App\Core\Settings\Domain\Service\TierPriceDisplayModeResolver::fromCookies(
            $isShopContext ? $configService->priceDisplayMode() : 'gross'
        );
        $defaultShopPath = '/shop';
        $syncDefaults = [
            'current_path' => $isShopContext ? $defaultShopPath : '', 'shop_theme_mode' => 'light',
            'active_menu_id' => 0, 'menu_route' => null, 'shop_ui_theme' => 'tabler',
            'shop_preset' => $isShopContext ? $configService->themePreset() : 'clean-retail',
            'price_display_mode' => $priceCtx['setting'], 'price_display_default' => $priceCtx['default_mode'],
            'effective_price_mode' => $priceCtx['effective_mode'], 'price_display_locked' => $priceCtx['is_locked'],
            'active_storefront_theme' => null, 'available_storefront_themes' => [],
            'storefront_theme_preview' => false, 'storefront_preview_pv_token' => null,
            'storefront_tokens_query' => 'v=1', 'storefront_base_style' => [], 'shop_privacy' => [],
            // Every key StorefrontRequestContextSynchronizer publishes must exist before Twig locks its globals.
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
            ::ensureStaticBundle($activeLang, false, 'shop')
            ?? \App\Core\Translation\Application\Service\JsTranslationCatalogBuilder::ensureStaticBundle($activeLang);
        $currencySvc = new \App\Modules\Shop\Application\Service\StorefrontCurrencyService($pdo, $configService);
        $currencies = $pdo !== null ? (new ShopB2bCorporatePolicyService($pdo))->listActiveCurrencies() : array_map(
            static fn(array $c): array => [
                'code' => $c['code'], 'symbol' => $c['symbol'], 'exchange_rate' => $c['rate'], 'rate_table_no' => null,
            ],
            $currencySvc->listActiveCurrencies()
        );

        return $syncDefaults + [
            'base_currency' => $currencySvc->resolveBaseCurrencyCode(),
            'storefront_config' => $configService->toTwigArray($activeLang),
            'storefront_header_menu' => $menuRouter->getNavigationTree('storefront_header', $activeLang),
            'storefront_footer_menu' => $menuRouter->getNavigationTree('storefront_footer', $activeLang),
            'storefront_user_menu'   => $menuRouter->getNavigationTree('storefront_user', $activeLang),
            'mobile_bottom_menu'     => $menuRouter->getNavigationTree('mobile_bottom', $activeLang),
            'storefront_currencies'  => $currencies,
            'storefront_positions'   => [],
        ];
    }

    /** @return array<string, Markup> */
    public static function renderStorefrontPositionsMarkup(
        StorefrontLayoutWidgetService $layoutWidgetService, string $activeLang
    ): array {
        return array_map(
            static fn(string $h): Markup => new Markup($h, 'UTF-8'),
            $layoutWidgetService->renderAllPositions($activeLang)
        );
    }
}
