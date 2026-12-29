-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Forms - Picklists (Module 145)
-- Picklist 1450: form_submission_type
-- Picklist 1451: form_submission_status
-- Picklist 1452: form_requested_action
-- Picklist 1453: form_error_reason
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(1450, 145, 'form_submission_type', 'Form Submission Type',
 'Target domain classification of form and consent events', 1, 1, 1, 1),
(1451, 145, 'form_submission_status', 'Form Submission Status',
 'Unified lifecycle status across web form submissions, spam filtering, and newsletter DOI', 1, 1, 1, 1),
(1452, 145, 'form_requested_action', 'Form Requested Action',
 'Visitor or operator action recorded on the immutable form submission ledger', 1, 1, 1, 1),
(1453, 145, 'form_error_reason', 'Form Rejection & Error Reason',
 'Diagnostic reason code when a submission fails spam, validation, or campaign rules', 1, 1, 1, 1),
(220, 145, 'newsletter_status', 'Newsletter Status',
 'Newsletter consent event status dictionary (subscribed, confirmed, unsubscribed, error)', 1, 1, 1, 1),
(951, 145, 'newsletter_error_reason', 'Newsletter Error Reason',
 'Diagnostic reason code when a newsletter event fails campaign validation', 1, 1, 1, 1),
(952, 145, 'newsletter_requested_action', 'Newsletter Requested Action',
 'Original action requested by subscriber or operator prior to validation', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `module_id` = VALUES(`module_id`),
    `label` = VALUES(`label`),
    `description` = VALUES(`description`),
    `is_active` = 1;

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 1450: form_submission_type
(145001, 1450, 'lead', 'B2B Lead & Partner', 10, 'indigo', 'bi bi-person-plus', 1, 1, 1, 1),
(145002, 1450, 'contact', 'Contact Request', 20, 'blue', 'bi bi-person-vcard', 0, 1, 1, 1),
(145003, 1450, 'ticket', 'Support Ticket', 30, 'orange', 'bi bi-ticket-detailed', 0, 1, 1, 1),
(145004, 1450, 'inquiry', 'General / Product Inquiry', 40, 'cyan', 'bi bi-chat-square-text', 0, 1, 1, 1),
(145005, 1450, 'newsletter', 'Newsletter Subscription', 50, 'teal', 'bi bi-envelope-paper-heart', 0, 1, 1, 1),
(145006, 1450, 'custom', 'Custom Form', 60, 'purple', 'bi bi-ui-checks-grid', 0, 1, 1, 1),

-- Picklist 1451: form_submission_status
(145101, 1451, 'accepted', 'Accepted', 10, 'azure', 'bi bi-inbox', 1, 1, 1, 1),
(145102, 1451, 'subscribed', 'Subscribed', 20, 'cyan', 'bi bi-envelope-plus', 0, 1, 1, 1),
(145103, 1451, 'confirmed', 'Confirmed', 30, 'success', 'bi bi-check-circle', 0, 1, 1, 1),
(145104, 1451, 'processed', 'Processed', 40, 'green', 'bi bi-check2-all', 0, 1, 1, 1),
(145105, 1451, 'unsubscribed', 'Cancelled', 50, 'secondary', 'bi bi-slash-circle', 0, 1, 1, 1),
(145106, 1451, 'rejected_spam', 'Rejected (Spam)', 60, 'warning', 'bi bi-shield-exclamation', 0, 1, 1, 1),
(145107, 1451, 'rejected_validation', 'Rejected (Validation)', 70, 'orange', 'bi bi-exclamation-triangle', 0, 1, 1, 1),
(145108, 1451, 'error', 'Error', 80, 'danger', 'bi bi-exclamation-octagon', 0, 1, 1, 1),

-- Picklist 1452: form_requested_action
(145201, 1452, 'submit', 'Submit Form', 10, 'blue', 'bi bi-send', 1, 1, 1, 1),
(145202, 1452, 'subscribe', 'Subscribe', 20, 'azure', 'bi bi-envelope-plus', 0, 1, 1, 1),
(145203, 1452, 'confirm', 'Confirm', 30, 'success', 'bi bi-check2-circle', 0, 1, 1, 1),
(145204, 1452, 'unsubscribe', 'Unsubscribe', 40, 'secondary', 'bi bi-box-arrow-right', 0, 1, 1, 1),

-- Picklist 1453: form_error_reason
(145301, 1453, 'campaign_not_found', 'Campaign Not Found', 10, 'danger', 'bi bi-question-octagon', 0, 1, 1, 1),
(145302, 1453, 'campaign_inactive', 'Campaign Inactive or Closed', 20, 'warning', 'bi bi-lock', 0, 1, 1, 1),
(145303, 1453, 'no_prior_subscription', 'No Prior Subscription', 30, 'warning', 'bi bi-slash-square', 0, 1, 1, 1),
(145304, 1453, 'invalid_contact_payload', 'Missing or Invalid Contact Email',
 40, 'danger', 'bi bi-person-x', 0, 1, 1, 1),
(145305, 1453, 'spam_honeypot', 'Spam Honeypot Triggered', 50, 'warning', 'bi bi-robot', 0, 1, 1, 1),
(145306, 1453, 'spam_pow_failed', 'Anti-Bot Challenge Failed', 60, 'warning', 'bi bi-shield-slash', 0, 1, 1, 1),
(145307, 1453, 'disposable_email_domain', 'Blocked Email Domain', 70, 'warning', 'bi bi-envelope-slash', 0, 1, 1, 1),
(145308, 1453, 'validation_failed', 'Field Validation Failed', 80, 'orange', 'bi bi-exclamation-circle', 0, 1, 1, 1),
(145309, 1453, 'form_inactive', 'Form Deactivated', 90, 'secondary', 'bi bi-pause-circle', 0, 1, 1, 1),

-- Picklist 220: newsletter_status (unified under Forms #145)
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
