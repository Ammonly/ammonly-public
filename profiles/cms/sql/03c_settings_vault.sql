-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- On-Demand Storefront Tier: Ephemeral Vault & Hydration Lease Settings
-- ============================================================================

INSERT IGNORE INTO `t3_core_settings_records`
(`setting_key`, `setting_value`, `value_type`, `is_system`, `is_readonly`, `description`, `category`, `used_by`,
 `created_by`, `owner`)
VALUES
('sync.on_demand_session_lease_ttl_seconds', '1800', 'integer', 1, 0,
 'Time-to-live in seconds for authenticated customer session hydration leases',
 'security', 'OnDemandLeaseContextFactory::issueSessionLease()', 1, 1),
('sync.on_demand_link_lease_ttl_seconds', '900', 'integer', 1, 0,
 'Time-to-live in seconds for dedicated share-link and password-gated resource leases',
 'security', 'OnDemandLeaseContextFactory::issueDedicatedLinkLease()', 1, 1);
