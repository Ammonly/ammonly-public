-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Catalog - Default Single Service & Form view templates
-- ============================================================================

INSERT INTO `t3_core_view_template_records`
(`code`, `name`, `package_code`, `version`, `view_type`, `target_scope`, `layout_mode`, `twig_template`,
 `style_config_json`, `widgets_enabled`, `layout_json`, `description`, `is_default`, `special_access`,
 `created_by`, `owner`)
SELECT 'cms_service_detail', 'CMS Single Service Card', 'template_cms_pro', '2.0.0',
 'cms_service', 'cms', 'two_columns_8_4', 'cms/service.twig',
 '{"container_size":"container-xl","show_breadcrumbs":true}', 1,
 '{"zones":["breadcrumbs","service_gallery","service_buy_box","service_description"]}',
 'Detailed service view with gallery, pricing buy-box, and full description.', 1, 1, 1, 1
WHERE NOT EXISTS (
    SELECT 1 FROM `t3_core_view_template_records`
    WHERE `code` = 'cms_service_detail' OR `view_type` = 'cms_service'
);

INSERT INTO `t3_core_view_template_records`
(`code`, `name`, `package_code`, `version`, `view_type`, `target_scope`, `layout_mode`, `twig_template`,
 `style_config_json`, `widgets_enabled`, `layout_json`, `description`, `is_default`, `special_access`,
 `created_by`, `owner`)
SELECT 'cms_form_standard', 'CMS Interactive Form View (Standard Layout)', 'template_cms_pro', '2.0.0',
 'cms_form', 'cms', 'two_columns_8_4', 'cms/cms_form.twig',
 '{"container_size":"container-xl","show_breadcrumbs":true}', 1,
 '{"zones":["breadcrumbs","cms_form_header","cms_form_fields"]}',
 'Interactive CMS form page rendering declarative UIType fields, GDPR consents, and anti-bot.', 1, 1, 1, 1
WHERE NOT EXISTS (
    SELECT 1 FROM `t3_core_view_template_records`
    WHERE `code` = 'cms_form_standard' OR `view_type` = 'cms_form'
);
