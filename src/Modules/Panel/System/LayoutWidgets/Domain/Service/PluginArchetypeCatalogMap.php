<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\LayoutWidgets\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Static declarative archetype metadata tables for `PluginArchetypeRegistry`.
 *
 * @package App\Modules\Panel\System\LayoutWidgets\Domain\Service
 */
final readonly class PluginArchetypeCatalogMap
{
    private const string ROUTE_PRODUCTS = '/products';
    private const string LABEL_MANAGE_PRODUCTS = 'Manage Products';
    private const string ROUTE_PAGES = '/cms-pages';
    private const string LABEL_MANAGE_PAGES = 'Manage Pages';
    private const string ROUTE_SETTINGS_PARAMS = '/settings/parameters';

    /** @var array<string, array{0: string, 1: string, 2: list<string>}> */
    public const array STRUCTURED_MAP = [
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
    public const array DYNAMIC_MAP = [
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
            self::ROUTE_PAGES, self::LABEL_MANAGE_PAGES,
            ['default', 'cards', 'card', 'compact'], ['limit', 'root_category', 'schema_type'],
        ],
        'article_toc' => [
            'bi bi-list-nested',
            'Dynamic Article Table of Contents with ScrollSpy, reading progress, and section switcher.',
            self::ROUTE_PAGES, self::LABEL_MANAGE_PAGES,
            ['card', 'default', 'inline', 'compact'],
            ['default_mode', 'min_headings', 'show_progress', 'collapsible_subheadings'],
        ],
        'article_prev_next' => [
            'bi bi-arrow-left-right',
            'Previous and Next adjacent article navigation cards for CMS & Knowledge Base pages.',
            self::ROUTE_PAGES, self::LABEL_MANAGE_PAGES,
            ['default', 'card', 'compact'], [],
        ],
        'categories_tree' => [
            'bi bi-diagram-3', 'Renders N-level category/subcategory or Knowledge Base tree starting from any root.',
            '/categories', 'Manage Categories', ['default', 'tiles', 'compact', 'kb_sidebar', 'docs_sidebar'],
            [
                'mode', 'root_category_id', 'max_depth', 'show_articles_in_tree',
                'show_counts', 'show_empty_categories', 'expand_mode',
            ],
        ],
        'release_feed' => [
            'bi bi-box-seam-fill',
            'Fetches, parses, and caches the latest software release version and downloadable artifacts.',
            '/automation/integrations', 'Manage Integrations',
            ['default', 'badge', 'download_card', 'compact_bar'],
            [
                'integration_id', 'source_url', 'parser_driver', 'include_prereleases',
                'cache_ttl', 'fallback_label', 'fallback_releases_url', 'cli_template',
            ],
        ],
        'google_tag' => [
            'bi bi-google',
            'Injects Google Tag Manager (GTM-*) or Google Tag (G-* / GT-* / AW-*) into <head> with CSP & Consent Mode.',
            self::ROUTE_SETTINGS_PARAMS, 'Edit Store Settings',
            ['default'],
            ['tag_id', 'loader_mode', 'consent_mode', 'render_noscript', 'data_layer_name', 'integration_id'],
        ],
        'store_identity' => [
            'bi bi-building-check', 'Displays seller legal identity, address, Tax ID, and contact data from Settings.',
            self::ROUTE_SETTINGS_PARAMS, 'Edit Store Settings', ['default', 'compact'], [],
        ],
        'newsletter' => [
            'bi bi-envelope-paper-heart',
            'GDPR double-opt-in newsletter subscription widget connected to Shop Newsletter.',
            self::ROUTE_SETTINGS_PARAMS, 'Configure Newsletter',
            ['default', 'compact', 'footer_form', 'inline', 'announcement_bar', 'support_hotline'],
            ['campaign_names', 'form_fields'],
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
        'cms_form' => [
            'bi bi-ui-checks-grid',
            'Embeds any declarative CMS Form page (lead, contact, ticket, inquiry) as a card or modal.',
            self::ROUTE_PAGES, self::LABEL_MANAGE_PAGES,
            ['card', 'modal'],
            ['slug', 'page_id', 'variant', 'show_trigger', 'trigger_label'],
        ],
        'b2b_lead_modal' => [
            'bi bi-person-plus',
            'Modal B2B lead and partner inquiry dialog triggered by #lead-modal CTAs and synced via #65 Workflows.',
            self::ROUTE_PAGES, self::LABEL_MANAGE_PAGES,
            ['default'],
            ['form_key', 'lead_type', 'campaign_public_name', 'show_message', 'show_newsletter'],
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
    public const array SYSTEM_MAP = [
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
        'task_queue_button' => [
            'bi bi-layers', 'Built-in workspace background task queue button and live progress drawer.',
            '/automation/queue', 'Manage Task Queue',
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

    /** @var array<string, string> */
    public const array BLOCK_CLASS_MAP = [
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
        'NavigationMenuBlock' => 'navigation_menu',
        'NavigationMenuPluginBlock' => 'navigation_menu',
        'NotificationBannerPluginBlock' => 'notification_banner',
        'FeaturedProductsWidgetBlock' => 'featured_products',
        'LatestArticlesWidgetBlock' => 'latest_articles',
        'ArticleTocPluginBlock' => 'article_toc',
        'ArticlePrevNextPluginBlock' => 'article_prev_next',
        'CategoriesTreeWidgetBlock' => 'categories_tree',
        'ReleaseFeedWidgetBlock' => 'release_feed',
        'GoogleTagPluginBlock' => 'google_tag',
        'PricingComparisonWidgetBlock' => 'pricing_comparison',
        'CalendarFilterSidebarPluginBlock' => 'calendar_filter_sidebar',
        'DocumentFoldersTreePluginBlock' => 'document_folders_tree',
        'StoreIdentityWidgetBlock' => 'store_identity',
        'NewsletterPluginBlock' => 'newsletter',
        'ContactFormPluginBlock' => 'contact_form',
        'CmsFormPluginBlock' => 'cms_form',
        'B2bLeadModalPluginBlock' => 'b2b_lead_modal',
        'ShippingPaymentMatrixPluginBlock' => 'shipping_payment_matrix',
        'PrivacyRetentionMatrixPluginBlock' => 'privacy_retention_matrix',
        'LanguageSwitcherPluginBlock' => 'language_switcher',
        'LanguageSwitcherWidgetBlock' => 'language_switcher',
        'AccessibilityControlsPluginBlock' => 'a11y_controls',
        'WorkspaceBreadcrumbsPluginBlock' => 'breadcrumbs',
        'BreadcrumbsPluginBlock' => 'breadcrumbs',
        'TaskQueuePluginBlock' => 'task_queue_button',
    ];
}
