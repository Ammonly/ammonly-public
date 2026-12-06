<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Integrations\Application\Service\EntityRegistryLookupService;
use App\Modules\Shop\Application\Service\{
    StorefrontConfigService, StorefrontCurrencyService,
    StorefrontDashboardAnalyticsService, StorefrontVisitorPreferenceResolver
};
use App\Modules\Shop\Cart\Application\Service\{ShopB2bCorporatePolicyService, ShopEwalletService};
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopCartWalletAndSavedRepository;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Checkout\Application\Service\{
    ShopCheckoutPriceCalculator, ShopOrderEntityResolver,
    ShopShippingMatrixAndPaymentService, StorefrontCheckoutCurrencyProjector
};
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use App\Modules\Shop\Coupons\Application\Service\{ShopAutomaticPromotionService, ShopDiscountEngineService};
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAddressBookService;
use App\Modules\Shop\Customer\Domain\Model\ShopCustomer;
use App\Modules\Shop\Infrastructure\Repository\{SqlShopIntegrationConfigRepository, SqlStorefrontLayoutRepository};
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Tax\Application\Service\ShopTaxDeterminationService;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\Translator\TranslatorInterface;

/** Assembles Twig view context, country labels, currency projection, and DB method validation for Checkout. */
final readonly class ShopCheckoutViewContextBuilder
{
    private const array COUNTRY_ENGLISH_FALLBACKS = [
        'AT' => 'Austria', 'BE' => 'Belgium', 'BG' => 'Bulgaria', 'CH' => 'Switzerland',
        'CY' => 'Cyprus', 'CZ' => 'Czechia', 'DE' => 'Germany', 'DK' => 'Denmark',
        'EE' => 'Estonia', 'ES' => 'Spain', 'FI' => 'Finland', 'FR' => 'France',
        'GB' => 'United Kingdom', 'GR' => 'Greece', 'HR' => 'Croatia', 'HU' => 'Hungary',
        'IE' => 'Ireland', 'IS' => 'Iceland', 'IT' => 'Italy', 'LI' => 'Liechtenstein',
        'LT' => 'Lithuania', 'LU' => 'Luxembourg', 'LV' => 'Latvia', 'MT' => 'Malta',
        'NL' => 'Netherlands', 'NO' => 'Norway', 'PL' => 'Poland', 'PT' => 'Portugal',
        'RO' => 'Romania', 'SE' => 'Sweden', 'SI' => 'Slovenia', 'SK' => 'Slovakia',
    ];

    public function __construct(
        private PDO $pdo,
        private ShopCatalogService $catalogService,
        private ?ViewTemplateResolverService $templateResolver = null,
        private ?StorefrontConfigService $configService = null,
        private ?ShopDiscountEngineService $discountEngine = null,
        private ?SessionInterface $session = null,
        private ?TranslatorInterface $translator = null
    ) {
    }

    /** @return array<string, string> */
    public function buildInitialFormData(?ShopCustomer $customer, Cart $cart, ?string $defaultCountry = null): array
    {
        $carriedCoupon = $this->resolveEffectiveCouponCode('', $cart);
        $fallbackCountry = ($defaultCountry !== null && $defaultCountry !== '')
            ? $defaultCountry : $this->effectiveConfig()->defaultCountry();
        $base = $carriedCoupon !== '' ? ['coupon_code' => $carriedCoupon] : [];
        if ($fallbackCountry !== '') {
            $base['country'] = $fallbackCountry;
        }
        if ($customer === null) {
            return $base;
        }
        $def = (new ShopCustomerAddressBookService($this->pdo))->resolveDefaultShippingAddress($customer->id) ?? [];
        $orderType = ($customer->vatId !== null && trim($customer->vatId) !== '') ? 'b2b' : 'b2c';
        $savedCountry = trim((string) ($def['country_code'] ?? ''));

        return array_merge($base, [
            'first_name' => (string) ($def['first_name'] ?? $customer->firstName ?? ''),
            'last_name' => (string) ($def['last_name'] ?? $customer->lastName ?? ''),
            'email' => $customer->email, 'phone' => (string) ($def['phone'] ?? $customer->phone ?? ''),
            'street' => (string) ($def['street'] ?? ''),
            'building_number' => (string) ($def['building_number'] ?? ''),
            'apartment_number' => (string) ($def['apartment_number'] ?? ''),
            'postal_code' => (string) ($def['postal_code'] ?? ''), 'city' => (string) ($def['city'] ?? ''),
            'country' => $savedCountry !== '' ? $savedCountry : $fallbackCountry,
            'locker_code' => (string) ($def['locker_code'] ?? ''),
            'company_name' => (string) ($def['company_name'] ?? $customer->companyName ?? ''),
            'vat_id' => (string) ($def['vat_id'] ?? $customer->vatId ?? ''), 'order_type' => $orderType,
        ]);
    }

    public function resolveEffectiveCouponCode(string $postedRaw, Cart $cart): string
    {
        $posted = trim($postedRaw);
        $sess = trim((string) ($this->session?->get('applied_coupon') ?? ''));
        $candidate = $posted !== '' ? $posted : $sess;
        if ($candidate !== '') {
            return $candidate;
        }

        return $cart->id > 0
            ? (new SqlShopCartWalletAndSavedRepository($this->pdo))->fetchCartCouponCode($cart->id) : '';
    }

    public function persistCartCouponCode(int $cartId, ?string $couponCode): void
    {
        if ($cartId > 0) {
            (new SqlShopCartWalletAndSavedRepository($this->pdo))->updateCartCouponCode($cartId, $couponCode);
        }
    }

    /**
     * @param array<string, mixed> $formData
     * @return array<int|string, string>
     */
    public function validateDynamicCheckoutSelection(
        array $formData, Cart $cart, ?int $customerId = null, ?string $locale = null
    ): array {
        $cfg = $this->effectiveConfig();
        if ($customerId === null && !empty($formData['create_account'])) {
            $pwdErr = $this->validateAccountCreationPassword($formData, $cfg->passwordMinLength(), $locale);
            if ($pwdErr !== null) {
                return ['account_password' => $pwdErr];
            }
        }
        $shippable = $cfg->shippableCountries();
        $rawCountry = trim((string) ($formData['country'] ?? ''));
        $country = strtoupper($rawCountry !== '' ? $rawCountry : $cfg->defaultCountry());
        if (!in_array($country, $shippable, true)) {
            return ['Shipping to the selected country is currently unavailable.'];
        }
        $methodRepo = new SqlShopShippingAndPaymentMethodRepository($this->pdo);
        $methodErr = $this->validateShippingMethodSelection($methodRepo, $formData, $cart, $country, $shippable)
            ?? $this->validatePaymentMethodSelection($methodRepo, $formData, $cart);

        return $methodErr !== null ? [$methodErr] : [];
    }

    /** @param array<string, mixed> $formData */
    private function validateAccountCreationPassword(array $formData, int $minLen, ?string $locale): ?string
    {
        $len = mb_strlen((string) ($formData['account_password'] ?? ''));
        if ($len >= $minLen) {
            return null;
        }
        $effLocale = ($locale !== null && trim($locale) !== '')
            ? strtolower(trim($locale)) : $this->effectiveConfig()->defaultLocale();
        if ($len === 0) {
            $key = 'checkout_account_password_required';
            $tr = $this->translator?->translate($key, ['min' => $minLen], 'shop', $effLocale) ?? $key;
            return ($tr !== $key && $tr !== '')
                ? $tr : "Enter a password (min. {$minLen} characters) or uncheck account creation.";
        }
        $key = 'checkout_account_password_too_short';
        $tr = $this->translator?->translate(
            $key, ['min' => $minLen, 'current' => $len], 'shop', $effLocale
        ) ?? $key;

        return ($tr !== $key && $tr !== '')
            ? $tr : "Password is too short - enter at least {$minLen} characters (currently {$len}).";
    }

    /**
     * @param array<string, mixed> $formData
     * @param list<string>         $shippable
     */
    private function validateShippingMethodSelection(
        SqlShopShippingAndPaymentMethodRepository $methodRepo, array $formData,
        Cart $cart, string $country, array $shippable
    ): ?string {
        $hasPhys = $cart->hasPhysicalItems();
        $defaultPhys = (string) ($methodRepo->findActiveShippingMethods(true)[0]['code'] ?? 'courier');
        $shipCode = $hasPhys
            ? strtolower(trim((string) ($formData['shippingMethod'] ?? $formData['shipping_method'] ?? $defaultPhys)))
            : 'electronic';
        $shipMeta = $methodRepo->findShippingMethodByCode($shipCode);
        if ($shipMeta === null) {
            return 'Selected shipping method is currently unavailable.';
        }
        if ($hasPhys && !$methodRepo->isShippingMethodAllowedForCountry($shipMeta, $country, $shippable)) {
            return 'Selected shipping method is not available for the destination country.';
        }

        return null;
    }

    /** @param array<string, mixed> $formData */
    private function validatePaymentMethodSelection(
        SqlShopShippingAndPaymentMethodRepository $methodRepo, array $formData, Cart $cart
    ): ?string {
        $orderType = strtolower(trim((string) ($formData['orderType'] ?? $formData['order_type'] ?? 'b2c')));
        $defaultPay = (string) ($methodRepo->findActivePaymentMethods($orderType)[0]['code'] ?? 'transfer');
        $rawPay = $formData['paymentMethod'] ?? $formData['payment_method'] ?? $defaultPay;
        $payCode = strtolower(trim((string) $rawPay));
        $payMeta = $methodRepo->findPaymentMethodByCode($payCode);
        if ($payMeta === null) {
            return 'Selected payment method is currently unavailable.';
        }
        $allowedType = (string) ($payMeta['allowed_order_types'] ?? 'all');
        if ($allowedType !== 'all' && $allowedType !== $orderType) {
            return 'Selected payment method is not permitted for this customer type.';
        }
        $max = $payMeta['max_order_gross'] ?? null;
        $min = (float) ($payMeta['min_order_gross'] ?? 0.0);

        return ($cart->totalGross < $min || ($max !== null && $cart->totalGross > (float) $max))
            ? 'Selected payment method is not available for this order total.' : null;
    }

    /**
     * @param list<string> $countryCodes
     * @return array<string, string>
     */
    public function buildLocalizedCountryLabels(array $countryCodes, string $locale): array
    {
        $labels = [];
        foreach ($countryCodes as $code) {
            $cc = strtoupper(trim($code));
            $fallback = self::COUNTRY_ENGLISH_FALLBACKS[$cc] ?? $cc;
            $key = 'country_name_' . strtolower($cc);
            $translated = $this->translator?->translate($key, [], 'shop', $locale) ?? $key;
            $labels[$cc] = ($translated !== $key && $translated !== '')
                ? $translated . ' (' . $cc . ')' : $fallback . ' (' . $cc . ')';
        }

        return $labels;
    }

    /**
     * @param array<string, mixed>     $formData
     * @param array<int|string, mixed> $errors
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function build(
        ServerRequestInterface $request, Cart $cart, ?ShopCustomer $customer,
        array $formData, ?string $errorMsg, array $errors = [], ?int $templateIdOverride = null
    ): array {
        $params = $request->getQueryParams();
        if ($errorMsg === null && $errors === []) {
            StorefrontDashboardAnalyticsService::fromPdo($this->pdo)->recordEvent('checkout_entries');
        }
        $cfg = $this->effectiveConfig();
        $currencySvc = new StorefrontCurrencyService($this->pdo, $cfg);
        [$locale, $currSnap, $defaultCountry, $formData] = $this->resolveRequestPreferences(
            $request, $cfg, $currencySvc, $formData
        );
        $tplId = $templateIdOverride ?? (isset($params['template_id']) ? (int) $params['template_id'] : null);
        $resolved = $this->templateResolver?->resolveViewTemplate('shop_checkout', $tplId);
        $shippable = $cfg->shippableCountries();
        $methodRepo = new SqlShopShippingAndPaymentMethodRepository($this->pdo);
        $addrs = $customer !== null
            ? (new ShopCustomerAddressBookService($this->pdo))->listAddresses($customer->id) : [];
        $corp = $this->resolveCorporateCheckoutStatus($customer, $cart);
        $logistics = (new ShopShippingMatrixAndPaymentService(
            $this->pdo, '', null, null, $methodRepo, $cfg
        ))->evaluateCartLogistics($cart);
        $requiresDigital = (new ShopOrderEntityResolver($this->pdo))->cartRequiresDigitalConsent($cart);
        $ewallet = $customer !== null ? (new ShopEwalletService($this->pdo))->getWalletSummary($customer->id) : null;
        $couponCode = $this->resolveEffectiveCouponCode((string) ($formData['coupon_code'] ?? ''), $cart);
        if ($couponCode !== '' && empty($formData['coupon_code'])) {
            $formData['coupon_code'] = $couponCode;
        }
        $previewEmail = $customer !== null ? $customer->email : 'guest-cart-preview@local.invalid';
        $couponCalc = ($couponCode !== '' && $this->discountEngine !== null)
            ? $this->discountEngine->evaluateCode(
                $couponCode, $cart->totalGross, $cart->items, $customer?->id, $previewEmail
            ) : null;
        $autoPromoSvc = new ShopAutomaticPromotionService($this->pdo, $this->discountEngine);
        $autoPromo = $autoPromoSvc->evaluateAutomaticCartPromotions($cart->totalGross, $cart->items);
        $lockerPrice = isset($logistics['locker_price_gross']) ? (float) $logistics['locker_price_gross'] : null;
        $calcBody = array_merge($formData, ['currency' => $currSnap['code']]);
        $checkoutCalc = (new ShopCheckoutPriceCalculator(
            new ShopTaxDeterminationService(pdo: $this->pdo), $cfg, null, $autoPromoSvc, null, $methodRepo, $currencySvc
        ))->recalculate($cart, $calcBody, $couponCalc, $couponCode, $lockerPrice);
        $viewCart = $currencySvc->projectCartToCurrency($cart, $currSnap['code']);
        [$shipMethods, $payMethods, $logisticsView] = (new StorefrontCheckoutCurrencyProjector($currencySvc))
            ->projectCheckoutCatalogs(
                $methodRepo->findActiveShippingMethods(true),
                $methodRepo->findActivePaymentMethods(),
                $logistics,
                $currSnap
            );
        $intRepo = new SqlShopIntegrationConfigRepository($this->pdo);
        $nipLookup = (new EntityRegistryLookupService($this->pdo, tablePrefix: AppTier::shop()->prefix()))
            ->describeModuleLookup('companies')['enabled'];

        return [$resolved['twig_template'] ?? 'shop/checkout.twig', [
            'page_title' => 'Complete Order', 'cart' => $viewCart, 'mini_cart' => $viewCart,
            'cart_count' => $viewCart->totalQuantity(),
            'base_currency' => $currencySvc->resolveBaseCurrencyCode(), 'active_currency' => $currSnap['code'],
            'requires_physical_shipping' => $cart->hasPhysicalItems(), 'requires_digital_consent' => $requiresDigital,
            'ksef_enabled' => $intRepo->isDriverActive('ksef_v2'), 'lookup_nip_enabled' => $nipLookup,
            'shippable_countries' => $shippable, 'default_country' => $defaultCountry,
            'country_labels' => $this->buildLocalizedCountryLabels($shippable, $locale),
            'shipping_methods' => $shipMethods, 'payment_methods' => $payMethods,
            'categories' => $this->catalogService->getAllCategories(), 'customer' => $customer,
            'customer_addresses' => $addrs, 'logistics' => $logisticsView, 'corporate_status' => $corp,
            'ewallet_summary' => $ewallet, 'coupon_calc' => $couponCalc, 'auto_promo' => $autoPromo,
            'checkout_calc' => $checkoutCalc, 'form_data' => $formData,
            'field_errors' => $this->normalizeFieldErrors($errors), 'error_msg' => $errorMsg,
            'view_template' => $resolved, 'style_config' => $this->resolveCheckoutStyleConfig($request, $resolved),
            'shop_theme_mode' => StorefrontThemeModeResolver::resolveThemeMode($request),
            'sidebar_position' => $resolved['sidebar_position'] ?? 'right',
            'menu_route' => $request->getAttribute('resolved_menu_route'),
        ]];
    }

    /**
     * @param array<string, mixed> $formData
     * @return array{0: string, 1: array{code: string, is_base: bool}, 2: string, 3: array<string, mixed>}
     */
    private function resolveRequestPreferences(
        ServerRequestInterface $request, StorefrontConfigService $cfg,
        StorefrontCurrencyService $currencySvc, array $formData
    ): array {
        $prefs = (new StorefrontVisitorPreferenceResolver($cfg, $currencySvc, $this->session))
            ->resolve($request, (bool) $request->getAttribute('storefront_deny_pref_cookies', false));
        $locale = strtolower(trim((string) ($request->getAttribute('storefront_locale') ?? $prefs['locale'])));
        $reqCurr = (string) ($request->getAttribute('storefront_currency') ?? $prefs['currency']);
        $activeCurr = !empty($formData['currency']) ? (string) $formData['currency'] : $reqCurr;
        $snap = $currencySvc->resolveCurrencySnapshot($activeCurr);
        if (empty($formData['country']) && $prefs['country'] !== '') {
            $formData['country'] = $prefs['country'];
        }

        return [$locale, $snap, $prefs['country'], $formData];
    }

    /** @return ?array<string, mixed> */
    private function resolveCorporateCheckoutStatus(?ShopCustomer $customer, Cart $cart): ?array
    {
        if ($customer === null) {
            return null;
        }
        $b2bPolicy = new ShopB2bCorporatePolicyService($this->pdo);
        $corp = $b2bPolicy->evaluateCorporateStatus($customer->id, $cart->totalGross);
        $approvedId = (int) ($this->session?->get('approved_b2b_approval_id') ?? 0);
        if (
            $corp['requires_approval']
            && $b2bPolicy->isCartApprovalValidForCheckout($approvedId, $customer->id, $cart->totalGross, $cart->items)
        ) {
            $corp['requires_approval'] = false;
            $corp['approved_approval_id'] = $approvedId;
        }

        return $corp;
    }

    /** @param ?array<string, mixed> $resolved @return array<string, mixed> */
    private function resolveCheckoutStyleConfig(ServerRequestInterface $request, ?array $resolved): array
    {
        $resolvedStyle = is_array($resolved['style_config'] ?? null) ? $resolved['style_config'] : [];
        $themeBase = $request->getAttribute('storefront_base_style');
        $chkOverride = is_array($themeBase) ? trim((string) ($themeBase['checkout_header_variant'] ?? '')) : '';
        $rawHdr = trim((string) ($resolvedStyle['header_variant'] ?? ''));
        if ($chkOverride !== '') {
            $resolvedStyle['header_variant'] = $chkOverride;
        } elseif ($rawHdr === '' || $rawHdr === 'standard') {
            $resolvedStyle['header_variant'] = 'minimal_checkout';
        }

        return StorefrontThemeModeResolver::enrichStyleConfig($request, $resolvedStyle);
    }

    /** @param array<int|string, mixed> $errors @return array<string, string> */
    private function normalizeFieldErrors(array $errors): array
    {
        $camelToSnake = [
            'firstName' => 'first_name', 'lastName' => 'last_name', 'postalCode' => 'postal_code',
            'buildingNumber' => 'building_number', 'vatId' => 'vat_id', 'companyName' => 'company_name',
            'shippingMethod' => 'shipping_method', 'paymentMethod' => 'payment_method',
            'termsAccepted' => 'terms_accepted',
        ];
        $flat = [];
        foreach ($errors as $key => $val) {
            $msg = is_array($val) ? (string) array_first($val) : (string) $val;
            if (!is_string($key) || $msg === '') {
                continue;
            }
            $flat[$key] = $msg;
            if (isset($camelToSnake[$key])) {
                $flat[$camelToSnake[$key]] = $msg;
            }
        }

        return $flat;
    }

    private function effectiveConfig(): StorefrontConfigService
    {
        return $this->configService ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($this->pdo));
    }
}
