-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Forms - Sections (Module 145)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(145001, 145, 'basic', 'Submission & Relations', 'bi bi-ui-checks-grid', 10, 1, 1, 1, 1, 1),
(145002, 145, 'consent_audit', 'GDPR Consent Evidence & Audit Log', 'bi bi-shield-check', 20, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
