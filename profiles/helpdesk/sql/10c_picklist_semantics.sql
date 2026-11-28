-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative Picklist Option Semantics & Domain Metadata (Helpdesk Tier 2)
-- ============================================================================

-- Apply identical semantics directly on Helpdesk h_core_picklist_value_records
UPDATE `h_core_picklist_value_records`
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

UPDATE `h_core_picklist_value_records`
SET `meta_json` = CASE `value`
    WHEN 'p1_critical' THEN '{"sla_response_minutes":60,"sla_resolution_minutes":240,"hex_color":"#d63939"}'
    WHEN 'p2_high' THEN '{"sla_response_minutes":120,"sla_resolution_minutes":480,"hex_color":"#f76707"}'
    WHEN 'p3_medium' THEN '{"sla_response_minutes":240,"sla_resolution_minutes":960,"hex_color":"#f59f00"}'
    WHEN 'p4_low' THEN '{"sla_response_minutes":480,"sla_resolution_minutes":1920,"hex_color":"#4299e1"}'
END
WHERE `picklist_id` = 62 AND `value` IN ('p1_critical', 'p2_high', 'p3_medium', 'p4_low');

UPDATE `h_core_picklist_value_records`
SET `stage_category` = CASE `value`
    WHEN 'resolved_success' THEN 'won'
    WHEN 'workaround' THEN 'won'
    WHEN 'rejected' THEN 'lost'
    ELSE 'open'
END
WHERE `picklist_id` = 67 AND `value` IN ('resolved_success', 'workaround', 'cannot_reproduce', 'known_bug', 'rejected');

UPDATE `h_core_picklist_value_records`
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

UPDATE `h_core_picklist_value_records`
SET `meta_json` = CASE
    WHEN `value` IN ('work', 'business_trip', 'implementation', 'consultation', 'maintenance_sla')
        THEN '{"billing_multiplier":1.0}'
    WHEN `value` = 'analysis_audit' THEN '{"billing_multiplier":1.25}'
    WHEN `value` = 'overtime' THEN '{"billing_multiplier":1.5}'
    WHEN `value` = 'emergency_24_7' THEN '{"billing_multiplier":2.0}'
    ELSE `meta_json`
END
WHERE `picklist_id` = 120
  AND `value` IN (
      'work', 'business_trip', 'implementation', 'consultation',
      'maintenance_sla', 'analysis_audit', 'overtime', 'emergency_24_7'
  );
