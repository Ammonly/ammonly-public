<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$containerXlPrefix = '{"container_size":"container-xl",';
$containerXlBreadcrumbs = '{"container_size":"container-xl","show_breadcrumbs":true}';
$homeZones = '{"zones":["hero_banner","featured_categories","featured_products","featured_articles"]}';

return [
    [
        'id' => 15,
        'code' => 'shop_home_hybrid',
        'name' => 'Hybrid Storefront + CMS Magazine Home',
        'view_type' => 'shop_home',
        'target_scope' => 'shop',
        'layout_mode' => 'full_width',
        'twig_template' => 'shop/home.twig',
        'style_config_json' => $containerXlPrefix . '"show_featured_products":true,"show_featured_articles":true}',
        'widgets_enabled' => 1,
        'wysiwyg_html' => null,
        'layout_json' => $homeZones,
        'description' => 'Hybrid homepage combining featured eCommerce products with CMS featured articles.',
        'is_default' => 1,
        'is_active' => 1,
    ],
    [
        'id' => 16,
        'code' => 'shop_catalog_grid',
        'name' => 'Storefront Product Catalog - 3-Column Card Grid',
        'view_type' => 'shop_catalog',
        'target_scope' => 'shop',
        'layout_mode' => 'two_columns_8_4',
        'twig_template' => 'shop/catalog.twig',
        'style_config_json' => $containerXlPrefix . '"show_breadcrumbs":true,"columns":3}',
        'widgets_enabled' => 1,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["breadcrumbs","faceted_filters","product_grid","pagination"]}',
        'description' => 'Standard B2C/B2B product catalog grid with faceted sidebar filters.',
        'is_default' => 1,
        'is_active' => 1,
    ],
    [
        'id' => 17,
        'code' => 'shop_catalog_b2b_table',
        'name' => 'Storefront Product Catalog - High-Density B2B Wholesale Table',
        'view_type' => 'shop_catalog',
        'target_scope' => 'shop',
        'layout_mode' => 'full_width',
        'twig_template' => 'shop/catalog_b2b_table.twig',
        'style_config_json' => $containerXlPrefix . '"show_breadcrumbs":true,"show_sku":true}',
        'widgets_enabled' => 1,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["breadcrumbs","quick_search","b2b_order_table","pagination"]}',
        'description' => 'High-density B2B wholesale table template with SKU, net/gross prices, stock status, '
            . 'and instant cart quantity.',
        'is_default' => 0,
        'is_active' => 1,
    ],
    [
        'id' => 18,
        'code' => 'shop_product_detail',
        'name' => 'Storefront Single Product Card',
        'view_type' => 'shop_product',
        'target_scope' => 'shop',
        'layout_mode' => 'two_columns_8_4',
        'twig_template' => 'shop/product.twig',
        'style_config_json' => $containerXlPrefix . '"show_breadcrumbs":true,"show_reviews":true}',
        'widgets_enabled' => 1,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["breadcrumbs","product_gallery","product_buy_box",'
            . '"product_tabs","related_products"]}',
        'description' => 'Detailed product view with gallery, variant selector, specifications, and customer reviews.',
        'is_default' => 1,
        'is_active' => 1,
    ],
    [
        'id' => 19,
        'code' => 'shop_category_view',
        'name' => 'Storefront Product Category View',
        'view_type' => 'shop_category',
        'target_scope' => 'shop',
        'layout_mode' => 'two_columns_8_4',
        'twig_template' => 'shop/category.twig',
        'style_config_json' => $containerXlBreadcrumbs,
        'widgets_enabled' => 1,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["breadcrumbs","category_header","product_grid"]}',
        'description' => 'Storefront product and service category view template.',
        'is_default' => 1,
        'is_active' => 1,
    ],
    [
        'id' => 20,
        'code' => 'shop_services_catalog',
        'name' => 'Storefront Services Catalog',
        'view_type' => 'shop_services',
        'target_scope' => 'shop',
        'layout_mode' => 'full_width',
        'twig_template' => 'shop/services.twig',
        'style_config_json' => $containerXlBreadcrumbs,
        'widgets_enabled' => 1,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["breadcrumbs","services_grid"]}',
        'description' => 'Storefront catalog view for B2B and B2C services.',
        'is_default' => 1,
        'is_active' => 1,
    ],
    [
        'id' => 21,
        'code' => 'shop_cart_view',
        'name' => 'Storefront Shopping Cart - Standard 2-Column (8/4)',
        'view_type' => 'shop_cart',
        'target_scope' => 'shop',
        'layout_mode' => 'two_columns_8_4',
        'twig_template' => 'shop/cart.twig',
        'style_config_json' => $containerXlPrefix . '"sub_layout":"standard","show_breadcrumbs":true,'
            . '"show_stepper":true,"show_free_shipping_bar":true,"show_coupon_box":true,"show_trust_badges":true}',
        'widgets_enabled' => 1,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["cart-top","cart_items","cart_summary","cart-sidebar","cart-cross-sell"]}',
        'description' => 'Standard 2-column shopping cart with progress stepper, free shipping bar, '
            . 'coupon box, and cross-sell zone.',
        'is_default' => 1,
        'is_active' => 1,
    ],
    [
        'id' => 22,
        'code' => 'shop_checkout_view',
        'name' => 'Storefront Checkout Flow - Standard 2-Column',
        'view_type' => 'shop_checkout',
        'target_scope' => 'shop',
        'layout_mode' => 'two_columns_8_4',
        'twig_template' => 'shop/checkout.twig',
        'style_config_json' => $containerXlPrefix . '"header_variant":"minimal_checkout","show_topbar":false,'
            . '"sub_layout":"standard_two_column","show_breadcrumbs":false,'
            . '"show_stepper":true,"show_company_fields":true,"show_order_notes":true,"show_trust_badges":true}',
        'widgets_enabled' => 1,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["checkout-top","checkout_form","order_summary",'
            . '"checkout-sidebar","checkout-trust-badges"]}',
        'description' => 'Storefront 2-column checkout with step indicator, B2B VAT invoice toggle, '
            . 'payment methods, and trust badges.',
        'is_default' => 1,
        'is_active' => 1,
    ],
    [
        'id' => 23,
        'code' => 'shop_orders_view',
        'name' => 'Customer Order History View',
        'view_type' => 'shop_orders',
        'target_scope' => 'shop',
        'layout_mode' => 'two_columns_8_4',
        'twig_template' => 'shop/account/orders.twig',
        'style_config_json' => $containerXlBreadcrumbs,
        'widgets_enabled' => 0,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["account_sidebar","orders_table"]}',
        'description' => 'Customer portal order history and invoice download view.',
        'is_default' => 1,
        'is_active' => 1,
    ],
    [
        'id' => 24,
        'code' => 'shop_account_view',
        'name' => 'Customer Account Dashboard View',
        'view_type' => 'shop_account',
        'target_scope' => 'shop',
        'layout_mode' => 'two_columns_8_4',
        'twig_template' => 'shop/account/dashboard.twig',
        'style_config_json' => $containerXlBreadcrumbs,
        'widgets_enabled' => 0,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["account_sidebar","account_overview"]}',
        'description' => 'Customer portal profile and account overview template.',
        'is_default' => 1,
        'is_active' => 1,
    ],
    [
        'id' => 25,
        'code' => 'shop_cart_b2b',
        'name' => 'Storefront Shopping Cart - B2B Quick-Order Table',
        'view_type' => 'shop_cart',
        'target_scope' => 'shop',
        'layout_mode' => 'full_width',
        'twig_template' => 'shop/cart.twig',
        'style_config_json' => $containerXlPrefix . '"sub_layout":"b2b_quick_order","show_breadcrumbs":true,'
            . '"show_stepper":true,"show_free_shipping_bar":true,"show_coupon_box":true,"show_trust_badges":true}',
        'widgets_enabled' => 1,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["cart-top","b2b_quick_add","cart_items_table","cart_summary","cart-cross-sell"]}',
        'description' => 'High-density B2B wholesale cart with instant SKU quick-order bar, net/VAT breakdown, '
            . 'and bulk controls.',
        'is_default' => 0,
        'is_active' => 1,
    ],
    [
        'id' => 26,
        'code' => 'shop_checkout_distraction_free',
        'name' => 'Storefront Checkout - Distraction-Free 1-Page SSL',
        'view_type' => 'shop_checkout',
        'target_scope' => 'shop',
        'layout_mode' => 'distraction_free',
        'twig_template' => 'shop/checkout.twig',
        'style_config_json' => $containerXlPrefix . '"header_variant":"minimal_checkout",'
            . '"sub_layout":"distraction_free","show_topbar":false,"show_breadcrumbs":false,'
            . '"show_stepper":true,"show_company_fields":true,"show_order_notes":true,'
            . '"show_trust_badges":true,"show_footer":false}',
        'widgets_enabled' => 1,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["checkout_stepper","checkout_form","order_summary","checkout-trust-badges"]}',
        'description' => 'Conversion-optimized distraction-free checkout with minimal SSL header '
            . 'and hidden topbar/footer.',
        'is_default' => 0,
        'is_active' => 1,
    ],
    [
        'id' => 27,
        'code' => 'shop_order_confirmation_default',
        'name' => 'Storefront Order Confirmation & Next Steps',
        'view_type' => 'shop_order_confirmation',
        'target_scope' => 'shop',
        'layout_mode' => 'centered_narrow',
        'twig_template' => 'shop/order_confirmation.twig',
        'style_config_json' => $containerXlPrefix . '"show_breadcrumbs":false,"show_stepper":true,'
            . '"show_print_button":true,"show_next_steps_timeline":true}',
        'widgets_enabled' => 1,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["checkout_stepper","confirmation_card",'
            . '"next_steps_timeline","order-confirmation-bottom"]}',
        'description' => 'Post-purchase order confirmation template with step completion, fulfillment timeline, '
            . 'and print action.',
        'is_default' => 1,
        'is_active' => 1,
    ],
    [
        'id' => 28,
        'code' => 'shop_product_b2b_technical',
        'name' => 'Storefront Product - B2B Technical Datasheet',
        'view_type' => 'shop_product',
        'target_scope' => 'shop',
        'layout_mode' => 'two_columns_8_4',
        'twig_template' => 'shop/product.twig',
        'style_config_json' => '{"preset":"industrial-b2b","container_size":"container-xl",'
            . '"sub_layout":"b2b_datasheet","show_breadcrumbs":true,"show_omnibus":true,"show_b2b_net":true,'
            . '"show_specs":true,"show_faq":true,"show_reviews":true}',
        'widgets_enabled' => 1,
        'wysiwyg_html' => null,
        'layout_json' => '{"zones":["breadcrumbs","product_gallery","product_buy_box",'
            . '"product-below-buybox","product-bottom"]}',
        'description' => 'B2B technical product card highlighting net pricing, SKU, SLA specifications, '
            . 'and volume licensing.',
        'is_default' => 0,
        'is_active' => 1,
    ],
    [
        'id' => 29,
        'code' => 'shop_theme_orbital_pro',
        'name' => 'Storefront Pro — Clean Modern B2C & B2B',
        'view_type' => 'storefront_theme',
        'target_scope' => 'shop',
        'layout_mode' => 'full_width',
        'header_variant' => 'sticky',
        'container_width' => 'container-xl',
        'color_primary' => '#0284c7',
        'color_accent' => '#38bdf8',
        'font_family' => 'sans',
        'twig_template' => 'shop/layout.twig',
        'style_config_json' => '{"preset":"orbital-pro","theme_mode":"light","container_size":"container-xl",'
            . '"header_variant":"sticky","hero_variant":"orbital_3d","card_variant":"glass_tech",'
            . '"footer_variant":"columns_card","show_topbar":true,"show_header":true,"show_breadcrumbs":true,'
            . '"show_stepper":true,"show_free_shipping_bar":true,"show_trust_badges":true,"show_footer":true}',
        'widgets_enabled' => 1,
        'wysiwyg_html' => '<div class="tpl-zone tpl-zone--topbar">{{ zone.announcement_bar }}</div>'
            . '<header class="tpl-zone tpl-zone--header">{{ zone.sticky_glass_header }}</header>'
            . '<main class="tpl-zone tpl-zone--main">{{ zone.storefront_content }}</main>'
            . '<footer class="tpl-zone tpl-zone--footer">{{ zone.storefront_footer }}</footer>',
        'layout_json' => '{"zones":["announcement-bar","header","hero-banner","home-top","content-top",'
            . '"content-bottom","footer-about","footer-bottom"]}',
        'description' => 'Clean neutral reference B2C & B2B storefront theme with crisp typography, '
            . '1:1 product cards, sticky header, net/gross showcase, and full Light/Dark & WCAG AAA support.',
        'is_default' => 1,
        'is_active' => 1,
    ],
];
