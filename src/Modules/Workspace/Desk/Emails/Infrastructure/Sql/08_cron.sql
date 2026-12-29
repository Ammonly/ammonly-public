-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Mail - CRON Tasks (t2_mod_cron_records)
-- ============================================================================

INSERT INTO `t2_mod_cron_records`
(`id`, `name`, `label`, `command_class`, `expression`, `timeout_seconds`,
 `is_active`, `created_by`, `owner`)
VALUES
(4, 'mail_queue_worker', 'Outgoing Email Queue Dispatcher Worker',
 'App\\Modules\\Workspace\\Desk\\Emails\\Application\\Task\\ProcessMailQueueTask', '* * * * *', 300, 1, 1, 1),
(9, 'inbound_email_sync', 'Inbound Email Fetcher & Ticket Automation Worker',
 'App\\Modules\\Workspace\\Desk\\Emails\\Application\\Task\\InboundEmailSyncTask', '* * * * *', 300, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `label` = VALUES(`label`),
  `command_class` = VALUES(`command_class`),
  `expression` = VALUES(`expression`),
  `timeout_seconds` = VALUES(`timeout_seconds`);
