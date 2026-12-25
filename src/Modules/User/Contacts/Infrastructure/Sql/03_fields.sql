-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Contacts - Fields (Module 38)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
-- Section 3801: Basic Information
(38, 'first_name', 'cnt.first_name', 'First Name', 1001,
 1, 1, 1, 0, 0, 0, 20, 3801, NULL, NULL,
 NULL, NULL, NULL, NULL, '{"max_length":64}', NULL, NULL, 'John',
 1, 1, 1),
(38, 'last_name', 'cnt.last_name', 'Last Name', 1001,
 1, 1, 1, 0, 0, 0, 30, 3801, NULL, NULL,
 NULL, NULL, NULL, NULL, '{"max_length":64}', NULL, NULL, 'Doe',
 1, 1, 1),
(38, 'organizations', 'cnt.organizations', 'Related Organizations', 7008,
 1, 1, 0, 0, 0, 0, 35, 3801, NULL, '["companies","partners"]',
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Search phrase...',
 1, 1, 1),
(38, 'formatted_name', 'cnt.formatted_name', 'Full Name (FN)', 1001,
 1, 1, 0, 0, 1, 1, 38, 3801, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'John Doe',
 1, 1, 1),
(38, 'gender', 'cnt.gender', 'Gender', 6001,
 1, 1, 0, 0, 0, 0, 40, 3801, 50, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'other', NULL,
 1, 1, 1),
(38, 'job_title', 'cnt.job_title', 'Job Title', 1001,
 1, 1, 0, 0, 0, 0, 50, 3801, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Sales Director',
 1, 1, 1),
(38, 'c_o', 'cnt.c_o', 'Company', 1001,
 1, 1, 0, 0, 0, 0, 52, 3801, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Ammonly Sp. z o.o.',
 1, 1, 1),
(38, 'tags', 'cnt.tags', 'Tags', 6013,
 0, 1, 0, 0, 0, 0, 54, 3801, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Select or type a new tag...',
 1, 1, 1),
(38, 'campaigns', 'cnt.id', 'Campaigns', 7010,
 0, 1, 0, 0, 0, 1, 54, 3801, NULL, 'campaigns',
 'c_mod_campaigns_records', 'id', 'name', NULL,
 '{"pivot_table":"c_rel_campaigns_contacts_records","source_fk":"contact_id","target_fk":"campaign_id"}',
 NULL, NULL, NULL,
 1, 1, 1),
