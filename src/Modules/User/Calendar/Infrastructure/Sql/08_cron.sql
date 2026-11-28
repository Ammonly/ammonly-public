-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Calendar - CRON Tasks (c_mod_cron_records)
-- ============================================================================

INSERT INTO `c_mod_cron_records`
(`id`, `name`, `label`, `command_class`, `expression`, `timeout_seconds`,
 `is_active`, `created_by`, `owner`)
VALUES
(10, 'calendar_status_supervisor', 'Calendar Event Status Lifecycle Supervisor',
 'App\\Modules\\Calendar\\Application\\Task\\CalendarStatusSupervisorTask', '* * * * *', 300, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `label` = VALUES(`label`),
  `command_class` = VALUES(`command_class`),
  `expression` = VALUES(`expression`),
  `timeout_seconds` = VALUES(`timeout_seconds`);
