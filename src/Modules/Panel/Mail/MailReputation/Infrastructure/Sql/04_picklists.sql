-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/MailReputation - Picklists (#5801..#5803)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(5801, 58, 'mail_reputation_target_type', 'Reputation Target Type', 'Domain, IP, or Email target kind', 1, 1, 1, 1),
(5802, 58, 'mail_reputation_status', 'Mail Reputation Status', 'Computed and effective trust state', 1, 1, 1, 1),
(5803, 58, 'mail_reputation_override', 'Admin Override Policy', 'Panel administrator override mode', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(580101, 5801, 'domain', 'Domain', 10, 'primary', 'bi bi-globe2', 1, 1, 1, 1),
(580102, 5801, 'ip', 'IP Address', 20, 'info', 'bi bi-hdd-network', 0, 1, 1, 1),
(580103, 5801, 'email', 'Sender Email', 30, 'teal', 'bi bi-envelope-at', 0, 1, 1, 1),

(580201, 5802, 'trusted', 'Trusted (Active)', 10, 'success', 'bi bi-shield-fill-check', 0, 1, 1, 1),
(580202, 5802, 'neutral', 'Neutral (Observed)', 20, 'secondary', 'bi bi-shield', 1, 1, 1, 1),
(580203, 5802, 'untrusted', 'Untrusted (Incident Detected)', 30, 'warning', 'bi bi-shield-exclamation', 0, 1, 1, 1),
(580204, 5802, 'blocked', 'Blocked by Administrator', 40, 'danger', 'bi bi-shield-fill-x', 0, 1, 1, 1),

(580301, 5803, 'none', 'Automatic (90-Day Rolling Window)', 10, 'secondary', 'bi bi-robot', 1, 1, 1, 1),
(580302, 5803, 'timestamped_trusted', 'Approved Until Next Incident', 20, 'success', 'bi bi-clock-history', 0, 1, 1, 1),
(580303, 5803, 'permanent_trusted', 'Permanent Exception (Allow Images)', 30, 'info', 'bi bi-check-all', 0, 1, 1, 1),
(580304, 5803, 'force_blocked', 'Force Blocked Globally', 40, 'danger', 'bi bi-slash-circle', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `color` = VALUES(`color`),
  `icon_class` = VALUES(`icon_class`);
