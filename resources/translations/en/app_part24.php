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
    'System Releases' => 'System Releases',
    'Manual Hotfixes' => 'Manual Hotfixes',
    'Active manual hotfixes' => 'Active manual hotfixes',
    'active hotfix(es)' => 'active hotfix(es)',
    'Hotfix Rules & Guarantees' => 'Hotfix Rules & Guarantees',
    'Version stays unchanged' => 'Version stays unchanged',
    'Applying a hotfix never increments your system version' =>
        'Applying a hotfix never increments your system version',
    'Zero implicit deletions' => 'Zero implicit deletions',
    'Only files explicitly listed in the signed manifest are modified.' =>
        'Only files explicitly listed in the signed manifest are modified.',
    'Per-tier control' => 'Per-tier control',
    'Switch the tier selector above to load a hotfix onto each tier.' =>
        'Switch the tier selector under the sidebar menu to load a hotfix onto each tier.',
    'Clean next release upgrade' => 'Clean next release upgrade',
    'Future full releases overwrite patched files without version conflicts.' =>
        'Future full releases overwrite patched files without version conflicts.',
    'Install Manual Hotfix (ZIP or Link)' => 'Install Manual Hotfix (ZIP or Link)',
    'Hotfix package source' => 'Hotfix package source',
    'Upload ZIP File' => 'Upload ZIP File',
    'Fetch from HTTPS Link' => 'Fetch from HTTPS Link',
    'Select Signed Hotfix Archive (.zip)' => 'Select Signed Hotfix Archive (.zip)',
    'Ed25519-signed versionless hotfix package (max 25 MB).' =>
        'Ed25519-signed versionless hotfix package (max 25 MB).',
    'Verify & Inspect Hotfix' => 'Verify & Inspect Hotfix',
    'Direct HTTPS Link to Hotfix (.zip)' => 'Direct HTTPS Link to Hotfix (.zip)',
    'Expected SHA-256 Checksum (optional)' => 'Expected SHA-256 Checksum (optional)',
    'Download & Inspect Link' => 'Download & Inspect Link',
    'Hotfix Signature Verified' => 'Hotfix Signature Verified',
    'Read-only container filesystem detected' => 'Read-only container filesystem detected',
    'Run this single host command to apply the verified hotfix safely:' =>
        'Run this single host command to apply the verified hotfix safely:',
    'Docker host command' => 'Docker host command',
    'Copy command' => 'Copy command',
    'I confirm applying this hotfix (automatic file backup will be created).' =>
        'I confirm applying this hotfix (automatic file backup will be created).',
    'Apply Hotfix Now' => 'Apply Hotfix Now',
    'Manual Hotfixes Registry' => 'Manual Hotfixes Registry',
    'Reload hotfixes' => 'Reload hotfixes',
    'Patch ID' => 'Patch ID',
    'Base Version' => 'Base Version',
    'HTTPS Link' => 'HTTPS Link',
    'CLI Hotfix' => 'CLI Hotfix',
    'Included in' => 'Included in',
    'Roll back hotfix' => 'Roll back hotfix',
    'No manual hotfixes have been installed on this tier.' => 'No manual hotfixes have been installed on this tier.',
    'Modified Files' => 'Modified Files',
    'Hotfix verified. Container filesystem is read-only — copy the host CLI command below.' =>
        'Hotfix verified. Container filesystem is read-only — copy the host CLI command below.',
    'Hotfix verified. Confirm backup to apply without changing version.' =>
        'Hotfix verified. Confirm backup to apply without changing version.',
    'Please select a .zip hotfix archive first.' => 'Please select a .zip hotfix archive first.',
    'Hotfix verification failed.' => 'Hotfix verification failed.',
    'Network error while inspecting hotfix archive.' => 'Network error while inspecting hotfix archive.',
    'Please enter a valid https:// hotfix link.' => 'Please enter a valid https:// hotfix link.',
    'Remote hotfix verification failed.' => 'Remote hotfix verification failed.',
    'Network error while downloading remote hotfix.' => 'Network error while downloading remote hotfix.',
    'Hotfix installation failed.' => 'Hotfix installation failed.',
    'Hotfix applied successfully. System version unchanged.' =>
        'Hotfix applied successfully. System version unchanged.',
    'Unexpected error while applying hotfix.' => 'Unexpected error while applying hotfix.',
    'Staged hotfix package discarded.' => 'Staged hotfix package discarded.',
    'Hotfix rollback failed.' => 'Hotfix rollback failed.',
    'Unexpected error during hotfix rollback.' => 'Unexpected error during hotfix rollback.',
    'Docker host command copied to clipboard.' => 'Docker host command copied to clipboard.',
    'Verify File Integrity' => 'Verify File Integrity',
    'Runtime Warning' => 'Runtime Warning',
    'File integrity verified: all tracked files match SHA-256 baseline.' =>
        'File integrity verified: all tracked files match SHA-256 baseline.',
    'No installed release manifest baseline found yet for this tier.' =>
        'No installed release manifest baseline found yet for this tier.',
    'File integrity drift detected on disk' => 'File integrity drift detected on disk',
    'File integrity verification failed.' => 'File integrity verification failed.',
    'Install System Release (ZIP or Link)' => 'Install System Release (ZIP or Link)',
    'Release package source' => 'Release package source',
    'Direct HTTPS Link to Release (.zip)' => 'Direct HTTPS Link to Release (.zip)',
    'Please enter a valid https:// release link.' => 'Please enter a valid https:// release link.',
    'Remote release verification failed.' => 'Remote release verification failed.',
    'Network error while downloading remote release.' => 'Network error while downloading remote release.',
    'Upload Package Manually' => 'Upload Package Manually',
    'Last Installed' => 'Last Installed',
    'Tier switched via sidebar menu' => 'Tier switched via sidebar menu',
    'Update Readiness Diagnostics' => 'Update Readiness Diagnostics',
    'All Checks OK' => 'All Checks OK',
    'Attention' => 'Attention',
    'Action Required' => 'Action Required',
    'diag_tuf_keyring_title' => 'Ed25519 & TUF Keyring',
    'diag_tuf_ok' => 'Trusted release and hotfix signing keys are active.',
    'diag_tuf_warn' => 'Signature enforcement is disabled in development mode.',
    'diag_tuf_fail' => 'Missing active Ed25519 key in config/updater/keyring.json or crypto extension.',
    'diag_db_ddl_title' => 'Database & Declarative DDL',
    'diag_db_ddl_ok' => 'Engine version and tier version/hotfix tables are ready for declarative sync.',
    'diag_db_ddl_warn' => 'Database connection offline or hotfix registry table pending sync.',
    'diag_db_ddl_fail' => 'Incompatible database engine version (requires MariaDB >= 10.6 or MySQL >= 8.0).',
    'diag_update_lock_title' => 'Maintenance Lock & 2-Phase Queue',
    'diag_update_lock_ok' => 'No active maintenance lock or pending Phase B schema token.',
    'diag_update_lock_warn' => 'A two-phase update is awaiting Phase B schema finalization.',
    'diag_update_lock_fail' => 'Maintenance lock is currently active — another update is in progress.',
    'diag_integrity_title' => 'Release Baseline & Active Hotfixes',
    'diag_integrity_manifest_ok' => 'SHA-256 release baseline manifest is present on disk.',
    'diag_integrity_seed_ok' => 'Initial installation baseline verified; manifest created on next release.',
    'diag_disk_space_title' => 'Backup & Staging Disk Space',
    'diag_disk_ok' => 'Sufficient writable space for rollback archive and package extraction.',
    'diag_disk_warn' => 'Free space below 256 MiB safety buffer for large release backups.',
    'diag_disk_fail' => 'Insufficient free space (< 50 MiB) or storage/backups is not writable.',
    'diag_fs_transport_title' => 'Code Tree Mode & Upload Transport',
    'diag_fs_ok' => 'In-place Web update enabled with automatic 4 MB chunked upload fallback.',
    'diag_fs_ro_container' => 'Immutable container code tree — apply staged updates via host CLI command.',
    'diag_fs_fail' => 'PHP >= 8.4 required and storage/{updates,backups,cache} must be writable.',
];
