-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Profile Shop: Tier 4 (`s_`) Sync Outbox Runtime Defaults
-- Declarative cross-tier sync profiles (`t1_mod_sync_profiles_records`) are
-- seeded exclusively in Panel Control Plane (`profiles/panel/sql/12_sync_profiles_seed.sql`).
-- ============================================================================

INSERT INTO `t3_core_settings_records`
(`setting_key`, `setting_value`, `value_type`, `is_system`, `is_readonly`, `description`, `category`, `used_by`,
 `created_by`, `owner`)
VALUES
('sync.cart_debounce_seconds',     '45',  'integer', 1, 0,
 'Debounce window in seconds for storefront cart outbox events',
 'sync', 'CmsSyncOutboxService::enqueueCartSync()', 1, 1),
('sync.outbox_stale_lease_seconds','300', 'integer', 1, 0,
 'Lease timeout in seconds before locked outbox jobs are reclaimed',
 'sync', 'OneWayPanelSyncHubService::drainTierOutbox()', 1, 1),
('sync.outbox_max_attempts',       '5',   'integer', 1, 0,
 'Maximum delivery attempts before marking a Shop outbox event failed',
 'sync', 'OneWayPanelSyncHubService::drainTierOutbox()', 1, 1)
ON DUPLICATE KEY UPDATE
  `setting_value` = VALUES(`setting_value`),
  `description`   = VALUES(`description`);
