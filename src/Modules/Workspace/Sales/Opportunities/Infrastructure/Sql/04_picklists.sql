-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Opportunities - Picklists & Stage Intelligence (#86)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(286, 86, 'opportunity_status', 'Opportunity Status',
 'Opportunity sales pipeline stage and progression status', 1, 1, 1, 1),
(287, 86, 'opportunity_type', 'Opportunity Type',
 'Opportunity type classification and business deal model', 1, 1, 1, 1),
(288, 86, 'opportunity_status_reason', 'Transition Reason',
 'Structured reasons for deal cancellation or loss analytics', 1, 1, 1, 1),
(289, 86, 'billing_interval', 'Billing Interval',
 'Revenue recurrence cycle for MRR/ARR calculation', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `module_id` = VALUES(`module_id`),
    `name` = VALUES(`name`),
    `label` = VALUES(`label`),
    `description` = VALUES(`description`),
    `is_active` = VALUES(`is_active`),
    `is_system` = VALUES(`is_system`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `stage_category`, `default_probability`, `sla_max_hours`, `requires_reason_picklist_id`,
 `followup_preset_json`, `stage_hint`, `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 286: opportunity_status (Metadata-Driven Pipeline Stages)
(86001, 286, 'verification', 'Verification', 10, 'secondary', 'bi bi-search',
 'open', 10, 48, NULL, NULL, 'Verify qualification criteria and decision-maker contact', 1, 1, 1, 1),
(86002, 286, 'requirements', 'Requirements', 20, 'info', 'bi bi-list-check',
 'open', 25, 120, NULL, NULL, 'Capture technical, functional, and timeline requirements', 0, 1, 1, 1),
(86003, 286, 'estimation', 'Quotation', 30, 'azure', 'bi bi-calculator',
 'open', 40, 96, NULL, NULL, 'Prepare cost estimation and delivery scope', 0, 1, 1, 1),
(86004, 286, 'quote', 'Quote', 40, 'primary', 'bi bi-file-earmark-text',
 'open', 60, 168, NULL, NULL, 'Present commercial proposal and confirm budget approval', 0, 1, 1, 1),
(86005, 286, 'order', 'Order', 50, 'purple', 'bi bi-cart-check',
 'open', 80, 120, NULL, NULL, 'Finalize contract terms and purchase order signature', 0, 1, 1, 1),
(86006, 286, 'fulfillment', 'Execution', 60, 'warning', 'bi bi-gear-wide-connected',
 'open', 90, 240, NULL, NULL, 'Coordinate delivery and acceptance protocol', 0, 1, 1, 1),
(86007, 286, 'won', 'Completed', 70, 'success', 'bi bi-check-circle',
 'won', 100, NULL, NULL, '{"subject":"Onboarding & Kickoff Follow-up","offset_days":2}',
 'Deal closed-won: schedule kickoff and customer success handoff', 0, 1, 1, 1),
(86008, 286, 'cancelled', 'Cancelled', 80, 'danger', 'bi bi-x-circle',
 'lost', 0, NULL, 288, '{"subject":"Re-engagement Check-in","offset_days":60}',
 'Select cancellation/loss reason for funnel conversion diagnostics', 0, 1, 1, 1),

-- Picklist 287: opportunity_type
(86101, 287, 'new_sale', 'New Business', 10, 'primary', 'bi bi-plus-circle',
 'open', NULL, NULL, NULL, NULL, NULL, 1, 1, 1, 1),
(86102, 287, 'renewal', 'Renewal', 20, 'azure', 'bi bi-arrow-repeat',
 'open', NULL, NULL, NULL, NULL, NULL, 0, 1, 1, 1),
(86103, 287, 'upsell', 'Upsell / Cross-sell', 30, 'teal', 'bi bi-graph-up-arrow',
 'open', NULL, NULL, NULL, NULL, NULL, 0, 1, 1, 1),
(86104, 287, 'tender', 'Tender', 40, 'purple', 'bi bi-award',
 'open', NULL, NULL, NULL, NULL, NULL, 0, 1, 1, 1),

-- Picklist 288: opportunity_status_reason
(86201, 288, 'price', 'Price / Budget Exceeded', 10, 'danger', 'bi bi-cash-coin',
 'open', NULL, NULL, NULL, NULL, NULL, 0, 1, 1, 1),
(86202, 288, 'competitor', 'Chosen Competitor', 20, 'warning', 'bi bi-trophy',
 'open', NULL, NULL, NULL, NULL, NULL, 0, 1, 1, 1),
(86203, 288, 'timing', 'Postponed / Wrong Timing', 30, 'info', 'bi bi-clock-history',
 'open', NULL, NULL, NULL, NULL, NULL, 0, 1, 1, 1),
(86204, 288, 'missing_feature', 'Missing Scope / Feature', 40, 'purple', 'bi bi-puzzle',
 'open', NULL, NULL, NULL, NULL, NULL, 0, 1, 1, 1),
(86205, 288, 'no_response', 'Unresponsive / No Decision', 50, 'secondary', 'bi bi-telephone-x',
 'open', NULL, NULL, NULL, NULL, NULL, 0, 1, 1, 1),

-- Picklist 289: billing_interval
(86301, 289, 'one_time', 'One-Time', 10, 'secondary', 'bi bi-receipt',
 'open', NULL, NULL, NULL, NULL, NULL, 1, 1, 1, 1),
(86302, 289, 'monthly', 'Monthly (MRR)', 20, 'primary', 'bi bi-calendar-month',
 'open', NULL, NULL, NULL, NULL, NULL, 0, 1, 1, 1),
(86303, 289, 'quarterly', 'Quarterly', 30, 'azure', 'bi bi-calendar3-range',
 'open', NULL, NULL, NULL, NULL, NULL, 0, 1, 1, 1),
(86304, 289, 'yearly', 'Annual (ARR)', 40, 'teal', 'bi bi-calendar-check',
 'open', NULL, NULL, NULL, NULL, NULL, 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `picklist_id` = VALUES(`picklist_id`),
    `value` = VALUES(`value`),
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `stage_category` = VALUES(`stage_category`),
    `default_probability` = VALUES(`default_probability`),
    `sla_max_hours` = VALUES(`sla_max_hours`),
    `requires_reason_picklist_id` = VALUES(`requires_reason_picklist_id`),
    `followup_preset_json` = VALUES(`followup_preset_json`),
    `stage_hint` = VALUES(`stage_hint`),
    `is_default` = VALUES(`is_default`),
    `is_active` = VALUES(`is_active`);
