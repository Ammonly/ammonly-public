-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Newsletter - Picklists (Module 95)
-- Picklist 220: newsletter_status
-- Picklist 951: newsletter_error_reason
-- Picklist 952: newsletter_requested_action
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(220, 95, 'newsletter_status', 'Newsletter Status',
 'Newsletter consent event status dictionary (subscribed, confirmed, unsubscribed, error)', 1, 1, 1, 1),
(951, 95, 'newsletter_error_reason', 'Newsletter Error Reason',
 'Diagnostic reason code when a newsletter event fails campaign validation', 1, 1, 1, 1),
(952, 95, 'newsletter_requested_action', 'Newsletter Requested Action',
 'Original action requested by subscriber or operator prior to validation', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`),
    `is_active` = 1;

INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 220: newsletter_status
(22001, 220, 'subscribed', 'Subscribed', 10, 'azure', 'bi bi-envelope-plus', 1, 1, 1, 1),
(22002, 220, 'confirmed', 'Confirmed', 20, 'success', 'bi bi-check-circle', 0, 1, 1, 1),
(22003, 220, 'unsubscribed', 'Cancelled', 30, 'secondary', 'bi bi-slash-circle', 0, 1, 1, 1),
(22004, 220, 'error', 'Error', 40, 'danger', 'bi bi-exclamation-octagon', 0, 1, 1, 1),

-- Picklist 951: newsletter_error_reason
(95101, 951, 'campaign_not_found', 'Campaign Not Found', 10, 'danger', 'bi bi-question-octagon', 0, 1, 1, 1),
(95102, 951, 'campaign_inactive', 'Campaign Inactive or Closed', 20, 'warning', 'bi bi-lock', 0, 1, 1, 1),
(95103, 951, 'no_prior_subscription', 'No Prior Subscription', 30, 'warning', 'bi bi-slash-square', 0, 1, 1, 1),
(95104, 951, 'invalid_contact_payload', 'Missing or Invalid Contact Email',
 40, 'danger', 'bi bi-person-x', 0, 1, 1, 1),

-- Picklist 952: newsletter_requested_action
(95201, 952, 'subscribe', 'Subscribe', 10, 'azure', 'bi bi-envelope-plus', 1, 1, 1, 1),
(95202, 952, 'confirm', 'Confirm', 20, 'success', 'bi bi-check2-circle', 0, 1, 1, 1),
(95203, 952, 'unsubscribe', 'Unsubscribe', 30, 'secondary', 'bi bi-box-arrow-right', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
