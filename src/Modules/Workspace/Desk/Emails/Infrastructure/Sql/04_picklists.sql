-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Mail - Picklists (Module 67)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(165, 67, 'email_direction', 'Direction', 'Email message transfer direction', 1, 1, 1, 1),
(166, 67, 'email_status', 'Message Status', 'Current email processing lifecycle state', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_editable`, `is_active`, `created_by`, `owner`)
VALUES
(16501, 165, 'inbound', 'Incoming', 10, 'info', 'bi bi-envelope-arrow-down', 1, 1, 1, 1, 1),
(16502, 165, 'outbound', 'Outgoing', 20, 'primary', 'bi bi-envelope-arrow-up', 0, 1, 1, 1, 1),

(16601, 166, 'received', 'Received', 10, 'success', 'bi bi-envelope-check', 1, 1, 1, 1, 1),
(16602, 166, 'sent', 'Sent', 20, 'primary', 'bi bi-send-check', 0, 1, 1, 1, 1),
(16603, 166, 'draft', 'Draft', 30, 'secondary', 'bi bi-file-earmark', 0, 1, 1, 1, 1),
(16604, 166, 'archived', 'Archived', 40, 'dark', 'bi bi-archive', 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`),
    `is_editable` = VALUES(`is_editable`),
    `is_active` = 1;
