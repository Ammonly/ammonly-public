<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative bootstrap picklist option semantics for pre-DB and minimal SQLite test environments.
 *
 * Primary source of truth at runtime is `#19 system_picklists` (`*_core_picklist_value_records`).
 *
 * @return array<string, mixed>
 */
$hexAzure = '#4299e1';
$hexPrimary = '#206bc4';
$hexWarning = '#f59f00';
$hexPurple = '#ae3ec9';
$hexSuccess = '#2fb344';
$hexSecondary = '#6c757d';
$hexDanger = '#d63939';
$hexOrange = '#f76707';
$hexTeal = '#0ca678';
$lblInProgress = 'In Progress';

$projectStatusDefaults = [
    'planned' => [
        'label' => 'Planned', 'color' => 'info', 'stage_category' => 'open', 'default_probability' => 0,
        'meta' => ['hex_color' => $hexAzure, 'progress_role' => 'initial'],
    ],
    'in_progress' => [
        'label' => $lblInProgress, 'color' => 'primary', 'stage_category' => 'open', 'default_probability' => 50,
        'meta' => ['hex_color' => $hexPrimary, 'progress_role' => 'active', 'min_progress' => 10, 'max_progress' => 95],
    ],
    'on_hold' => [
        'label' => 'On Hold', 'color' => 'warning', 'stage_category' => 'on_hold', 'default_probability' => 25,
        'meta' => ['hex_color' => $hexWarning, 'progress_role' => 'paused'],
    ],
    'in_acceptance' => [
        'label' => 'Pending Approval', 'color' => 'purple', 'stage_category' => 'open', 'default_probability' => 90,
        'meta' => ['hex_color' => $hexPurple, 'progress_role' => 'review', 'min_progress' => 90, 'max_progress' => 99],
    ],
    'completed' => [
        'label' => 'Completed', 'color' => 'success', 'stage_category' => 'won', 'default_probability' => 100,
        'meta' => [
            'hex_color' => $hexSuccess, 'progress_role' => 'completed', 'min_progress' => 100, 'max_progress' => 100,
        ],
    ],
    'cancelled' => [
        'label' => 'Cancelled', 'color' => 'secondary', 'stage_category' => 'cancelled', 'default_probability' => 0,
        'meta' => ['hex_color' => $hexSecondary, 'progress_role' => 'cancelled'],
    ],
];

$ticketPriorityDefaults = [
    'p1_critical' => ['label' => 'Critical (P1)', 'color' => 'danger', 'stage_category' => 'open',
        'meta' => ['sla_response_minutes' => 60, 'sla_resolution_minutes' => 240, 'hex_color' => $hexDanger]],
    'p2_high' => ['label' => 'High (P2)', 'color' => 'orange', 'stage_category' => 'open',
        'meta' => ['sla_response_minutes' => 120, 'sla_resolution_minutes' => 480, 'hex_color' => $hexOrange]],
    'p3_medium' => ['label' => 'Medium (P3)', 'color' => 'yellow', 'stage_category' => 'open',
        'meta' => ['sla_response_minutes' => 240, 'sla_resolution_minutes' => 960, 'hex_color' => $hexWarning]],
    'p4_low' => ['label' => 'Low (P4)', 'color' => 'azure', 'stage_category' => 'open',
        'meta' => ['sla_response_minutes' => 480, 'sla_resolution_minutes' => 1920, 'hex_color' => $hexAzure]],
];

