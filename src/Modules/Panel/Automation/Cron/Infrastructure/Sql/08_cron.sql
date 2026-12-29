-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Automation - CRON Tasks (t1_mod_cron_records)
-- ============================================================================

INSERT INTO `t1_mod_cron_records`
(`id`, `name`, `label`, `command_class`, `expression`, `timeout_seconds`,
 `is_active`, `created_by`, `owner`)
VALUES
(3, 'queue_worker', 'Background Task Queue Worker',
 'App\\Modules\\Panel\\Automation\\Queue\\Application\\Task\\ProcessQueueTask', '* * * * *', 300, 1, 1, 1),
(16, 'gatekeeper_ingest_drain', 'DMZ Webhook & Email Gatekeeper Ingest Drain',
 'App\\Modules\\Panel\\Automation\\Queue\\Application\\Task\\DrainGatekeeperIngestTask', '* * * * *', 120, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `label` = VALUES(`label`),
  `command_class` = VALUES(`command_class`),
  `expression` = VALUES(`expression`),
  `timeout_seconds` = VALUES(`timeout_seconds`);
