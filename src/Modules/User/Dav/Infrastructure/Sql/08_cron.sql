-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Dav - CRON Tasks (c_mod_cron_records)
-- ============================================================================

INSERT INTO `c_mod_cron_records`
(`id`, `name`, `label`, `command_class`, `expression`, `timeout_seconds`,
 `is_active`, `created_by`, `owner`)
VALUES
(7, 'dav_queue_worker', 'DAV Push Queue Worker',
 'App\\Modules\\Dav\\Application\\Task\\ProcessDavQueueTask', '* * * * *', 300, 1, 1, 1),
(8, 'dav_pull_sync', 'DAV Inbound Pull Sync Worker',
 'App\\Modules\\Dav\\Application\\Task\\PullDavSyncTask', '*/2 * * * *', 300, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `label` = VALUES(`label`),
  `command_class` = VALUES(`command_class`),
  `expression` = VALUES(`expression`),
  `timeout_seconds` = VALUES(`timeout_seconds`);
