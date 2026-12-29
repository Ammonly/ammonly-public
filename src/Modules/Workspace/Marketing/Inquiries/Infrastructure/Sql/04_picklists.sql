-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Inquiries - Picklists (Module 102)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(240, 102, 'inquiry_status', 'Inquiry Status',
 'Sales inquiry workflow status', 1, 1, 1, 1),
(241, 102, 'inquiry_source', 'Inquiry Source',
 'Origination channel of customer inquiry', 1, 1, 1, 1),
(242, 102, 'inquiry_priority', 'Inquiry Priority',
 'Inquiry triage priority level', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 240: inquiry_status
(24001, 240, 'new', 'New', 10, 'primary', 'bi bi-envelope-plus', 1, 1, 1, 1),
(24002, 240, 'in_progress', 'In Progress', 20, 'info', 'bi bi-hourglass-split', 0, 1, 1, 1),
(24003, 240, 'waiting_customer', 'Waiting for Customer', 30, 'warning', 'bi bi-clock', 0, 1, 1, 1),
(24004, 240, 'answered', 'Answered', 40, 'azure', 'bi bi-chat-check', 0, 1, 1, 1),
(24005, 240, 'converted', 'Converted to Opportunity', 50, 'success', 'bi bi-bullseye', 0, 1, 1, 1),
(24006, 240, 'closed', 'Closed', 60, 'secondary', 'bi bi-archive', 0, 1, 1, 1),

-- Picklist 241: inquiry_source
(24101, 241, 'shop_pdp', 'Product Page', 10, 'primary', 'bi bi-box-seam', 1, 1, 1, 1),
(24102, 241, 'shop_portal', 'Customer Portal', 20, 'azure', 'bi bi-person-badge', 0, 1, 1, 1),
(24103, 241, 'manual', 'Manual CRM Entry', 30, 'secondary', 'bi bi-pencil-square', 0, 1, 1, 1),
(24104, 241, 'email', 'Email', 40, 'info', 'bi bi-envelope', 0, 1, 1, 1),
(24105, 241, 'phone', 'Phone', 50, 'teal', 'bi bi-telephone', 0, 1, 1, 1),
(24106, 241, 'shop_b2b_lead', 'B2B / Partner Modal', 60, 'indigo', 'bi bi-person-plus', 0, 1, 1, 1),

-- Picklist 242: inquiry_priority
(24201, 242, 'low', 'Low', 10, 'secondary', 'bi bi-arrow-down', 0, 1, 1, 1),
(24202, 242, 'medium', 'Medium', 20, 'info', 'bi bi-dash', 1, 1, 1, 1),
(24203, 242, 'high', 'High', 30, 'warning', 'bi bi-exclamation-circle', 0, 1, 1, 1),
(24204, 242, 'urgent', 'Urgent', 40, 'danger', 'bi bi-lightning', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
