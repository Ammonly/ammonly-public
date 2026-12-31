<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Canonical catalog resolving explicit, unambiguous single-record view names/icons
 * and collection `tree` mode labels/icons across `panel`, `workspace`, and `cms` modules.
 */
final readonly class RecordViewLabelCatalog
{
    private const string ICON_TREE = 'bi bi-diagram-3';
    private const string ICON_SHIELD = 'bi bi-shield-check';
    private const string ICON_TAGS = 'bi bi-tags';
    private const string ICON_TRANSLATE = 'bi bi-translate';

    /** @var list<string> Technical, dictionary, and audit modules that must display `Record Card` (not `360° View`). */
    private const array RECORD_CARD_TECHNICAL_MODULES = [
        'account_lockouts', 'automation_cron', 'automation_queue', 'cms_payment_methods', 'cms_shipping_methods',
        'cron', 'currencies', 'data_mapping', 'discounts', 'fields', 'filters', 'impersonation', 'instances',
        'ksef_sync_logs', 'mail_queue', 'mail_reputation', 'mail_reputation_events', 'mail_servers', 'mail_smtp',
        'prefixes', 'queue', 'relations_1m', 'relations_grid', 'relations_mm', 'sections', 'server_dns',
        'server_instances', 'settings', 'settings_parameters', 'sso_providers', 'sync_monitor', 'system_actions',
        'system_api', 'system_debugging', 'system_fields', 'system_filters', 'system_prefixes',
        'system_record_views', 'system_relations_1m', 'system_relations_grid', 'system_relations_mm',
        'system_sections', 'system_sharing', 'system_uitypes', 'system_updates', 'system_view_templates',
        'taxes', 'uitypes', 'user_mailboxes', 'user_password_resets', 'view_templates',
    ];

    /**
     * @return array{0: string, 1: string} `[label, iconClass]`
     */
    public static function resolveRecordView(string $moduleName, bool $is360Workspace): array
    {
        $mod = self::normalizeModuleSlug($moduleName);
        if (!$is360Workspace) {
            return self::matchDedicatedRecordView($mod) ?? ['Record Card', 'bi bi-file-earmark-text'];
        }
        $isTechnicalOrLog = str_starts_with($mod, 'logs_')
            || str_starts_with($mod, 'log_')
            || str_starts_with($mod, 'about_')
            || in_array($mod, self::RECORD_CARD_TECHNICAL_MODULES, true);

        return $isTechnicalOrLog
            ? ['Record Card', 'bi bi-file-earmark-text']
            : ['360° View', 'bi bi-bullseye'];
    }

    /**
     * @return array{0: string, 1: string} `[treeLabel, treeIcon]`
     */
    public static function resolveCollectionTree(string $moduleName): array
    {
        return match (self::normalizeModuleSlug($moduleName)) {
            'system_profiles', 'profiles'       => ['Profiles Matrix', self::ICON_SHIELD],
            'system_access', 'access'           => ['Access Rules Matrix', 'bi bi-shield-lock'],
            'system_modules', 'modules'         => ['Module Builder', 'bi bi-tools'],
            'system_menu', 'menu', 'cms_menu'   => ['Menu Editor', 'bi bi-list-nested'],
            'system_structure', 'structure'     => ['Structure Tree', self::ICON_TREE],
            'categories', 'cms_categories'      => ['Category Tree', self::ICON_TREE],
            'warehouses'                        => ['Warehouse Tree', self::ICON_TREE],
            'automation_cron', 'cron'           => ['CRON Telemetry', 'bi bi-activity'],
            'mail_templates', 'pdf_templates'   => ['Templates Preview', 'bi bi-eye'],
            'workflows'                         => ['Workflows DAG', 'bi bi-bezier2'],
            'system_sharing'                    => ['Sharing Matrix', 'bi bi-share'],
            'system_languages'                  => ['Languages & Translations', self::ICON_TRANSLATE],
            'system_picklists', 'picklists'     => ['Picklists Manager', 'bi bi-list-check'],
            'system_tags', 'tags'               => ['Tags Manager', self::ICON_TAGS],
            'system_api'                        => ['API Accounts', 'bi bi-key'],
            'checklist'                         => ['Checklist Designer', 'bi bi-ui-checks'],
            'view_templates'                    => ['Theme Studio', 'bi bi-palette2'],
            'sync_profiles'                     => ['Sync Wizard', 'bi bi-magic'],
            'settings_parameters'               => ['Parameters Console', 'bi bi-sliders2'],
            default                             => ['Hierarchy View', self::ICON_TREE],
        };
    }

    /** @return array{0: string, 1: string}|null */
    private static function matchDedicatedRecordView(string $mod): ?array
    {
        return match ($mod) {
            'system_profiles', 'profiles'             => ['Profile Permissions View', self::ICON_SHIELD],
            'system_access', 'access'                 => ['Access Rules View', 'bi bi-shield-lock-fill'],
            'workflows'                               => ['Workflow DAG View', 'bi bi-diagram-3-fill'],
            'users', 'system_users'                   => ['User Account View', 'bi bi-person-badge'],
            'system_modules', 'modules'               => ['Module Structure View', 'bi bi-boxes'],
            'system_picklists', 'picklists'           => ['Picklist Dictionary View', 'bi bi-card-list'],
            'system_tags', 'tags'                     => ['Tag Catalog View', self::ICON_TAGS],
            'system_languages'                        => ['Language & Translations View', self::ICON_TRANSLATE],
            'system_structure', 'structure'           => ['Organizational Unit View', 'bi bi-building-gear'],
            'mail_templates', 'pdf_templates'         => ['Template & Preview View', 'bi bi-file-earmark-richtext'],
            'layout_widgets', 'system_widgets_layout' => ['CMS Plugin View', 'bi bi-puzzle'],
            'cms_pages', 'pages'                      => ['CMS Page View', 'bi bi-window'],
            'categories', 'cms_categories'            => ['Category View', 'bi bi-folder2-open'],
            'system_menu', 'menu', 'cms_menu'         => ['Navigation Item View', 'bi bi-menu-button-wide'],
            'sync_profiles'                           => ['Sync Profile View', 'bi bi-arrow-left-right'],
            'system_widgets', 'widgets'               => ['Widget Definition View', 'bi bi-grid-1x2'],
            default                                   => null,
        };
    }

    private static function normalizeModuleSlug(string $moduleName): string
    {
        $clean = str_replace('-', '_', strtolower(trim($moduleName)));

        return str_contains($clean, '.') ? substr($clean, (int) strpos($clean, '.') + 1) : $clean;
    }
}
