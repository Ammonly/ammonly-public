-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Companies - Sections (Module 39)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(3901, 39, 'basic', 'Basic', 'bi bi-building', 10, 1, 1, 1, 1, 1),
(3902, 39, 'contact_info', 'Contact Details', 'bi bi-telephone', 20, 0, 1, 1, 1, 1),
(3903, 39, 'address_info', 'Address Details', 'bi bi-geo-alt', 30, 0, 1, 1, 1, 1),
(3904, 39, 'description', 'Description', 'bi bi-card-text', 40, 0, 1, 1, 1, 1),
(3906, 39, 'helpdesk_sync', 'Helpdesk Portal & Sync', 'bi bi-headset', 45, 0, 1, 1, 1, 1),
(3905, 39, 'system', 'System', 'bi bi-gear', 50, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;
