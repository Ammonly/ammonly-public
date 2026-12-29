-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative Picklist Option Semantics & Domain Metadata (Panel Tier 1)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(230, 90, 'unit', 'Unit of Measure', 'Catalog and inventory measurement units with precision rules', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`       = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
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
 '{"quantity_format":"decimal_4","decimal_places":4,"allow_decimal":true}', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `meta_json` = VALUES(`meta_json`);

-- Ticket Status Semantics (#61)
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `default_probability` = 10,
    `meta_json` = '{"hex_color":"#4299e1","pauses_sla":false,"wakes_on_reply":false}'
WHERE `picklist_id` = 61 AND `value` = 'verification';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `default_probability` = 50,
    `meta_json` = '{"hex_color":"#206bc4","pauses_sla":false,"wakes_on_reply":false}'
WHERE `picklist_id` = 61 AND `value` = 'in_progress';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'on_hold', `default_probability` = 60,
    `meta_json` = CONCAT(
        '{"hex_color":"#f76707","pauses_sla":true,"wakes_on_reply":true,',
        '"wakeup_target_status":"in_progress"}'
    )
WHERE `picklist_id` = 61 AND `value` = 'awaiting_response';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'on_hold', `default_probability` = 85,
    `meta_json` = CONCAT(
        '{"hex_color":"#ae3ec9","pauses_sla":true,"wakes_on_reply":true,',
        '"wakeup_target_status":"in_progress"}'
    )
WHERE `picklist_id` = 61 AND `value` = 'awaiting_acceptance';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'on_hold', `default_probability` = 40,
    `meta_json` = CONCAT(
        '{"hex_color":"#f59f00","pauses_sla":true,"wakes_on_reply":true,',
        '"is_pending_timer":true,"wakeup_target_status":"in_progress"}'
    )
WHERE `picklist_id` = 61 AND `value` IN ('pending', 'pending_reminder');

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'on_hold', `default_probability` = 40,
    `meta_json` = CONCAT(
        '{"hex_color":"#0ca678","pauses_sla":true,"wakes_on_reply":true,"is_pending_timer":true,',
        '"expired_target_status":"closed","expired_resolution_code":"resolved_success",',
        '"wakeup_target_status":"in_progress"}'
    )
WHERE `picklist_id` = 61 AND `value` = 'pending_auto_close_success';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'on_hold', `default_probability` = 40,
    `meta_json` = CONCAT(
        '{"hex_color":"#f76707","pauses_sla":true,"wakes_on_reply":true,"is_pending_timer":true,',
        '"expired_target_status":"rejected","expired_resolution_code":"rejected",',
        '"wakeup_target_status":"in_progress"}'
    )
WHERE `picklist_id` = 61 AND `value` = 'pending_auto_close_unsuccessful';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'won', `default_probability` = 100,
    `meta_json` = '{"hex_color":"#2fb344","issues_csat":true}'
WHERE `picklist_id` = 61 AND `value` = 'closed';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'lost', `default_probability` = 0,
    `meta_json` = '{"hex_color":"#d63939","issues_csat":false}'
WHERE `picklist_id` = 61 AND `value` = 'rejected';

-- Ticket Resolution Code & Pending Action Semantics (#67, #214)
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = CASE `value`
    WHEN 'resolved_success' THEN 'won'
    WHEN 'workaround' THEN 'won'
    WHEN 'rejected' THEN 'lost'
    ELSE 'open'
END
WHERE `picklist_id` = 67 AND `value` IN ('resolved_success', 'workaround', 'cannot_reproduce', 'known_bug', 'rejected');

UPDATE `t1_core_picklist_value_records`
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

-- Ticket Priority SLA Targets (#62)
UPDATE `t1_core_picklist_value_records`
SET `meta_json` = '{"sla_response_minutes":60,"sla_resolution_minutes":240,"hex_color":"#d63939"}'
WHERE `picklist_id` = 62 AND `value` = 'p1_critical';

UPDATE `t1_core_picklist_value_records`
SET `meta_json` = '{"sla_response_minutes":120,"sla_resolution_minutes":480,"hex_color":"#f76707"}'
WHERE `picklist_id` = 62 AND `value` = 'p2_high';

UPDATE `t1_core_picklist_value_records`
SET `meta_json` = '{"sla_response_minutes":240,"sla_resolution_minutes":960,"hex_color":"#f59f00"}'
WHERE `picklist_id` = 62 AND `value` = 'p3_medium';

UPDATE `t1_core_picklist_value_records`
SET `meta_json` = '{"sla_response_minutes":480,"sla_resolution_minutes":1920,"hex_color":"#4299e1"}'
WHERE `picklist_id` = 62 AND `value` = 'p4_low';

-- Project, Stage & Task Status Semantics (#110, #113, #116)
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `default_probability` = 0,
    `meta_json` = '{"hex_color":"#4299e1","progress_role":"initial"}'
WHERE `picklist_id` IN (110, 113, 116) AND `value` = 'planned';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `default_probability` = 50,
    `meta_json` = '{"hex_color":"#206bc4","progress_role":"active","min_progress":10,"max_progress":95}'
WHERE `picklist_id` IN (110, 113, 116) AND `value` = 'in_progress';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'on_hold', `default_probability` = 25,
    `meta_json` = '{"hex_color":"#f59f00","progress_role":"paused"}'
WHERE `picklist_id` IN (110, 113, 116) AND `value` = 'on_hold';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `default_probability` = 90,
    `meta_json` = '{"hex_color":"#ae3ec9","progress_role":"review","min_progress":90,"max_progress":99}'
WHERE `picklist_id` IN (110, 113, 116) AND `value` = 'in_acceptance';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'won', `default_probability` = 100,
    `meta_json` = '{"hex_color":"#2fb344","progress_role":"completed","min_progress":100,"max_progress":100}'
WHERE `picklist_id` IN (110, 113, 116) AND `value` = 'completed';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'cancelled', `default_probability` = 0,
    `meta_json` = '{"hex_color":"#6c757d","progress_role":"cancelled"}'
WHERE `picklist_id` IN (110, 113, 116) AND `value` = 'cancelled';

-- Work Time Status & Billing Multipliers (#119, #120)
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'won' WHERE `picklist_id` = 119 AND `value` = 'accepted';
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'lost' WHERE `picklist_id` = 119 AND `value` = 'rejected';

UPDATE `t1_core_picklist_value_records`
SET `meta_json` = '{"billing_multiplier":1.0}'
WHERE `picklist_id` = 120 AND `value` IN ('work', 'business_trip');

UPDATE `t1_core_picklist_value_records`
SET `meta_json` = '{"billing_multiplier":1.5}'
WHERE `picklist_id` = 120 AND `value` = 'overtime';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'on_hold', `meta_json` = '{"billing_multiplier":0.0}'
WHERE `picklist_id` = 120 AND `value` IN ('break', 'vacation', 'sick_leave');

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'cancelled', `meta_json` = '{"billing_multiplier":0.0}'
WHERE `picklist_id` = 120 AND `value` = 'unpaid_leave';

-- Quote Stages & Order Statuses (#102, #104)
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `default_probability` = 20 WHERE `picklist_id` = 102 AND `value` = 'draft';
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `default_probability` = 50 WHERE `picklist_id` = 102 AND `value` = 'sent';
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'won', `default_probability` = 100 WHERE `picklist_id` = 102 AND `value` = 'accepted';
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'lost', `default_probability` = 0 WHERE `picklist_id` = 102 AND `value` = 'rejected';
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'cancelled', `default_probability` = 0 WHERE `picklist_id` = 102 AND `value` = 'cancelled';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `default_probability` = 25 WHERE `picklist_id` = 104 AND `value` = 'created';
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `default_probability` = 60 WHERE `picklist_id` = 104 AND `value` = 'in_progress';
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `default_probability` = 85 WHERE `picklist_id` = 104 AND `value` = 'shipped';
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'won', `default_probability` = 100 WHERE `picklist_id` = 104 AND `value` = 'delivered';
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'cancelled', `default_probability` = 0 WHERE `picklist_id` = 104 AND `value` = 'cancelled';

-- Calendar Event Statuses (IDs 8406..8411)
UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `meta_json` = '{"is_overdue_flag":false,"hex_color":"#4299e1"}'
WHERE `id` = 8406 AND `value` = 'planned';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `meta_json` = '{"is_overdue_flag":false,"hex_color":"#f59f00"}'
WHERE `id` = 8407 AND `value` = 'in_progress';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'open', `meta_json` = '{"is_overdue_flag":true,"hex_color":"#d63939"}'
WHERE `id` = 8408 AND `value` = 'overdue';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'won', `default_probability` = 100, `meta_json` = '{"hex_color":"#2fb344"}'
WHERE `id` = 8409 AND `value` = 'completed';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'cancelled', `default_probability` = 0, `meta_json` = '{"hex_color":"#6c757d"}'
WHERE `id` = 8410 AND `value` = 'cancelled';

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = 'on_hold',
    `followup_preset_json` = CONCAT(
        '{"presets":{"+30min":{"offset_minutes":30,"label_key":"postpone_30_min"},',
        '"+60min":{"offset_minutes":60,"label_key":"postpone_60_min"},',
        '"+90min":{"offset_minutes":90,"label_key":"postpone_90_min"},',
        '"+120min":{"offset_minutes":120,"label_key":"postpone_120_min"},',
        '"+240min":{"offset_minutes":240,"label_key":"postpone_240_min"},',
        '"+1day":{"offset_minutes":1440,"label_key":"postpone_1_day"},',
        '"+3days":{"offset_minutes":4320,"label_key":"postpone_3_days"},',
        '"+7days":{"offset_minutes":10080,"label_key":"postpone_7_days"},',
        '"+30days":{"offset_minutes":43200,"label_key":"postpone_30_days"}}}'
    ),
    `meta_json` = '{"hex_color":"#1e293b"}'
WHERE `id` = 8411 AND `value` = 'postponed';
