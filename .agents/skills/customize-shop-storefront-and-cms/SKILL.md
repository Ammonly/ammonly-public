---
name: customize-shop-storefront-and-cms
description: >-
  Customize the Tier 4 B2B/B2C Shop storefront, layout widget positions, view templates, CMS pages, blog, and SEO.
---

# Customize Shop Storefront & CMS (`customize-shop-storefront-and-cms`)

Use this playbook when the user wants to restyle the `shop` (`s_`) e-commerce storefront, rearrange homepage widgets,
publish landing pages / legal terms / blog articles, or configure B2B vs B2C catalog rules.

---

## 1. Tier 4 (`shop`) Isolation & Visibility Rules

1. **Dedicated `s_` Tables**: All storefront data resides in `s_*` tables (`s_mod_products_records`,
   `s_mod_categories_records`, `s_mod_pages_records`, `s_core_view_template_records`, `s_core_widget_records`,
   `s_core_layout_assignments`).
2. **Strict Sale Visibility (`is_for_sale = 1`)**: Internal CRM supplies or draft items with `is_for_sale = 0` or
   `special_access != 1` are strictly excluded from storefront listings, search, sitemaps, and cart endpoints.
3. **Storefront View Templates & Safe Twig Overrides (`extensions/custom/`)**:
   Storefront themes live in `s_core_view_template_records`. To override any Twig template or partial without modifying
   core files, place the mirror path inside `extensions/custom/resources/templates/shop/...` (permanent) or
   `extensions/release/resources/templates/shop/...` (temporary until next release), and place custom styles/scripts in
   `extensions/custom/public/assets/custom.{css,js}`. Never copy storefront view template rows into `panel`/`helpdesk`/
   `crm`.

---

## 2. Layout Positions & Visual Widget Placement (`PositionManager`)

Storefront pages compose dynamic widget slots resolved by `ViewTemplateResolverService`:
- **Preview Slot Map Live**: Append `?tp=1` to any storefront URL (e.g., `/shop/?tp=1` or `/shop/products?tp=1`) when
  authenticated with preview privileges to inspect named layout positions (`hero_banner`, `top_promo`, `sidebar_left`,
  `home_featured`, `footer_columns`, etc.).
- **Assign or Reorder Widgets (`s_core_widget_records` & `s_core_layout_assignments`)**:
  Insert custom banners, featured category carousels, trust badges, or HTML blocks with `id >= 10000`, specifying the
  target `position_name`, `route_pattern` (`'*'` for all pages or `'/'` for homepage only), `sort_order`, and
  `special_access = 1`.

---

## 3. Creating CMS Pages, Legal Documents & Blog Posts (`s_mod_pages_records`)

1. Insert rows into `s_mod_pages_records` (`id >= 10000`) with:
   - `slug` (URL-safe kebab-case, e.g., `'b2b-wholesale-program'`, `'shipping-and-returns'`),
   - `title`, `excerpt`, `content_html` (clean semantic HTML; sanitized via `HtmlSanitizerService`),
   - `page_type` (`'page'` for static CMS pages or `'post'` for blog articles),
   - `meta_title`, `meta_description`, `canonical_url`, and `special_access = 1`.
2. Link key pages in storefront header/footer navigation menus (`s_core_menu_records`).

---

## 4. B2B Features, Checkout & Schema.org SEO

- **B2B Mode**: Supports company NIP/VAT registration, net/gross price switcher, matrix bulk ordering
  (`/shop/products?view=matrix`), quote requests (`/shop/account/quotes`), and credit/invoice payment methods.
- **SEO & Structured Data**: `SchemaOrgAndHreflangBuilder` emits JSON-LD (`Product`, `Offer`, `BreadcrumbList`,
  `Organization`) and dynamic `/shop/sitemap.xml` automatically from product/category metadata — never hardcode domain
  names inside Twig templates; let `AppUrlResolver` resolve canonical URLs dynamically from instance configuration.
- Run `php bin/clear-cache` after updating storefront templates, widgets, or menus.
