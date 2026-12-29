<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative bootstrap constraints, integer bounds, and select option fallbacks for `#8 settings_parameters`.
 *
 * Dynamic runtime options for currencies (`#87`), languages (`#17`), and picklists (`#19`) are queried via
 * `SqlSettingOptionsProvider`; these lists serve as deterministic pre-DB / unit-test fallbacks.
 *
 * @return array<string, mixed>
 */
return [
    'static_select_options' => [
        'default_theme_guest' => [
            ['value' => 'tabler', 'label' => 'Light (Tabler)'],
            ['value' => 'dark', 'label' => 'Dark'],
            ['value' => 'wcag', 'label' => 'High Contrast (WCAG AAA)'],
        ],
        'default_theme_authenticated' => [
            ['value' => 'tabler', 'label' => 'Light (Tabler)'],
            ['value' => 'dark', 'label' => 'Dark'],
            ['value' => 'wcag', 'label' => 'High Contrast (WCAG AAA)'],
        ],
        'record_sections_display_mode' => [
            ['value' => 'icons_only', 'label' => 'Icons Only'],
            ['value' => 'icons_and_labels', 'label' => 'Icons & Labels'],
            ['value' => 'labels_only', 'label' => 'Labels Only'],
        ],
        'price_display_mode' => [
            ['value' => 'gross', 'label' => 'Default to Gross (incl. VAT, switchable)'],
            ['value' => 'net', 'label' => 'Default to Net (+ VAT, switchable)'],
            ['value' => 'gross_only', 'label' => 'Gross Only (incl. VAT, switcher disabled)'],
            ['value' => 'net_only', 'label' => 'Net Only (+ VAT, switcher disabled)'],
        ],
        'debug.log_driver' => [
            ['value' => 'file', 'label' => 'File Storage'],
            ['value' => 'database', 'label' => 'Database'],
            ['value' => 'external_api', 'label' => 'External API'],
        ],
    ],
    'fallback_currencies' => [
        ['value' => 'EUR', 'label' => 'EUR — Euro'],
        ['value' => 'USD', 'label' => 'USD — US Dollar'],
        ['value' => 'GBP', 'label' => 'GBP — British Pound'],
        ['value' => 'CHF', 'label' => 'CHF — Swiss Franc'],
        ['value' => 'PLN', 'label' => 'PLN — Polish Zloty'],
        ['value' => 'CZK', 'label' => 'CZK — Czech Koruna'],
    ],
    'fallback_languages' => [
        ['value' => 'en', 'label' => 'English (EN)'],
        ['value' => 'pl', 'label' => 'Polish (PL)'],
    ],
    'integer_bounds' => [
        'session_idle_timeout'                    => [60, 604800, 's'],
        'session_warning_lead_seconds'            => [15, 600, 's'],
        'session_absolute_lifetime_seconds'       => [300, 2592000, 's'],
        'session_lifetime_seconds'                => [60, 604800, 's'],
        'auth_max_login_attempts'                 => [1, 100, null],
        'auth_min_password_length'                => [12, 128, null],
        'auth_lockout_max_attempts'               => [1, 100, null],
        'auth_lockout_mfa_max_attempts'           => [1, 100, null],
        'auth_lockout_ip_threshold'               => [1, 1000, null],
        'auth_lockout_window_seconds'             => [30, 86400, 's'],
        'auth_lockout_duration_seconds'           => [30, 86400, 's'],
        'cron_max_execution_time'                 => [10, 3600, 's'],
        'datagrid_default_limit'                  => [5, 500, null],
        'record_360_timeline_default_limit'       => [5, 100, null],
        'record_360_relation_default_limit'       => [3, 25, null],
        'line_items_catalog_picker_limit'         => [1, 500, null],
        'cms.preview_token_ttl_seconds'           => [60, 86400, 's'],
        'tickets.sla_monitor_batch_limit'        => [1, 2000, null],
        'tickets.default_sla_response_minutes'   => [1, 10080, 'min'],
        'tickets.default_sla_resolution_minutes' => [1, 43200, 'min'],
        'tickets.pending_default_hours'          => [1, 720, 'h'],
        'global_search_limit'                     => [1, 50, null],
        'bulk_edit_limit'                         => [1, 1000, null],
        'auth_log_retention_days'                 => [1, 3650, 'days'],
        'audit_retention_days'                    => [1, 3650, 'days'],
        'security_log_retention_days'             => [1, 3650, 'days'],
        'api_log_retention_days'                  => [1, 3650, 'days'],
        'api_error_log_retention_days'            => [1, 3650, 'days'],
        'cron_log_retention_days'                 => [1, 3650, 'days'],
        'mail_sync_interval'                      => [15, 3600, 's'],
        'mail.max_attachment_size_mb'             => [1, 250, 'MB'],
        'mail.queue_batch_size'                   => [1, 500, null],
        'mail.queue_zombie_timeout_seconds'       => [30, 86400, 's'],
        'mail.inbound_sync_batch_limit'           => [1, 500, null],
        'mail.inbound_sync_lookback_days'         => [1, 365, 'days'],
        'comments_max_file_size_mb'               => [1, 250, 'MB'],
        'queue.worker_batch_size'                 => [1, 500, null],
        'queue.zombie_timeout_seconds'            => [30, 86400, 's'],
        'debug.max_lines_preview'                 => [10, 5000, null],
        'cms.guest_session_retention_days'       => [1, 365, 'days'],
        'cms.cart_retention_days'                => [1, 365, 'days'],
        'cms.cookie_consent_retention_days'      => [1, 1095, 'days'],
        'cms.chat_retention_days'                => [1, 3650, 'days'],
        'cms.contact_inquiry_retention_days'     => [1, 3650, 'days'],
        'cms.order_retention_years'              => [1, 20, 'years'],
        'cms.newsletter_doi_ttl_hours'           => [1, 168, 'h'],
        'cms.newsletter_unsub_token_ttl_hours'   => [1, 168, 'h'],
        'cms.newsletter_resend_cooldown_seconds' => [10, 3600, 's'],
        'cms.newsletter_retention_days'          => [30, 3650, 'days'],
        'ai.max_concurrent_requests'              => [1, 64, null],
        'ai.request_timeout_seconds'              => [5, 180, 's'],
        'ai.connect_timeout_seconds'              => [1, 30, 's'],
        'ai.circuit_breaker_failures'             => [1, 20, null],
        'ai.circuit_breaker_cooldown_seconds'     => [10, 3600, 's'],
        'ai.hourly_requests_per_integration'      => [1, 100000, 'req/h'],
        'ai.hourly_requests_per_user'             => [1, 5000, 'req/h'],
        'ai.daily_tokens_limit'                   => [1000, 100000000, 'tokens'],
        'ai.max_prompt_chars'                     => [200, 32000, 'chars'],
        'ai.max_output_tokens'                    => [128, 16384, 'tokens'],
        'ai.max_context_turns'                    => [1, 50, 'turns'],
        'ai.max_api_sample_rows'                  => [1, 200, 'rows'],
        'ai.proposal_ttl_minutes'                 => [1, 1440, 'min'],
        'ai.log_retention_days'                   => [7, 3650, 'days'],
    ],
    'decimal_price_keys' => [
        'contracts.default_overtime_hourly_rate',
        'cms.loyalty_min_order_gross',
        'cms.loyalty_points_divisor',
    ],
    'optional_merchant_keys' => [
        'cms.company_name',
        'cms.company_tax_id',
        'cms.company_nip',
        'cms.company_krs',
        'cms.company_street',
        'cms.company_postal_code',
        'cms.company_city',
        'cms.company_country',
        'cms.default_country',
        'cms.contact_phone',
        'cms.support_hours',
    ],
    'slug_keys' => [
        'cms.terms_page_slug',
        'cms.privacy_page_slug',
        'cms.returns_page_slug',
        'cms.shipping_page_slug',
        'cms.contact_page_slug',
    ],
];
