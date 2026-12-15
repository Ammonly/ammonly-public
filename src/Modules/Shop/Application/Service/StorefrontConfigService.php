<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Analytics\Domain\Contract\GoogleTagSettingsProviderInterface;
use App\Core\Seo\Application\Service\SiteIdentitySchemaBuilder;
use App\Core\Settings\Domain\Service\TierPriceDisplayModeResolver;
use App\Modules\Shop\Checkout\Domain\Repository\ShopShippingAndPaymentMethodRepositoryInterface;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use App\Modules\Shop\Domain\Model\{
    StorefrontOperationalPolicy, StorefrontRetentionPolicy, StorefrontShippingCutoffPolicy,
};
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;

/**
 * Centralized storefront configuration service backed by `s_mod_structure_records`, `s_core_settings_records`,
 * `s_core_language_records`, and `#135 s_mod_shipping_methods_records`.
 *
 * @phpstan-import-type EffectiveMerchantIdentity from StorefrontStructureIdentityResolver
 */
final class StorefrontConfigService implements GoogleTagSettingsProviderInterface
{
    private const array FALLBACK_LOCALES = ['en', 'pl'];
    public const array ALLOWED_PRESETS = [
        'orbital-pro', 'atelier-editorial', 'pulse-bento', 'clean-retail',
        'industrial-b2b', 'luxury-minimal', 'tech-dark',
    ];
    public const string DEFAULT_LOGO_ON_DARK = '/assets/images/brand/ammonly-store-logo-white.svg?v=1.2.0';
    public const string DEFAULT_LOGO_ON_LIGHT = '/assets/images/brand/ammonly-store-logo-dark.svg?v=1.2.0';
    private const string SHOP_PREFIX = '/shop/';
    private const string LEGAL_PREFIX = '/shop/legal/';
    /** @var list<string> */
    public const array DEFAULT_SHIPPABLE_COUNTRIES = [
        'AT', 'BE', 'BG', 'CH', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GB', 'GR', 'HR', 'HU',
        'IE', 'IS', 'IT', 'LI', 'LT', 'LU', 'LV', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];
    private const array DEFAULT_EN_SLUGS = [
        'regulamin' => 'terms', 'polityka-prywatnosci' => 'privacy-policy',
        'zwroty-i-reklamacje' => 'returns-and-complaints', 'dostawa-i-platnosci' => 'shipping-and-payments',
        'kontakt' => 'contact', 'o-nas' => 'about-us',
    ];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;
    /** @var list<string>|null */
    private ?array $localesCache = null;
    private ?StorefrontOperationalPolicy $operationalCache = null;
    /** @var EffectiveMerchantIdentity|null */
    private ?array $identityCache = null;
    /** @param array<string, string> $overrides */
    public function __construct(
        private readonly ?SqlStorefrontLayoutRepository $layoutRepository = null,
        private readonly array $overrides = [],
        private readonly ?ShopShippingAndPaymentMethodRepositoryInterface $methodRepository = null
    ) {}

