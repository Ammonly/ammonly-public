-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Profiles - Metadata & System Profiles
-- ============================================================================
-- Required Baseline Data: Module 83 (system_profiles) - Admin Profile
-- ============================================================================

-- 1. Register Module 83 (system_profiles)
INSERT INTO `t1_core_module_records`
(`id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`,
 `version`, `is_active`, `has_list`, `has_grid`, `default_view`, `tier`, `is_panel_managed`,
 `description`, `table_name`, `table_alias`, `primary_key`,
 `allowed_hosts`, `created_by`, `owner`)
VALUES
(83, 'crud', 'system_profiles', 'Profiles', '/system/profiles',
 '/api/v1/engine/system_profiles/list', 'bi bi-person-badge', '1.0.0', 1, 1, 0, 'tree', 'panel', 1,
 'Permission profiles and module/field access control manager',
 't1_mod_profiles_records', 'prof', 'id', '[]', 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `route_url` = VALUES(`route_url`),
 `icon_class` = VALUES(`icon_class`),
 `tier` = VALUES(`tier`),
 `is_panel_managed` = VALUES(`is_panel_managed`),
 `table_name` = VALUES(`table_name`),
 `table_alias` = VALUES(`table_alias`);

-- 2. Form Sections for Module 83 (Single Section for modules < 18 fields)
INSERT INTO `t1_core_section_records`
(`module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(83, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

-- 3. Fields for Module 83 (system_profiles)
INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(83, 'id', 'prof.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 900,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(83, 'name', 'prof.name', 'Name', 1001, 1, 1, 1, 1, 0, 0, 10,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(83, 'code', 'prof.code', 'Label', 1001, 1, 1, 0, 1, 0, 0, 20,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(83, 'status', 'prof.status', 'Status', 6001, 1, 1, 1, 0, 0, 0, 30,
 161, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'active', NULL, 1, 1),
(83, 'is_default', 'prof.is_default', 'Default', 5001, 1, 1, 0, 0, 0, 0, 32,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(83, 'require_mfa', 'prof.require_mfa', 'Require MFA', 5001, 1, 1, 0, 0, 0, 0, 35,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(83, 'description', 'prof.description', 'Description', 1002, 0, 0, 0, 0, 0, 0, 1000,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(83, 'special_access', 'prof.special_access', 'Access', 6001, 1, 1, 0, 0, 1, 1, 960,
 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1),
(83, 'created_at', 'prof.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 940,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(83, 'updated_at', 'prof.updated_at', 'Updated At', 4002, 1, 1, 0, 0, 1, 1, 950,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(83, 'created_by', 'prof.created_by', 'Created By', 7004, 1, 1, 0, 0, 1, 1, 930,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(83, 'owner', 'prof.owner', 'Owner', 7004, 1, 1, 0, 0, 0, 0, 910,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(83, 'co_owners', 'prof.co_owners', 'Co-owners', 7005, 0, 1, 0, 0, 0, 0, 920,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

-- Assign section_id for module 83 fields (all into single basic section)
UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = f.module_id AND s.name = 'basic'
SET f.section_id = s.id
WHERE f.module_id = 83;

-- Remove technical code field from UI metadata
DELETE FROM `t1_core_field_records`
WHERE `module_id` = 83 AND `field_key` = 'code';

-- 4. Add profile_id field for Module 16 (system_users)
INSERT IGNORE INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(1601, 16, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1);

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
SELECT
 16, 'profile_id', 'usr.profile_id', 'Profile', 7001,
 1, 1, 0, 0, 0,
 0, 145, s.id, NULL, 'system_profiles', 't1_mod_profiles_records',
 'id', 'name', NULL, NULL,
 NULL, NULL, 'Select profile...', 1, 1
FROM `t1_core_section_records` s
WHERE s.module_id = 16 AND s.name = 'basic'
LIMIT 1
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);

-- 5. Default Profiles Seeding Per Tier
INSERT INTO `t1_mod_profiles_records`
(`id`, `tier_id`, `name`, `code`, `description`, `is_default`, `status`, `special_access`, `created_by`, `owner`)
VALUES
(1, 1, 'Administrator', 'admin', 'Platform administrator profile with full access to all panel modules and fields',
 1, 'active', 1, 1, 1),
(2, 1, 'Viewer', 'readonly', 'Read-only platform profile with view-only permissions',
 0, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `description` = VALUES(`description`),
    `is_default` = VALUES(`is_default`),
    `special_access` = VALUES(`special_access`);

INSERT INTO `t2_mod_profiles_records`
(`id`, `tier_id`, `name`, `code`, `description`, `is_default`, `app_profile`, `status`, `special_access`,
 `created_by`, `owner`)
VALUES
(1, 2, 'Workspace Administrator', 'admin', 'CRM administrator profile with full access to business modules and fields',
 1, 'user', 'active', 1, 1, 1),
(2, 2, 'Workspace Viewer', 'readonly', 'Read-only CRM profile with view-only permissions',
 0, 'user', 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `description` = VALUES(`description`),
    `is_default` = VALUES(`is_default`),
    `special_access` = VALUES(`special_access`);

UPDATE `t3_mod_profiles_records`
SET `name` = 'Shop Administrator', `code` = 'admin', `is_default` = 1
WHERE `id` = 1 AND `tier_id` = 3 AND `code` = 'storefront_customer';

INSERT INTO `t3_mod_profiles_records`
(`id`, `tier_id`, `name`, `code`, `description`, `is_default`, `app_profile`, `status`, `special_access`,
 `created_by`, `owner`)
VALUES
(1, 3, 'CMS Administrator', 'admin',
 'Shop administrator profile with full access to shop modules and fields', 1, 'user', 'active', 1, 1, 1),
(2, 3, 'Storefront Guest', 'readonly', 'Read-only storefront profile with view-only permissions',
 0, 'user', 'active', 1, 1, 1),
(3, 3, 'Storefront Customer', 'storefront_customer',
 'Storefront customer profile with zero backoffice module grants', 0, 'user', 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `description` = VALUES(`description`),
    `is_default` = VALUES(`is_default`),
    `special_access` = VALUES(`special_access`);

-- 6. Seed Profile Modules Access
INSERT INTO `t1_core_profile_modules`
(`profile_id`, `module_id`, `module_name`, `tier_id`, `can_view`, `can_create`,
 `can_edit`, `can_delete`, `can_export`, `can_import`)
SELECT 1, `id`, `name`, `tier_id`, 1, 1, 1, 1, 1, 1
FROM `t1_core_module_records`
WHERE `is_active` = 1
ON DUPLICATE KEY UPDATE
 `module_id` = VALUES(`module_id`),
 `can_view` = 1, `can_create` = 1, `can_edit` = 1, `can_delete` = 1, `can_export` = 1, `can_import` = 1;

INSERT INTO `t1_core_profile_modules`
(`profile_id`, `module_id`, `module_name`, `tier_id`, `can_view`, `can_create`,
 `can_edit`, `can_delete`, `can_export`, `can_import`)
SELECT 2, `id`, `name`, `tier_id`, 1, 0, 0, 0, 0, 0
FROM `t1_core_module_records`
WHERE `is_active` = 1
ON DUPLICATE KEY UPDATE
 `module_id` = VALUES(`module_id`),
 `can_view` = 1, `can_create` = 0, `can_edit` = 0, `can_delete` = 0, `can_export` = 0, `can_import` = 0;

-- 8. Seed Profile Fields Access
INSERT INTO `t1_core_profile_fields`
(`profile_id`, `module_id`, `module_name`, `tier_id`, `field_key`, `permission`)
SELECT 1, m.`id`, m.`name`, m.`tier_id`, f.`field_key`, 'edit'
FROM `t1_core_field_records` f
JOIN `t1_core_module_records` m ON m.`id` = f.`module_id`
WHERE m.`is_active` = 1 AND f.`special_access` = 1
ON DUPLICATE KEY UPDATE `module_id` = VALUES(`module_id`), `permission` = 'edit';

INSERT INTO `t1_core_profile_fields`
(`profile_id`, `module_id`, `module_name`, `tier_id`, `field_key`, `permission`)
SELECT 2, m.`id`, m.`name`, m.`tier_id`, f.`field_key`, 'view'
FROM `t1_core_field_records` f
JOIN `t1_core_module_records` m ON m.`id` = f.`module_id`
WHERE m.`is_active` = 1
ON DUPLICATE KEY UPDATE `module_id` = VALUES(`module_id`), `permission` = 'view';

-- 9. Register Filter for Module 83 (system_profiles)
INSERT INTO `t1_core_filter_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `special_access`, `created_by`, `owner`)
VALUES
(238, 83, 'all', 'All Profiles', 'bi bi-person-badge',
 '["name","code","description","status"]', 'name', 'ASC',
 20, 1, 1, 'public', 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `visible_fields` = VALUES(`visible_fields`);

INSERT INTO `t2_core_profile_modules`
(`profile_id`, `module_id`, `module_name`, `tier_id`, `can_view`, `can_create`,
 `can_edit`, `can_delete`, `can_export`, `can_import`)
SELECT 2, `id`, `name`, 2, 1, 0, 0, 0, 0, 0
FROM `t2_core_module_records`
WHERE `is_active` = 1
ON DUPLICATE KEY UPDATE
 `module_id` = VALUES(`module_id`),
 `can_view` = 1, `can_create` = 0, `can_edit` = 0, `can_delete` = 0, `can_export` = 0, `can_import` = 0;

INSERT INTO `t3_core_profile_modules`
(`profile_id`, `module_id`, `module_name`, `tier_id`, `can_view`, `can_create`,
 `can_edit`, `can_delete`, `can_export`, `can_import`)
SELECT 1, `id`, `name`, 3, 1, 0, 0, 0, 0, 0
FROM `t3_core_module_records`
WHERE `is_active` = 1
ON DUPLICATE KEY UPDATE
 `module_id` = VALUES(`module_id`),
 `can_view` = 1, `can_create` = 0, `can_edit` = 0, `can_delete` = 0, `can_export` = 0, `can_import` = 0;

INSERT INTO `t3_core_profile_modules`
(`profile_id`, `module_id`, `module_name`, `tier_id`, `can_view`, `can_create`,
 `can_edit`, `can_delete`, `can_export`, `can_import`)
SELECT 2, `id`, `name`, 3, 1,
       CASE WHEN `name` IN ('cms_orders', 'cms_cart', 'cms_inquiries', 'cms_checkout', 'cms_forms')
            THEN 1 ELSE 0 END,
       0, 0, 0, 0
FROM `t3_core_module_records`
WHERE `is_active` = 1
ON DUPLICATE KEY UPDATE
 `module_id` = VALUES(`module_id`),
 `can_view` = VALUES(`can_view`), `can_create` = VALUES(`can_create`),
 `can_edit` = 0, `can_delete` = 0, `can_export` = 0, `can_import` = 0;

INSERT INTO `t3_core_profile_modules`
(`profile_id`, `module_id`, `module_name`, `tier_id`, `can_view`, `can_create`,
 `can_edit`, `can_delete`, `can_export`, `can_import`)
SELECT 3, `id`, `name`, 3, 1, 1,
       CASE WHEN `name` IN ('cms_orders', 'cms_cart') THEN 1 ELSE 0 END,
       0, 0, 0
FROM `t3_core_module_records`
WHERE `is_active` = 1
  AND `name` IN (
    'cms_orders', 'cms_cart', 'cms_checkout', 'cms_inquiries', 'cms_forms',
    'cms_product_chats', 'cms_tickets', 'cms_returns', 'cms_complaints'
  )
ON DUPLICATE KEY UPDATE
 `module_id` = VALUES(`module_id`),
 `can_view` = VALUES(`can_view`), `can_create` = VALUES(`can_create`),
 `can_edit` = VALUES(`can_edit`), `can_delete` = 0, `can_export` = 0, `can_import` = 0;

-- 11. Seed Default Plugin Functional Capabilities in Profile Actions (Zero Hardcoding)
INSERT INTO `t1_core_profile_actions` (`profile_id`, `tier_id`, `module_name`, `action_name`, `is_permitted`)
VALUES
(1, 1, 'system_sharing', 'sharing.manage', 1),
(1, 1, 'webmail', 'webmail_send', 1),
(1, 1, 'webmail', 'webmail_folder_manage', 1),
(1, 1, 'webmail', 'webmail_message_manage', 1),
(1, 1, 'webmail', 'webmail_relations', 1),
(1, 1, 'webmail', 'webmail_account_manage', 1),
(1, 1, 'webmail', 'webmail_download_attachment', 1),
(1, 1, 'webmail', 'webmail_download_raw', 1),
(1, 1, 'webmail', 'webmail_create_record', 1)
ON DUPLICATE KEY UPDATE `is_permitted` = VALUES(`is_permitted`);

INSERT INTO `t2_core_profile_actions` (`profile_id`, `tier_id`, `module_name`, `action_name`, `is_permitted`)
VALUES
(1, 2, 'webmail', 'webmail_send', 1),
(1, 2, 'webmail', 'webmail_folder_manage', 1),
(1, 2, 'webmail', 'webmail_message_manage', 1),
(1, 2, 'webmail', 'webmail_relations', 1),
(1, 2, 'webmail', 'webmail_account_manage', 1),
(1, 2, 'webmail', 'webmail_download_attachment', 1),
(1, 2, 'webmail', 'webmail_download_raw', 1),
(1, 2, 'webmail', 'webmail_create_record', 1),
(1, 2, 'contacts', 'browser_extension_capture', 1),
(1, 2, 'products', 'create_purchase_order', 1),
(1, 2, 'services', 'create_purchase_order', 1),
(1, 2, 'digitals', 'create_purchase_order', 1),
(1, 2, 'cost_invoices', 'allocate_cost_invoice_orders', 1),
(2, 2, 'webmail', 'webmail_download_attachment', 1),
(2, 2, 'webmail', 'webmail_download_raw', 1)
ON DUPLICATE KEY UPDATE `is_permitted` = VALUES(`is_permitted`);

INSERT INTO `t3_core_profile_actions` (`profile_id`, `tier_id`, `module_name`, `action_name`, `is_permitted`)
VALUES
(1, 3, '', 'cms.manage_cart', 1),
(1, 3, '', 'cms.place_order', 1),
(1, 3, '', 'cms.cancel_unpaid_order', 1),
(1, 3, '', 'cms.submit_complaint', 1),
(1, 3, '', 'cms.submit_return', 1),
(1, 3, '', 'cms.submit_inquiry', 1),
(1, 3, '', 'cms.request_quote', 1),
(1, 3, '', 'cms.book_appointment', 1),
(1, 3, '', 'cms.order_grace_update', 1),
(2, 3, '', 'cms.manage_cart', 1),
(2, 3, '', 'cms.place_order', 1),
(2, 3, '', 'cms.order_grace_update', 1),
(2, 3, '', 'cms.submit_inquiry', 1),
(2, 3, '', 'cms.request_quote', 1),
(2, 3, '', 'cms.book_appointment', 1),
(3, 3, '', 'cms.manage_cart', 1),
(3, 3, '', 'cms.place_order', 1),
(3, 3, '', 'cms.cancel_unpaid_order', 1),
(3, 3, '', 'cms.submit_complaint', 1),
(3, 3, '', 'cms.submit_return', 1),
(3, 3, '', 'cms.submit_inquiry', 1),
(3, 3, '', 'cms.request_quote', 1),
(3, 3, '', 'cms.book_appointment', 1),
(3, 3, '', 'cms.order_grace_update', 1)
ON DUPLICATE KEY UPDATE `is_permitted` = VALUES(`is_permitted`);
