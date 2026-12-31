-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Campaigns - Sections (Module 105)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(10501, 105, 'basic', 'Basic Information', 'bi bi-megaphone', 10, 1, 1, 1, 1, 1),
(10502, 105, 'goals_budget', 'Goals & Budget', 'bi bi-bullseye', 20, 0, 1, 1, 1, 1),
(10503, 105, 'description', 'Audience & Description', 'bi bi-card-text', 30, 0, 1, 1, 1, 1),
(10505, 105, 'gdpr_consent', 'GDPR Processing & Consent', 'bi bi-shield-check', 35, 0, 1, 1, 1, 1),
(10504, 105, 'system', 'System Information', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
