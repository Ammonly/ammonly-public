-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Companies - Fields (Module 39)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
-- Section 3901: Basic Information
(39, 'name', 'cmp.name', 'Name', 1001,
 1, 1, 1, 0, 0, 0, 20, 3901, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Acme Corporation',
 1, 1, 1),
(39, 'logo_url', 'cmp.logo_url', 'Logo', 6012,
 0, 0, 0, 0, 0, 0, 25, 3901, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(39, 'tax_identifier', 'cmp.tax_identifier', 'Tax ID', 1001,
 1, 1, 0, 0, 0, 0, 30, 3901, NULL, NULL,
 NULL, NULL, NULL, NULL, '{"format":"tax_id"}', NULL, NULL, 'PL5261040828',
 1, 1, 1),
(39, 'status', 'cmp.status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 40, 3901, 51, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'lead', NULL,
 1, 1, 1),
(39, 'categories', 'cmp.categories', 'Categories', 6009,
 0, 1, 0, 0, 0, 0, 42, 3901, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Select categories...',
 1, 1, 1),
(39, 'tags', 'cmp.tags', 'Tags', 6013,
 0, 1, 0, 0, 0, 0, 44, 3901, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Select or type a new tag...',
 1, 1, 1),
(39, 'parent_id', 'cmp.parent_id', 'Parent', 7001,
 1, 1, 0, 0, 0, 0, 45, 3901, NULL, 'companies',
 'c_mod_companies_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(39, 'locale', 'cmp.locale', 'Language', 6001,
 1, 1, 0, 0, 0, 0, 50, 3901, 8, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'pl', NULL,
 1, 1, 1),

-- Section 3902: Contact Details
(39, 'phone', 'cmp.phone', 'Phone', 1006,
 1, 1, 0, 0, 0, 0, 110, 3902, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '+48 22 123 45 67',
 1, 1, 1),
(39, 'secondary_phone', 'cmp.secondary_phone', 'Secondary Phone', 1006,
 1, 1, 0, 0, 0, 0, 120, 3902, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '+48 22 987 65 43',
 1, 1, 1),
(39, 'email', 'cmp.email', 'Email', 1003,
 1, 1, 0, 0, 0, 0, 130, 3902, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'contact@acme.example.com',
 1, 1, 1),
(39, 'secondary_email', 'cmp.secondary_email', 'Secondary Email', 1003,
 1, 1, 0, 0, 0, 0, 140, 3902, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'office@acme.example.com',
 1, 1, 1),
(39, 'website', 'cmp.website', 'Website', 1007,
 1, 1, 0, 0, 0, 0, 150, 3902, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'https://acme.example.com',
 1, 1, 1),

-- Section 3903: Address Details
(39, 'address_full',
 CONCAT(
   'CONCAT_WS(\' \', NULLIF(cmp.address_street, \'\'), NULLIF(cmp.address_building_number, \'\'), ',
   'NULLIF(cmp.address_apartment_number, \'\'), NULLIF(cmp.address_postal_code, \'\'), ',
   'NULLIF(cmp.address_city, \'\'), NULLIF(cmp.address_country, \'\'))'
 ),
 'Address', 1010,
 1, 1, 0, 0, 0, 0, 95, 3903, NULL, NULL,
 NULL, NULL, NULL, NULL,
 CONCAT(
   '{"composite_fields":["address_street","address_building_number","address_apartment_number",',
   '"address_postal_code","address_city","address_country"],"separator":" ","format":"address"}'
 ),
 NULL, NULL, 'Grzybowska St. 62/12, 00-844 Warsaw',
 1, 1, 1),
(39, 'address_street', 'cmp.address_street', 'Street', 1001,
 1, 1, 0, 0, 0, 0, 100, 3903, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Grzybowska St.',
 1, 1, 1),
(39, 'address_building_number', 'cmp.address_building_number', 'Building Number', 1001,
 1, 1, 0, 0, 0, 0, 110, 3903, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '62',
 1, 1, 1),
(39, 'address_apartment_number', 'cmp.address_apartment_number', 'Apartment Number', 1001,
 1, 1, 0, 0, 0, 0, 120, 3903, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '12',
 1, 1, 1),
(39, 'address_postal_code', 'cmp.address_postal_code', 'Postal Code', 1001,
 1, 1, 0, 0, 0, 0, 130, 3903, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '00-844',
 1, 1, 1),
(39, 'address_city', 'cmp.address_city', 'City / Locality', 1001,
 1, 1, 0, 0, 0, 0, 140, 3903, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Warsaw',
 1, 1, 1),
(39, 'address_country', 'cmp.address_country', 'Country', 1001,
 1, 1, 0, 0, 0, 0, 150, 3903, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Poland',
 1, 1, 1),
(39, 'address_latitude', 'cmp.address_latitude', 'GPS Latitude', 1001,
 1, 1, 0, 0, 0, 0, 152, 3903, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '52.0693',
 1, 1, 1),
(39, 'address_longitude', 'cmp.address_longitude', 'GPS Longitude', 1001,
 1, 1, 0, 0, 0, 0, 154, 3903, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '19.4803',
 1, 1, 1),

-- Section 3904: Description
(39, 'description', 'cmp.description', 'Description', 1002,
 0, 0, 0, 0, 0, 0, 160, 3904, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 3906: Helpdesk Portal & Sync
(39, 'is_helpdesk_enabled', 'cmp.is_helpdesk_enabled', 'Helpdesk Enabled', 5001,
 1, 1, 0, 0, 0, 0, 510, 3906, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL,
 1, 1, 1),
(39, 'helpdesk_sync_profile_id', 'cmp.helpdesk_sync_profile_id', 'Sync Workflow', 7001,
 0, 1, 0, 0, 0, 0, 520, 3906, NULL, 'workflows',
 'p_mod_workflows_records', 'id', 'name', NULL, NULL, NULL, '2', NULL,
 1, 1, 1),
(39, 'helpdesk_synced_at', 'cmp.helpdesk_synced_at', 'Last Synced At', 4002,
 1, 1, 0, 0, 0, 1, 530, 3906, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(39, 'helpdesk_client_status', 'cmp.helpdesk_client_status', 'Portal Status', 6001,
 1, 1, 0, 0, 0, 0, 540, 3906, 51, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'inactive', NULL,
 1, 1, 1),

-- Section 3905: System Fields
(39, 'id', 'cmp.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 3905, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(39, 'is_favorite', 'is_favorite', 'Favorite', 5002,
 1, 1, 0, 0, 1, 1, 905, 3905, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(39, 'is_pinned', 'cmp.is_pinned', 'Pinned', 5003,
 1, 1, 0, 0, 0, 0, 906, 3905, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(39, 'owner', 'cmp.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, 3905, NULL, 'system_users',
 'c_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(39, 'co_owners', 'cmp.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, 3905, NULL, 'system_users',
 'c_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(39, 'created_by', 'cmp.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, 3905, NULL, 'system_users',
 'c_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(39, 'created_at', 'cmp.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 3905, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(39, 'updated_at', 'cmp.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 3905, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(39, 'special_access', 'cmp.special_access', 'Access', 6001,
 1, 1, 0, 0, 1, 1, 960, 3905, 80, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL,
 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id` = VALUES(`uitype_id`),
    `sort_order` = VALUES(`sort_order`),
    `section_id` = VALUES(`section_id`),
    `validation_rules` = VALUES(`validation_rules`);

UPDATE `p_core_field_records`
SET `hidden_views` = 'create,edit,detail,list'
WHERE `module_id` = 39
  AND `field_key` IN (
      'address_street', 'address_building_number', 'address_apartment_number',
      'address_postal_code', 'address_city', 'address_country'
  );

UPDATE `p_core_field_records`
SET `is_global_search` = 1
WHERE `module_id` = 39
  AND `field_key` IN ('name', 'tax_identifier', 'address_full', 'tags');

UPDATE `p_core_field_records`
SET `duplicate_matcher` = 'entity_name_fuzzy', `duplicate_mode` = 'warn'
WHERE `module_id` = 39 AND `field_key` = 'name';

UPDATE `p_core_field_records`
SET `ui_widget` = 'masked_smart_input', `duplicate_matcher` = 'exact_normalized', `duplicate_mode` = 'warn'
WHERE `module_id` = 39 AND `field_key` = 'tax_identifier';

UPDATE `p_core_field_records`
SET `duplicate_matcher` = 'phone_national_digits', `duplicate_mode` = 'warn'
WHERE `module_id` = 39 AND `field_key` IN ('phone', 'secondary_phone');

UPDATE `p_core_field_records`
SET `duplicate_matcher` = 'email_canonical', `duplicate_mode` = 'warn'
WHERE `module_id` = 39 AND `field_key` IN ('email', 'secondary_email');

UPDATE `p_core_field_records`
SET `duplicate_matcher` = 'url_domain_root', `duplicate_mode` = 'warn'
WHERE `module_id` = 39 AND `field_key` = 'website';
