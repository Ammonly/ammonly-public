-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Companies - Fields (Module 2039)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
-- Section 20391: Basic Information
(2039, 'name', 'cmp.name', 'Name', 1001,
 1, 1, 1, 0, 0, 0, 20, 20391, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Acme Sp. z o.o.',
 1, 1, 1),
(2039, 'short_name', 'cmp.short_name', 'Short Name', 1001,
 1, 1, 0, 0, 0, 0, 22, 20391, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Acme',
 1, 1, 1),
(2039, 'logo_url', 'cmp.logo_url', 'Logo', 6012,
 0, 0, 0, 0, 0, 0, 25, 20391, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(2039, 'tax_identifier', 'cmp.tax_identifier', 'Tax ID', 1001,
 1, 1, 0, 0, 0, 0, 30, 20391, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'PL1234567890',
 1, 1, 1),
(2039, 'status', 'cmp.status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 40, 20391, 51, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'active', NULL,
 1, 1, 1),
(2039, 'categories', 'cmp.categories', 'Categories', 6009,
 0, 1, 0, 0, 0, 0, 42, 20391, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Select categories...',
 1, 1, 1),
(2039, 'tags', 'cmp.tags', 'Tags', 6013,
 0, 1, 0, 0, 0, 0, 44, 20391, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Select or type a new tag...',
 1, 1, 1),
(2039, 'parent_id', 'cmp.parent_id', 'Parent', 7001,
 1, 1, 0, 0, 0, 0, 45, 20391, NULL, 'companies',
 'h_mod_companies_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(2039, 'locale', 'cmp.locale', 'Language', 6001,
 1, 1, 0, 0, 0, 0, 50, 20391, 8, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'pl', NULL,
 1, 1, 1),

-- Section 20392: Contact Details
(2039, 'phone', 'cmp.phone', 'Phone', 1006,
 1, 1, 0, 0, 0, 0, 110, 20392, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '+48 22 100 20 30',
 1, 1, 1),
(2039, 'secondary_phone', 'cmp.secondary_phone', 'Secondary Phone', 1006,
 1, 1, 0, 0, 0, 0, 120, 20392, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '+48 22 987 65 43',
 1, 1, 1),
(2039, 'email', 'cmp.email', 'Email', 1003,
 1, 1, 0, 0, 0, 0, 130, 20392, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'contact@company.example.com',
 1, 1, 1),
(2039, 'secondary_email', 'cmp.secondary_email', 'Secondary Email', 1003,
 1, 1, 0, 0, 0, 0, 140, 20392, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'support@company.example.com',
 1, 1, 1),
(2039, 'website', 'cmp.website', 'Website', 1004,
 1, 1, 0, 0, 0, 0, 150, 20392, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'https://company.example.com',
 1, 1, 1),
(2039, 'domains', 'cmp.domains', 'Domains', 1002,
 0, 1, 0, 0, 0, 0, 160, 20392, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'company.example.com, acme.example.com',
 1, 1, 1),

-- Section 20393: Address
(2039, 'address_full',
 CONCAT(
   'CONCAT_WS(\' \', NULLIF(cmp.address_street, \'\'), NULLIF(cmp.address_building_number, \'\'), ',
   'NULLIF(cmp.address_apartment_number, \'\'), NULLIF(cmp.address_postal_code, \'\'), ',
   'NULLIF(cmp.address_city, \'\'), NULLIF(cmp.address_country, \'\'))'
 ),
 'Address', 1010,
 1, 1, 0, 0, 0, 0, 205, 20393, NULL, NULL,
 NULL, NULL, NULL, NULL,
 CONCAT(
   '{"composite_fields":["address_street","address_building_number","address_apartment_number",',
   '"address_postal_code","address_city","address_country"],"separator":" ","format":"address"}'
 ),
 NULL, NULL, 'ul. Prosta 10/4B, 00-001 Warsaw',
 1, 1, 1),
(2039, 'address_street', 'cmp.address_street', 'Street', 1001,
 1, 1, 0, 0, 0, 0, 210, 20393, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'ul. Prosta',
 1, 1, 1),
(2039, 'address_building_number', 'cmp.address_building_number', 'Building Number', 1001,
 0, 0, 0, 0, 0, 0, 220, 20393, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '10',
 1, 1, 1),
(2039, 'address_apartment_number', 'cmp.address_apartment_number', 'Apartment Number', 1001,
 0, 0, 0, 0, 0, 0, 230, 20393, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '4B',
 1, 1, 1),
(2039, 'address_postal_code', 'cmp.address_postal_code', 'Postal Code', 1001,
 1, 1, 0, 0, 0, 0, 240, 20393, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '00-001',
 1, 1, 1),
(2039, 'address_city', 'cmp.address_city', 'City', 1001,
 1, 1, 0, 0, 0, 0, 250, 20393, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Warsaw',
 1, 1, 1),
(2039, 'address_country', 'cmp.address_country', 'Country', 1001,
 1, 1, 0, 0, 0, 0, 260, 20393, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Poland',
 1, 1, 1),

-- Section 20394: Description & Notes
(2039, 'description', 'cmp.description', 'Description', 1002,
 0, 1, 0, 0, 0, 0, 310, 20394, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 20395: System
(2039, 'is_pinned', 'cmp.is_pinned', 'Pinned', 5001,
 1, 1, 0, 0, 0, 0, 410, 20395, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL,
 1, 1, 1),
(2039, 'special_access', 'cmp.special_access', 'Access', 2001,
 0, 1, 0, 0, 1, 1, 420, 20395, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL,
 1, 1, 1),
(2039, 'created_at', 'cmp.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 430, 20395, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(2039, 'updated_at', 'cmp.updated_at', 'Updated At', 4002,
 1, 1, 0, 0, 1, 1, 440, 20395, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(2039, 'created_by', 'cmp.created_by', 'Created By', 7001,
 0, 1, 0, 0, 1, 1, 450, 20395, NULL, 'users',
 'h_mod_users_records', 'id', 'username', NULL, NULL, NULL, '1', NULL,
 1, 1, 1),
(2039, 'owner', 'cmp.owner', 'Owner', 7001,
 1, 1, 0, 0, 1, 0, 460, 20395, NULL, 'users',
 'h_mod_users_records', 'id', 'username', NULL, NULL, NULL, '1', NULL,
 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`             = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id`         = VALUES(`uitype_id`),
    `is_sortable`       = VALUES(`is_sortable`),
    `is_filterable`     = VALUES(`is_filterable`),
    `section_id`        = VALUES(`section_id`),
    `picklist_id`       = VALUES(`picklist_id`),
    `relation_module`   = VALUES(`relation_module`),
    `relation_table`    = VALUES(`relation_table`),
    `sort_order`        = VALUES(`sort_order`),
    `validation_rules`  = VALUES(`validation_rules`);

UPDATE `p_core_field_records`
SET `hidden_views` = 'create,edit,detail,list'
WHERE `module_id` = 2039
  AND `field_key` IN (
      'address_street', 'address_building_number', 'address_apartment_number',
      'address_postal_code', 'address_city', 'address_country'
  );

UPDATE `p_core_field_records`
SET `is_global_search` = 1
WHERE `module_id` = 2039
  AND `field_key` IN ('name', 'tax_identifier', 'address_full', 'tags');

UPDATE `p_core_field_records`
SET `duplicate_matcher` = 'entity_name_fuzzy', `duplicate_mode` = 'warn'
WHERE `module_id` = 2039 AND `field_key` = 'name';

UPDATE `p_core_field_records`
SET `ui_widget` = 'masked_smart_input', `duplicate_matcher` = 'exact_normalized', `duplicate_mode` = 'warn'
WHERE `module_id` = 2039 AND `field_key` = 'tax_identifier';

UPDATE `p_core_field_records`
SET `duplicate_matcher` = 'phone_national_digits', `duplicate_mode` = 'warn'
WHERE `module_id` = 2039 AND `field_key` IN ('phone', 'secondary_phone');

UPDATE `p_core_field_records`
SET `duplicate_matcher` = 'email_canonical', `duplicate_mode` = 'warn'
WHERE `module_id` = 2039 AND `field_key` IN ('email', 'secondary_email');