(38, 'parent_id', 'cnt.parent_id', 'Parent', 7001,
 1, 1, 0, 0, 0, 0, 55, 3801, NULL, 'contacts',
 'c_mod_contacts_records', 'id', 'first_name,last_name', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(38, 'birthday', 'cnt.birthday', 'Birth Date (BDAY)', 4001,
 1, 1, 0, 0, 0, 0, 60, 3801, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(38, 'locale', 'cnt.locale', 'Language', 6001,
 1, 1, 0, 0, 0, 0, 70, 3801, 8, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'pl', NULL,
 1, 1, 1),

-- Section 3802: Contact Details
(38, 'phone', 'cnt.phone', 'Phone', 1006,
 1, 1, 0, 0, 0, 0, 110, 3802, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '+48 123 456 789',
 1, 1, 1),
(38, 'secondary_phone', 'cnt.secondary_phone', 'Secondary Phone', 1006,
 1, 1, 0, 0, 0, 0, 120, 3802, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '+48 987 654 321',
 1, 1, 1),
(38, 'email', 'cnt.email', 'Email', 1003,
 1, 1, 0, 1, 0, 0, 130, 3802, NULL, NULL,
 NULL, NULL, NULL, NULL, '{"max_length":191}', NULL, NULL, 'john.doe@example.com',
 1, 1, 1),
(38, 'secondary_email', 'cnt.secondary_email', 'Secondary Email', 1003,
 1, 1, 0, 0, 0, 0, 140, 3802, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'contact@example.com',
 1, 1, 1),
(38, 'website', 'cnt.website', 'Website', 1007,
 1, 1, 0, 0, 0, 0, 150, 3802, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'https://example.com',
 1, 1, 1),

-- Section 3803: Address Details
(38, 'address_full',
 CONCAT(
   'CONCAT_WS(\' \', NULLIF(cnt.address_street, \'\'), NULLIF(cnt.address_building_number, \'\'), ',
   'NULLIF(cnt.address_apartment_number, \'\'), NULLIF(cnt.address_postal_code, \'\'), ',
   'NULLIF(cnt.address_city, \'\'), NULLIF(cnt.address_country, \'\'))'
 ),
 'Address', 1010,
 1, 1, 0, 0, 0, 0, 105, 3803, NULL, NULL,
 NULL, NULL, NULL, NULL,
 CONCAT(
   '{"composite_fields":["address_street","address_building_number","address_apartment_number",',
   '"address_postal_code","address_city","address_country"],"separator":" ","format":"address"}'
 ),
 NULL, NULL, 'Marszalkowska St. 10/4B, 00-001 Warsaw',
 1, 1, 1),
(38, 'address_street', 'cnt.address_street', 'Street', 1001,
 1, 1, 0, 0, 0, 0, 110, 3803, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Marszalkowska St.',
 1, 1, 1),
(38, 'address_building_number', 'cnt.address_building_number', 'Building Number', 1001,
 1, 1, 0, 0, 0, 0, 120, 3803, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '10',
 1, 1, 1),
(38, 'address_apartment_number', 'cnt.address_apartment_number', 'Apartment Number', 1001,
 1, 1, 0, 0, 0, 0, 130, 3803, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '4B',
 1, 1, 1),
(38, 'address_postal_code', 'cnt.address_postal_code', 'Postal Code', 1001,
 1, 1, 0, 0, 0, 0, 140, 3803, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '00-001',
 1, 1, 1),
(38, 'address_city', 'cnt.address_city', 'City / Locality', 1001,
 1, 1, 0, 0, 0, 0, 150, 3803, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Warsaw',
 1, 1, 1),
(38, 'address_country', 'cnt.address_country', 'Country', 1001,
 1, 1, 0, 0, 0, 0, 160, 3803, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Poland',
 1, 1, 1),
(38, 'address_latitude', 'cnt.address_latitude', 'GPS Latitude', 1001,
 1, 1, 0, 0, 0, 0, 162, 3803, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '52.2297',
 1, 1, 1),
(38, 'address_longitude', 'cnt.address_longitude', 'GPS Longitude', 1001,
 1, 1, 0, 0, 0, 0, 164, 3803, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '21.0122',
 1, 1, 1),

-- Section 3804: Description
(38, 'description', 'cnt.description', 'Description', 1002,
 0, 0, 0, 0, 0, 0, 170, 3804, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 3805: DAV Synchronization
(38, 'c_name', 'cnt.c_name', 'UID (CardDAV)', 1001,
 1, 1, 0, 1, 1, 1, 12, 3805, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(38, 'c_etag', 'cnt.c_etag', 'ETag (DAV Version)', 1001,
 0, 0, 0, 0, 1, 1, 14, 3805, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 3807: Helpdesk Access
(38, 'has_helpdesk_access', 'cnt.has_helpdesk_access', 'Helpdesk Access', 5001,
 1, 1, 0, 0, 0, 0, 15, 3807, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL,
 1, 1, 1),
(38, 'helpdesk_user_id', 'cnt.helpdesk_user_id', 'Helpdesk User ID', 2001,
 1, 1, 0, 0, 0, 1, 16, 3807, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(38, 'helpdesk_role', 'cnt.helpdesk_role', 'Helpdesk Role', 6001,
 1, 1, 0, 0, 0, 0, 17, 3807, 3801, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'customer', NULL,
 1, 1, 1),

-- Section 3806: System Fields
(38, 'id', 'cnt.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 3806, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(38, 'is_favorite', 'is_favorite', 'Favorite', 5002,
 1, 1, 0, 0, 1, 1, 905, 3806, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(38, 'is_pinned', 'cnt.is_pinned', 'Pinned', 5003,
 1, 1, 0, 0, 0, 0, 906, 3806, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(38, 'owner', 'cnt.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, 3806, NULL, 'system_users',
 'c_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(38, 'co_owners', 'cnt.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, 3806, NULL, 'system_users',
 'c_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(38, 'created_by', 'cnt.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, 3806, NULL, 'system_users',
 'c_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(38, 'created_at', 'cnt.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 3806, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(38, 'updated_at', 'cnt.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 3806, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(38, 'special_access', 'cnt.special_access', 'Access', 6001,
 1, 1, 0, 0, 1, 1, 960, 3806, 80, NULL,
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
WHERE `module_id` = 38
  AND `field_key` IN (
      'address_street', 'address_building_number', 'address_apartment_number',
      'address_postal_code', 'address_city', 'address_country'
  );

UPDATE `p_core_field_records`
SET `hidden_views` = 'create,edit'
WHERE `module_id` = 38
  AND `field_key` = 'campaigns';

UPDATE `p_core_field_records`
SET `is_global_search` = 1
WHERE `module_id` = 38
  AND `field_key` IN ('first_name', 'last_name', 'formatted_name', 'email', 'phone', 'tags');

UPDATE `p_core_field_records`
SET `duplicate_matcher` = 'email_canonical', `duplicate_mode` = 'warn'
WHERE `module_id` = 38 AND `field_key` IN ('email', 'secondary_email');

UPDATE `p_core_field_records`
SET `duplicate_matcher` = 'phone_national_digits', `duplicate_mode` = 'warn'
WHERE `module_id` = 38 AND `field_key` IN ('phone', 'secondary_phone');

UPDATE `p_core_field_records`
SET `duplicate_matcher` = 'url_domain_root', `duplicate_mode` = 'warn'
WHERE `module_id` = 38 AND `field_key` = 'website';
