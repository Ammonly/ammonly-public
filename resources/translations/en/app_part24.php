<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'predefined_library' => 'Predefined Library',
    'kpi_metric_card' => 'KPI Metric Card',
    'widget_wizard_subtitle' => 'Pick a ready-made statistics widget or build a custom KPI, chart, or list',
    'select_catalog_widget' => 'Select a ready-made widget from the library',
    'search_widget_library' => 'Search widgets, metrics, modules...',
    'tab_name' => 'Tab name',
    'grid_tab_name_placeholder' => 'e.g. Security & Sessions',
    'tab_options' => 'Tab options',
    'destination_tab' => 'Destination tab',
    'share_tab_with_tier_users' => 'Share this tab with other users in this tier',
    'icon_grid_layout' => 'Grid Layout',
    'icon_analytics_charts' => 'Analytics & Charts',
    'icon_kpi_overview' => 'KPI Overview',
    'icon_security_auth' => 'Security & Auth',
    'icon_users_sessions' => 'Users & Sessions',
    'icon_traffic_geo' => 'Traffic & Countries',
    'icon_live_activity' => 'Live Activity',
    'live_widget_filter_title' => 'Configure Widget Live Filters',
    'live_widget_filter_subtitle' => 'Filter records below using column inputs or dynamic @tokens, then apply',
    'open_filtered_list' => 'Open matching records',
    'Guest Activity Logs' => 'Guest Activity Logs',
    'Audit: Domain Actions' => 'Audit: Domain Actions',
    'Security & Authentication' => 'Security & Authentication',
    'Storefront Analytics' => 'Storefront Analytics',
    'General & Productivity' => 'General & Productivity',
    'Active Sessions Now' => 'Active Sessions Now',
    'Unique Logged-In Users (30d)' => 'Unique Logged-In Users (30d)',
    'Failed Login Attempts (30d)' => 'Failed Login Attempts (30d)',
    'Average Session Duration' => 'Average Session Duration',
    'MFA-Verified Logins (30d)' => 'MFA-Verified Logins (30d)',
    'Guest Visits (30d)' => 'Guest Visits (30d)',
    'Logins Over Time (Success vs Failed)' => 'Logins Over Time (Success vs Failed)',
    'Failed Logins by Reason' => 'Failed Logins by Reason',
    'Logins by Authentication Method' => 'Logins by Authentication Method',
    'Peak Login Hours (00:00-23:00)' => 'Peak Login Hours (00:00-23:00)',
    'Most Active Logged-In Users' => 'Most Active Logged-In Users',
    'Sessions by Termination Reason' => 'Sessions by Termination Reason',
    'Sessions by Device Type' => 'Sessions by Device Type',
    'Logins by Browser Family' => 'Logins by Browser Family',
    'Logins by Operating System' => 'Logins by Operating System',
    'Logins by Country (GeoIP)' => 'Logins by Country (GeoIP)',
    'CRM Logins by Organization Unit' => 'CRM Logins by Organization Unit',
    'Panel Logins by Organization Unit' => 'Panel Logins by Organization Unit',
    'Portal Logins by Customer Company' => 'Portal Logins by Customer Company',
    'Storefront Logins: B2C vs B2B Customers' => 'Storefront Logins: B2C vs B2B Customers',
    'Guest Traffic by Page Category' => 'Guest Traffic by Page Category',
    'Top Visited Public Pages (Guests)' => 'Top Visited Public Pages (Guests)',
    'External Traffic Sources (Referrer Hosts)' => 'External Traffic Sources (Referrer Hosts)',
    'Guest Traffic: Human Visitors vs Bots' => 'Guest Traffic: Human Visitors vs Bots',
    'Live Active User Sessions' => 'Live Active User Sessions',
    'Geographic Map of Logins (GeoIP)' => 'Geographic Map of Logins (GeoIP)',
    'User Sessions Over Time (Active vs Ended)' => 'User Sessions Over Time (Active vs Ended)',
    'Guest Campaigns & UTM Sources' => 'Guest Campaigns & UTM Sources',
    'REST API Traffic by HTTP Status' => 'REST API Traffic by HTTP Status',
    'Audit Operations by Module' => 'Audit Operations by Module',
    'Interactive point map of login and session locations resolved from IP GeoIP cache' =>
        'Interactive point map of login and session locations resolved from IP GeoIP cache',
    'Daily timeline of user sessions grouped by current status and termination reason' =>
        'Daily timeline of user sessions grouped by current status and termination reason',
    'Top UTM marketing sources and campaign tags recorded on public guest visits' =>
        'Top UTM marketing sources and campaign tags recorded on public guest visits',
    'Distribution of REST and HTMX API requests grouped by HTTP response status code' =>
        'Distribution of REST and HTMX API requests grouped by HTTP response status code',
    'Executed domain actions, exports, and audit operations grouped by module' =>
        'Executed domain actions, exports, and audit operations grouped by module',
    'save_column_filter_title' => 'Save Active Column Filters as View',
    'save_column_filter_name_label' => 'Filter view name',
    'save_column_filter_name_placeholder' => 'e.g. Failed logins (last 7 days)',
    'share_filter_with_tier_users' => 'Make this filter visible to all users in this tier',
    'kpi_unit_suffix' => 'Value unit / suffix (optional)',
    'kpi_invert_delta' => 'Treat increase as negative (e.g. errors, failed logins)',
    'Currently active authenticated user sessions in this tier' =>
        'Currently active authenticated user sessions in this tier',
    'Distinct users who signed in successfully during the selected period' =>
        'Distinct users who signed in successfully during the selected period',
    'Rejected authentication attempts across passwords, MFA, and rate limits' =>
        'Rejected authentication attempts across passwords, MFA, and rate limits',
    'Average duration of completed user sessions in this tier' =>
        'Average duration of completed user sessions in this tier',
    'Successful sign-ins verified with a second factor (TOTP, WebAuthn, or recovery code)' =>
        'Successful sign-ins verified with a second factor (TOTP, WebAuthn, or recovery code)',
    'Unauthenticated human page visits recorded in this tier (excluding bots)' =>
        'Unauthenticated human page visits recorded in this tier (excluding bots)',
    'Daily timeline comparing successful sign-ins against failed login attempts' =>
        'Daily timeline comparing successful sign-ins against failed login attempts',
    'Breakdown of failed sign-ins by reason (bad password, invalid MFA, locked account, rate limit)' =>
        'Breakdown of failed sign-ins by reason (bad password, invalid MFA, locked account, rate limit)',
    'Share of password, TOTP, Passkey/WebAuthn, and SSO sign-ins' =>
        'Share of password, TOTP, Passkey/WebAuthn, and SSO sign-ins',
    'Hourly distribution of successful user sign-ins across the day' =>
        'Hourly distribution of successful user sign-ins across the day',
    'Ranking of users with the highest number of sign-ins in this tier' =>
        'Ranking of users with the highest number of sign-ins in this tier',
    'How user sessions ended: explicit logout, idle expiry, admin revoke, or rotation' =>
        'How user sessions ended: explicit logout, idle expiry, admin revoke, or rotation',
    'Desktop, mobile, tablet, API client, and bot session share' =>
        'Desktop, mobile, tablet, API client, and bot session share',
    'Browser family breakdown of successful sign-ins' => 'Browser family breakdown of successful sign-ins',
    'Operating system breakdown of successful sign-ins' => 'Operating system breakdown of successful sign-ins',
    'Geographic distribution of successful sign-ins by ISO country code' =>
        'Geographic distribution of successful sign-ins by ISO country code',
    'Sign-in activity grouped by CRM user department / organization structure' =>
        'Sign-in activity grouped by CRM user department / organization structure',
    'Control-plane sign-in activity grouped by administrator organization unit' =>
        'Control-plane sign-in activity grouped by administrator organization unit',
    'Helpdesk support portal sign-ins grouped by customer company' =>
        'Helpdesk support portal sign-ins grouped by customer company',
    'Storefront customer sign-ins split between individual B2C and business B2B accounts' =>
        'Storefront customer sign-ins split between individual B2C and business B2B accounts',
    'Unauthenticated visitor activity grouped by route category (login, storefront, catalog, cart, portal)' =>
        'Unauthenticated visitor activity grouped by route category (login, storefront, catalog, cart, portal)',
    'Most frequently visited public URLs by unauthenticated visitors' =>
        'Most frequently visited public URLs by unauthenticated visitors',
    'Top external referrer domains bringing unauthenticated visitors' =>
        'Top external referrer domains bringing unauthenticated visitors',
    'Proportion of human guest requests versus automated crawlers and bots' =>
        'Proportion of human guest requests versus automated crawlers and bots',
    'Real-time list of currently open user sessions in this tier' =>
        'Real-time list of currently open user sessions in this tier',
    '3 / 12 (Quarter - KPI)' => '3 / 12 (Quarter - KPI)',
    '4 / 12 (One third - Standard)' => '4 / 12 (One third - Standard)',
    '8 / 12 (Two thirds)' => '8 / 12 (Two thirds)',
    '3 rows (Compact KPI)' => '3 rows (Compact KPI)',
    '4 rows (Standard)' => '4 rows (Standard)',
    '8 rows (Tall)' => '8 rows (Tall)',
    'Mailbox options' => 'Mailbox options',
    'Folder options' => 'Folder options',
    'Mail actions' => 'Mail actions',
];
