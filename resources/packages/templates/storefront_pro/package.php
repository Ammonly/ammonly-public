<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/** @var list<array<string, mixed>> $cmsTemplates */
$cmsTemplates = require __DIR__ . '/templates_cms.php';
/** @var list<array<string, mixed>> $shopTemplates */
$shopTemplates = require __DIR__ . '/templates_shop.php';

return [
    'name' => 'template_storefront_pro',
    'type' => 'template',
    'label' => 'Ammonly Storefront Pro — Clean Modern B2C & B2B Storefront',
    'theme_name' => 'storefront_pro',
    'version' => '2.0.0',
    'allowed_profiles' => ['@storefront'],
    'assets' => [
        'css' => ['shop.min.css'],
        'js' => ['ammonly-core.min.js'],
    ],
    'regions' => [
        'head-scripts',
        'body-start',
        'customtop',
        'topbar',
        'below-top',
        'brand',
        'menu',
        'search',
        'status',
        'toolbar',
        'main-top',
        'content-main',
        'main-bottom',
        'login',
        'footer',
        'debug',
        'announcement-bar',
        'topbar-start',
        'topbar-end',
        'header-left',
        'header-center',
        'header-right',
        'banner',
        'hero-banner',
        'top-a',
        'top-b',
        'home-top',
        'home-bottom',
        'breadcrumbs',
        'content-top',
        'sidebar-left',
        'sidebar-right',
        'bottom-a',
        'bottom-b',
        'login-showcase',
        'article-before',
        'article-after',
        'product-below-buybox',
        'product-bottom',
        'cart-top',
        'cart-sidebar',
        'cart-cross-sell',
        'checkout-top',
        'checkout-sidebar',
        'checkout-trust-badges',
        'order-confirmation-bottom',
        'content-bottom',
        'bottom-promo',
        'footer-about',
        'footer-col-1',
        'footer-col-2',
        'footer-col-3',
        'footer-col-4',
        'footer-bottom',
    ],
    'view_templates' => [...$cmsTemplates, ...$shopTemplates],
];
