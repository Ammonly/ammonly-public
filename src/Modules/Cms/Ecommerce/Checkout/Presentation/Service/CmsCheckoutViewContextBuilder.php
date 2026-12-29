<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Panel\Automation\Integrations\Application\Service\EntityRegistryLookupService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsCurrencyService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsDashboardAnalyticsService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsVisitorPreferenceResolver;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsB2bCorporatePolicyService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsEwalletService;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsCheckoutPriceCalculator;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsOrderEntityResolver;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsShippingMatrixAndPaymentService;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsCheckoutCurrencyProjector;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsShippingAndPaymentMethodRepository;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAddressBookService;
use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsIntegrationConfigRepository;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsLayoutRepository;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Modules\Cms\Ecommerce\Tax\Application\Service\CmsTaxDeterminationService;
use App\Modules\Cms\Ecommerce\Tax\Application\Service\CmsTaxDiscountAllocator;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\Translator\TranslatorInterface;

/** Assembles Twig view context, country labels, currency projection, and DB method validation for Checkout. */
final readonly class CmsCheckoutViewContextBuilder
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
        private CmsCatalogService $catalogService,
        private ?ViewTemplateResolverService $templateResolver = null,
        private ?CmsConfigService $configService = null,
        private ?SessionInterface $session = null,
        private ?TranslatorInterface $translator = null
    ) {
    }

    /** @return array<string, string> */
    public function buildInitialFormData(?CmsCustomer $customer, Cart $cart, ?string $defaultCountry = null): array
    {
        unset($cart);
        $fallbackCountry = ($defaultCountry !== null && $defaultCountry !== '')
            ? $defaultCountry : $this->effectiveConfig()->defaultCountry();
        $base = [];
        if ($fallbackCountry !== '') {
            $base['country'] = $fallbackCountry;
        }
        if ($customer === null) {
            return $base;
        }
        $def = (new CmsCustomerAddressBookService($this->pdo))->resolveDefaultShippingAddress($customer->id) ?? [];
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
        $methodRepo = new SqlCmsShippingAndPaymentMethodRepository($this->pdo);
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
            $tr = $this->translator?->translate($key, ['min' => $minLen], 'cms', $effLocale) ?? $key;
            return ($tr !== $key && $tr !== '')
                ? $tr : "Enter a password (min. {$minLen} characters) or uncheck account creation.";
        }
        $key = 'checkout_account_password_too_short';
        $tr = $this->translator?->translate(
            $key, ['min' => $minLen, 'current' => $len], 'cms', $effLocale
        ) ?? $key;

        return ($tr !== $key && $tr !== '')
            ? $tr : "Password is too short - enter at least {$minLen} characters (currently {$len}).";
    }

    /**
     * @param array<string, mixed> $formData
     * @param list<string>         $shippable
     */
    private function validateShippingMethodSelection(
        SqlCmsShippingAndPaymentMethodRepository $methodRepo, array $formData,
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
        SqlCmsShippingAndPaymentMethodRepository $methodRepo, array $formData, Cart $cart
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
            $translated = $this->translator?->translate($key, [], 'cms', $locale) ?? $key;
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
        ServerRequestInterface $request, Cart $cart, ?CmsCustomer $customer,
        array $formData, ?string $errorMsg, array $errors = [], ?int $templateIdOverride = null
    ): array {
        $params = $request->getQueryParams();
        if ($errorMsg === null && $errors === []) {
            CmsDashboardAnalyticsService::fromPdo($this->pdo)->recordEvent('checkout_entries');
        }
        $cfg = $this->effectiveConfig();
        $currencySvc = new CmsCurrencyService($this->pdo, $cfg);
        [$locale, $currSnap, $defaultCountry, $formData] = $this->resolveRequestPreferences(
            $request, $cfg, $currencySvc, $formData
        );
        $tplId = $templateIdOverride ?? (isset($params['template_id']) ? (int) $params['template_id'] : null);
        $resolved = $this->templateResolver?->resolveViewTemplate('cms_checkout', $tplId);
        $shippable = $cfg->shippableCountries();
        $methodRepo = new SqlCmsShippingAndPaymentMethodRepository($this->pdo);
        $addrs = $customer !== null
            ? (new CmsCustomerAddressBookService($this->pdo))->listAddresses($customer->id) : [];
        $corp = $this->resolveCorporateCheckoutStatus($customer, $cart);
        $logistics = (new CmsShippingMatrixAndPaymentService(
            $this->pdo, '', null, null, $methodRepo, $cfg
        ))->evaluateCartLogistics($cart);
        $requiresDigital = (new CmsOrderEntityResolver($this->pdo))->cartRequiresDigitalConsent($cart);
        $ewallet = $customer !== null ? (new CmsEwalletService($this->pdo))->getWalletSummary($customer->id) : null;
        $autoPromo = CmsTaxDiscountAllocator::evaluateDefaultCatalogDiscount($this->pdo, $cart->totalGross);
        $lockerPrice = isset($logistics['locker_price_gross']) ? (float) $logistics['locker_price_gross'] : null;
        $calcBody = array_merge($formData, ['currency' => $currSnap['code']]);
        $checkoutCalc = (new CmsCheckoutPriceCalculator(
            new CmsTaxDeterminationService(pdo: $this->pdo), $cfg, null, null, $methodRepo, $currencySvc, $this->pdo
        ))->recalculate($cart, $calcBody, $lockerPrice);
        $viewCart = $currencySvc->projectCartToCurrency($cart, $currSnap['code']);
        [$shipMethods, $payMethods, $logisticsView] = (new CmsCheckoutCurrencyProjector($currencySvc))
            ->projectCheckoutCatalogs(
                $methodRepo->findActiveShippingMethods(true),
                $methodRepo->findActivePaymentMethods(),
                $logistics,
                $currSnap
            );
        $intRepo = new SqlCmsIntegrationConfigRepository($this->pdo);
        $nipLookup = (new EntityRegistryLookupService($this->pdo, tablePrefix: CmsTierContext::prefix()))
            ->describeModuleLookup('companies')['enabled'];

        return [$resolved['twig_template'] ?? 'cms/checkout.twig', [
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
            'ewallet_summary' => $ewallet, 'auto_promo' => $autoPromo,
            'checkout_calc' => $checkoutCalc, 'form_data' => $formData,
            'field_errors' => $this->normalizeFieldErrors($errors), 'error_msg' => $errorMsg,
            'view_template' => $resolved, 'style_config' => $this->resolveCheckoutStyleConfig($request, $resolved),
            'shop_theme_mode' => CmsThemeModeResolver::resolveThemeMode($request),
            'sidebar_position' => $resolved['sidebar_position'] ?? 'right',
            'menu_route' => $request->getAttribute('resolved_menu_route'),
        ]];
    }

    /**
     * @param array<string, mixed> $formData
     * @return array{0: string, 1: array{code: string, is_base: bool}, 2: string, 3: array<string, mixed>}
     */
    private function resolveRequestPreferences(
        ServerRequestInterface $request, CmsConfigService $cfg,
        CmsCurrencyService $currencySvc, array $formData
    ): array {
        $prefs = (new CmsVisitorPreferenceResolver($cfg, $currencySvc, $this->session))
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
    private function resolveCorporateCheckoutStatus(?CmsCustomer $customer, Cart $cart): ?array
    {
        if ($customer === null) {
            return null;
        }
        $b2bPolicy = new CmsB2bCorporatePolicyService($this->pdo);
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

        return CmsThemeModeResolver::enrichStyleConfig($request, $resolvedStyle);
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

    private function effectiveConfig(): CmsConfigService
    {
        return $this->configService ?? new CmsConfigService(new SqlCmsLayoutRepository($this->pdo));
    }
}