    public function appName(): string { return $this->readString('app_name', '', 'Ammonly Shop'); }
    public function defaultCurrency(): string { return strtoupper($this->readString('default_currency', '', 'EUR')); }
    public function priceDisplayMode(): string {
        return TierPriceDisplayModeResolver::normalizeSetting($this->readScoped('price_display_mode'));
    }
    public function timezone(): string { return $this->readString('timezone', '', 'UTC'); }
    public function companyName(): string { return $this->identity()['company_name']; }
    public function brandName(): string { return $this->readScoped('brand_name') ?: $this->displayCompanyName(); }
    public function companyTaxId(): string { return $this->identity()['company_tax_id']; }
    public function companyNip(): string { return $this->identity()['company_tax_id']; }
    public function companyKrs(): string { return $this->identity()['company_krs']; }
    public function companyRegon(): string { return $this->identity()['company_regon']; }
    public function companyBdo(): string { return $this->identity()['company_bdo']; }
    public function companyStreet(): string { return $this->identity()['company_street']; }
    public function companyPostalCode(): string { return $this->identity()['company_postal_code']; }
    public function companyCity(): string { return $this->identity()['company_city']; }
    public function companyCountry(): string { return $this->identity()['company_country']; }
    public function companyCountryDisplay(): string { return $this->identity()['company_country_display']; }
    public function contactEmail(): string { return $this->identity()['contact_email']; }
    public function returnsEmail(): string {
        return $this->readString('shop.returns_email', '', '') ?: $this->contactEmail();
    }
    public function ticketReturnCategoryEnabled(): bool {
        return $this->readBool('shop.ticket_return_category_enabled', false);
    }
    public function contactPhone(): string { return $this->identity()['contact_phone']; }
    public function companyWebsite(): string { return $this->identity()['company_website']; }
    public function supportHours(): string {
        return $this->readString('shop.support_hours', '', 'Mon-Fri 08:00-18:00');
    }
    public function bankIban(): string { return $this->identity()['bank_iban']; }
    public function logoUrl(): string { return $this->identity()['logo_url']; }
    public function hasStructureLogo(): bool { return $this->identity()['has_structure_logo']; }
    public function logoDarkUrl(): string { return $this->identity()['logo_dark_url']; }
    public function logoLightUrl(): string { return $this->identity()['logo_light_url']; }
    public function euOssEnabled(): bool { return $this->readBool('shop.eu_oss_enabled', false); }
    public function shippingCutoffHour(): int {
        $raw = (int) $this->readString('shop.shipping_cutoff_hour', '', '14');
        return ($raw >= 6 && $raw <= 20) ? $raw : 14;
    }
    /** @return array<string, int|bool|string> */
    public function shippingCutoffInfo(?\DateTimeImmutable $now = null): array {
        return StorefrontShippingCutoffPolicy::resolve($this->shippingCutoffHour(), $now, $this->timezone());
    }
    /** @return list<string> */
    public function allowedLocales(): array {
        if ($this->localesCache !== null) { return $this->localesCache; }
        $dbLocales = $this->layoutRepository?->fetchActiveLanguageCodes() ?? [];
        if ($dbLocales !== []) { return $this->localesCache = $dbLocales; }
        $cfg = SqlShopShippingAndPaymentMethodRepository::loadDefaults()['locales'] ?? self::FALLBACK_LOCALES;
        return $this->localesCache = is_array($cfg) && $cfg !== []
            ? array_values(array_map('strval', $cfg)) : self::FALLBACK_LOCALES;
    }
    public static function createDefaultMethodRepository(): ShopShippingAndPaymentMethodRepositoryInterface {
        return new SqlShopShippingAndPaymentMethodRepository();
    }
    public function defaultLocale(): string {
        $allowed = $this->allowedLocales();
        $fallback = $allowed[0] ?? 'en';
        $raw = strtolower($this->readString('shop.default_locale', '', $fallback));
        return in_array($raw, $allowed, true) ? $raw : $fallback;
    }
    public function defaultCountry(): string {
        $shippable = $this->shippableCountries();
        foreach ([$this->readString('shop.default_country', '', ''), $this->companyCountry()] as $candidate) {
            $cc = strtoupper(trim($candidate));
            if (preg_match('/^[A-Z]{2}$/', $cc) === 1 && ($shippable === [] || in_array($cc, $shippable, true))) {
                return $cc;
            }
        }
        return count($shippable) === 1 ? $shippable[0] : '';
    }
    public function displayCompanyName(): string { return $this->companyName() ?: $this->appName(); }
    public function themePreset(): string {
        $raw = strtolower(trim($this->readString('shop.theme_preset', 'SHOP_THEME_PRESET', 'clean-retail')));
        return in_array($raw, self::ALLOWED_PRESETS, true) ? $raw : 'clean-retail';
    }
    public function seoSchemaContextUrl(): string {
        return $this->readScoped('seo_schema_context_url', 'AMMONLY_SCHEMA_CONTEXT_URL');
    }
    public function entityRoleType(): string {
        return SiteIdentitySchemaBuilder::normalizeEntityRoleType($this->readScoped('entity_role_type'));
    }
    public function contactDisplayScope(): string {
        return SiteIdentitySchemaBuilder::normalizeContactDisplayScope($this->readScoped('contact_display_scope'));
    }
    /** @return list<string> */
    public function seoSameAsUrls(): array {
        return SiteIdentitySchemaBuilder::parseSameAsUrls($this->readScoped('seo_same_as_urls'));
    }
    public function seoSoftwareApplicationCategory(): string {
        return $this->readScoped('seo_software_application_category');
    }
    public function googleTagScriptBaseUrl(): string {
        return $this->readScoped('google_tag_script_base_url', 'AMMONLY_GOOGLE_TAG_SCRIPT_BASE_URL');
    }
    public function googleTagConnectOrigins(): string {
        return $this->readScoped('google_tag_connect_origins', 'AMMONLY_GOOGLE_TAG_CONNECT_ORIGINS');
    }
    public function hasSellerAddress(): bool { return $this->companyStreet() !== '' || $this->companyCity() !== ''; }
    public function hasSellerIdentity(): bool {
        return $this->companyName() !== '' || $this->companyNip() !== '' || $this->companyKrs() !== ''
            || $this->companyRegon() !== '' || $this->companyBdo() !== '' || $this->hasSellerAddress()
            || $this->contactEmail() !== '' || $this->contactPhone() !== ''
            || $this->companyWebsite() !== '' || $this->bankIban() !== '';
    }
    public function freeShippingThreshold(): float {
        $repo = $this->methodRepository ?? new SqlShopShippingAndPaymentMethodRepository();
        foreach ($repo->findActiveShippingMethods(true) as $m) {
            $val = !empty($m['free_shipping_eligible']) ? (float) ($m['free_from_gross'] ?? 0.0) : 0.0;
            if ($val > 0.0) { return round($val, 2); }
        }
        return 0.0;
    }
    public function shippingCourierPrice(): float { return $this->resolveMethodPrice('courier'); }
    public function shippingLockerPrice(): float { return $this->resolveMethodPrice('locker'); }
    public function shippingExpressPrice(): float { return $this->resolveMethodPrice('express'); }
    public function primaryShippingServiceName(): string {
        $methods = ($this->methodRepository ?? new SqlShopShippingAndPaymentMethodRepository())
            ->findActiveShippingMethods(true);
        return trim((string) ($methods[0]['name'] ?? '')) ?: 'Standard Shipping';
    }
    private function resolveMethodPrice(string $deliveryType): float {
        $repo = $this->methodRepository ?? new SqlShopShippingAndPaymentMethodRepository();
        foreach ($repo->findActiveShippingMethods(true) as $m) {
            if (($m['delivery_type'] ?? '') === $deliveryType) {
                return round(max(0.0, (float) ($m['price_gross'] ?? $m['base_price_gross'] ?? 0.0)), 2);
            }
        }
        return 0.0;
    }
    /** @return list<string> */
    public function shippableCountries(): array {
        $raw = $this->readString('shop.shippable_countries', 'SHOP_SHIPPABLE_COUNTRIES', '');
        $parsed = [];
        foreach ($raw !== '' ? explode(',', $raw) : [] as $part) {
            $code = strtoupper(trim($part));
            if (preg_match('/^[A-Z]{2}$/', $code) === 1 && !in_array($code, $parsed, true)) { $parsed[] = $code; }
        }
        if ($parsed !== []) { return $parsed; }
        $cfg = SqlShopShippingAndPaymentMethodRepository::loadDefaults()['shippable_countries'] ?? null;
        return is_array($cfg) && $cfg !== []
            ? array_values(array_map('strval', $cfg)) : self::DEFAULT_SHIPPABLE_COUNTRIES;
    }
    public function requireTermsAcceptance(): bool { return $this->readBool('shop.require_terms_acceptance', true); }
    public function requireEmailVerificationBeforeLogin(): bool {
        return $this->readBool('shop.require_email_verification_before_login', true);
    }
    public function b2bVatLinkMode(): string {
        $mode = strtolower(trim($this->readString('shop.b2b_vat_link_mode', '', 'manual_crm_approval')));
        return in_array($mode, ['manual_crm_approval', 'auto_link_verified_email'], true)
            ? $mode : 'manual_crm_approval';
    }
    public function b2bQuoteRepriceOnQuantityChange(): bool {
        return $this->readBool('shop.b2b_quote_reprice_on_quantity_change', true);
    }
    public function cookieBannerEnabled(): bool { return $this->readBool('shop.cookie_banner_enabled', true); }
    public function wishlistEnabled(): bool { return $this->readBool('shop.wishlist_enabled', true); }
    public function newsletterDoiTtlHours(): int { return $this->retentionPolicy()->newsletterDoiTtlHours; }
    public function newsletterUnsubTokenTtlHours(): int { return $this->retentionPolicy()->newsletterUnsubTtlHours; }
    public function newsletterUnsubscribeLinkTtlDays(): int {
        return $this->retentionPolicy()->newsletterUnsubLinkTtlDays;
    }
    public function newsletterDefaultLanguage(): string {
        $fb = $this->readString('newsletter.default_language', '', 'en');
        $raw = strtolower(trim($this->readString('shop.newsletter_default_language', '', $fb)));
        return in_array($raw, $this->allowedLocales(), true) ? $raw : 'en';
    }
    public function newsletterSendLifecycleNotices(): bool {
        return $this->readBool('shop.newsletter_send_lifecycle_notices', false);
    }
    public function newsletterResendCooldownSeconds(): int {
        $raw = (int) $this->readString('shop.newsletter_resend_cooldown_seconds', '', '120');
        return ($raw >= 10 && $raw <= 3600) ? $raw : 120;
    }
    public function newsletterDefaultCategory(): string {
        $raw = trim($this->readString('shop.newsletter_default_category', '', 'Store News'));
        $parsed = \App\Modules\Shop\Newsletter\Domain\Service\CampaignPublicNameListParser::parse($raw);
        return $parsed[0] ?? 'Store News';
    }
    public function operationalPolicy(): StorefrontOperationalPolicy {
        return $this->operationalCache ??= StorefrontOperationalPolicy::fromSettings($this->loadSettings());
    }
    private function op(): StorefrontOperationalPolicy { return $this->operationalPolicy(); }
    public function loyaltyEnabled(): bool { return $this->op()->loyaltyEnabled; }
    public function loyaltyMinOrderGross(): float { return $this->op()->loyaltyMinOrderGross; }
    public function loyaltyPointsDivisor(): float { return $this->op()->loyaltyPointsDivisor; }
    public function loyaltyCashbackRate(): float { return $this->op()->loyaltyCashbackRate; }
    public function ewalletEscrowDays(): int { return $this->op()->ewalletEscrowDays; }
    public function returnEwalletBonusRate(): float { return $this->op()->returnEwalletBonusRate; }
    public function orderGraceWindowMinutes(): int { return $this->op()->orderGraceWindowMinutes; }
    public function calendarCheckoutHoldMinutes(): int { return $this->op()->calendarCheckoutHoldMinutes; }
    public function defaultAppointmentDurationMinutes(): int { return $this->op()->defaultAppointmentDurationMinutes; }
    public function returnWindowDays(): int { return $this->op()->returnWindowDays; }
    public function b2bRfqValidityDays(): int { return $this->op()->b2bRfqValidityDays; }
    public function sharedCartTtlHours(): int { return $this->op()->sharedCartTtlHours; }
    public function catalogPerPage(): int { return $this->op()->catalogPerPage; }
    public function ordersPerPage(): int { return $this->op()->ordersPerPage; }
    public function passwordMinLength(): int { return $this->op()->passwordMinLength; }
    public function abandonedCartMinHours(): int { return $this->op()->abandonedCartMinHours; }
    public function abandonedCartMaxHours(): int { return $this->op()->abandonedCartMaxHours; }
    public function abandonedCartBatchLimit(): int { return $this->op()->abandonedCartBatchLimit; }
    public function reviewInviteMinDays(): int { return $this->op()->reviewInviteMinDays; }
    public function reviewInviteMaxDays(): int { return $this->op()->reviewInviteMaxDays; }
    public function reviewInviteBatchLimit(): int { return $this->op()->reviewInviteBatchLimit; }
    public function searchBoostWeight(string $type): int { return $this->op()->searchBoostFor($type); }
    public function termsPageSlug(string $loc = 'en'): string { return $this->slug('terms', 'terms', $loc); }
    public function privacyPageSlug(string $loc = 'en'): string {
        return $this->slug('privacy', 'privacy-policy', $loc);
    }
    public function privacyUrl(string $loc = 'en'): string { return self::SHOP_PREFIX . $this->privacyPageSlug($loc); }
    public function newsletterUnsubscribeUrl(): string { return '/shop/newsletter/unsubscribe'; }
    public function withdrawalUrl(string $loc = 'en'): string { unset($loc); return ''; }
    public function accessibilityUrl(string $loc = 'en'): string {
        return strtolower(trim($loc)) === 'pl' ? '/shop/deklaracja-dostepnosci' : '/shop/accessibility-statement';
    }
    public function returnsPageSlug(string $loc = 'en'): string {
        return $this->slug('returns', 'returns-and-complaints', $loc);
    }
    public function shippingPageSlug(string $loc = 'en'): string {
        return $this->slug('shipping', 'shipping-and-payments', $loc);
    }
    public function contactPageSlug(string $loc = 'en'): string { return $this->slug('contact', 'contact', $loc); }
    public function aboutPageSlug(string $loc = 'en'): string { return $this->localizeSlug('about-us', $loc); }
    private function slug(string $type, string $default, string $loc): string {
        return $this->localizeSlug($this->readString('shop.' . $type . '_page_slug', '', $default), $loc);
    }
    public function toSellerPdfArray(): array
    {
        $id = $this->identity();
        return [
            'name' => $this->displayCompanyName(), 'vat_id' => $id['company_tax_id'],
            'tax_id' => $id['company_tax_id'], 'krs' => $id['company_krs'],
            'regon' => $id['company_regon'], 'bdo' => $id['company_bdo'],
            'street' => $id['company_street'], 'postal_code' => $id['company_postal_code'],
            'city' => $id['company_city'], 'country' => $id['company_country'],
            'country_display' => $id['company_country_display'], 'email' => $id['contact_email'],
            'phone' => $id['contact_phone'], 'website' => $id['company_website'],
            'iban' => $id['bank_iban'], 'logo_url' => $id['logo_url'],
        ];
    }
    public function retentionPolicy(): StorefrontRetentionPolicy {
        return StorefrontRetentionPolicy::fromSettings($this->loadSettings());
    }
    /** @return array<string, mixed> */
    public function toTwigArray(string $locale = 'en'): array
    {
        $slugs = [
            'terms' => $this->termsPageSlug($locale), 'privacy' => $this->privacyPageSlug($locale),
            'returns' => $this->returnsPageSlug($locale), 'shipping' => $this->shippingPageSlug($locale),
            'contact' => $this->contactPageSlug($locale), 'about' => $this->aboutPageSlug($locale),
        ];
        $ops = $this->operationalPolicy();
        $id = $this->identity();
        $identityExport = array_diff_key($id, ['logo' => true]);

        return array_merge($identityExport, [
            'app_name' => $this->appName(), 'currency' => $this->defaultCurrency(),
            'price_display_mode' => $this->priceDisplayMode(), 'timezone' => $this->timezone(),
            'default_locale' => $this->defaultLocale(), 'default_country' => $this->defaultCountry(),
            'shippable_countries' => $this->shippableCountries(), 'allowed_locales' => $this->allowedLocales(),
            'display_company_name' => $this->displayCompanyName(), 'brand_name' => $this->brandName(),
            'company_nip' => $id['company_tax_id'], 'returns_email' => $this->returnsEmail(),
            'ticket_return_category_enabled' => $this->ticketReturnCategoryEnabled(),
            'support_hours' => $this->supportHours(), 'has_seller_address' => $this->hasSellerAddress(),
            'has_seller_identity' => $this->hasSellerIdentity(),
            'free_shipping_threshold' => $this->freeShippingThreshold(),
            'shipping_courier_price' => $this->shippingCourierPrice(),
            'shipping_locker_price' => $this->shippingLockerPrice(),
            'shipping_express_price' => $this->shippingExpressPrice(),
            'require_terms_acceptance' => $this->requireTermsAcceptance(),
            'cookie_banner_enabled' => $this->cookieBannerEnabled(), 'wishlist_enabled' => $this->wishlistEnabled(),
            'terms_slug' => $slugs['terms'], 'privacy_slug' => $slugs['privacy'], 'returns_slug' => $slugs['returns'],
            'shipping_slug' => $slugs['shipping'], 'contact_slug' => $slugs['contact'], 'about_slug' => $slugs['about'],
            'terms_url' => self::SHOP_PREFIX . $slugs['terms'], 'privacy_url' => self::SHOP_PREFIX . $slugs['privacy'],
            'returns_url' => self::SHOP_PREFIX . $slugs['returns'],
            'shipping_url' => self::SHOP_PREFIX . $slugs['shipping'],
            'contact_url' => self::SHOP_PREFIX . $slugs['contact'], 'about_url' => self::SHOP_PREFIX . $slugs['about'],
            'terms_modal_url' => self::LEGAL_PREFIX . $slugs['terms'],
            'privacy_modal_url' => self::LEGAL_PREFIX . $slugs['privacy'],
            'returns_modal_url' => self::LEGAL_PREFIX . $slugs['returns'],
            'newsletter_default_category' => $this->newsletterDefaultCategory(),
            'newsletter_default_language' => $this->newsletterDefaultLanguage(),
            'newsletter_unsubscribe_url' => '/shop/newsletter/unsubscribe', 'theme_preset' => $this->themePreset(),
            'withdrawal_url' => $this->withdrawalUrl($locale), 'accessibility_url' => $this->accessibilityUrl($locale),
            'eu_oss_enabled' => $this->euOssEnabled(), 'seo_schema_context_url' => $this->seoSchemaContextUrl(),
            'entity_role_type' => $this->entityRoleType(), 'contact_display_scope' => $this->contactDisplayScope(),
            'seo_same_as_urls' => $this->seoSameAsUrls(),
            'seo_social_links' => SiteIdentitySchemaBuilder::buildSocialLinksForFooter($this->seoSameAsUrls()),
            'seo_software_application_category' => $this->seoSoftwareApplicationCategory(),
            'shipping_cutoff' => $this->shippingCutoffInfo(),
            'password_min_length' => $ops->passwordMinLength, 'return_window_days' => $ops->returnWindowDays,
            'return_ewallet_bonus_rate' => $ops->returnEwalletBonusRate,
            'return_ewallet_bonus_pct' => (int) round($ops->returnEwalletBonusRate * 100),
            'order_grace_window_minutes' => $ops->orderGraceWindowMinutes, 'catalog_per_page' => $ops->catalogPerPage,
            'orders_per_page' => $ops->ordersPerPage, 'loyalty_enabled' => $ops->loyaltyEnabled,
            'operational' => $ops->toArray(), 'retention' => $this->retentionPolicy()->toArray(),
        ]);
    }
    /** @return EffectiveMerchantIdentity */
    private function identity(): array {
        return $this->identityCache ??= StorefrontStructureIdentityResolver::resolveMerchantIdentity(
            $this->layoutRepository?->fetchStorefrontIdentityStructureRow(),
            $this->loadSettings(), self::DEFAULT_LOGO_ON_LIGHT, self::DEFAULT_LOGO_ON_DARK
        );
    }
    private function localizeSlug(string $slug, string $locale): string {
        $cleanSlug = trim($slug, '/ ');
        if (strtolower(trim($locale)) === 'en' && isset(self::DEFAULT_EN_SLUGS[$cleanSlug])) {
            return self::DEFAULT_EN_SLUGS[$cleanSlug];
        }
        return $cleanSlug !== '' ? $cleanSlug : 'terms';
    }
    private function readScoped(string $key, string $envKey = ''): string {
        return $this->readString('shop.' . $key, '', '') ?: $this->readString($key, $envKey, '');
    }
    private function readString(string $key, string $envKey, string $default): string {
        $resolved = StorefrontStructureIdentityResolver::readSettingOrEnv($this->loadSettings(), $key, $envKey);
        return $resolved !== '' ? $resolved : $default;
    }
    private function readBool(string $key, bool $default): bool {
        $settings = $this->loadSettings();
        if (!array_key_exists($key, $settings) || $settings[$key] === '') {
            return $default;
        }
        return in_array(strtolower($settings[$key]), ['1', 'true', 'yes', 'on'], true);
    }
    /** @return array<string, string> */
    private function loadSettings(): array {
        return $this->settingsCache ??= array_merge(
            $this->layoutRepository?->fetchStorefrontSettingsMap() ?? [], $this->overrides
        );
    }
}