$calendarPostponePresets = [
    '+30min'  => ['offset_minutes' => 30, 'label_key' => 'postpone_30_min', 'label' => '+30 minutes'],
    '+60min'  => ['offset_minutes' => 60, 'label_key' => 'postpone_60_min', 'label' => '+60 minutes (1 hour)'],
    '+90min'  => ['offset_minutes' => 90, 'label_key' => 'postpone_90_min', 'label' => '+90 minutes (1.5 hours)'],
    '+120min' => ['offset_minutes' => 120, 'label_key' => 'postpone_120_min', 'label' => '+120 minutes (2 hours)'],
    '+240min' => ['offset_minutes' => 240, 'label_key' => 'postpone_240_min', 'label' => '+240 minutes (4 hours)'],
    '+1day'   => ['offset_minutes' => 1440, 'label_key' => 'postpone_1_day', 'label' => '+1 day (tomorrow)'],
    '+3days'  => ['offset_minutes' => 4320, 'label_key' => 'postpone_3_days', 'label' => '+3 days'],
    '+7days'  => ['offset_minutes' => 10080, 'label_key' => 'postpone_7_days', 'label' => '+7 days (1 week)'],
    '+30days' => ['offset_minutes' => 43200, 'label_key' => 'postpone_30_days', 'label' => '+30 days (1 month)'],
];

$intUnitMeta = ['quantity_format' => 'integer', 'decimal_places' => 0, 'allow_decimal' => false];
$dec2UnitMeta = ['quantity_format' => 'decimal_2', 'decimal_places' => 2, 'allow_decimal' => true];
$dec3UnitMeta = ['quantity_format' => 'decimal_3', 'decimal_places' => 3, 'allow_decimal' => true];
$dec4UnitMeta = ['quantity_format' => 'decimal_4', 'decimal_places' => 4, 'allow_decimal' => true];
$zeroBillMeta = ['billing_multiplier' => 0.00];

$invoiceExempt = [
    'payment_status', 'paid_amount', 'remaining_amount', 'paid_date',
    'allocated_cost_net', 'unallocated_cost_net', 'cost_allocation_status',
    'is_shared', 'owner', 'co_owners',
];
$warehouseExempt = ['notes', 'paired_mw_id', 'paired_mp_id', 'is_shared', 'owner', 'co_owners'];
$fiscalMeta = ['fiscal_lock' => true];

