-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Partners - Fields (Module 40)
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
-- Section 4001: Basic Information
(40, 'name', 'ptn.name', 'Name', 1001,
 1, 1, 1, 0, 0, 0, 20, 4001, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'TechPartner Sp. z o.o.',
 1, 1, 1),
(40, 'logo_url', 'ptn.logo_url', 'Logo', 6012,
 0, 0, 0, 0, 0, 0, 25, 4001, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(40, 'tax_identifier', 'ptn.tax_identifier', 'Tax ID', 1001,
 1, 1, 0, 0, 0, 0, 30, 4001, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'PL9876543210',
 1, 1, 1),
(40, 'status', 'ptn.status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 40, 4001, 52, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'lead', NULL,
 1, 1, 1),
(40, 'categories', 'ptn.categories', 'Categories', 6009,
 0, 1, 0, 0, 0, 0, 42, 4001, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Select categories...',
 1, 1, 1),
(40, 'tags', 'ptn.tags', 'Tags', 6013,
 0, 1, 0, 0, 0, 0, 44, 4001, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Select or type a new tag...',
 1, 1, 1),
(40, 'parent_id', 'ptn.parent_id', 'Parent', 7001,
 1, 1, 0, 0, 0, 0, 45, 4001, NULL, 'partners',
 't2_mod_partners_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(40, 'locale', 'ptn.locale', 'Language', 6001,
 1, 1, 0, 0, 0, 0, 50, 4001, 8, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'pl', NULL,
 1, 1, 1),

-- Section 4002: Contact Details
(40, 'phone', 'ptn.phone', 'Phone', 1006,
 1, 1, 0, 0, 0, 0, 110, 4002, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '+48 12 345 67 89',
 1, 1, 1),
(40, 'secondary_phone', 'ptn.secondary_phone', 'Secondary Phone', 1006,
 1, 1, 0, 0, 0, 0, 120, 4002, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '+48 12 987 65 43',
 1, 1, 1),
(40, 'email', 'ptn.email', 'Email', 1003,
 1, 1, 0, 0, 0, 0, 130, 4002, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'partners@techpartner.example.com',
 1, 1, 1),
(40, 'secondary_email', 'ptn.secondary_email', 'Secondary Email', 1003,
 1, 1, 0, 0, 0, 0, 140, 4002, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'office@techpartner.example.com',
 1, 1, 1),
(40, 'website', 'ptn.website', 'Website', 1007,
 1, 1, 0, 0, 0, 0, 150, 4002, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'https://techpartner.example.com',
 1, 1, 1),

-- Section 4003: Address Details
(40, 'address_full',
 CONCAT(
   'CONCAT_WS(\' \', NULLIF(ptn.address_street, \'\'), NULLIF(ptn.address_building_number, \'\'), ',
   'NULLIF(ptn.address_apartment_number, \'\'), NULLIF(ptn.address_postal_code, \'\'), ',
   'NULLIF(ptn.address_city, \'\'), NULLIF(ptn.address_country, \'\'))'
 ),
 'Address', 1010,
 1, 1, 0, 0, 0, 0, 95, 4003, NULL, NULL,
 NULL, NULL, NULL, NULL,
 CONCAT(
   '{"composite_fields":["address_street","address_building_number","address_apartment_number",',
   '"address_postal_code","address_city","address_country"],"separator":" ","format":"address"}'
 ),
 NULL, NULL, 'Florianska St. 15/3, 31-019 Krakow',
 1, 1, 1),
(40, 'address_street', 'ptn.address_street', 'Street', 1001,
 1, 1, 0, 0, 0, 0, 100, 4003, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Florianska St.',
 1, 1, 1),
(40, 'address_building_number', 'ptn.address_building_number', 'Building Number', 1001,
 1, 1, 0, 0, 0, 0, 110, 4003, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '15',
 1, 1, 1),
(40, 'address_apartment_number', 'ptn.address_apartment_number', 'Apartment Number', 1001,
 1, 1, 0, 0, 0, 0, 120, 4003, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '3',
 1, 1, 1),
(40, 'address_postal_code', 'ptn.address_postal_code', 'Postal Code', 1001,
 1, 1, 0, 0, 0, 0, 130, 4003, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '31-019',
 1, 1, 1),
(40, 'address_city', 'ptn.address_city', 'City / Locality', 1001,
 1, 1, 0, 0, 0, 0, 140, 4003, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Krakow',
 1, 1, 1),
(40, 'address_country', 'ptn.address_country', 'Country', 6016,
 1, 1, 0, 0, 0, 0, 150, 4003, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(40, 'address_latitude', 'ptn.address_latitude', 'GPS Latitude', 1001,
 1, 1, 0, 0, 0, 0, 152, 4003, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '50.0647',
 1, 1, 1),
(40, 'address_longitude', 'ptn.address_longitude', 'GPS Longitude', 1001,
 1, 1, 0, 0, 0, 0, 154, 4003, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '19.9450',
 1, 1, 1),

-- Section 4004: Description
(40, 'description', 'ptn.description', 'Description', 1002,
 0, 0, 0, 0, 0, 0, 160, 4004, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 4005: System Fields
(40, 'id', 'ptn.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 4005, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(40, 'is_favorite', 'is_favorite', 'Favorite', 5002,
 1, 1, 0, 0, 1, 1, 905, 4005, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(40, 'is_pinned', 'ptn.is_pinned', 'Pinned', 5003,
 1, 1, 0, 0, 0, 0, 906, 4005, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(40, 'owner', 'ptn.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, 4005, NULL, 'system_users',
 't2_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(40, 'co_owners', 'ptn.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, 4005, NULL, 'system_users',
 't2_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(40, 'created_by', 'ptn.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, 4005, NULL, 'system_users',
 't2_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(40, 'created_at', 'ptn.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 4005, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(40, 'updated_at', 'ptn.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 4005, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(40, 'special_access', 'ptn.special_access', 'Access', 6001,
 1, 1, 0, 0, 1, 1, 960, 4005, 80, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL,
 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id` = VALUES(`uitype_id`),
    `sort_order` = VALUES(`sort_order`),
    `section_id` = VALUES(`section_id`),
    `validation_rules` = VALUES(`validation_rules`),
    `placeholder` = VALUES(`placeholder`);

UPDATE `t1_core_field_records`
SET `hidden_views` = 'create,edit,detail,list'
WHERE `module_id` = 40
  AND `field_key` IN (
      'address_street', 'address_building_number', 'address_apartment_number',
      'address_postal_code', 'address_city', 'address_country'
  );

UPDATE `t1_core_field_records`
SET `is_global_search` = 1
WHERE `module_id` = 40
  AND `field_key` IN ('name', 'tax_identifier', 'address_full', 'tags');

UPDATE `t1_core_field_records`
SET `duplicate_matcher` = 'entity_name_fuzzy', `duplicate_mode` = 'warn'
WHERE `module_id` = 40 AND `field_key` = 'name';

UPDATE `t1_core_field_records`
SET `ui_widget` = 'masked_smart_input', `duplicate_matcher` = 'exact_normalized', `duplicate_mode` = 'warn'
WHERE `module_id` = 40 AND `field_key` = 'tax_identifier';

UPDATE `t1_core_field_records`
SET `duplicate_matcher` = 'phone_national_digits', `duplicate_mode` = 'warn'
WHERE `module_id` = 40 AND `field_key` IN ('phone', 'secondary_phone');

UPDATE `t1_core_field_records`
SET `duplicate_matcher` = 'email_canonical', `duplicate_mode` = 'warn'
WHERE `module_id` = 40 AND `field_key` IN ('email', 'secondary_email');

UPDATE `t1_core_field_records`
SET `duplicate_matcher` = 'url_domain_root', `duplicate_mode` = 'warn'
WHERE `module_id` = 40 AND `field_key` = 'website';
