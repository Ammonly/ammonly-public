-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Profile Layout Widgets: Shop (Target Tier 4: Baseline Clean-Install Widgets)
-- ============================================================================

INSERT INTO `t3_core_layout_widgets` (
    `widget_key`, `owner_module_id`, `plugin_type`, `widget_type`, `title`, `show_title`, `heading_tag`,
    `position_code`, `theme_name`, `display_variant`, `chrome`, `block_class`,
    `params_json`, `language_code`, `view_access`, `menu_assignment`, `assigned_menu_ids`,
    `sort_order`, `is_active`, `special_access`, `owner`, `created_by`
) VALUES
    ('ui_shop_notification_banner', 1050, 'ui_shell', 'notification_banner',
     'CMS Scheduled Notifications Bar', 0, 'h6',
     'announcement-bar', '*', 'inline_bar', 'raw',
     'App\\Plugins\\Shell\\NotificationBanner\\Presentation\\Block\\NotificationBannerPluginBlock',
     NULL, '*', 'guest', 'all', NULL, 1, 1, 1, 1, 1),
    ('storefront_hero_main_en', 1081, 'layout_block', 'hero_banner', 'CMS Hero Banner', 0, 'h1',
     'hero-banner', '*', 'default', 'raw',
     'App\\Plugins\\Content\\HeroBanner\\Presentation\\Block\\HeroBannerWidgetBlock',
     CONCAT(
         '{"badge_lead":"Online Store & B2B Portal","badge_tag":"B2C & B2B",',
         '"title_lead":"Products & Services","title_accent":"Integrated with Workspace",',
         '"subtitle":"Fast order fulfillment, automated VAT invoicing, online availability, and B2B pricing.",',
         '"primary_cta_label":"Browse Products","primary_cta_url":"/cms/products",',
         '"secondary_cta_label":"Categories","secondary_cta_url":"#categories",',
         '"metrics":[{"value":"24h","label":"Fast Dispatch"},{"value":"B2B & B2C","label":"VAT Invoices"},',
         '{"value":"14 days","label":"Online RMA"}]}'
     ),
     'en', 'guest', 'selected', '4110', 1, 1, 1, 1, 1),
    ('storefront_home_pillars_en', 1081, 'layout_block', 'feature_pillars', 'CMS Trust Pillars', 0, 'h3',
     'home-top', '*', 'card', 'raw',
     'App\\Plugins\\Content\\FeaturePillars\\Presentation\\Block\\FeaturePillarsWidgetBlock',
     CONCAT(
         '{"columns":4,"pillars":[',
         '{"icon":"bi bi-truck","title":"Fast Fulfillment","description":"Tracked courier & locker dispatch"},',
         '{"icon":"bi bi-receipt-cutoff","title":"Automated VAT Invoices","description":"Instant B2C & EU VIES B2B"},',
         '{"icon":"bi bi-arrow-return-left","title":"14-Day Easy Returns","description":"Online RMA & warranty"},',
         '{"icon":"bi bi-headset","title":"Dedicated Support","description":"Direct inquiry & product chat"}',
         ']}'
     ),
     'en', 'guest', 'selected', '4110', 1, 1, 1, 1, 1),
    ('storefront_footer_about_en', 1081, 'layout_block', 'custom_html', 'About Our Store & Contact', 0, 'h6',
     'footer-about', '*', 'default', 'raw',
     'App\\Plugins\\Content\\CustomHtml\\Presentation\\Block\\CustomHtmlWidgetBlock',
     CONCAT(
         '{"html":"<p class=\\"small shop-text-muted lh-base mb-3\\">',
         'Modern B2C &amp; B2B online store powered by Ammonly CMS &amp; Workspace with automated invoicing, ',
         'customer portal, and transparent RMA support.</p>"}'
     ),
     'en', 'guest', 'all', NULL, 1, 1, 1, 1, 1),
    ('ui_shop_google_tag', 1081, 'seo', 'google_tag', 'Google Tag / Tag Manager', 0, 'h6',
     'head-scripts', '*', 'default', 'raw',
     'App\\Plugins\\Seo\\GoogleTag\\Presentation\\Block\\GoogleTagPluginBlock',
     '{"tag_id":"","loader_mode":"auto","consent_mode":1,"render_noscript":1}',
     '*', 'guest', 'all', NULL, 1, 0, 1, 1, 1),
    ('ui_shop_newsletter_widget', 146, 'commerce', 'newsletter', 'CMS Newsletter Subscription', 0, 'h3',
     'home-bottom', '*', 'inline', 'raw',
     'App\\Plugins\\Forms\\Newsletter\\Presentation\\Block\\NewsletterPluginBlock',
     '{"campaign_names":"Store News","form_fields":"","source":"cms_plugin"}',
     '*', 'guest', 'all', NULL, 10, 0, 1, 1, 1),
    ('ui_shop_b2b_lead_modal', 146, 'commerce', 'b2b_lead_modal', 'B2B Lead & Partner Inquiry Modal', 0, 'h3',
     'debug', '*', 'default', 'raw',
     'App\\Plugins\\Forms\\B2bLeadModal\\Presentation\\Block\\B2bLeadModalPluginBlock',
     CONCAT(
         '{"form_key":"partner_application","lead_type":"partner",',
         '"campaign_public_name":"","show_message":1,"show_newsletter":0}'
     ),
     '*', 'guest', 'all', NULL, 11, 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `owner_module_id` = VALUES(`owner_module_id`),
    `block_class` = IF(
        `block_class` LIKE 'App\\\\Modules\\\\%' OR `block_class` LIKE 'App\\\\Core\\\\%',
        VALUES(`block_class`),
        `block_class`
    );
