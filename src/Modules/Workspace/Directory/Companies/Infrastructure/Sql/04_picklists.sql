-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Companies - Picklists (Module 39)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(51, 39, 'company_status', 'Company Status',
 'Business relationship status with company', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(153, 51, 'lead', 'Lead', 10, 'azure', 'bi bi-star', 1, 1, 1, 1),
(154, 51, 'active', 'Active', 20, 'success', 'bi bi-check-circle', 0, 1, 1, 1),
(155, 51, 'lost', 'Lost', 30, 'danger', 'bi bi-x-circle', 0, 1, 1, 1),
(156, 51, 'inactive', 'Inactive', 40, 'secondary', 'bi bi-pause-circle', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(383, 39, 'tax_identifier_kind', 'Counterparty Tax ID Kind',
 'FA(3) Podmiot2 / Podmiot3 polymorphic tax identifier classification', 1, 1, 1, 1),
(384, 39, 'jst_gv_flag', 'JST / VAT Group Flag',
 'FA(3) statutory 1=Yes / 2=No subordinate unit and VAT Group marker', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(38301, 383, 'nip', 'NIP', 'Polish Tax ID (NIP)', 10, 'primary', 'bi bi-building', 1, 1, 1, 1),
(38302, 383, 'eu_vat', 'EU', 'EU VIES VAT Number (KodUE + NrVatUE)',
 20, 'info', 'bi bi-globe-europe-africa', 0, 1, 1, 1),
(38303, 383, 'other', 'FOR', 'Non-EU Foreign Tax ID (KodKraju + NrID)', 30, 'teal', 'bi bi-globe', 0, 1, 1, 1),
(38304, 383, 'internal_id', 'IDW', 'KSeF Internal Unit ID (IDWew)', 40, 'purple', 'bi bi-diagram-3', 0, 1, 1, 1),
(38305, 383, 'none', 'NON', 'No Tax ID / Consumer (BrakID=1)', 50, 'secondary', 'bi bi-person', 0, 1, 1, 1),
(38401, 384, '2', 'NO', 'No (2 - Standard Entity)', 10, 'secondary', 'bi bi-dash', 1, 1, 1, 1),
(38402, 384, '1', 'YES', 'Yes (1 - Subordinate Unit / Member)', 20, 'primary', 'bi bi-check-lg', 0, 1, 1,
    1)
ON DUPLICATE KEY UPDATE
    `short_code` = VALUES(`short_code`),
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
