-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/MailReputation - 1:M Relation (#58 -> #59 Events)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `is_active`, `sort_order`, `created_by`, `owner`)
VALUES
('mail_reputation_events_rel', 'Reputation History & Telemetry', 58, 59, 'reputation_id', NULL, '1:M', 1, 10, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `source_module_id` = VALUES(`source_module_id`),
  `target_module_id` = VALUES(`target_module_id`),
  `target_field_key` = VALUES(`target_field_key`),
  `is_active` = 1;
