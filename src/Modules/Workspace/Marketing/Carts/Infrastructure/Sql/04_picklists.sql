-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Carts - Picklists (Module 103)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(243, 103, 'cart_status', 'Cart Status',
 'Storefront cart lifecycle state', 1, 1, 1, 1),
(244, 103, 'cart_identification_type', 'Customer Identification',
 'Identity assurance state of storefront shopper', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 243: cart_status
(24301, 243, 'active', 'Active', 10, 'primary', 'bi bi-cart3', 1, 1, 1, 1),
(24302, 243, 'abandoned', 'Abandoned', 20, 'warning', 'bi bi-cart-x', 0, 1, 1, 1),
(24303, 243, 'checkout_started', 'Checkout Started', 30, 'info', 'bi bi-credit-card', 0, 1, 1, 1),
(24304, 243, 'converted_quote', 'Converted to Quote', 40, 'azure', 'bi bi-file-earmark-text', 0, 1, 1, 1),
(24305, 243, 'converted_order', 'Converted to Order', 50, 'success', 'bi bi-bag-check', 0, 1, 1, 1),
(24306, 243, 'archived', 'Archived', 60, 'secondary', 'bi bi-archive', 0, 1, 1, 1),

-- Picklist 244: cart_identification_type
(24401, 244, 'registered_customer', 'Registered Customer', 10, 'success', 'bi bi-person-check', 0, 1, 1, 1),
(24402, 244, 'unverified_guest', 'Unverified Guest', 20, 'info', 'bi bi-person-badge', 0, 1, 1, 1),
(24403, 244, 'email_captured', 'Email Captured', 30, 'warning', 'bi bi-envelope-at', 0, 1, 1, 1),
(24404, 244, 'anonymous_session', 'Anonymous Session', 40, 'secondary', 'bi bi-incognito', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
