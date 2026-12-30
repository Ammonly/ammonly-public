-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Documents - Picklists (Module 79)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_system`, `is_active`, `created_by`, `owner`)
VALUES
(121, 79, 'document_type', 'Document Type',
 'Document origin type: internal, external, or link', 1, 1, 1, 1),
(122, 79, 'document_status', 'Status',
 'Current document approval state', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 121: document_type
(620, 121, 'internal', 'Internal', 10, 'primary', 'bi bi-file-earmark-lock', 1, 1, 1, 1),
(621, 121, 'external', 'External', 20, 'info', 'bi bi-file-earmark-arrow-up', 0, 1, 1, 1),
(622, 121, 'link', 'External Link', 30, 'purple', 'bi bi-link-45deg', 0, 1, 1, 1),

-- Picklist 122: document_status
(630, 122, 'draft', 'Draft', 10, 'secondary', 'bi bi-pencil-square', 1, 1, 1, 1),
(631, 122, 'verification', 'Verification', 20, 'warning', 'bi bi-hourglass-split', 0, 1, 1, 1),
(632, 122, 'accepted', 'Approved', 30, 'success', 'bi bi-check-circle', 0, 1, 1, 1),
(633, 122, 'rejected', 'Rejected', 40, 'danger', 'bi bi-x-circle', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `value` = VALUES(`value`),
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
