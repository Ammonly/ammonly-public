-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Reviews - Picklists (Module 104)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(246, 104, 'review_status', 'Review Status',
 'Product review moderation workflow status', 1, 1, 1, 1),
(247, 104, 'review_source', 'Review Source',
 'Origination channel of customer product review', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 246: review_status
(24601, 246, 'pending', 'Pending Moderation', 10, 'warning', 'bi bi-hourglass-split', 1, 1, 1, 1),
(24602, 246, 'approved', 'Approved', 20, 'success', 'bi bi-check-circle', 0, 1, 1, 1),
(24603, 246, 'rejected', 'Rejected', 30, 'danger', 'bi bi-x-circle', 0, 1, 1, 1),
(24604, 246, 'hidden', 'Hidden', 40, 'secondary', 'bi bi-eye-slash', 0, 1, 1, 1),

-- Picklist 247: review_source
(24701, 247, 'shop_pdp', 'Product Page', 10, 'primary', 'bi bi-box-seam', 1, 1, 1, 1),
(24702, 247, 'shop_invite', 'Post-Purchase Invite', 20, 'azure', 'bi bi-envelope-check', 0, 1, 1, 1),
(24703, 247, 'manual', 'Manual CRM Entry', 30, 'secondary', 'bi bi-pencil-square', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
