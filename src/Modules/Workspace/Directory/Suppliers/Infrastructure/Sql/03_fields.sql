-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Suppliers - Fields (Module 96)
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
-- Section 9601: Basic Information
(96, 'name', 'sup.name', 'Name', 1001,
 1, 1, 1, 0, 0, 0, 10, 9601, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'e.g. Lenovo, Dell, Ubiquiti',
 1, 1, 1),
(96, 'short_name', 'sup.short_name', 'Short Name', 1001,
 1, 1, 0, 0, 0, 0, 20, 9601, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'e.g. Lenovo',
 1, 1, 1),
(96, 'slug', 'sup.slug', 'URL Identifier (Slug)', 1001,
 1, 1, 1, 1, 0, 0, 30, 9601, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'e.g. lenovo',
 1, 1, 1),
(96, 'logo_url', 'sup.logo_url', 'Logo', 6012,
 0, 0, 0, 0, 0, 0, 40, 9601, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'SVG/PNG/WebP file URL',
 1, 1, 1),
(96, 'tax_identifier', 'sup.tax_identifier', 'Tax ID', 1001,
 1, 1, 0, 0, 0, 0, 50, 9601, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'PL1234567890',
 1, 1, 1),
(96, 'status', 'sup.status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 60, 9601, 52, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'active', NULL,
 1, 1, 1),

-- Section 9602: Contact Details
(96, 'website', 'sup.website', 'Website', 1007,
 1, 1, 0, 0, 0, 0, 10, 9602, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'https://...',
 1, 1, 1),
(96, 'email', 'sup.email', 'Email', 1003,
 1, 1, 0, 0, 0, 0, 20, 9602, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'contact@supplier.example.com',
 1, 1, 1),
(96, 'phone', 'sup.phone', 'Phone', 1006,
 1, 1, 0, 0, 0, 0, 30, 9602, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '+48 22 123 45 67',
 1, 1, 1),
(96, 'postal_address', 'sup.postal_address', 'Registered Postal Address (GPSR)', 1001,
 0, 1, 0, 0, 0, 0, 40, 9602, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Street, postal code, city',
 1, 1, 1),
(96, 'country_code', 'sup.country_code', 'Country ISO Code (GPSR)', 1001,
 1, 1, 0, 0, 0, 0, 50, 9602, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'PL', 'e.g. PL, DE, US',
 1, 1, 1),
(96, 'eu_responsible_name', 'sup.eu_responsible_name', 'EU Responsible Person (GPSR)', 1001,
 0, 1, 0, 0, 0, 0, 60, 9602, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Authorized EU importer / representative',
 1, 1, 1),
(96, 'eu_responsible_address', 'sup.eu_responsible_address', 'EU Responsible Address (GPSR)', 1001,
 0, 0, 0, 0, 0, 0, 70, 9602, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'EU postal address',
 1, 1, 1),
(96, 'eu_responsible_email', 'sup.eu_responsible_email', 'EU Responsible Email (GPSR)', 1003,
 0, 0, 0, 0, 0, 0, 80, 9602, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'gpsr@eu-rep.example',
 1, 1, 1),
(96, 'safety_info', 'sup.safety_info', 'GPSR Safety Notices', 1002,
 0, 0, 0, 0, 0, 0, 20, 9604, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Manufacturer safety warnings and compliance info...',
 1, 1, 1),

-- Section 9603: Storefront Visibility
(96, 'is_public', 'sup.is_public', 'In Store', 5001,
 1, 1, 1, 0, 0, 0, 10, 9603, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL,
 1, 1, 1),
(96, 'sort_order', 'sup.sort_order', 'Display Order', 2001,
 1, 1, 0, 0, 0, 0, 20, 9603, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', '0',
 1, 1, 1),

-- Section 9604: Description & Presentation
(96, 'description', 'sup.description', 'Description', 1002,
 0, 1, 0, 0, 0, 0, 10, 9604, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Brief note about the manufacturer...',
 1, 1, 1),

-- Section 9605: System Information
(96, 'id', 'sup.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 100, 9605, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(96, 'owner', 'sup.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 110, 9605, NULL, 'system_users',
 't2_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(96, 'created_at', 'sup.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 120, 9605, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(96, 'updated_at', 'sup.updated_at', 'Updated At', 4002,
 1, 1, 0, 0, 1, 1, 130, 9605, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(96, 'special_access', 'sup.special_access', 'Access', 6010,
 1, 1, 0, 0, 0, 0, 140, 9605, 80, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL,
 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `uitype_id` = VALUES(`uitype_id`),
    `section_id` = VALUES(`section_id`),
    `sort_order` = VALUES(`sort_order`);

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(96, 9601, 'tax_identifier_kind', 'sup.tax_identifier_kind', 'Tax ID Kind (FA(3))', 6001,
 1, 1, 0, 0, 0, 0, 42, 383, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'nip', NULL, 1, 1, 1),
(96, 9601, 'eori_number', 'sup.eori_number', 'EORI Number (NrEORI)', 1001,
 1, 1, 0, 0, 0, 0, 43, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(96, 9601, 'is_related_party_tp', 'sup.is_related_party_tp', 'Related Party Entity (TP)', 5001,
 1, 1, 0, 0, 0, 0, 44, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(96, 9601, 'default_bank_account_id', 'sup.default_bank_account_id', 'Default Payout Bank Account', 7001,
 1, 1, 0, 0, 0, 0, 45, NULL, 'bank_accounts', 't2_mod_bank_accounts_records', 'id', 'account_label',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`             = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id`         = VALUES(`uitype_id`),
    `section_id`        = VALUES(`section_id`),
    `picklist_id`       = VALUES(`picklist_id`),
    `sort_order`        = VALUES(`sort_order`);
