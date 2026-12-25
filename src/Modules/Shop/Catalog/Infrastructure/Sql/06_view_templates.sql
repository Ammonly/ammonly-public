-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Catalog - Default Single Service view template (view_type `shop_service`)
-- Fresh installs receive it from `storefront_pro` (templates_shop.php); this missing-only seed converges
-- upgraded tiers. Skipped when the operator already owns a `shop_service` template.
-- ============================================================================

INSERT INTO `s_core_view_template_records`
(`code`, `name`, `package_code`, `version`, `view_type`, `target_scope`, `layout_mode`, `twig_template`,
 `style_config_json`, `widgets_enabled`, `layout_json`, `description`, `is_default`, `is_active`,
 `created_by`, `owner`)
SELECT 'shop_service_detail', 'Storefront Single Service Card', 'template_storefront_pro', '2.0.0',
 'shop_service', 'shop', 'two_columns_8_4', 'shop/service.twig',
 '{"container_size":"container-xl","show_breadcrumbs":true}', 1,
 '{"zones":["breadcrumbs","service_gallery","service_buy_box","service_description"]}',
 'Detailed service view with gallery, pricing buy-box, and full description.', 1, 1, 1, 1
WHERE NOT EXISTS (
    SELECT 1 FROM `s_core_view_template_records`
    WHERE `code` = 'shop_service_detail' OR `view_type` = 'shop_service'
);

INSERT INTO `s_core_view_template_records`
(`code`, `name`, `package_code`, `version`, `view_type`, `target_scope`, `layout_mode`, `twig_template`,
 `style_config_json`, `widgets_enabled`, `layout_json`, `description`, `is_default`, `is_active`,
 `created_by`, `owner`)
SELECT 'cms_form_standard', 'CMS Interactive Form View (Standard Layout)', 'template_storefront_pro', '2.0.0',
 'cms_form', 'shop', 'two_columns_8_4', 'cms/cms_form.twig',
 '{"container_size":"container-xl","show_breadcrumbs":true}', 1,
 '{"zones":["breadcrumbs","cms_form_header","cms_form_fields"]}',
 'Interactive CMS form page rendering declarative UIType fields, GDPR consents, and anti-bot.', 1, 1, 1, 1
WHERE NOT EXISTS (
    SELECT 1 FROM `s_core_view_template_records`
    WHERE `code` = 'cms_form_standard' OR `view_type` = 'cms_form'
);
