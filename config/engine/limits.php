<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative bootstrap defaults and memory safety bounds for engine runtime parameters.
 *
 * Primary source of truth at runtime is `#8 settings_parameters` (`*_core_settings_records`).
 * These values provide deterministic pre-DB / unit-test fallbacks and upper OOM ceilings.
 *
 * @return array<string, mixed>
 */
return [
    'datagrid_default_limit'                  => 15,
    'datagrid_allowed_limits'                 => [10, 15, 25, 50, 100],
    'datagrid_max_limit'                      => 500,
    'inventory_catalog_picker_limit'          => 50,
    'default_product_unit'                    => 'pcs',
    'default_service_unit'                    => 'h',
    'kanban_card_limit'                       => 300,
    'calendar_event_limit'                    => 1000,
    'scoped_calendar_event_limit'             => 250,
    'related_calendar_limit'                  => 100,
    'related_work_time_limit'                 => 100,
    'timeline_page_limit'                     => 20,
    'session_idle_timeout'                    => 900,
    'impersonation_max_ttl'                   => 3600,
    'default_currency'                        => 'PLN',
    'timezone'                                => 'Europe/Warsaw',
    'helpdesk.default_sla_response_minutes'   => 240,
    'helpdesk.default_sla_resolution_minutes' => 960,
    'helpdesk.pending_default_hours'          => 72,
    'helpdesk.sla_monitor_batch_limit'        => 200,
    'sla_at_risk_threshold_seconds'           => 3600,
    'sla.default_schedule'                    => 'business_8_16',
    'sla.default_holiday_country'             => 'PL',
    'contracts.default_overtime_hourly_rate'  => 0.00,
    'comments_max_file_size_mb'               => 15,
    'comments_allowed_extensions'             => [
        'jpg', 'jpeg', 'png', 'gif', 'webp',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'odt', 'ods', 'txt', 'csv', 'zip', '7z',
    ],
    'mail.max_attachment_size_mb'             => 25,
    'mail.blocked_attachment_extensions'      => [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'shtml',
        'svg', 'html', 'htm', 'xhtml', 'js', 'mjs', 'ps1', 'hta',
        'exe', 'dll', 'so', 'sh', 'bash', 'bat', 'cmd', 'com', 'msi', 'scr', 'vbs', 'jsp', 'asp', 'aspx', 'cgi',
    ],
    'mail.queue_batch_size'                   => 25,
    'mail.queue_zombie_timeout_seconds'       => 600,
    'mail.inbound_sync_batch_limit'           => 50,
    'mail.inbound_sync_lookback_days'         => 3,
    'queue.worker_batch_size'                 => 10,
    'queue.zombie_timeout_seconds'            => 300,
    'api_log_retention_days'                  => 14,
    'api_error_log_retention_days'            => 90,
    'cron_log_retention_days'                 => 30,
    'auth_min_password_length'                => 12,
    'auth_unlock_token_ttl_seconds'           => 900,
    'default_locale'                          => 'pl',
    'app_name'                                => 'Ammonly',
    'pdf.chromium_virtual_time_budget_ms'     => 4000,
    'pdf.queue_batch_size'                    => 3,
    'sync.cart_debounce_seconds'              => 45,
    'sync.outbox_stale_lease_seconds'         => 300,
    'sync.outbox_max_attempts'                => 5,
    'sync.abandoned_cart_idle_minutes'        => 45,
    'sync.shop_b2c_company_name'              => 'B2C Storefront Customers',
    'sync.complaint_ticket_type'              => 'complaint',
    'sync.complaint_ticket_status'            => 'verification',
    'sync.complaint_ticket_category'          => 'hardware',
    'sync.complaint_ticket_priority'          => 'p3_medium',
    'sync.complaint_ticket_channel'           => 'portal',
    'ai.chat_enabled'                         => 1,
    'ai.max_concurrent_requests'              => 8,
    'ai.request_timeout_seconds'              => 30,
    'ai.connect_timeout_seconds'              => 4,
    'ai.circuit_breaker_failures'             => 3,
    'ai.circuit_breaker_cooldown_seconds'     => 60,
    'ai.hourly_requests_per_integration'      => 300,
    'ai.hourly_requests_per_user'             => 60,
    'ai.daily_tokens_limit'                   => 500000,
    'ai.max_prompt_chars'                     => 4000,
    'ai.max_output_tokens'                    => 1024,
    'ai.max_context_turns'                    => 8,
    'ai.max_api_sample_rows'                  => 25,
    'ai.proposal_ttl_minutes'                 => 15,
    'ai.log_retention_days'                   => 180,
];
