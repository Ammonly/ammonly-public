<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Standard Polish labels and synonym mappings for search result module badges.
 *
 * @package App\Core\Search\Application\Service
 */
final readonly class SearchModuleLabelDictionary
{
    private const string LABEL_PROJECT_STAGES = 'Project Stages';
    private const string LABEL_PROJECT_TASKS = 'Project Tasks';
    private const string LABEL_TASK_QUEUE = 'Task Queue';
    private const string LABEL_FILTERS_LIST = 'Filters - List';
    private const string LABEL_LANGUAGES_TRANSLATIONS = 'Languages & Translations';

    private const array MODULE_LABEL_FALLBACKS = [
        'calendar'              => 'Calendar',
        'contacts'              => 'Contacts',
        'companies'             => 'Companies',
        'opportunities'         => 'Opportunities',
        'szanse'                => 'Opportunities',
        'quotes'                => 'Quotes',
        'orders'                => 'Orders',
        'projects'              => 'Projects',
        'project_stages'        => self::LABEL_PROJECT_STAGES,
        'project-stages'        => self::LABEL_PROJECT_STAGES,
        'etapy'                 => self::LABEL_PROJECT_STAGES,
        'project_tasks'         => self::LABEL_PROJECT_TASKS,
        'project-tasks'         => self::LABEL_PROJECT_TASKS,
        'zadania'               => self::LABEL_PROJECT_TASKS,
        'tickets'               => 'Tickets',
        'contracts'             => 'Contracts',
        'documents'             => 'Documents',
        'products'              => 'Products',
        'services'              => 'Services',
        'digitals'              => 'Digitals',
        'sold_items'            => 'Sold Items',
        'sold-items'            => 'Sold Items',
        'emails'                => 'Emails',
        'work_time'             => 'Work Time',
        'work-time'             => 'Work Time',
        'dashboard'             => 'Dashboard',
        'partners'              => 'Partners',
        'comments'              => 'Comments',
        'users'                 => 'Users',
        'system_users'          => 'Users',
        'structure'             => 'Organization Structure',
        'system_structure'      => 'Organization Structure',
        'profiles'              => 'Permission Profiles',
        'system_profiles'       => 'Permission Profiles',
        'access'                => 'Access Rules',
        'system_access'         => 'Access Rules',
        'impersonation'         => 'Impersonation',
        'system_impersonation'  => 'Impersonation',
        'mailboxes'             => 'Mailboxes',
        'user_mailboxes'      => 'Mailboxes',
        'mail_templates'        => 'Email Templates',
        'pdf_templates'         => 'PDF Templates',
        'taxes'                 => 'Taxes & VAT Rates',
        'discounts'             => 'Discounts & Rebates',
        'currencies'            => 'Currencies',
        'automation_cron'       => 'CRON Jobs',
        'cron'                  => 'CRON Jobs',
        'automation_queue'      => self::LABEL_TASK_QUEUE,
        'queue'                 => self::LABEL_TASK_QUEUE,
        'task_queue'            => self::LABEL_TASK_QUEUE,
        'workflows'             => 'Workflows',
        'system_administrators' => 'Administrators',
        'administrators'        => 'Administrators',
        'system_modules'        => 'Modules',
        'modules'               => 'Modules',
        'system_uitypes'        => 'Field Types (UiTypes)',
        'uitypes'               => 'Field Types (UiTypes)',
        'system_fields'         => 'System Fields',
        'fields'                => 'System Fields',
        'system_sections'       => 'Sections',
        'sections'              => 'Sections',
        'system_picklists'      => 'Picklists',
        'picklists'             => 'Picklists',
        'system_tags'           => 'Tags',
        'tags'                  => 'Tags',
        'system_prefixes'       => 'Numbering Prefixes',
        'prefixes'              => 'Numbering Prefixes',
        'system_menu'           => 'Menu',
        'menu'                  => 'Menu',
        'view_templates'        => 'Templates',
        'system_plugins'        => 'Plugins',
        'shop_pages'            => 'Pages',
        'system_languages'      => self::LABEL_LANGUAGES_TRANSLATIONS,
        'languages'             => self::LABEL_LANGUAGES_TRANSLATIONS,
        'system_translations'   => self::LABEL_LANGUAGES_TRANSLATIONS,
        'translations'          => self::LABEL_LANGUAGES_TRANSLATIONS,
        'system_filters'        => self::LABEL_FILTERS_LIST,
        'filters'               => 'Filters',
        'filters___list'        => self::LABEL_FILTERS_LIST,
        'filters_list'          => self::LABEL_FILTERS_LIST,
        'system_widgets'        => 'Widgets - Grid',
        'system_widgets_record' => 'Widgets - Record',
        'layout_widgets'        => 'Plugins',
        'widgets'               => 'Widgets',
        'system_actions'        => 'System Actions',
        'actions'               => 'System Actions',
        'system_relations_1m'   => '1:M Relations',
        'system_relations_mm'   => 'M:M Relations',
        'system_relations_grid' => 'Grid Relations',
        'system_instances'      => 'Customer Instances',
        'instances'             => 'Customer Instances',
        'settings_parameters'   => 'System Parameters',
        'parameters'            => 'System Parameters',
        'integrations'          => 'Integrations',
        'server_dns'            => 'DNS Servers',
        'dns_servers'           => 'DNS Servers',
        'server_ntp'            => 'NTP Servers',
        'ntp_servers'           => 'NTP Servers',
        'mail_servers'          => 'Mail Servers',
        'mail_smtp'             => 'SMTP Servers',
        'smtp_servers'          => 'SMTP Servers',
        'webmail'               => 'Webmail Client',
        'mail_queue'            => 'Mail Queue',
        'about_requirements'    => 'System Requirements',
        'about_licenses'        => 'Licenses',
        'logs_auth'             => 'Authentication Logs',
        'logs_sessions'         => 'Login Sessions',
        'logs_cron'             => 'CRON Job Logs',
        'logs_api'              => 'API Logs',
        'logs_ai_chat'          => 'AI Chat Logs',
        'logs_audit_create'     => 'Create Audit',
        'logs_audit_read'       => 'Read Audit',
        'logs_audit_update'     => 'Update Audit',
        'logs_audit_delete'     => 'Delete Audit',
        'user_password_resets'  => 'Password Resets',
    ];

    /**
     * Finds label fallback for a given module key or synonym.
     *
     * @param string $key
     * @return string|null
     */
    public static function find(string $key): ?string
    {
        return self::MODULE_LABEL_FALLBACKS[$key] ?? null;
    }
}
