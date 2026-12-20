<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'key_desc_app_name' => 'Primary application name displayed in browser titles and headers.',
    'key_desc_app_name_panel' => 'System display name shown inside the Panel control plane.',
    'key_desc_app_name_helpdesk' => 'System display name shown inside the customer Helpdesk portal.',
    'key_desc_app_name_crm' => 'System display name shown inside the operational CRM workspace.',
    'key_desc_app_name_shop' => 'System display name shown inside the Storefront eCommerce tier.',
    'key_desc_system_serial_number' =>
        'Unique immutable serial number generated during installation of this tier (read-only).',
    'key_desc_app_profile_helpdesk' => 'Immutable profile identifier of the Helpdesk tier.',
    'key_desc_app_profile_shop' => 'Immutable profile identifier of the Shop tier.',
    'key_desc_default_landing_route' => 'Internal route opened by default after signing in or visiting root URL.',
    'key_desc_default_landing_route_hd' => 'Default landing route for Helpdesk operators and portal visitors.',
    'key_desc_default_theme_guest' => 'Default visual skin rendered for unauthenticated guest pages.',
    'key_desc_default_theme_authenticated' =>
        'Default visual skin applied to signed-in users without custom preference.',
    'key_desc_default_currency' => 'Primary ISO 4217 billing currency code used across calculations.',
    'key_desc_timezone' => 'Default IANA timezone used for dates, schedules, and audit timestamps.',
    'key_desc_session_lifetime_seconds' =>
        'Maximum user inactivity time in seconds before automatic session expiration.',
    'key_desc_auth_max_login_attempts' => 'Maximum failed sign-in attempts permitted before rate limiting applies.',
    'key_desc_cron_max_execution_time' =>
        'Maximum execution timeout in seconds allowed for a single scheduled cron job.',
    'key_desc_datagrid_default_limit' => 'Default number of rows displayed per page in DataGrid list views.',
    'key_desc_record_360_timeline_default_limit' =>
        'Initial number of chronological entries displayed per page in the Unified 360° Timeline.',
    'key_desc_record_360_relation_default_limit' =>
        'Initial row limit per right-column tab in 360° views before compact mini-pagination appears.',
    'key_desc_engine_audit_read_log' => 'Record every CRUD list/detail read access in the audit read log table.',
    'key_desc_audit_retention_days' => 'Number of days to retain CRUD create/read/update/delete audit records.',
    'key_desc_security_log_retention_days' => 'Number of days to retain authentication and security event logs.',
    'key_desc_record_sections_display_mode' => 'Visual presentation of section navigation tabs inside record forms.',
    'key_desc_mail_sync_interval' => 'Background polling interval in seconds for incoming mailbox notifications.',
    'key_desc_global_search_limit' => 'Maximum matching records returned per module in Spotlight global search.',
    'key_desc_bulk_edit_limit' => 'Maximum number of records that can be modified in a single bulk edit action.',
    'key_desc_auth_lockout_enabled' => 'Automatically lock accounts after repeated failed login or MFA attempts.',
    'key_desc_auth_lockout_max_attempts' =>
        'Failed password attempts within observation window triggering account lockout.',
    'key_desc_auth_lockout_mfa_max_attempts' => 'Failed second-factor MFA codes triggering adaptive account lockout.',
    'key_desc_auth_lockout_window_seconds' =>
        'Rolling time window in seconds used to count consecutive failed attempts.',
    'key_desc_auth_lockout_duration_seconds' => 'Duration in seconds for which a locked account remains suspended.',
    'key_desc_auth_lockout_ip_threshold' => 'Maximum failed login attempts from one IP address before IP throttling.',
    'key_desc_auth_lockout_allow_self_unlock' =>
        'Allow locked users to request a one-time email verification unlock link.',
    'key_desc_debug.log_driver' => 'Active storage backend used when reading tier diagnostic logs.',
    'key_desc_debug.log_path' => 'Relative directory inside storage/logs storing diagnostic log files.',
    'key_desc_debug.log_path.panel' => 'Sandboxed relative directory inside storage/logs for Panel tier logs.',
    'key_desc_debug.log_path.helpdesk' => 'Sandboxed relative directory inside storage/logs for Helpdesk tier logs.',
    'key_desc_debug.log_path.crm' => 'Sandboxed relative directory inside storage/logs for CRM tier logs.',
    'key_desc_debug.log_path.shop' => 'Sandboxed relative directory inside storage/logs for Shop tier logs.',
    'key_desc_debug.max_lines_preview' => 'Maximum tail lines fetched at once in the live diagnostic log viewer.',
    'key_desc_debug.capture_sql' => 'Write executed SQL statements and timings into queries.log during debug mode.',
    'key_desc_helpdesk_ticket_sla_notify' => 'Dispatch automated alerts when tickets approach or breach SLA targets.',
    'key_desc_helpdesk_default_priority' => 'Initial priority assigned to newly submitted Helpdesk tickets.',
    'key_desc_helpdesk_default_channel' => 'Default intake channel recorded when creating Helpdesk tickets.',
    'key_desc_shop.company_name' => 'Legal merchant name shown in storefront footer, legal pages, and invoices.',
    'key_desc_shop.brand_name' =>
        'Public brand name shown in <title> suffix and Schema.org Organization.name (falls back to legal name).',
    'key_desc_shop.company_nip' => 'Merchant tax identification number (NIP or EU VAT ID).',
    'key_desc_shop.company_krs' => 'Commercial register identifier (KRS number or CEIDG registration note).',
    'key_desc_shop.company_street' => 'Registered company street address and building/unit number.',
    'key_desc_shop.company_postal_code' => 'Registered company postal/ZIP code.',
    'key_desc_shop.company_city' => 'Registered company city.',
    'key_desc_shop.contact_email' => 'Public customer support email displayed in storefront footer and contact page.',
    'key_desc_shop.contact_phone' => 'Public customer service phone number displayed in storefront contact blocks.',
    'key_desc_shop.support_hours' => 'Customer support operating schedule shown to shoppers.',
    'key_desc_shop.bank_iban' => 'Bank account number (IBAN) displayed for wire transfer orders.',
    'key_desc_shop.default_locale' => 'Fallback storefront language when visitor has no saved locale preference.',
    'key_desc_shop.default_country' =>
        'Fallback ISO-3166-1 alpha-2 country code when visitor has no explicit or browser country preference.',
    'key_desc_shop.require_terms_acceptance' => 'Require customers to accept Terms of Service during checkout.',
    'key_desc_shop.terms_page_slug' => 'URL slug of the CMS page containing Storefront Terms of Service.',
    'key_desc_shop.privacy_page_slug' => 'URL slug of the CMS page containing Privacy and Cookie Policy.',
    'key_desc_shop.returns_page_slug' => 'URL slug of the CMS page describing returns and RMA complaints.',
    'key_desc_shop.shipping_page_slug' => 'URL slug of the CMS page listing delivery and payment methods.',
    'key_desc_shop.contact_page_slug' => 'URL slug of the CMS page with merchant contact details.',
    'key_desc_shop.cookie_banner_enabled' => 'Show GDPR / ePrivacy cookie consent banner on Storefront pages.',
    'key_desc_shop.wishlist_enabled' =>
        'Show wishlist navigation links and product heart toggles across the Storefront.',
    'key_desc_shop.newsletter_doi_ttl_hours' =>
        'Validity window in hours for Double Opt-In newsletter confirmation links.',
    'key_desc_shop.newsletter_unsub_token_ttl_hours' =>
        'Validity window in hours for public email-confirmed unsubscribe links.',
    'key_desc_shop.newsletter_resend_cooldown_seconds' =>
        'Minimum cooldown in seconds between confirmation email resends per address.',
    'key_desc_shop.newsletter_retention_days' =>
        'Number of days to retain unsubscribed or unconfirmed newsletter consent records.',
    'key_desc_shop.newsletter_default_category' =>
        'Default Picklist #221 category code pre-assigned to standard storefront sign-ups.',
    'key_label_price_display_mode' => 'Price Display Mode (Net / Gross)',
    'key_desc_price_display_mode' =>
        'Controls whether catalog and plan prices render as Gross or Net by default, or lock out the Net/Gross toggle.',
    'Default to Gross (incl. VAT, switchable)' => 'Default to Gross (incl. VAT, switchable)',
    'Default to Net (+ VAT, switchable)' => 'Default to Net (+ VAT, switchable)',
    'Gross Only (incl. VAT, switcher disabled)' => 'Gross Only (incl. VAT, switcher disabled)',
    'Net Only (+ VAT, switcher disabled)' => 'Net Only (+ VAT, switcher disabled)',
    'badge_unused_tier' => 'Unused on this tier',
    'inactive_no_pricing_module_hint' => 'Inactive (no pricing module enabled on this tier)',
];
