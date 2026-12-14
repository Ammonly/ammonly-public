<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;

/**
 * Static dictionary and label mappings for widget discovery and user module resolution.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetCatalogDictionary
{
    /** @var list<string> Operational end-user user SaaS modules. */
    public const array USER_MODULES = [
        'dashboard',
        'calendar',
        'work_time',
        'documents',
        'contacts',
        'companies',
        'partners',
        'opportunities',
        'quotes',
        'orders',
        'projects',
        'project_stages',
        'project_tasks',
        'tickets',
        'contracts',
        'products',
        'services',
        'digitals',
        'sold_items',
        'emails',
        'comments',
        'accounts',
    ];

    /** @var array<string, string> Fallback English module display labels. */
    public const array MODULE_TRANSLATIONS = [
        'calendar'              => 'Calendar',
        'work_time'             => 'Work Time',
        'documents'             => 'Documents',
        'contacts'              => 'Contacts',
        'companies'             => 'Companies',
        'partners'              => 'Partners',
        'opportunities'         => 'Opportunities',
        'quotes'                => 'Quotes',
        'orders'                => 'Orders',
        'projects'              => 'Projects',
        'project_stages'        => 'Project Stages',
        'project_tasks'         => 'Project Tasks',
        'tickets'               => 'Tickets',
        'contracts'             => 'Contracts',
        'products'              => 'Products',
        'services'              => 'Services',
        'digitals'              => 'Digitals',
        'sold_items'            => 'Sold Items',
        'emails'                => 'Emails',
        'comments'              => 'Comments',
        'accounts'              => 'Accounts',
        'dashboard'             => 'Dashboard',
        'users'                 => 'Users',
        'system_users'          => 'Users',
        'system_administrators' => 'Administrators',
        'system_profiles'       => 'Permission Profiles',
        'system_structure'      => 'Organization Structure',
        'system_modules'        => 'Modules',
        'system_fields'         => 'System Fields',
        'system_sections'       => 'Form Sections',
        'system_uitypes'        => 'Field Types',
        'system_picklists'      => 'Picklists',
        'system_prefixes'       => 'Numbering Prefixes',
        'system_menu'           => 'System Menu',
        'system_languages'      => 'Languages & Translations',
        'system_translations'   => 'Languages & Translations',
        'system_filters'        => 'List Filters',
        'system_widgets'        => 'Widgets',
        'system_actions'        => 'Actions',
        'system_relations_1m'   => '1:M Relations',
        'system_relations_mm'   => 'M:M Relations',
        'system_relations_grid' => 'GRID Relations',
        'automation_cron'       => 'CRON Jobs',
        'automation_queue'      => 'Task Queue',
        'mail_smtp'             => 'SMTP Servers',
        'mail_templates'        => 'Email Templates',
        'mail_servers'          => 'Mail Servers',
        'mail_queue'            => 'Mail Queue',
        'pdf_templates'         => 'PDF Templates',
        'user_mailboxes'      => 'Mailboxes',
        'taxes'                 => 'Taxes & VAT',
        'discounts'             => 'Discounts & Offers',
        'currencies'            => 'Currencies',
        'settings_parameters'   => 'System Parameters',
        'about_licenses'        => 'Licenses',
        'about_requirements'    => 'System Requirements',
        'logs_auth'             => 'Authentication Logs',
        'logs_sessions'         => 'Session Logs',
        'logs_cron'             => 'Cron Job Logs',
        'logs_api'              => 'API Logs',
        'logs_ai_chat'          => 'AI Chat Logs',
        'logs_audit_create'     => 'Audit: Create',
        'logs_audit_read'       => 'Audit: Read',
        'logs_audit_update'     => 'Audit: Update',
        'logs_audit_delete'     => 'Audit: Delete',
        'logs_audit_actions'    => 'Audit: Domain Actions',
        'logs_audit_guest'      => 'Guest Activity Logs',
        'workflows'             => 'Workflows',
        'server_ntp'            => 'NTP Servers',
        'server_dns'            => 'DNS Servers',
        'integrations'          => 'Integrations',
        'user_password_resets'  => 'Password Reset Log',
        'account_lockouts'      => 'Account Lockouts',
    ];

    /**
     * Checks whether the specified module is an operational user SaaS module.
     */
    public static function isUserModule(ModuleMetadata $module): bool
    {
        $cleanName = strtolower(str_replace([' ', '-'], '_', $module->name));
        if (in_array($cleanName, self::USER_MODULES, true)) {
            return true;
        }

        $prefix = \App\Core\Tier\Domain\Service\TierRegistry::extractTablePrefix($module->tableName);
        $tier = $prefix !== null ? \App\Core\Tier\Domain\Model\AppTier::tryFromPrefix($prefix) : null;
        if ($tier !== null && !$tier->isControlPlane()) {
            return !in_array($cleanName, ['system_users', 'system_structure', 'users', 'structure'], true);
        }

        return false;
    }

    /**
     * Resolves fallback display label for a module.
     */
    public static function resolveFallbackModuleLabel(ModuleMetadata $module): string
    {
        $cleanName = strtolower(str_replace([' ', '-'], '_', $module->name));
        if (isset(self::MODULE_TRANSLATIONS[$cleanName])) {
            return self::MODULE_TRANSLATIONS[$cleanName];
        }

        $labelLower = strtolower(str_replace([' ', '-'], '_', $module->label));
        if (isset(self::MODULE_TRANSLATIONS[$labelLower])) {
            return self::MODULE_TRANSLATIONS[$labelLower];
        }

        return $module->label !== '' ? $module->label : $module->name;
    }

    /**
     * Resolves human-readable label for catalog widget.
     */
    public static function resolveCatalogWidgetLabel(string $name, string $fallback): string
    {
        return match ($name) {
            'current_calendar_events'          => 'Current Events',
            'overdue_calendar_events'          => 'Overdue Events',
            'admin_api_traffic_chart'          => 'API Traffic & Statuses (REST / HTMX)',
            'admin_api_errors_list'            => 'API Errors & Slow Requests',
            'admin_auth_success_chart'         => 'Logins: Success vs Failure',
            'admin_auth_recent_list'           => 'Recent Administrator Logins',
            'admin_cron_execution_chart'       => 'CRON Schedule Executions',
            'admin_cron_recent_list'           => 'Recent CRON Job Executions',
            'admin_audit_activity_chart'       => 'Audit Activity by Module',
            'admin_audit_delete_list'          => 'Recent Data Deletions (Audit)',
            'admin_failed_logins_chart'        => 'Failed Administrator Logins',
            'admin_password_resets_chart'      => 'Administrator Password Resets',
            'lockout_security_kpi_summary'     => 'Lockout KPI & Adaptive Policy',
            'lockout_incidents_timeline_chart' => 'Lockout Incidents Timeline',
            'lockout_status_breakdown_chart'   => 'Lockout Breakdown by Status',
            'lockout_active_threats_list'      => 'Active Lockouts & Top Blocked IPs',
            default                            => $fallback !== '' ? $fallback : $name,
        };
    }

    /**
     * Resolves icon class for catalog widget.
     */
    public static function resolveCatalogWidgetIcon(string $name, string $category): string
    {
        return match ($name) {
            'current_calendar_events'          => 'bi bi-calendar-check text-primary',
            'overdue_calendar_events'          => 'bi bi-exclamation-triangle-fill text-danger',
            'admin_api_traffic_chart'          => 'bi bi-activity text-info',
            'admin_api_errors_list'            => 'bi bi-exclamation-octagon-fill text-danger',
            'admin_auth_success_chart'         => 'bi bi-shield-check text-success',
            'admin_auth_recent_list'           => 'bi bi-journal-text text-primary',
            'admin_cron_execution_chart'       => 'bi bi-cpu text-info',
            'admin_cron_recent_list'           => 'bi bi-clock-history text-secondary',
            'admin_audit_activity_chart'       => 'bi bi-fingerprint text-warning',
            'admin_audit_delete_list'          => 'bi bi-trash3-fill text-danger',
            'admin_failed_logins_chart'        => 'bi bi-shield-x text-danger',
            'admin_password_resets_chart'      => 'bi bi-key text-warning',
            'lockout_security_kpi_summary'     => 'bi bi-shield-lock-fill text-danger',
            'lockout_incidents_timeline_chart' => 'bi bi-graph-up-arrow text-danger',
            'lockout_status_breakdown_chart'   => 'bi bi-pie-chart-fill text-primary',
            'lockout_active_threats_list'      => 'bi bi-exclamation-octagon-fill text-danger',
            'stats_active_sessions_kpi'        => 'bi bi-broadcast text-success',
            'stats_unique_logins_kpi'          => 'bi bi-person-check-fill text-primary',
            'stats_failed_logins_kpi'          => 'bi bi-shield-exclamation text-danger',
            'stats_avg_session_duration_kpi'   => 'bi bi-stopwatch text-info',
            'stats_mfa_logins_kpi'             => 'bi bi-shield-lock-fill text-success',
            'stats_guest_visits_kpi'           => 'bi bi-eye-fill text-warning',
            'stats_logins_timeline_chart'      => 'bi bi-graph-up text-primary',
            'stats_auth_failure_reasons_chart' => 'bi bi-pie-chart-fill text-danger',
            'stats_auth_methods_chart'         => 'bi bi-key-fill text-success',
            'stats_logins_peak_hours_chart'    => 'bi bi-clock-history text-info',
            'stats_top_active_users_chart'     => 'bi bi-people-fill text-primary',
            'stats_session_end_reasons_chart'  => 'bi bi-box-arrow-right text-secondary',
            'stats_devices_breakdown_chart'    => 'bi bi-laptop text-info',
            'stats_browsers_breakdown_chart'   => 'bi bi-globe2 text-primary',
            'stats_os_breakdown_chart'         => 'bi bi-hdd-network text-secondary',
            'stats_countries_geo_chart'        => 'bi bi-geo-alt-fill text-success',
            'stats_live_sessions_list'         => 'bi bi-activity text-success',
            'stats_geo_ip_map'                 => 'bi bi-pin-map-fill text-primary',
            'stats_sessions_timeline_chart'    => 'bi bi-graph-up-arrow text-info',
            'stats_guest_utm_campaigns_chart'  => 'bi bi-megaphone-fill text-warning',
            'stats_api_status_codes_chart'     => 'bi bi-hdd-rack-fill text-info',
            'stats_audit_operations_chart'     => 'bi bi-journal-check text-primary',
            default                            => match ($category) {
                'kpi'   => 'bi bi-speedometer2 text-primary',
                'chart' => 'bi bi-bar-chart-line',
                'list'  => 'bi bi-list-ul',
                'map'   => 'bi bi-geo-alt-fill text-primary',
                default => 'bi bi-grid-3x3',
            },
        };
    }
}
