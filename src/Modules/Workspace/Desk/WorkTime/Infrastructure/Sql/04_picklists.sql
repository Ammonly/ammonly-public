-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/WorkTime - Picklists (Module 78)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(119, 78, 'work_time_status', 'Work Time Status',
 'Work time log entry approval status', 1, 1, 1, 1),
(120, 78, 'work_time_type', 'Work Time Type',
 'Billing qualification of logged work time', 1, 1, 1, 1),
(215, 78, 'work_time_billing_status', 'Billing Status',
 'Contract hours budget and invoicing status', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 119: work_time_status
(590, 119, 'pending', 'Pending Approval', 10, 'warning', 'bi bi-hourglass-split', 1, 1, 1, 1),
(591, 119, 'accepted', 'Accepted', 20, 'success', 'bi bi-check2-all', 0, 1, 1, 1),
(592, 119, 'rejected', 'Rejected', 30, 'danger', 'bi bi-x-circle', 0, 1, 1, 1),

-- Picklist 120: work_time_type
(600, 120, 'work', 'Regular Hours', 10, 'primary', 'bi bi-clock', 1, 1, 1, 1),
(601, 120, 'overtime', 'Overtime', 20, 'warning', 'bi bi-clock-history', 0, 1, 1, 1),
(602, 120, 'break', 'Break', 30, 'secondary', 'bi bi-cup-hot', 0, 1, 1, 1),
(603, 120, 'business_trip', 'Business Trip', 40, 'info', 'bi bi-car-front', 0, 1, 1, 1),
(604, 120, 'vacation', 'Vacation Leave', 50, 'success', 'bi bi-sun', 0, 1, 1, 1),
(605, 120, 'unpaid_leave', 'Unpaid Leave', 60, 'dark', 'bi bi-calendar-x', 0, 1, 1, 1),
(606, 120, 'sick_leave', 'Sick Leave', 70, 'danger', 'bi bi-bandaid', 0, 1, 1, 1),
(9755, 120, 'implementation', 'Implementation / Dev', 12, 'indigo', 'bi bi-code-slash', 0, 1, 1, 1),
(9756, 120, 'consultation', 'IT Consultation', 14, 'azure', 'bi bi-headset', 0, 1, 1, 1),
(9757, 120, 'analysis_audit', 'Analysis & Security Audit', 16, 'purple', 'bi bi-shield-check', 0, 1, 1, 1),
(9758, 120, 'maintenance_sla', 'SLA Maintenance', 18, 'teal', 'bi bi-hdd-network', 0, 1, 1, 1),
(9759, 120, 'emergency_24_7', 'Emergency 24/7 Intervention', 22, 'danger', 'bi bi-lightning-fill', 0, 1, 1, 1),
(9760, 120, 'training', 'Customer Training', 24, 'green', 'bi bi-mortarboard', 0, 1, 1, 1),

-- Picklist 215: work_time_billing_status
(9750, 215, 'unbilled', 'Unbilled', 10, 'secondary', 'bi bi-hourglass', 1, 1, 1, 1),
(9751, 215, 'included_in_contract', 'Included in SLA Package', 20, 'success', 'bi bi-shield-check', 0, 1, 1, 1),
(9752, 215, 'overtime_billable', 'Overtime (Billable)', 30, 'warning', 'bi bi-cash-coin', 0, 1, 1, 1),
(9753, 215, 'invoiced', 'Invoiced', 40, 'primary', 'bi bi-receipt', 0, 1, 1, 1),
(9754, 215, 'non_billable', 'Non-Billable (Internal)', 50, 'dark', 'bi bi-slash-circle', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
