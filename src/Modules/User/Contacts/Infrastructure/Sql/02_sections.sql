-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Contacts - Sections (Module 38)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(3801, 38, 'basic', 'Basic', 'bi bi-person', 10, 1, 1, 1, 1, 1),
(3802, 38, 'contact_info', 'Contact Details', 'bi bi-telephone', 20, 0, 1, 1, 1, 1),
(3803, 38, 'address_info', 'Address Details', 'bi bi-geo-alt', 30, 0, 1, 1, 1, 1),
(3804, 38, 'description', 'Description', 'bi bi-card-text', 40, 0, 1, 1, 1, 1),
(3805, 38, 'dav', 'DAV Synchronization', 'bi bi-cloud-arrow-down', 50, 0, 1, 1, 1, 1),
(3807, 38, 'helpdesk_access', 'Helpdesk Access', 'bi bi-person-badge', 55, 0, 1, 1, 1, 1),
(3806, 38, 'system', 'System', 'bi bi-gear', 60, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;
