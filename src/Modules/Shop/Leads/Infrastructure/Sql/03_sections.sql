-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Leads - Sections (Module 144)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(144001, 144, 'lead_details', 'Lead Submission Details', 'bi bi-person-plus', 10, 1, 1, 1, 1, 1),
(144002, 144, 'sync_system', 'Synchronization & System', 'bi bi-arrow-repeat', 20, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active`  = 1;
