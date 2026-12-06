-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Contracts - Picklists (Module 2051)
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(70, 2051, 'contract_type', 'Contract Type', 'Type of concluded service contract', 1, 1, 1, 1),
(71, 2051, 'contract_status', 'Contract Status', 'Contract validity phase', 1, 1, 1, 1),
(72, 2051, 'sla_level', 'SLA Level', 'Guaranteed response time package', 1, 1, 1, 1),
(73, 2051, 'support_hours', 'Service Windows', 'Support service days and hours', 1, 1, 1, 1),
(74, 2051, 'billing_frequency', 'Billing Cycle', 'Frequency of invoicing', 1, 1, 1, 1),
(75, 2051, 'currency', 'Currency', 'Billing currency', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `description` = VALUES(`description`),
  `is_active` = 1;

INSERT IGNORE INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
-- contract_type
(301, 70, 'sla_support',   'SLA Technical Support', 10, 'azure',   'bi bi-shield-check',   1, 1, 1, 1),
(302, 70, 'fixed_monthly', 'Flat-rate Subscription',   20, 'success', 'bi bi-calendar-check', 0, 1, 1, 1),
(303, 70, 'prepaid_hours', 'Support Hours Package',  30, 'purple',  'bi bi-clock-history',  0, 1, 1, 1),
-- contract_status
(310, 71, 'draft',       'Draft',          10, 'secondary', 'bi bi-pencil-square', 1, 1, 1, 1),
(311, 71, 'negotiation', 'In Negotiation',20, 'azure',     'bi bi-chat-left-text',0, 1, 1, 1),
(312, 71, 'active',      'Active',        30, 'success',   'bi bi-check-circle',  0, 1, 1, 1),
(313, 71, 'suspended',   'Suspended',     40, 'warning',   'bi bi-pause-circle',  0, 1, 1, 1),
(314, 71, 'expired',     'Expired',        50, 'danger',    'bi bi-calendar-x',    0, 1, 1, 1),
(315, 71, 'terminated',  'Terminated',     60, 'dark',      'bi bi-slash-circle',  0, 1, 1, 1),
-- sla_level
(7201, 72, 'no_sla',   'Hidden SLA (Standard / Best Effort)',   10, 'secondary', 'bi bi-dash-circle', 1, 1, 1, 1),
(7202, 72, 'bronze',   'Bronze (Business Days 8-16, NBD)',      20, 'warning',   'bi bi-award',       0, 1, 1, 1),
(7203, 72, 'silver',   'Silver (Business Days 7-19, 4h)',       30, 'info',      'bi bi-award-fill',  0, 1, 1, 1),
(7204, 72, 'gold',     'Gold (24/7 Support, 2h Response)',      40, 'yellow',    'bi bi-star-fill',   0, 1, 1, 1),
(324,  72, 'platinum', 'Platinum (24/7 Support, 15m Response)', 50, 'purple',    'bi bi-gem',         0, 1, 1, 1),
(325,  72, 'custom',   'Custom',                                60, 'azure',     'bi bi-sliders',     0, 1, 1, 1),
-- support_hours
(7301, 73, 'none',          'No Guaranteed Window',        10, 'secondary', 'bi bi-dash',  1, 1, 1, 1),
(7302, 73, 'business_8_16', 'Business Days 8:00 - 16:00',  20, 'azure',     'bi bi-sun',   0, 1, 1, 1),
(7303, 73, 'extended_7_19', 'Business Days 7:00 - 19:00',  30, 'info',      'bi bi-clock', 0, 1, 1, 1),
(333,  73, '24_7_365',      '24/7/365 Non-stop',           40, 'purple',    'bi bi-stars', 0, 1, 1, 1),
-- billing_frequency
(340,  74, 'monthly',     'Monthly',       10, 'azure',     'bi bi-calendar-month', 1, 1, 1, 1),
(341,  74, 'quarterly',   'Quarterly',     20, 'info',      'bi bi-calendar3',      0, 1, 1, 1),
(7401, 74, 'semi_annual', 'Semi-annually', 30, 'purple',    'bi bi-calendar-range', 0, 1, 1, 1),
(342,  74, 'yearly',      'Annually',      35, 'success',   'bi bi-calendar-check', 0, 1, 1, 1),
(343,  74, 'annual',      'Annually',      40, 'success',   'bi bi-calendar-check', 0, 1, 1, 1),
(344,  74, 'one_time',    'One-time',      50, 'secondary', 'bi bi-cash',           0, 1, 1, 1),
-- currency
(350, 75, 'PLN', 'PLN', 10, 'azure', 'bi bi-currency-dollar', 1, 1, 1, 1),
(351, 75, 'EUR', 'EUR (€)', 20, 'info', 'bi bi-currency-euro', 0, 1, 1, 1),
(352, 75, 'USD', 'USD ($)', 30, 'success', 'bi bi-currency-dollar', 0, 1, 1, 1),
(353, 75, 'GBP', 'GBP (£)', 40, 'purple', 'bi bi-currency-pound', 0, 1, 1, 1),
(354, 75, 'CHF', 'CHF', 50, 'warning', 'bi bi-cash-coin', 0, 1, 1, 1);
