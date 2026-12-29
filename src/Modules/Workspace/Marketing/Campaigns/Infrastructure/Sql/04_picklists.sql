-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Campaigns - Picklists (Module 105)
-- Picklist 1051: campaign_category
-- Picklist 1052: campaign_status
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(1051, 105, 'campaign_category', 'Campaign Category',
 'Marketing campaign channel and acquisition category dictionary', 1, 1, 1, 1),
(1052, 105, 'campaign_status', 'Campaign Status',
 'Marketing campaign lifecycle and execution status dictionary', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`),
    `is_active` = 1;

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 1051: campaign_category
(105101, 1051, 'newsletter', 'Newsletter', 10, 'primary', 'bi bi-envelope-paper', 1, 1, 1, 1),
(105102, 1051, 'linkedin', 'LinkedIn', 20, 'azure', 'bi bi-linkedin', 0, 1, 1, 1),
(105103, 1051, 'google_ads', 'Google Ads', 30, 'warning', 'bi bi-google', 0, 1, 1, 1),
(105104, 1051, 'phone', 'Phone', 40, 'teal', 'bi bi-telephone', 0, 1, 1, 1),
(105105, 1051, 'email', 'Direct Email', 50, 'info', 'bi bi-envelope-at', 0, 1, 1, 1),
(105106, 1051, 'social_media', 'Social Media', 60, 'purple', 'bi bi-share', 0, 1, 1, 1),
(105107, 1051, 'event_webinar', 'Event / Webinar', 70, 'indigo', 'bi bi-camera-video', 0, 1, 1, 1),
(105108, 1051, 'referral_partner', 'Referral / Partner', 80, 'success', 'bi bi-people', 0, 1, 1, 1),

-- Picklist 1052: campaign_status
(105201, 1052, 'draft', 'Draft', 10, 'secondary', 'bi bi-file-earmark', 1, 1, 1, 1),
(105202, 1052, 'planned', 'Planned', 20, 'info', 'bi bi-calendar-event', 0, 1, 1, 1),
(105203, 1052, 'active', 'Active', 30, 'success', 'bi bi-play-circle', 0, 1, 1, 1),
(105204, 1052, 'paused', 'Paused', 40, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(105205, 1052, 'completed', 'Completed', 50, 'azure', 'bi bi-check-circle', 0, 1, 1, 1),
(105206, 1052, 'cancelled', 'Cancelled', 60, 'danger', 'bi bi-x-circle', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
