-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative Picklist Option Semantics & Domain Metadata (CRM Tier 3)
-- ============================================================================

INSERT INTO `t2_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(230, 90, 'unit', 'Unit of Measure', 'Catalog and inventory measurement units with precision rules', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `t2_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(230, 90, 'unit', 'Unit of Measure', 'Catalog and inventory measurement units with precision rules', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `t2_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `stage_category`,
 `meta_json`, `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(23001, 230, 'szt', 'pcs', 10, 'secondary', 'bi bi-box', 'open',
 '{"quantity_format":"integer","decimal_places":0,"allow_decimal":false}', 1, 1, 1, 1),
(23002, 230, 'kpl', 'set', 20, 'secondary', 'bi bi-boxes', 'open',
 '{"quantity_format":"integer","decimal_places":0,"allow_decimal":false}', 0, 1, 1, 1),
(23003, 230, 'opak', 'pack', 30, 'secondary', 'bi bi-archive', 'open',
 '{"quantity_format":"integer","decimal_places":0,"allow_decimal":false}', 0, 1, 1, 1),
(23004, 230, 'lic.', 'license', 40, 'azure', 'bi bi-key', 'open',
 '{"quantity_format":"integer","decimal_places":0,"allow_decimal":false}', 0, 1, 1, 1),
(23005, 230, 'lic', 'license (short)', 45, 'azure', 'bi bi-key', 'open',
 '{"quantity_format":"integer","decimal_places":0,"allow_decimal":false}', 0, 1, 1, 1),
(23006, 230, 'stanowisko', 'seat', 50, 'azure', 'bi bi-pc-display', 'open',
 '{"quantity_format":"integer","decimal_places":0,"allow_decimal":false}', 0, 1, 1, 1),
(23007, 230, 'godz', 'hour', 60, 'primary', 'bi bi-clock', 'open',
 '{"quantity_format":"decimal_2","decimal_places":2,"allow_decimal":true}', 0, 1, 1, 1),
(23008, 230, 'dni', 'day', 70, 'primary', 'bi bi-calendar-day', 'open',
 '{"quantity_format":"decimal_2","decimal_places":2,"allow_decimal":true}', 0, 1, 1, 1),
(23009, 230, 'usl', 'service', 80, 'info', 'bi bi-tools', 'open',
 '{"quantity_format":"decimal_2","decimal_places":2,"allow_decimal":true}', 0, 1, 1, 1),
(23010, 230, 'm', 'meter', 90, 'teal', 'bi bi-rulers', 'open',
 '{"quantity_format":"decimal_2","decimal_places":2,"allow_decimal":true}', 0, 1, 1, 1),
(23011, 230, 'm²', 'sq. meter', 100, 'teal', 'bi bi-aspect-ratio', 'open',
 '{"quantity_format":"decimal_2","decimal_places":2,"allow_decimal":true}', 0, 1, 1, 1),
(23012, 230, 'msc', 'month', 110, 'purple', 'bi bi-calendar-month', 'open',
 '{"quantity_format":"decimal_2","decimal_places":2,"allow_decimal":true}', 0, 1, 1, 1),
(23013, 230, 'kg', 'kilogram', 120, 'warning', 'bi bi-box-seam', 'open',
 '{"quantity_format":"decimal_3","decimal_places":3,"allow_decimal":true}', 0, 1, 1, 1),
(23014, 230, 't', 'tonne', 130, 'warning', 'bi bi-truck', 'open',
 '{"quantity_format":"decimal_3","decimal_places":3,"allow_decimal":true}', 0, 1, 1, 1),
(23015, 230, 'l', 'liter', 140, 'info', 'bi bi-droplet', 'open',
 '{"quantity_format":"decimal_3","decimal_places":3,"allow_decimal":true}', 0, 1, 1, 1),
(23016, 230, 'm³', 'cubic meter', 150, 'teal', 'bi bi-box', 'open',
 '{"quantity_format":"decimal_4","decimal_places":4,"allow_decimal":true}', 0, 1, 1, 1),
(651, 120, 'implementation', 'Implementation', 15, 'primary', 'bi bi-box-arrow-in-down', 'open',
 '{"billing_multiplier":1.0}', 0, 1, 1, 1),
(652, 120, 'consultation', 'Consultation', 16, 'info', 'bi bi-chat-dots', 'open',
 '{"billing_multiplier":1.0}', 0, 1, 1, 1),
(653, 120, 'analysis_audit', 'Analysis & Audit', 17, 'azure', 'bi bi-search', 'open',
 '{"billing_multiplier":1.25}', 0, 1, 1, 1),
(654, 120, 'maintenance_sla', 'SLA Maintenance', 18, 'teal', 'bi bi-shield-check', 'open',
 '{"billing_multiplier":1.0}', 0, 1, 1, 1),
(655, 120, 'emergency_24_7', 'Emergency 24/7', 25, 'danger', 'bi bi-lightning-charge', 'open',
 '{"billing_multiplier":2.0}', 0, 1, 1, 1),
(656, 120, 'training', 'Training', 28, 'purple', 'bi bi-mortarboard', 'open',
 '{"billing_multiplier":1.0}', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `stage_category` = VALUES(`stage_category`),
    `meta_json` = VALUES(`meta_json`);

INSERT INTO `t2_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `stage_category`,
 `meta_json`, `is_default`, `is_active`, `created_by`, `owner`)
SELECT `id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `stage_category`,
       `meta_json`, `is_default`, `is_active`, `created_by`, `owner`
FROM `t2_core_picklist_value_records`
WHERE `id` IN (
    23001, 23002, 23003, 23004, 23005, 23006, 23007, 23008,
    23009, 23010, 23011, 23012, 23013, 23014, 23015, 23016,
    651, 652, 653, 654, 655, 656
)
ON DUPLICATE KEY UPDATE `meta_json` = VALUES(`meta_json`), `stage_category` = VALUES(`stage_category`);

-- Ticket Status Semantics (#61) on p_ and c_
UPDATE `t2_core_picklist_value_records`
SET `stage_category` = CASE `value`
        WHEN 'verification' THEN 'open'
        WHEN 'in_progress' THEN 'open'
        WHEN 'closed' THEN 'won'
        WHEN 'rejected' THEN 'lost'
        ELSE 'on_hold'
    END,
    `default_probability` = CASE `value`
        WHEN 'verification' THEN 10
        WHEN 'in_progress' THEN 50
        WHEN 'awaiting_response' THEN 60
        WHEN 'awaiting_acceptance' THEN 85
        WHEN 'closed' THEN 100
        WHEN 'rejected' THEN 0
        ELSE 40
    END,
    `meta_json` = CASE `value`
        WHEN 'verification' THEN '{"hex_color":"#4299e1","pauses_sla":false,"wakes_on_reply":false}'
        WHEN 'in_progress' THEN '{"hex_color":"#206bc4","pauses_sla":false,"wakes_on_reply":false}'
        WHEN 'awaiting_response' THEN CONCAT(
            '{"hex_color":"#f76707","pauses_sla":true,"wakes_on_reply":true,',
            '"wakeup_target_status":"in_progress"}'
        )
        WHEN 'awaiting_acceptance' THEN CONCAT(
            '{"hex_color":"#ae3ec9","pauses_sla":true,"wakes_on_reply":true,',
            '"wakeup_target_status":"in_progress"}'
        )
        WHEN 'pending' THEN CONCAT(
            '{"hex_color":"#f59f00","pauses_sla":true,"wakes_on_reply":true,',
            '"is_pending_timer":true,"wakeup_target_status":"in_progress"}'
        )
        WHEN 'pending_reminder' THEN CONCAT(
            '{"hex_color":"#f59f00","pauses_sla":true,"wakes_on_reply":true,',
            '"is_pending_timer":true,"wakeup_target_status":"in_progress"}'
        )
        WHEN 'pending_auto_close_success' THEN CONCAT(
            '{"hex_color":"#0ca678","pauses_sla":true,"wakes_on_reply":true,"is_pending_timer":true,',
            '"expired_target_status":"closed","expired_resolution_code":"resolved_success",',
            '"wakeup_target_status":"in_progress"}'
        )
        WHEN 'pending_auto_close_unsuccessful' THEN CONCAT(
            '{"hex_color":"#f76707","pauses_sla":true,"wakes_on_reply":true,"is_pending_timer":true,',
            '"expired_target_status":"rejected","expired_resolution_code":"rejected",',
            '"wakeup_target_status":"in_progress"}'
        )
        WHEN 'closed' THEN '{"hex_color":"#2fb344","issues_csat":true}'
        WHEN 'rejected' THEN '{"hex_color":"#d63939","issues_csat":false}'
    END
WHERE `picklist_id` = 61 AND `value` IN (
    'verification', 'in_progress', 'awaiting_response', 'awaiting_acceptance', 'pending',
    'pending_reminder', 'pending_auto_close_success', 'pending_auto_close_unsuccessful', 'closed', 'rejected'
);

-- Ticket Priority SLA Targets (#62), Resolution (#67), & Pending Actions (#214)
UPDATE `t2_core_picklist_value_records`
SET `meta_json` = CASE `value`
    WHEN 'p1_critical' THEN '{"sla_response_minutes":60,"sla_resolution_minutes":240,"hex_color":"#d63939"}'
    WHEN 'p2_high' THEN '{"sla_response_minutes":120,"sla_resolution_minutes":480,"hex_color":"#f76707"}'
    WHEN 'p3_medium' THEN '{"sla_response_minutes":240,"sla_resolution_minutes":960,"hex_color":"#f59f00"}'
    WHEN 'p4_low' THEN '{"sla_response_minutes":480,"sla_resolution_minutes":1920,"hex_color":"#4299e1"}'
END
WHERE `picklist_id` = 62 AND `value` IN ('p1_critical', 'p2_high', 'p3_medium', 'p4_low');

UPDATE `t2_core_picklist_value_records`
SET `stage_category` = CASE `value`
    WHEN 'resolved_success' THEN 'won'
    WHEN 'workaround' THEN 'won'
    WHEN 'rejected' THEN 'lost'
    ELSE 'open'
END
WHERE `picklist_id` = 67 AND `value` IN ('resolved_success', 'workaround', 'cannot_reproduce', 'known_bug', 'rejected');

UPDATE `t2_core_picklist_value_records`
SET `meta_json` = CASE `value`
    WHEN 'remind_owner' THEN '{"wakeup_target_status":"in_progress"}'
    WHEN 'auto_close_resolved' THEN CONCAT(
        '{"expired_target_status":"closed","expired_resolution_code":"resolved_success",',
        '"wakeup_target_status":"in_progress"}'
    )
    WHEN 'auto_close_unsuccessful' THEN CONCAT(
        '{"expired_target_status":"rejected","expired_resolution_code":"rejected",',
        '"wakeup_target_status":"in_progress"}'
    )
    ELSE `meta_json`
END
WHERE `picklist_id` = 214 AND `value` IN ('remind_owner', 'auto_close_resolved', 'auto_close_unsuccessful');

-- Project, Stage & Task Status Semantics (#110, #113, #116)
UPDATE `t2_core_picklist_value_records`
SET `stage_category` = CASE `value`
        WHEN 'on_hold' THEN 'on_hold'
        WHEN 'completed' THEN 'won'
        WHEN 'cancelled' THEN 'cancelled'
        ELSE 'open'
    END,
    `default_probability` = CASE `value`
        WHEN 'planned' THEN 0
        WHEN 'in_progress' THEN 50
        WHEN 'on_hold' THEN 25
        WHEN 'in_acceptance' THEN 90
        WHEN 'completed' THEN 100
        WHEN 'cancelled' THEN 0
    END,
    `meta_json` = CASE `value`
        WHEN 'planned' THEN '{"hex_color":"#4299e1","progress_role":"initial"}'
        WHEN 'in_progress' THEN '{"hex_color":"#206bc4","progress_role":"active","min_progress":10,"max_progress":95}'
        WHEN 'on_hold' THEN '{"hex_color":"#f59f00","progress_role":"paused"}'
        WHEN 'in_acceptance' THEN '{"hex_color":"#ae3ec9","progress_role":"review","min_progress":90,"max_progress":99}'
        WHEN 'completed' THEN CONCAT(
            '{"hex_color":"#2fb344","progress_role":"completed","min_progress":100,"max_progress":100}'
        )
        WHEN 'cancelled' THEN '{"hex_color":"#6c757d","progress_role":"cancelled"}'
    END
WHERE `picklist_id` IN (110, 113, 116)
  AND `value` IN ('planned', 'in_progress', 'on_hold', 'in_acceptance', 'completed', 'cancelled');

-- Work Time Status & Billing Multipliers (#119, #120)
UPDATE `t2_core_picklist_value_records`
SET `stage_category` = CASE `value` WHEN 'accepted' THEN 'won' WHEN 'rejected' THEN 'lost' ELSE `stage_category` END
WHERE `picklist_id` = 119 AND `value` IN ('accepted', 'rejected');

UPDATE `t2_core_picklist_value_records`
SET `stage_category` = CASE
        WHEN `value` IN ('break', 'vacation', 'sick_leave') THEN 'on_hold'
        WHEN `value` = 'unpaid_leave' THEN 'cancelled'
        ELSE `stage_category`
    END,
    `meta_json` = CASE
        WHEN `value` IN ('work', 'business_trip') THEN '{"billing_multiplier":1.0}'
        WHEN `value` = 'overtime' THEN '{"billing_multiplier":1.5}'
        WHEN `value` IN ('break', 'vacation', 'sick_leave', 'unpaid_leave') THEN '{"billing_multiplier":0.0}'
        ELSE `meta_json`
    END
WHERE `picklist_id` = 120
  AND `value` IN ('work', 'business_trip', 'overtime', 'break', 'vacation', 'sick_leave', 'unpaid_leave');

-- Quote Stages & Order Statuses (#102, #104)
UPDATE `t2_core_picklist_value_records`
SET `stage_category` = CASE `value`
        WHEN 'accepted' THEN 'won'
        WHEN 'rejected' THEN 'lost'
        WHEN 'cancelled' THEN 'cancelled'
        ELSE 'open'
    END,
    `default_probability` = CASE `value`
        WHEN 'draft' THEN 20
        WHEN 'sent' THEN 50
        WHEN 'accepted' THEN 100
        ELSE 0
    END
WHERE `picklist_id` = 102 AND `value` IN ('draft', 'sent', 'accepted', 'rejected', 'cancelled');

UPDATE `t2_core_picklist_value_records`
SET `stage_category` = CASE `value`
        WHEN 'delivered' THEN 'won'
        WHEN 'cancelled' THEN 'cancelled'
        ELSE 'open'
    END,
    `default_probability` = CASE `value`
        WHEN 'created' THEN 25
        WHEN 'in_progress' THEN 60
        WHEN 'shipped' THEN 85
        WHEN 'delivered' THEN 100
        ELSE 0
    END
WHERE `picklist_id` = 104 AND `value` IN ('created', 'in_progress', 'shipped', 'delivered', 'cancelled');

-- Calendar Event Statuses (IDs 8406..8411)
UPDATE `t2_core_picklist_value_records`
SET `stage_category` = CASE `id`
        WHEN 8409 THEN 'won'
        WHEN 8410 THEN 'cancelled'
        WHEN 8411 THEN 'on_hold'
        ELSE 'open'
    END,
    `default_probability` = CASE `id`
        WHEN 8409 THEN 100
        WHEN 8410 THEN 0
        ELSE `default_probability`
    END,
    `followup_preset_json` = CASE `id`
        WHEN 8411 THEN CONCAT(
            '{"presets":{"+30min":{"offset_minutes":30,"label_key":"postpone_30_min"},',
            '"+60min":{"offset_minutes":60,"label_key":"postpone_60_min"},',
            '"+90min":{"offset_minutes":90,"label_key":"postpone_90_min"},',
            '"+120min":{"offset_minutes":120,"label_key":"postpone_120_min"},',
            '"+240min":{"offset_minutes":240,"label_key":"postpone_240_min"},',
            '"+1day":{"offset_minutes":1440,"label_key":"postpone_1_day"},',
            '"+3days":{"offset_minutes":4320,"label_key":"postpone_3_days"},',
            '"+7days":{"offset_minutes":10080,"label_key":"postpone_7_days"},',
            '"+30days":{"offset_minutes":43200,"label_key":"postpone_30_days"}}}'
        )
        ELSE `followup_preset_json`
    END,
    `meta_json` = CASE `id`
        WHEN 8406 THEN '{"is_overdue_flag":false,"hex_color":"#4299e1"}'
        WHEN 8407 THEN '{"is_overdue_flag":false,"hex_color":"#f59f00"}'
        WHEN 8408 THEN '{"is_overdue_flag":true,"hex_color":"#d63939"}'
        WHEN 8409 THEN '{"hex_color":"#2fb344"}'
        WHEN 8410 THEN '{"hex_color":"#6c757d"}'
        WHEN 8411 THEN '{"hex_color":"#1e293b"}'
    END
WHERE `id` IN (8406, 8407, 8408, 8409, 8410, 8411);
