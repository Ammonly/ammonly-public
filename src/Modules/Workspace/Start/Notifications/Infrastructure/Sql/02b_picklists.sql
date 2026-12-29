-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Notifications - Picklists (Module 1050)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`,
 `is_system`, `status`, `special_access`, `created_by`, `owner`)
VALUES
(10501, 1050, 'notification_type', 'Notification Severity & Style',
 'Visual severity and icon preset for banner and bell notifications',
 1, 1, 'active', 1, 1, 1),
(10502, 1050, 'notification_display_mode', 'Notification Display Channel',
 'Controls whether a notification appears in the top banner bar, header bell feed, or both',
 1, 1, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`),
    `is_active` = 1;

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`,
 `color`, `icon_class`, `is_default`, `is_editable`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 10501: notification_type
(1050101, 10501, 'info', 'INFO', 'Information', 1, 'blue', 'bi bi-info-circle', 1, 1, 1, 1, 1),
(1050102, 10501, 'promo', 'PROMO', 'Promotion / Announcement', 2, 'cyan', 'bi bi-megaphone', 0, 1, 1, 1, 1),
(1050103, 10501, 'success', 'SUCCESS', 'Success / Release', 3, 'green', 'bi bi-check-circle', 0, 1, 1, 1, 1),
(1050104, 10501, 'warning', 'WARNING', 'Warning / Maintenance',
 4, 'yellow', 'bi bi-exclamation-triangle', 0, 1, 1, 1, 1),
(1050105, 10501, 'danger', 'DANGER', 'Critical Alert', 5, 'red', 'bi bi-exclamation-octagon', 0, 1, 1, 1, 1),
(1050106, 10501, 'security', 'SECURITY', 'Security Notice', 6, 'purple', 'bi bi-shield-exclamation', 0, 1, 1, 1, 1),
(1050107, 10501, 'mention', 'MENTION', 'Mention (@)', 7, 'indigo', 'bi bi-at', 0, 1, 1, 1, 1),
(1050108, 10501, 'workflow', 'WORKFLOW', 'Workflow Alert', 8, 'teal', 'bi bi-diagram-3', 0, 1, 1, 1, 1),
-- Picklist 10502: notification_display_mode
(1050201, 10502, 'banner', 'BANNER', 'Top Banner Bar', 1, 'cyan', 'bi bi-view-stacked', 1, 1, 1, 1, 1),
(1050202, 10502, 'bell', 'BELL', 'Header Bell Feed', 2, 'blue', 'bi bi-bell', 0, 1, 1, 1, 1),
(1050203, 10502, 'both', 'BOTH', 'Banner & Header Bell', 3, 'green', 'bi bi-broadcast', 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`);
