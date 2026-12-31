<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Application\Service\ModuleAutoRegistrar;
use App\Core\Module\Application\Service\ModuleManifestLoader;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;

/**
 * Resolves canonical Panel dictionary SQL (Panel profile picklists plus metadata SQL of Panel-owned modules whose
 * records table is also hosted on the tier) that a workload tier needs to converge without reading `t1_*`.
 */
final readonly class HostedModulePicklistSqlResolver
{
    private const string MODULE_SQL_GLOB = '/Infrastructure/Sql/*.sql';
    /** @var list<string> Panel profile dictionary files, in dependency order (records before values). */
    private const array PANEL_PROFILE_DICTIONARY_FILES = [
        '09_picklists.sql', '10_picklist_values.sql',
        '10_a_picklist_values_core.sql', '10_b_picklist_values_domain.sql', '66_actions.sql',
    ];

    public function __construct(
        private string $projectRoot,
        private ModuleManifestLoader $manifestLoader = new ModuleManifestLoader(),
    ) {
    }

    /**
     * @param array<string, bool> $existingTables Lower-cased live tables visible to the active connection.
     * @param list<string>        $collectedFiles SQL files already scheduled for this tier.
     * @return list<string>
     */
    public function resolve(string $prefix, array $existingTables, array $collectedFiles = []): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        if ($prefix === $panelPrefix || !isset($existingTables[$prefix . 'core_picklist_value_records'])) {
            return [];
        }
        $root = rtrim(self::normalizePath($this->projectRoot), '/');
        $candidates = array_map(
            static fn(string $name): string => $root . '/profiles/panel/sql/' . $name,
            self::PANEL_PROFILE_DICTIONARY_FILES
        );
        foreach ($this->hostedPanelModules($prefix, $existingTables) as $module) {
            $moduleFiles = glob($module['dir'] . self::MODULE_SQL_GLOB) ?: [];
            natsort($moduleFiles);
            array_push($candidates, ...array_filter($moduleFiles, self::isMetadataSqlFile(...)));
        }
        $domainGlobs = [
            '/src/Modules/Workspace/*/*',
            '/src/Modules/Cms/*/*',
            '/src/Modules/User/*',
            '/src/Modules/Shop/*',
        ];
        foreach ($domainGlobs as $domainGlob) {
            $domainMetaFiles = glob($root . $domainGlob . self::MODULE_SQL_GLOB) ?: [];
            natsort($domainMetaFiles);
            array_push($candidates, ...array_filter($domainMetaFiles, self::isMetadataSqlFile(...)));
        }
        $known = array_flip(array_map(self::normalizePath(...), $collectedFiles));
        $files = [];
        foreach ($candidates as $file) {
            $key = self::normalizePath($file);
            if (!isset($known[$key]) && is_file($file)) {
                $files[] = $file;
                $known[$key] = true;
            }
        }

        return $files;
    }

    private static function isMetadataSqlFile(string $file): bool
    {
        $base = strtolower(basename($file));

        return !str_contains($base, 'schema') && preg_match('/^07_(?:data|seed)/', $base) !== 1;
    }

    /**
     * Lists Panel-owned modules (`t1_*` records table) whose tier-prefixed records table exists on the workload tier.
     *
     * @param array<string, bool> $existingTables Lower-cased live tables visible to the active connection.
     * @return list<array{id: int, dir: string, table: string}>
     */
    public function hostedPanelModules(string $prefix, array $existingTables): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        if ($prefix === $panelPrefix) {
            return [];
        }
        $modules = [];
        foreach (ModuleAutoRegistrar::collectModuleManifestPaths($this->projectRoot) as $manifestFile) {
            $manifest = $this->loadCrudManifest($manifestFile);
            $table = strtolower((string) $manifest?->getTableName());
            $owner = TierRegistry::extractTablePrefix($table, $this->projectRoot);
            $tierTable = TierRegistry::replaceTablePrefix($table, $prefix, $this->projectRoot);
            if ($manifest !== null && $owner === $panelPrefix && isset($existingTables[$tierTable])) {
                $modules[] = [
                    'id' => (int) $manifest->getId(),
                    'dir' => dirname($manifestFile, 2),
                    'table' => $tierTable,
                ];
            }
        }

        return $modules;
    }

    private function loadCrudManifest(string $manifestFile): ?CrudModuleManifestInterface
    {
        try {
            $manifest = $this->manifestLoader->loadFromFile($manifestFile);
        } catch (Exception $e) {
            error_log('HostedModulePicklistSqlResolver manifest skipped: ' . $e->getMessage());

            return null;
        }

        return $manifest instanceof CrudModuleManifestInterface ? $manifest : null;
    }

    private static function normalizePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    /** @return list<string> */
    public static function resolveWorkloadModuleFieldFiles(string $projectRoot, string $profile): array
    {
        $tier = AppTier::tryFromProfile($profile);
        if ($tier === null) {
            return [];
        }
        $root = rtrim(self::normalizePath($projectRoot), '/');
        if ($tier->isControlPlane()) {
            return array_values(array_filter(self::controlPlaneFieldCandidates($root), 'is_file'));
        }

        $candidates = self::workloadSharedFieldCandidates($root);
        $desc = TierRegistry::descriptor($tier->value, $projectRoot);
        if ($desc === null || !$desc->exposesGuestPlane()) {
            array_push(
                $candidates,
                $root . '/src/Modules/Workspace/Desk/Emails/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/User/Mail/Infrastructure/Sql/03_fields.sql'
            );
        }
        if ($desc !== null && $desc->exposesGuestPlane()) {
            array_push($candidates, ...self::cmsGuestPlaneFieldCandidates($root));
        }

        return array_values(array_filter($candidates, 'is_file'));
    }

    /** @return list<string> */
    private static function controlPlaneFieldCandidates(string $root): array
    {
        $rels = [
            '/src/Modules/Panel/System/Fields/Infrastructure/Sql/02_picklists.sql',
            '/src/Modules/Panel/Logs/LogsKsef/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Panel/Logs/LogsKsef/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Panel/Logs/LogsKsef/Infrastructure/Sql/04_filters.sql',
            '/src/Modules/Panel/Automation/Integrations/Infrastructure/Sql/05_ksef_metadata.sql',
            '/src/Modules/Panel/Identity/Structure/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/Companies/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/Companies/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/Contacts/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/Contacts/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/Products/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/Products/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/Services/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/Services/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Start/Forms/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Start/Forms/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Start/Forms/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Cms/Ecommerce/Invoices/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Cms/Ecommerce/Invoices/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/Invoices/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/Invoices/Infrastructure/Sql/05_relations.sql',
            '/src/Modules/Cms/Ecommerce/Invoices/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Workspace/Marketing/Inquiries/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Workspace/Marketing/Inquiries/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Directory/Companies/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Workspace/Directory/Companies/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Directory/Suppliers/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Directory/Partners/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Directory/Partners/Infrastructure/Sql/05_relations.sql',
            '/src/Modules/Workspace/Accounting/BankAccounts/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Workspace/Desk/Calendar/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Directory/Contacts/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Directory/Contacts/Infrastructure/Sql/05_relations.sql',
            '/src/Modules/Workspace/Directory/Contacts/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Workspace/Support/Contracts/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Support/Contracts/Infrastructure/Sql/05_relations.sql',
            '/src/Modules/Workspace/Desk/Documents/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Workspace/Desk/Documents/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Workspace/Desk/Documents/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Desk/Documents/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Workspace/Accounting/InvoicePayments/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Workspace/Accounting/Invoices/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Workspace/Accounting/Invoices/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Workspace/Accounting/Invoices/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Accounting/Invoices/Infrastructure/Sql/05_relations.sql',
            '/src/Modules/Workspace/Accounting/Invoices/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Workspace/Accounting/CostInvoices/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Workspace/Accounting/CostInvoices/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Workspace/Accounting/CostInvoices/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Accounting/CostInvoices/Infrastructure/Sql/05_relations.sql',
            '/src/Modules/Workspace/Accounting/CostInvoices/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Workspace/Accounting/ProformaInvoices/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Workspace/Sales/Quotes/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Workspace/Sales/Quotes/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Sales/Orders/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Workspace/Sales/Orders/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Desk/Mailboxes/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Workspace/Desk/Mailboxes/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Workspace/Desk/Mailboxes/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Desk/Emails/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Workspace/Desk/Emails/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Desk/Forms/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Workspace/Desk/Forms/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Workspace/Desk/Forms/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Desk/Forms/Infrastructure/Sql/05_relations.sql',
            '/src/Modules/Workspace/Desk/Forms/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Workspace/Marketing/Campaigns/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Workspace/Marketing/Campaigns/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Workspace/Marketing/Campaigns/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Marketing/Campaigns/Infrastructure/Sql/05_relations.sql',
            '/src/Modules/Workspace/Marketing/Campaigns/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Workspace/Marketing/Reviews/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Workspace/Marketing/Reviews/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Workspace/Marketing/Reviews/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Marketing/Reviews/Infrastructure/Sql/05_relations.sql',
            '/src/Modules/Workspace/Marketing/Reviews/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Workspace/Catalog/Products/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Catalog/Products/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Workspace/Catalog/Services/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Catalog/Services/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Workspace/Catalog/Digitals/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Catalog/Digitals/Infrastructure/Sql/06_filters.sql',
            // Pre-M4 fallback paths during staged verification
            '/src/Modules/User/Contracts/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/User/Documents/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/User/Reviews/Infrastructure/Sql/03_fields.sql',
        ];
        $logisticsFiles = glob($root . '/src/Modules/Workspace/Logistics/*/Infrastructure/Sql/*.sql') ?: [];
        natsort($logisticsFiles);
        $logisticsMeta = array_values(array_filter($logisticsFiles, self::isMetadataSqlFile(...)));

        return array_merge(array_map(static fn(string $rel): string => $root . $rel, $rels), $logisticsMeta);
    }

    /** @return list<string> */
    private static function workloadSharedFieldCandidates(string $root): array
    {
        $rels = [
            '/src/Modules/Panel/System/Menu/Infrastructure/Sql/02_fields.sql',
            '/src/Modules/Panel/System/Categories/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Panel/System/Categories/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Catalog/Categories/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Workspace/Catalog/Categories/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Accounting/CostInvoices/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Workspace/Accounting/CostInvoices/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Workspace/Accounting/CostInvoices/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Cms/Ecommerce/Invoices/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/Invoices/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/Invoices/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Panel/Logs/LogsApi/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Panel/Logs/LogsApi/Infrastructure/Sql/03_filters.sql',
            '/src/Modules/Panel/Logs/LogsAuth/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Panel/Logs/LogsAuth/Infrastructure/Sql/03_filters.sql',
            '/src/Modules/Panel/Logs/LogsSessions/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Panel/Logs/LogsSessions/Infrastructure/Sql/03_filters.sql',
            '/src/Modules/Panel/Logs/LogsCron/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Panel/Logs/LogsCron/Infrastructure/Sql/03_filters.sql',
            '/src/Modules/Panel/Logs/LogsAuditCreate/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Panel/Logs/LogsAuditCreate/Infrastructure/Sql/03_filters.sql',
            '/src/Modules/Panel/Logs/LogsAuditGuest/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Panel/Logs/LogsAuditGuest/Infrastructure/Sql/03_filters.sql',
            '/src/Modules/Panel/Mail/MailServers/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Panel/Mail/MailReputation/Infrastructure/Sql/04_picklists.sql',
            '/src/Modules/Panel/Mail/MailReputation/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Panel/Mail/MailReputation/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Panel/Mail/MailReputation/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Panel/Logs/MailReputationEvents/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Panel/Logs/MailReputationEvents/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Panel/Logs/MailReputationEvents/Infrastructure/Sql/06_filters.sql',
            '/src/Modules/Panel/Start/Notifications/Infrastructure/Sql/02b_picklists.sql',
            '/src/Modules/Panel/Start/Notifications/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Panel/Start/Notifications/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Panel/Start/Notifications/Infrastructure/Sql/04_filters.sql',
            '/src/Modules/Panel/Automation/Cron/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Panel/Automation/Cron/Infrastructure/Sql/03_filters.sql',
            '/src/Modules/Panel/Automation/Queue/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Panel/Automation/Queue/Infrastructure/Sql/03_filters.sql',
            '/src/Modules/Panel/Automation/Workflows/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Panel/Automation/Workflows/Infrastructure/Sql/03_filters.sql',
            '/src/Modules/Panel/Identity/Access/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Panel/Security/PasswordReset/Infrastructure/Sql/02_metadata.sql',
            '/src/Modules/Panel/Security/PasswordReset/Infrastructure/Sql/03_filters.sql',
            '/src/Modules/Panel/Security/AccountLockouts/Infrastructure/Sql/02_metadata_panel.sql',
            '/src/Modules/Menu/Infrastructure/Sql/02_fields.sql',
        ];

        return array_map(static fn(string $rel): string => $root . $rel, $rels);
    }

    /** @return list<string> */
    private static function cmsGuestPlaneFieldCandidates(string $root): array
    {
        $rels = [
            '/src/Modules/Cms/Ecommerce/Customer/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/Customer/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/Companies/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/Companies/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/Contacts/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/Contacts/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/Products/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/Products/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/Services/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/Services/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/Catalog/Infrastructure/Sql/06_view_templates.sql',
            '/src/Modules/Cms/Ecommerce/Categories/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/Categories/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Start/Pages/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Start/Pages/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/PaymentMethods/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/PaymentMethods/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/PaymentMethods/Infrastructure/Sql/04_filters.sql',
            '/src/Modules/Cms/Ecommerce/ShippingMethods/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Ecommerce/ShippingMethods/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Ecommerce/ShippingMethods/Infrastructure/Sql/04_filters.sql',
            '/src/Modules/Cms/Start/Forms/Infrastructure/Sql/02_sections.sql',
            '/src/Modules/Cms/Start/Forms/Infrastructure/Sql/03_fields.sql',
            '/src/Modules/Cms/Start/Forms/Infrastructure/Sql/06_filters.sql',
        ];

        return array_map(static fn(string $rel): string => $root . $rel, $rels);
    }
}
