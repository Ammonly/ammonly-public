<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\LayoutWidgets\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative registry classifying UI & CMS plugins (`layout_widgets`) into visual editor archetypes:
 *   - `html_content`: Editable rich HTML blocks with snippets, store tokens, and live preview.
 *   - `structured_visual`: Structured JSON blocks with dedicated visual card/CTA builders.
 *   - `dynamic_config`: Data-driven blocks backed by other domain modules (Menu, Catalog, Pages).
 *   - `system_fixed`: Built-in PHP shell/storefront controls with placement/variant toggles only.
 *
 * @package App\Modules\Admin\LayoutWidgets\Domain\Service
 */
final readonly class PluginArchetypeRegistry
{
    public const string MODE_HTML_CONTENT = 'html_content';
    public const string MODE_STRUCTURED_VISUAL = 'structured_visual';
    public const string MODE_DYNAMIC_CONFIG = 'dynamic_config';
    public const string MODE_SYSTEM_FIXED = 'system_fixed';
    private const string ROUTE_PRODUCTS = '/products';
    private const string LABEL_MANAGE_PRODUCTS = 'Manage Products';
    private const string ROUTE_SETTINGS_PARAMS = '/settings/parameters';

    /** @var array<string, array{0: string, 1: string, 2: list<string>}> */
    private const array STRUCTURED_MAP = [
        'hero_banner' => [
            'bi bi-stars',
            'Storefront hero stage & accessible slider with headline, CTA buttons, media, and metrics.',
            ['default', 'clean_commerce', 'orbital_3d', 'editorial_lookbook', 'bento_mosaic', 'wcag_clean', 'slider'],
        ],
        'feature_pillars' => [
            'bi bi-grid-1x2', 'Multi-column trust & benefit pillars or USP strip with icons, headings, and copy.',
            ['card', 'default', 'compact', 'usp_bar'],
        ],
        'promo_banner' => [
            'bi bi-megaphone', 'Promotional banner or 2-3 tile grid with split media, countdown badge, and CTA button.',
            ['default', 'card', 'minimal', 'split'],
        ],
        'announcement_bar' => [
            'bi bi-broadcast', 'Top storefront announcement strip with rotating messages, dismiss, shipping & CTA.',
            ['inline_bar', 'default', 'compact'],
        ],
        'usp_bar' => [
            'bi bi-patch-check', 'Horizontal storefront USP & trust benefits bar with icons and concise value props.',
            ['default', 'compact', 'card'],
        ],
        'testimonials' => [
            'bi bi-chat-quote', 'Accessible customer reviews & testimonials carousel or grid with star ratings.',
            ['default', 'carousel', 'grid', 'compact'],
        ],
        'faq_accordion' => [
            'bi bi-question-circle', 'Native accessible FAQ accordion built with expandable disclosure panels.',
            ['default', 'card', 'compact'],
        ],
        'media_text_split' => [
            'bi bi-layout-split', 'Reversible 50/50 split showcase combining image or video with copy and CTA.',
            ['default', 'reversed', 'card'],
        ],
        'lookbook_hotspots' => [
            'bi bi-bullseye', 'Interactive Shop-the-Look image with accessible product hotspot pins and popovers.',
            ['default', 'card'],
        ],
        'pricing_comparison' => [
            'bi bi-table', 'Configurable plan & license comparison matrix synced with Net/Gross and store currencies.',
            ['default', 'cards_only', 'matrix_only', 'compact'],
        ],
    ];

    /** @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: list<string>, 5: list<string>}> */
    private const array DYNAMIC_MAP = [
        'navigation_menu' => [
            'bi bi-menu-button-wide',
            'Renders navigation items managed in the Menu module for the active tier.',
            '/system/menu', 'Open Menu Manager',
            ['default', 'vertical_sidebar', 'horizontal_navbar', 'footer_links'], ['menu_location'],
        ],
        'notification_banner' => [
            'bi bi-bell',
            'Displays active scheduled notifications and storefront announcement banners.',
            '/system/notifications', 'Manage Notifications',
            ['default', 'inline_bar', 'compact'], ['limit'],
        ],
        'featured_products' => [
            'bi bi-bag-star',
            'Displays featured storefront products in grid, carousel, or compact layout.',
            self::ROUTE_PRODUCTS, self::LABEL_MANAGE_PRODUCTS,
            ['default', 'grid', 'carousel', 'compact', 'card'], ['limit', 'columns'],
        ],
        'home_merchandising_tabs' => [
            'bi bi-collection',
            'Tabbed Featured, New Arrivals, Bestsellers, and Promotions storefront section.',
            self::ROUTE_PRODUCTS, self::LABEL_MANAGE_PRODUCTS,
            ['default', 'carousel', 'grid'], ['limit'],
        ],
        'recently_viewed' => [
            'bi bi-clock-history',
            'Horizontal scroll-snap carousel of recently viewed catalog products.',
            self::ROUTE_PRODUCTS, self::LABEL_MANAGE_PRODUCTS,
            ['default', 'carousel', 'compact'], ['limit'],
        ],
        'flash_sale_countdown' => [
            'bi bi-lightning-charge',
            'Live flash-sale countdown ticker driven by product sale dates or explicit deadline.',
            self::ROUTE_PRODUCTS, 'Manage Promotions',
            ['default', 'banner', 'compact'], ['deadline', 'limit'],
        ],
        'brand_marquee' => [
            'bi bi-award',
            'Authorized brands and suppliers logo strip or grid backed by Shop Suppliers.',
            '/suppliers', 'Manage Suppliers',
            ['default', 'grid', 'compact'], ['limit'],
        ],
        'latest_articles' => [
            'bi bi-journal-richtext',
            'Lists recently published CMS pages and articles as cards or compact list.',
            '/shop-pages', 'Manage Pages',
            ['default', 'cards', 'card', 'compact'], ['limit'],
        ],
        'categories_tree' => [
            'bi bi-diagram-3', 'Renders N-level category/subcategory or Knowledge Base tree starting from any root.',
            '/categories', 'Manage Categories', ['default', 'tiles', 'compact', 'kb_sidebar', 'docs_sidebar'],
            ['mode', 'root_category_id', 'max_depth', 'show_articles_in_tree', 'show_counts', 'expand_mode'],
        ],
        'store_identity' => [
            'bi bi-building-check', 'Displays seller legal identity, address, Tax ID, and contact data from Settings.',
            self::ROUTE_SETTINGS_PARAMS, 'Edit Store Settings', ['default', 'compact'], [],
        ],
        'newsletter' => [
            'bi bi-envelope-paper-heart',
            'GDPR double-opt-in newsletter subscription widget connected to Shop Newsletter.',
            self::ROUTE_SETTINGS_PARAMS, 'Configure Newsletter',
            ['default', 'compact', 'footer_form', 'inline', 'announcement_bar', 'support_hotline'], ['category_code'],
        ],
        'checkout_trust' => [
            'bi bi-shield-lock',
            'Checkout trust guarantees, local payment method badges, post-order help & cross-sell cards.',
            self::ROUTE_SETTINGS_PARAMS, 'Configure Checkout Trust',
            ['trust_badges', 'default', 'compact_ssl', 'post_order_help', 'cross_sell'],
            ['return_days', 'payment_methods'],
        ],
        'contact_form' => [
            'bi bi-chat-square-text',
            'Interactive customer contact form with anti-spam protection.',
            self::ROUTE_SETTINGS_PARAMS, 'Configure Contact Details',
            ['default', 'card'], [],
        ],
        'shipping_payment_matrix' => [
            'bi bi-truck',
            'Live table of active shipping carriers and payment methods from Shop settings.',
            '/settings/shipping-methods', 'Manage Shipping & Payments',
            ['default'], [],
        ],
        'privacy_retention_matrix' => [
            'bi bi-shield-check', 'Automated GDPR retention schedule table derived from Shop configuration.',
            self::ROUTE_SETTINGS_PARAMS, 'Configure Retention Policy', ['default'], [],
        ],
        'calendar_filter_sidebar' => [
            'bi bi-sliders', 'Workspace Calendar Filter panel (sidebar-right / workspace-left) with 1000+ user scopes.',
            '/calendar', 'Open Calendar', ['default', 'compact', 'wcag'], [],
        ],
        'document_folders_tree' => [
            'bi bi-folder2-open', 'Hierarchical Document Folders explorer (sidebar-right / workspace-left).',
            '/documents', 'Open Documents', ['default', 'compact', 'wcag'], [],
        ],
        'map_tools_sidebar' => [
            'bi bi-geo-alt', 'Maps geocoding search, A-to-B routing, TSP trip optimizer & hierarchy sidebar.',
            '/maps', 'Open Maps', ['default', 'compact', 'wcag'], [],
        ],
    ];

    /** @var array<string, array{0: string, 1: string, 2?: string, 3?: string}> */
    private const array SYSTEM_MAP = [
        'language_switcher' => [
            'bi bi-translate', 'Built-in language selector powered by Languages & Translations.',
            '/system/languages', 'Manage Languages',
        ],
        'a11y_controls' => ['bi bi-universal-access', 'Built-in font scale, contrast, and WCAG 2.2 AAA controls.'],
        'template_switcher' => [
            'bi bi-palette2', 'Built-in shell template switcher for guest and workspace themes.',
            '/system/view-templates', 'Manage Templates',
        ],
        'device_mode_switcher' => ['bi bi-display', 'Built-in desktop/tablet/mobile display mode switcher.'],
        'brand_identity' => [
            'bi bi-award', 'Application brand identity and logo sourced from System Parameters.',
            self::ROUTE_SETTINGS_PARAMS, 'Edit Brand Settings',
        ],
        'storefront_brand' => [
            'bi bi-shop', 'Storefront brand logo and home link sourced from Shop Settings.',
            self::ROUTE_SETTINGS_PARAMS, 'Edit Storefront Brand',
        ],
        'breadcrumbs' => ['bi bi-signpost-split', 'Universal workspace breadcrumbs trail and view mode switcher.'],
        'global_search' => ['bi bi-search', 'Built-in global search bar with live autocomplete.'],
        'search_box' => ['bi bi-search', 'Built-in storefront catalog search input.'],
        'cart_indicator' => ['bi bi-cart3', 'Built-in storefront mini-cart counter and drawer trigger.'],
        'b2b_controls' => ['bi bi-briefcase', 'Built-in B2B net/gross price toggle and currency selector.'],
        'account_menu' => ['bi bi-person-circle', 'Built-in customer account launcher and sign-in menu.'],
        'notifications_bell' => [
            'bi bi-bell', 'Built-in workspace notifications bell with live unread badge.',
            '/system/notifications', 'Manage Notifications',
        ],
        'user_profile_launcher' => ['bi bi-person-badge', 'Built-in user avatar and profile menu launcher.'],
        'logout_action' => ['bi bi-box-arrow-right', 'Built-in secure CSRF-protected sign-out button.'],
        'tier_switcher' => ['bi bi-layers', 'Built-in Panel/Helpdesk/CRM/Shop tier context switcher.'],
        'impersonation_switcher' => ['bi bi-person-check', 'Built-in administrator user impersonation switcher.'],
        'system_footer_status' => ['bi bi-activity', 'Built-in system footer version and runtime diagnostics strip.'],
        'sidebar_collapse_toggle' => ['bi bi-layout-sidebar', 'Built-in sidebar collapse and expand toggle button.'],
        'mobile_bottom_nav' => ['bi bi-phone', 'Built-in responsive mobile bottom navigation dock.'],
        'auth_login_form' => ['bi bi-shield-lock', 'Built-in authentication sign-in form with MFA and SSO.'],
        'tier_showcase' => ['bi bi-window-sidebar', 'Built-in guest login workspace showcase panel.'],
    ];

    /**
     * Resolves the visual editor archetype descriptor for a `layout_widgets` record.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public static function resolve(array $record): array
    {
        $widgetType = self::normalizeWidgetType($record);
        $blockClass = trim((string) ($record['block_class'] ?? ''));

        $isHtml = $widgetType === 'custom_html'
            || str_ends_with($blockClass, 'CustomHtmlWidgetBlock')
            || ($widgetType === '' && $blockClass === '');

        return match (true) {
            $isHtml => self::buildHtmlDescriptor(),
            isset(self::STRUCTURED_MAP[$widgetType]) => self::buildStructuredDescriptor($widgetType),
            isset(self::DYNAMIC_MAP[$widgetType]) => self::buildDynamicDescriptor($widgetType),
            default => self::buildSystemDescriptor($widgetType),
        };
    }

    /** @param array<string, mixed> $record */
    public static function extractHtmlContent(array $record): string
    {
        $direct = trim((string) ($record['content_html'] ?? ''));
        return $direct !== ''
            ? $direct : trim((string) (($p = self::extractParamsArray($record))['html'] ?? $p['content'] ?? ''));
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public static function extractParamsArray(array $record): array
    {
        foreach (['params_json', 'config_json'] as $key) {
            $raw = $record[$key] ?? null;
            if (is_array($raw)) {
                return $raw;
            }
            if (is_string($raw) && trim($raw) !== '' && is_array($decoded = json_decode($raw, true))) {
                return $decoded;
            }
        }
        return [];
    }

    /** @return list<string> */
    public static function allTypes(): array
    {
        return array_values(array_unique([
            'custom_html',
            ...array_keys(self::STRUCTURED_MAP),
            ...array_keys(self::DYNAMIC_MAP),
            ...array_keys(self::SYSTEM_MAP),
        ]));
    }

    /** @return array<string, array{label: string, tone: string, icon: string}> */
    public static function catalog(): array
    {
        return [
            self::MODE_HTML_CONTENT => ['label' => 'Editable HTML', 'tone' => 'primary', 'icon' => 'bi bi-code-square'],
            self::MODE_STRUCTURED_VISUAL => ['label' => 'Visual Block', 'tone' => 'info', 'icon' => 'bi bi-grid-1x2'],
            self::MODE_DYNAMIC_CONFIG => ['label' => 'Dynamic Module', 'tone' => 'success', 'icon' => 'bi bi-database'],
            self::MODE_SYSTEM_FIXED => ['label' => 'System Plugin', 'tone' => 'secondary', 'icon' => 'bi bi-cpu'],
        ];
    }

    /** @return array<string, mixed> */
    private static function buildHtmlDescriptor(): array
    {
        return [
            'editor_mode' => self::MODE_HTML_CONTENT, 'widget_type' => 'custom_html',
            'badge_label' => 'Editable HTML', 'badge_tone' => 'primary', 'icon' => 'bi bi-code-square',
            'summary' => 'Custom rich HTML block supporting snippets, store tokens, and live preview.',
            'schema_kind' => 'custom_html', 'source_url' => '', 'source_label' => '',
            'supported_variants' => ['default', 'card', 'minimal', 'wcag'],
            'config_fields' => [], 'supports_html' => true, 'supports_structured' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function buildStructuredDescriptor(string $widgetType): array
    {
        $meta = self::STRUCTURED_MAP[$widgetType];

        return [
            'editor_mode' => self::MODE_STRUCTURED_VISUAL, 'widget_type' => $widgetType,
            'badge_label' => 'Visual Block', 'badge_tone' => 'info', 'icon' => $meta[0],
            'summary' => $meta[1], 'schema_kind' => $widgetType,
            'source_url' => '', 'source_label' => '', 'supported_variants' => $meta[2],
            'config_fields' => [], 'supports_html' => false, 'supports_structured' => true,
        ];
    }

    /** @return array<string, mixed> */
    private static function buildDynamicDescriptor(string $widgetType): array
    {
        $meta = self::DYNAMIC_MAP[$widgetType];

        return [
            'editor_mode' => self::MODE_DYNAMIC_CONFIG, 'widget_type' => $widgetType,
            'badge_label' => 'Dynamic Module', 'badge_tone' => 'success', 'icon' => $meta[0],
            'summary' => $meta[1], 'schema_kind' => '',
            'source_url' => $meta[2], 'source_label' => $meta[3],
            'supported_variants' => $meta[4], 'config_fields' => $meta[5],
            'supports_html' => false, 'supports_structured' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function buildSystemDescriptor(string $widgetType): array
    {
        $sys = self::SYSTEM_MAP[$widgetType] ?? [
            'bi bi-plug',
            'Built-in system plugin controlled via placement, display variant, and visibility rules.',
        ];

        return [
            'editor_mode' => self::MODE_SYSTEM_FIXED,
            'widget_type' => $widgetType !== '' ? $widgetType : 'system_plugin',
            'badge_label' => 'System Plugin', 'badge_tone' => 'secondary',
            'icon' => $sys[0], 'summary' => $sys[1], 'schema_kind' => '',
            'source_url' => $sys[2] ?? '', 'source_label' => $sys[3] ?? '',
            'supported_variants' => ['default', 'compact', 'icon_only', 'pill', 'labeled', 'minimal', 'wcag'],
            'config_fields' => [], 'supports_html' => false, 'supports_structured' => false,
        ];
    }

    /** @param array<string, mixed> $record */
    private static function normalizeWidgetType(array $record): string
    {
        $explicit = strtolower(trim((string) ($record['widget_type'] ?? '')));
        if ($explicit !== '') {
            return $explicit;
        }
        $blockClass = trim((string) ($record['block_class'] ?? ''));
        $short = str_contains($blockClass, '\\')
            ? substr($blockClass, strrpos($blockClass, '\\') + 1)
            : $blockClass;

        return match ($short) {
            'CustomHtmlWidgetBlock' => 'custom_html',
            'HeroBannerWidgetBlock' => 'hero_banner',
            'FeaturePillarsWidgetBlock' => 'feature_pillars',
            'PromoBannerWidgetBlock' => 'promo_banner',
            'AnnouncementBarWidgetBlock' => 'announcement_bar',
            'UspBarWidgetBlock' => 'usp_bar',
            'BrandMarqueeWidgetBlock' => 'brand_marquee',
            'TestimonialsWidgetBlock' => 'testimonials',
            'RecentlyViewedWidgetBlock' => 'recently_viewed',
            'FlashSaleCountdownWidgetBlock' => 'flash_sale_countdown',
            'FaqAccordionWidgetBlock' => 'faq_accordion',
            'MediaTextSplitWidgetBlock' => 'media_text_split',
            'LookbookHotspotsWidgetBlock' => 'lookbook_hotspots',
            'HomeMerchandisingTabsWidgetBlock' => 'home_merchandising_tabs',
            'CheckoutTrustAndCrossSellPluginBlock' => 'checkout_trust',
            'NavigationMenuBlock', 'NavigationMenuPluginBlock' => 'navigation_menu',
            'NotificationBannerPluginBlock' => 'notification_banner',
            'FeaturedProductsWidgetBlock' => 'featured_products',
            'LatestArticlesWidgetBlock' => 'latest_articles',
            'CategoriesTreeWidgetBlock' => 'categories_tree',
            'PricingComparisonWidgetBlock' => 'pricing_comparison',
            'CalendarFilterSidebarPluginBlock' => 'calendar_filter_sidebar',
            'DocumentFoldersTreePluginBlock' => 'document_folders_tree',
            'StoreIdentityWidgetBlock' => 'store_identity',
            'NewsletterPluginBlock' => 'newsletter',
            'ContactFormPluginBlock' => 'contact_form',
            'ShippingPaymentMatrixPluginBlock' => 'shipping_payment_matrix',
            'PrivacyRetentionMatrixPluginBlock' => 'privacy_retention_matrix',
            'LanguageSwitcherPluginBlock', 'LanguageSwitcherWidgetBlock' => 'language_switcher',
            'AccessibilityControlsPluginBlock' => 'a11y_controls',
            'WorkspaceBreadcrumbsPluginBlock', 'BreadcrumbsPluginBlock' => 'breadcrumbs',
            default => '',
        };
    }
}
