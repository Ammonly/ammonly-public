---
name: customize-cms-and-ecommerce
description: >-
  Customize the Tier 3 CMS website and B2B/B2C online store, layout widget positions, view templates, pages, and SEO.
---

# Customize CMS Website & B2B/B2C E-Commerce (`customize-cms-and-ecommerce`)

Use this playbook when the user wants to restyle the Tier 3 `cms` (`t3_`) website and online store, rearrange homepage
widgets, publish landing pages / legal terms / blog articles / lead forms, or configure B2B vs B2C catalog rules.

---

## 1. Tier 3 (`cms`, `t3_`) Isolation & Visibility Rules

1. **Dedicated `t3_` Tables**: All CMS and e-commerce data resides in `t3_*` tables (`t3_mod_products_records`,
   `t3_mod_categories_records`, `t3_mod_pages_records`, `t3_core_view_template_records`, `t3_core_layout_widgets`,
   `t3_core_sync_outbox`) across `src/Modules/Cms/{Start,Ecommerce}/*`.
2. **Strict Sale Visibility (`is_for_sale = 1`)**: Internal Workspace items or drafts with `is_for_sale = 0` or
   `special_access != 1` are strictly excluded from CMS product listings, search, sitemaps, and cart endpoints.
3. **CMS View Templates (`cms_pro`, `cms_theme`) & Safe Twig Overrides (`extensions/custom/`)**:
   CMS themes (`cms_pro`, `cms_atelier`, `cms_bento`, `cms_wcag`, view type `cms_theme`) live exclusively in
   `t3_core_view_template_records` (never mirror CMS templates into `panel` or `workspace`). To override any Twig
   template or partial without modifying core files, place the mirror path inside
   `extensions/custom/resources/templates/cms/...` (permanent) or `extensions/release/resources/templates/cms/...`
   (temporary until next release), and place custom styles/scripts in `extensions/custom/public/assets/custom.{css,js}`.

---

## 2. Independent Page Plugins (`Plugins/<Group>/<Plugin>/`) & Visual Positions (`PositionManager`)

Page and layout plugins are independent packages decoupled from CRUD modules (`src/Plugins/<Group>/<Plugin>/` in Core
and `extensions/custom/overlay/Plugins/<Group>/<Plugin>/` for custom plugins):
- **Scaffold & Validate a Custom Page Plugin**:
  Run `php bin/yii make:plugin Commerce RoiCalculator --profiles=cms --shortcode` and `php bin/yii extension:validate`.
  Each plugin defines `Config/plugin.php` (`key`, `origin = 'custom'`, mandatory `profiles`, `block_class`, `variants`,
  `cache` with `vary_by`, `parameters` backed by `UITypes` for automatic `#1081 Plugin Studio` form generation,
  optional `shortcode`, and on-demand `assets`), plus pure Twig templates in `Resources/views/<variant>.twig`.
- **Extend Any Core Plugin Additively (`Config/plugin.extend.php`)**:
  Add custom Twig variants (`extensions/custom/resources/templates/plugins/<key>/<variant>.twig`), extra `UITypes`
  parameters, or custom CSS/JS assets to any Core plugin via
  `extensions/custom/overlay/Plugins/<Group>/<CorePlugin>/Config/plugin.extend.php` without copying its PHP class.
- **Preview Slot Map & Assign Widgets (`t3_core_layout_widgets`)**:
  Append `?tp=1` to any CMS URL when authenticated with preview privileges to inspect named layout positions
  (`hero_banner`, `top_promo`, `home_featured`, `footer_columns`), assign plugin instances in `t3_core_layout_widgets`
  (`origin = 'custom'`, `widget_type = '<plugin_key>'`, `position_code`, `route_pattern`, `special_access = 1`), or
  embed shortcode-enabled plugins inline inside page content via `{{ plugin:roi_calculator variant="compact" }}`.

---

## 3. Creating CMS Pages, Legal Documents & Blog Posts (`t3_mod_pages_records`)

1. Insert rows into `t3_mod_pages_records` (using standard `AUTO_INCREMENT` IDs) with:
   - `slug` (URL-safe kebab-case, e.g., `'b2b-wholesale-program'`, `'shipping-and-returns'`),
   - `title`, `excerpt`, `content_html` (clean semantic HTML; sanitized via `HtmlSanitizerService`),
   - `page_type` (`'page'` for static CMS pages or `'post'` for blog articles),
   - `meta_title`, `meta_description`, `canonical_url`, and `special_access = 1`.
2. Link key pages in CMS navigation menu slots (`cms_header`, `cms_footer`, `cms_user` in `t3_core_menu_records`).

---

## 4. B2B Features, Checkout & Schema.org SEO

- **B2B Mode**: Supports company VAT registration, net/gross price switcher, matrix bulk ordering
  (`/cms/products?view=matrix`), quote requests (`/cms/account/quotes`), and credit/invoice payment methods.
- **SEO & Structured Data**: `SchemaOrgAndHreflangBuilder` emits JSON-LD (`Product`, `Offer`, `BreadcrumbList`,
  `Organization`) and dynamic `/cms/sitemap.xml` automatically from product/category metadata — never hardcode domain
  names inside Twig templates; let `AppUrlResolver` resolve canonical URLs dynamically from instance configuration.
- Run `php bin/clear-cache` after updating CMS templates, widgets, or menus.
