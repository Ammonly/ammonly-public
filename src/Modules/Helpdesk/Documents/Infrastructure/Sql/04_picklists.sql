-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Documents - Picklists (Module 2079)
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(121, 2079, 'document_type', 'Document Type', 'File or attachment categorization', 1, 1, 1, 1),
(122, 2079, 'document_status', 'Document Status', 'Document approval stage', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `description` = VALUES(`description`),
  `is_active` = 1;

INSERT IGNORE INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
-- document_type
(620, 121, 'document', 'Document',  10, 'primary', 'bi bi-file-earmark-text',     1, 1, 1, 1),
(621, 121, 'note',     'Note',   20, 'info',    'bi bi-journal-text',         0, 1, 1, 1),
(622, 121, 'file',     'Attachment', 30, 'success', 'bi bi-file-earmark-arrow-up', 0, 1, 1, 1),
-- document_status
(630, 122, 'draft',        'Draft',          10, 'secondary', 'bi bi-pencil-square',   1, 1, 1, 1),
(631, 122, 'verification', 'Verification',    20, 'warning',   'bi bi-hourglass-split', 0, 1, 1, 1),
(632, 122, 'accepted',     'Approved',  30, 'success',   'bi bi-check-circle',    0, 1, 1, 1),
(633, 122, 'rejected',     'Rejected',      40, 'danger',    'bi bi-x-circle',        0, 1, 1, 1);