return [
    'color_palette_hex' => [
        'success' => $hexSuccess, 'green' => $hexSuccess, 'teal' => $hexTeal,
        'primary' => $hexPrimary, 'blue' => $hexPrimary, 'info' => $hexAzure, 'azure' => $hexAzure, 'cyan' => '#17a2b8',
        'purple' => $hexPurple, 'indigo' => '#4263eb', 'pink' => '#d6336c',
        'warning' => $hexWarning, 'yellow' => $hexWarning, 'orange' => $hexOrange,
        'danger' => $hexDanger, 'red' => $hexDanger,
        'secondary' => $hexSecondary, 'dark' => '#1e293b',
    ],
    'picklist_aliases' => [
        'ticket_priority' => 'priority', 'stage_status' => 'project_status', 'task_status' => 'project_status',
        'cms_invoice_status' => 'invoice_status', 'credit_note_status' => 'invoice_status',
        'fiscal_receipt_status' => 'invoice_status', 'po_status' => 'purchase_order_status',
    ],
    'picklists' => [
        'ticket_status' => [
            'verification' => [
                'label' => 'Verification', 'color' => 'azure', 'stage_category' => 'open', 'default_probability' => 10,
                'meta' => ['hex_color' => $hexAzure, 'pauses_sla' => false, 'wakes_on_reply' => false],
            ],
            'in_progress' => [
                'label' => $lblInProgress, 'color' => 'primary', 'stage_category' => 'open',
                'default_probability' => 50,
                'meta' => ['hex_color' => $hexPrimary, 'pauses_sla' => false, 'wakes_on_reply' => false],
            ],
            'awaiting_response' => [
                'label' => 'Awaiting Response', 'color' => 'orange', 'stage_category' => 'on_hold',
                'default_probability' => 60,
                'meta' => ['hex_color' => $hexOrange, 'pauses_sla' => true, 'wakes_on_reply' => true,
                    'wakeup_target_status' => 'in_progress'],
            ],
            'awaiting_acceptance' => [
                'label' => 'Awaiting Approval', 'color' => 'purple', 'stage_category' => 'on_hold',
                'default_probability' => 85,
                'meta' => ['hex_color' => $hexPurple, 'pauses_sla' => true, 'wakes_on_reply' => true,
                    'wakeup_target_status' => 'in_progress'],
            ],
            'pending' => [
                'label' => 'Pending', 'color' => 'warning', 'stage_category' => 'on_hold', 'default_probability' => 40,
                'meta' => ['hex_color' => $hexWarning, 'pauses_sla' => true, 'wakes_on_reply' => true,
                    'is_pending_timer' => true, 'wakeup_target_status' => 'in_progress'],
            ],
            'pending_reminder' => [
                'label' => 'Pending Reminder', 'color' => 'warning', 'stage_category' => 'on_hold',
                'default_probability' => 40,
                'meta' => ['hex_color' => $hexWarning, 'pauses_sla' => true, 'wakes_on_reply' => true,
                    'is_pending_timer' => true, 'wakeup_target_status' => 'in_progress'],
            ],
            'pending_auto_close_plus' => [
                'label' => 'Pending Auto-Close (+)', 'color' => 'teal', 'stage_category' => 'on_hold',
                'default_probability' => 80,
                'meta' => ['hex_color' => $hexTeal, 'pauses_sla' => true, 'wakes_on_reply' => true,
                    'is_pending_timer' => true, 'expired_target_status' => 'closed',
                    'expired_resolution_code' => 'resolved_success', 'wakeup_target_status' => 'in_progress'],
            ],
            'pending_auto_close_minus' => [
                'label' => 'Pending Auto-Close (-)', 'color' => 'orange', 'stage_category' => 'on_hold',
                'default_probability' => 20,
                'meta' => ['hex_color' => $hexOrange, 'pauses_sla' => true, 'wakes_on_reply' => true,
                    'is_pending_timer' => true, 'expired_target_status' => 'rejected',
                    'expired_resolution_code' => 'rejected', 'wakeup_target_status' => 'in_progress'],
            ],
            'pending_auto_close_success' => [
                'label' => 'Pending Auto-Close (+)', 'color' => 'teal', 'stage_category' => 'on_hold',
                'default_probability' => 80,
                'meta' => ['hex_color' => $hexTeal, 'pauses_sla' => true, 'wakes_on_reply' => true,
                    'is_pending_timer' => true, 'expired_target_status' => 'closed',
                    'expired_resolution_code' => 'resolved_success', 'wakeup_target_status' => 'in_progress'],
            ],
            'pending_auto_close_unsuccessful' => [
                'label' => 'Pending Auto-Close (-)', 'color' => 'orange', 'stage_category' => 'on_hold',
                'default_probability' => 20,
                'meta' => ['hex_color' => $hexOrange, 'pauses_sla' => true, 'wakes_on_reply' => true,
                    'is_pending_timer' => true, 'expired_target_status' => 'rejected',
                    'expired_resolution_code' => 'rejected', 'wakeup_target_status' => 'in_progress'],
            ],
            'resolved'         => [
                'label' => 'Resolved', 'color' => 'success', 'stage_category' => 'won', 'default_probability' => 100,
                'meta' => ['hex_color' => $hexSuccess, 'issues_csat' => true],
            ],
            'resolved_success' => [
                'label' => 'Resolved Successfully', 'color' => 'success', 'stage_category' => 'won',
                'default_probability' => 100, 'meta' => ['hex_color' => $hexSuccess, 'issues_csat' => true],
            ],
            'closed'           => [
                'label' => 'Closed', 'color' => 'success', 'stage_category' => 'won', 'default_probability' => 100,
                'meta' => ['hex_color' => $hexSuccess, 'issues_csat' => true],
            ],
            'rejected'         => [
                'label' => 'Rejected', 'color' => 'danger', 'stage_category' => 'lost', 'default_probability' => 0,
                'meta' => ['hex_color' => $hexDanger],
            ],
            'cancelled'        => [
                'label' => 'Cancelled', 'color' => 'secondary', 'stage_category' => 'cancelled',
                'default_probability' => 0, 'meta' => ['hex_color' => $hexSecondary],
            ],
        ],
        'priority'        => $ticketPriorityDefaults,
        'ticket_priority' => $ticketPriorityDefaults,
        'project_status'  => $projectStatusDefaults,
        'stage_status'    => $projectStatusDefaults,
        'task_status'     => $projectStatusDefaults,
        'work_time_type' => [
            'work'            => ['color' => 'primary', 'meta' => ['billing_multiplier' => 1.00]],
            'implementation'  => ['color' => 'primary', 'meta' => ['billing_multiplier' => 1.00]],
            'consultation'    => ['color' => 'info', 'meta' => ['billing_multiplier' => 1.00]],
            'analysis_audit'  => ['color' => 'azure', 'meta' => ['billing_multiplier' => 1.25]],
            'maintenance_sla' => ['color' => 'teal', 'meta' => ['billing_multiplier' => 1.00]],
            'overtime'        => ['color' => 'warning', 'meta' => ['billing_multiplier' => 1.50]],
            'emergency_24_7'  => ['color' => 'danger', 'meta' => ['billing_multiplier' => 2.00]],
            'training'        => ['color' => 'purple', 'meta' => ['billing_multiplier' => 1.00]],
            'business_trip'   => ['color' => 'info', 'meta' => ['billing_multiplier' => 1.00]],
            'break'        => ['color' => 'secondary', 'stage_category' => 'on_hold', 'meta' => $zeroBillMeta],
            'vacation'     => ['color' => 'success', 'stage_category' => 'on_hold', 'meta' => $zeroBillMeta],
            'unpaid_leave' => ['color' => 'dark', 'stage_category' => 'cancelled', 'meta' => $zeroBillMeta],
            'sick_leave'   => ['color' => 'danger', 'stage_category' => 'on_hold', 'meta' => $zeroBillMeta],
        ],
        'work_time_status' => [
            'pending'  => ['label' => 'Pending Approval', 'color' => 'warning', 'stage_category' => 'open'],
            'accepted' => ['label' => 'Accepted', 'color' => 'success', 'stage_category' => 'won'],
            'rejected' => ['label' => 'Rejected', 'color' => 'danger', 'stage_category' => 'lost'],
        ],
        'unit' => [
            'szt'        => ['label' => 'pcs', 'color' => 'secondary', 'meta' => $intUnitMeta],
            'pcs'        => ['label' => 'pcs', 'color' => 'secondary', 'meta' => $intUnitMeta],
            'kpl'        => ['label' => 'set', 'color' => 'secondary', 'meta' => $intUnitMeta],
            'opak'       => ['label' => 'pack', 'color' => 'secondary', 'meta' => $intUnitMeta],
            'lic.'       => ['label' => 'license', 'color' => 'azure', 'meta' => $intUnitMeta],
            'lic'        => ['label' => 'license', 'color' => 'azure', 'meta' => $intUnitMeta],
            'stanowisko' => ['label' => 'seat', 'color' => 'azure', 'meta' => $intUnitMeta],
            'godz'       => ['label' => 'hour', 'color' => 'primary', 'meta' => $dec2UnitMeta],
            'h'          => ['label' => 'hour', 'color' => 'primary', 'meta' => $dec2UnitMeta],
            'dni'        => ['label' => 'day', 'color' => 'primary', 'meta' => $dec2UnitMeta],
            "us\u{0142}" => ['label' => 'service', 'color' => 'info', 'meta' => $dec2UnitMeta],
            'usl'        => ['label' => 'service', 'color' => 'info', 'meta' => $dec2UnitMeta],
            'm'          => ['label' => 'meter', 'color' => 'teal', 'meta' => $dec2UnitMeta],
            "m\u{00B2}"  => ['label' => 'sq. meter', 'color' => 'teal', 'meta' => $dec2UnitMeta],
            'msc'        => ['label' => 'month', 'color' => 'purple', 'meta' => $dec2UnitMeta],
            'kg'         => ['label' => 'kilogram', 'color' => 'warning', 'meta' => $dec3UnitMeta],
            't'          => ['label' => 'tonne', 'color' => 'warning', 'meta' => $dec3UnitMeta],
            'l'          => ['label' => 'liter', 'color' => 'info', 'meta' => $dec3UnitMeta],
            "m\u{00B3}"  => ['label' => 'cubic meter', 'color' => 'teal', 'meta' => $dec4UnitMeta],
        ],
        'calendar_status' => [
            'planned' => ['label' => 'Planned', 'color' => 'info', 'stage_category' => 'open',
                'meta' => ['is_overdue_flag' => false]],
            'in_progress' => ['label' => 'In Progress', 'color' => 'warning', 'stage_category' => 'open',
                'meta' => ['is_overdue_flag' => false]],
            'overdue' => ['label' => 'Overdue', 'color' => 'danger', 'stage_category' => 'open',
                'meta' => ['is_overdue_flag' => true]],
            'completed' => ['label' => 'Completed', 'color' => 'success', 'stage_category' => 'won',
                'default_probability' => 100],
            'cancelled' => ['label' => 'Cancelled', 'color' => 'secondary', 'stage_category' => 'cancelled',
                'default_probability' => 0],
            'postponed' => ['label' => 'Postponed', 'color' => 'dark', 'stage_category' => 'on_hold',
                'followup_preset' => ['presets' => $calendarPostponePresets]],
        ],
        'opportunity_status' => [
            'verification' => ['color' => 'secondary', 'stage_category' => 'open', 'default_probability' => 10],
            'requirements' => ['color' => 'info', 'stage_category' => 'open', 'default_probability' => 25],
            'estimation'   => ['color' => 'azure', 'stage_category' => 'open', 'default_probability' => 40],
            'quote'        => ['color' => 'primary', 'stage_category' => 'open', 'default_probability' => 60],
            'order'        => ['color' => 'purple', 'stage_category' => 'open', 'default_probability' => 80],
            'fulfillment'  => ['color' => 'warning', 'stage_category' => 'open', 'default_probability' => 90],
            'won'          => ['color' => 'success', 'stage_category' => 'won', 'default_probability' => 100],
            'lost'         => ['color' => 'danger', 'stage_category' => 'lost', 'default_probability' => 0],
            'closed_lost'  => ['color' => 'danger', 'stage_category' => 'lost', 'default_probability' => 0],
            'disqualified' => ['color' => 'danger', 'stage_category' => 'lost', 'default_probability' => 0],
            'abandoned'    => ['color' => 'secondary', 'stage_category' => 'cancelled', 'default_probability' => 0],
            'cancelled'    => ['color' => 'danger', 'stage_category' => 'lost', 'default_probability' => 0],
            'canceled'     => ['color' => 'danger', 'stage_category' => 'lost', 'default_probability' => 0],
        ],
        'quote_stage' => [
            'draft'     => ['color' => 'secondary', 'stage_category' => 'open', 'default_probability' => 20],
            'sent'      => ['color' => 'info', 'stage_category' => 'open', 'default_probability' => 50],
            'accepted'  => ['color' => 'success', 'stage_category' => 'won', 'default_probability' => 100],
            'ordered'   => [
                'label' => 'Ordered', 'color' => 'primary', 'stage_category' => 'won',
                'default_probability' => 100, 'locks_record_edit' => 1,
            ],
            'rejected'  => ['color' => 'danger', 'stage_category' => 'lost', 'default_probability' => 0],
            'cancelled' => ['color' => 'dark', 'stage_category' => 'cancelled', 'default_probability' => 0],
        ],
        'order_status' => [
            'created'     => ['color' => 'secondary', 'stage_category' => 'open', 'default_probability' => 25],
            'in_progress' => ['color' => 'primary', 'stage_category' => 'open', 'default_probability' => 60],
            'shipped'     => ['color' => 'info', 'stage_category' => 'open', 'default_probability' => 85],
            'delivered'   => ['color' => 'success', 'stage_category' => 'won', 'default_probability' => 100],
            'cancelled'   => ['color' => 'danger', 'stage_category' => 'cancelled', 'default_probability' => 0],
        ],
        'ticket_channel' => [
            'portal'         => ['label' => 'Customer Portal', 'color' => 'azure'],
            'email'          => ['label' => 'Email', 'color' => 'info'],
            'phone'          => ['label' => 'Phone', 'color' => 'success'],
            'chat'           => ['label' => 'Live Chat', 'color' => 'purple'],
            'in_person'      => ['label' => 'In Person', 'color' => 'yellow'],
            'api'            => ['label' => 'REST API', 'color' => 'dark'],
            'api_monitoring' => ['label' => 'Monitoring / API', 'color' => 'dark'],
        ],
        'ticket_pending_action' => [
            'remind_owner' => [
                'label' => 'Notify Engineer (Reminder)', 'color' => 'warning',
                'meta' => ['wakeup_target_status' => 'in_progress'],
            ],
            'auto_close_resolved' => [
                'label' => 'Auto-Close as Resolved (+)', 'color' => 'success', 'stage_category' => 'won',
                'meta' => ['expired_target_status' => 'closed', 'expired_resolution_code' => 'resolved_success'],
            ],
            'auto_close_unsuccessful' => [
                'label' => 'Auto-Close as Unresolved (-)', 'color' => 'danger', 'stage_category' => 'lost',
                'meta' => ['expired_target_status' => 'rejected', 'expired_resolution_code' => 'rejected'],
            ],
        ],
        'resolution_code' => [
            'resolved_success' => ['label' => 'Resolved Successfully', 'color' => 'success', 'stage_category' => 'won'],
            'workaround'       => ['label' => 'Workaround', 'color' => 'azure', 'stage_category' => 'won'],
            'cannot_reproduce' => [
                'label' => 'Unable to reproduce', 'color' => 'secondary', 'stage_category' => 'lost',
            ],
            'known_bug'        => ['label' => 'Software Bug', 'color' => 'warning', 'stage_category' => 'open'],
            'rejected'         => ['label' => 'Rejected', 'color' => 'danger', 'stage_category' => 'lost'],
        ],
        'invoice_status' => [
            'draft' => ['label' => 'Draft', 'color' => 'secondary', 'stage_category' => 'open'],
            'verification' => ['label' => 'In Verification', 'color' => 'info', 'stage_category' => 'open'],
            'pending_approval' => ['label' => 'Pending Approval', 'color' => 'warning', 'stage_category' => 'open'],
            'accepted' => [
                'label' => 'Accepted', 'color' => 'success', 'stage_category' => 'won', 'locks_record_edit' => 1,
                'is_lock_irreversible' => 1, 'required_transition_action' => 'approve_invoice',
                'lock_exempt_fields' => $invoiceExempt, 'meta' => $fiscalMeta,
            ],
            'issued' => [
                'label' => 'Issued', 'color' => 'success', 'stage_category' => 'won', 'locks_record_edit' => 1,
                'is_lock_irreversible' => 1, 'required_transition_action' => 'issue_invoice',
                'lock_exempt_fields' => $invoiceExempt, 'meta' => $fiscalMeta,
            ],
            'paid' => [
                'label' => 'Paid', 'color' => 'success', 'stage_category' => 'won', 'locks_record_edit' => 1,
                'is_lock_irreversible' => 1, 'lock_exempt_fields' => $invoiceExempt, 'meta' => $fiscalMeta,
            ],
            'fiscalized' => [
                'label' => 'Fiscalized', 'color' => 'success', 'stage_category' => 'won',
                'locks_record_edit' => 1, 'is_lock_irreversible' => 1, 'meta' => $fiscalMeta,
            ],
            'closed' => [
                'label' => 'Closed', 'color' => 'dark', 'stage_category' => 'won',
                'locks_record_edit' => 1, 'is_lock_irreversible' => 1, 'meta' => $fiscalMeta,
            ],
            'cancelled' => [
                'label' => 'Cancelled', 'color' => 'danger', 'stage_category' => 'cancelled',
                'locks_record_edit' => 1, 'is_lock_irreversible' => 1, 'meta' => $fiscalMeta,
            ],
        ],
        'document_status' => [
            'draft' => ['label' => 'Draft', 'color' => 'secondary', 'stage_category' => 'open'],
            'verification' => ['label' => 'Verification', 'color' => 'warning', 'stage_category' => 'open'],
            'accepted' => ['label' => 'Approved', 'color' => 'success', 'stage_category' => 'won'],
            'rejected' => ['label' => 'Rejected', 'color' => 'danger', 'stage_category' => 'lost'],
        ],
        'warehouse_document_status' => [
            'draft' => ['label' => 'Draft', 'color' => 'secondary', 'stage_category' => 'open'],
            'verification' => ['label' => 'In Verification', 'color' => 'info', 'stage_category' => 'open'],
            'pending_approval' => ['label' => 'Pending Approval', 'color' => 'warning', 'stage_category' => 'open'],
            'reserved' => [
                'label' => 'Reserved', 'color' => 'primary', 'stage_category' => 'on_hold', 'locks_record_edit' => 1,
                'is_lock_irreversible' => 0, 'unlock_action' => 'edit', 'lock_exempt_fields' => $warehouseExempt,
            ],
            'accepted' => [
                'label' => 'Accepted', 'color' => 'success', 'stage_category' => 'won', 'locks_record_edit' => 1,
                'is_lock_irreversible' => 0, 'unlock_action' => 'edit', 'lock_exempt_fields' => $warehouseExempt,
            ],
            'cancelled' => [
                'label' => 'Cancelled', 'color' => 'danger', 'stage_category' => 'cancelled',
                'locks_record_edit' => 1, 'is_lock_irreversible' => 1,
            ],
        ],
        'purchase_order_status' => [
            'draft' => ['label' => 'Draft', 'color' => 'secondary', 'stage_category' => 'open'],
            'sent' => ['label' => 'Sent to Supplier', 'color' => 'info', 'stage_category' => 'open'],
            'confirmed' => ['label' => 'Confirmed', 'color' => 'primary', 'stage_category' => 'open'],
            'partially_received' => ['label' => 'Partially Received', 'color' => 'warning', 'stage_category' => 'open'],
            'received' => [
                'label' => 'Received', 'color' => 'success', 'stage_category' => 'won', 'locks_record_edit' => 1,
                'is_lock_irreversible' => 0, 'unlock_action' => 'edit',
                'lock_exempt_fields' => [
                    'notes', 'settled_cost_net', 'remaining_cost_net', 'cost_settlement_status',
                    'is_shared', 'owner', 'co_owners',
                ],
            ],
            'cancelled' => [
                'label' => 'Cancelled', 'color' => 'danger', 'stage_category' => 'cancelled',
                'locks_record_edit' => 1, 'is_lock_irreversible' => 1,
            ],
        ],
        'newsletter_category' => [
            'cms_news'        => ['label' => 'Notify me about store news'],
            'cms_promotions'  => ['label' => 'Store promotions & special offers'],
            'product_updates' => ['label' => 'Product launches & updates'],
            'b2b_partner'     => ['label' => 'B2B & partner announcements'],
            'company_blog'    => ['label' => 'Guides, articles & knowledge base'],
        ],
    ],
];
