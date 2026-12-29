-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Panel Control Plane: On-Demand Tier Residency & Hydration Circuit-Breaker Settings
-- ============================================================================

INSERT IGNORE INTO `t1_core_settings_records`
(`setting_key`, `setting_value`, `value_type`, `is_system`, `is_readonly`, `description`, `category`, `used_by`,
 `created_by`, `owner`)
VALUES
('sync.on_demand_circuit_breaker_per_min', '30', 'integer', 1, 0,
 'Maximum distinct principal or link hydrations dispatched per minute to an On-Demand tier node',
 'sync', 'HydrationCircuitBreakerService::tryAcquire()', 1, 1),
('sync.on_demand_principal_cooldown_seconds', '15', 'integer', 1, 0,
 'Minimum cooldown in seconds between repeated on-demand hydration bursts for the same principal',
 'sync', 'HydrationCircuitBreakerService::tryAcquire()', 1, 1),
('sync.on_demand_session_lease_ttl_seconds', '1800', 'integer', 1, 0,
 'Time-to-live in seconds for authenticated session hydration leases on On-Demand tiers',
 'sync', 'PanelOnDemandHydrationOrchestrator::hydrateRequest()', 1, 1),
('sync.on_demand_link_lease_ttl_seconds', '900', 'integer', 1, 0,
 'Time-to-live in seconds for dedicated share-link hydration leases on On-Demand tiers',
 'sync', 'PanelOnDemandHydrationOrchestrator::hydrateRequest()', 1, 1);
