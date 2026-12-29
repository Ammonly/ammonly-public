-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/KnowledgeBase - Picklists (Module 101)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(216, 101, 'kb_category', 'Knowledge Base Category', 'Knowledge base topic category', 1, 1, 1, 1),
(217, 101, 'kb_article_status', 'Article Status', 'Knowledge base lifecycle status', 1, 1, 1, 1),
(218, 101, 'kb_visibility_scope', 'Visibility Scope', 'Article audience scope', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 216: kb_category
(9770, 216, 'general', 'General Guide', 10, 'primary', 'bi bi-book', 1, 1, 1, 1),
(9771, 216, 'troubleshooting', 'Troubleshooting & FAQ', 20, 'warning', 'bi bi-wrench-adjustable', 0, 1, 1, 1),
(9772, 216, 'licensing', 'Licenses & Activation', 30, 'purple', 'bi bi-key', 0, 1, 1, 1),
(9773, 216, 'security', 'Security Advisories', 40, 'danger', 'bi bi-shield-lock', 0, 1, 1, 1),
(9774, 216, 'release_notes', 'Release Notes', 50, 'teal', 'bi bi-megaphone', 0, 1, 1, 1),

-- Picklist 217: kb_article_status
(9775, 217, 'draft', 'Draft', 10, 'secondary', 'bi bi-pencil-square', 0, 1, 1, 1),
(9776, 217, 'in_review', 'In Technical Review', 20, 'warning', 'bi bi-eyeglasses', 0, 1, 1, 1),
(9777, 217, 'published', 'Published', 30, 'success', 'bi bi-check2-circle', 1, 1, 1, 1),
(9778, 217, 'archived', 'Archived', 40, 'dark', 'bi bi-archive', 0, 1, 1, 1),

-- Picklist 218: kb_visibility_scope
(9779, 218, 'internal_crm', 'Internal Only (CRM Engineers)', 10, 'danger', 'bi bi-lock', 0, 1, 1, 1),
(9780, 218, 'customer_portal', 'Customer Portal (Authenticated)', 20, 'azure', 'bi bi-people', 0, 1, 1, 1),
(9781, 218, 'public_helpdesk', 'Public Helpdesk & CRM', 30, 'success', 'bi bi-globe', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`);
