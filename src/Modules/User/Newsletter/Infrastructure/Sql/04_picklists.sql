-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Newsletter - Picklists (Module 95)
-- Picklist 220: newsletter_status
-- Picklist 221: newsletter_category (replicated across Panel, CRM & Shop nodes)
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(220, 95, 'newsletter_status', 'Newsletter Status',
 'Double opt-in lifecycle and category-driven subscription status', 1, 1, 1, 1),
(221, 95, 'newsletter_category', 'Newsletter Category',
 'Multi-channel newsletter topic and consent categories dictionary', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`),
    `is_active` = 1;

INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 220: newsletter_status
(22001, 220, 'pending_confirmation', 'Pending Confirmation', 10, 'warning', 'bi bi-hourglass-split', 0, 1, 1, 1),
(22002, 220, 'subscribed', 'Subscribed', 20, 'success', 'bi bi-check-circle', 1, 1, 1, 1),
(22003, 220, 'unsubscribed', 'Unsubscribed', 30, 'secondary', 'bi bi-slash-circle', 0, 1, 1, 1),
(22004, 220, 'bounced', 'Bounced / Blocked', 40, 'danger', 'bi bi-exclamation-octagon', 0, 1, 1, 1),

-- Picklist 221: newsletter_category
(22101, 221, 'shop_news', 'Notify me about store news', 10, 'primary', 'bi bi-megaphone', 1, 1, 1, 1),
(22102, 221, 'shop_promotions', 'Promotions, special offers and discount codes',
 20, 'success', 'bi bi-tag', 0, 1, 1, 1),
(22103, 221, 'product_updates', 'Product launches and technical updates',
 30, 'info', 'bi bi-box-seam', 0, 1, 1, 1),
(22104, 221, 'b2b_partner', 'Commercial updates for B2B companies and partners',
 40, 'indigo', 'bi bi-building', 0, 1, 1, 1),
(22105, 221, 'company_blog', 'Company newsletter and knowledge base',
 50, 'teal', 'bi bi-journal-richtext', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
