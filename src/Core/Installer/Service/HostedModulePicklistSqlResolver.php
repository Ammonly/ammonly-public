<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Application\Service\{ModuleAutoRegistrar, ModuleManifestLoader};
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;

/**
 * Resolves canonical Panel dictionary SQL (Panel profile picklists plus metadata SQL of Panel-owned modules whose
 * records table is also hosted on the tier) that a workload tier needs to converge without reading `p_*`. Only the
 * dictionary `INSERT` statements of these files are executed (see `WorkloadDictionarySqlApplier`).
 *
 * Panel-managed modules such as `layout_widgets` are restricted to the `panel` profile, yet every workload tier hosts
 * their records (`{prefix}core_layout_widgets`) and validates them against `{prefix}core_picklist_value_records`.
 * Fresh installs copy every Panel dictionary from `p_*`, but isolated workload nodes (own database or least-privilege
 * account) cannot read `p_*`, so options shipped by an update never reached the tier. `WorkloadDictionarySqlApplier`
 * applies the returned files with the tier prefix in missing-only mode, leaving operator edits untouched.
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
        foreach (['/src/Modules/User/*', '/src/Modules/Shop/*'] as $domainGlob) {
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
     * Lists Panel-owned modules (`p_*` records table) whose tier-prefixed records table exists on the workload tier.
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
                $modules[] = ['id' => (int) $manifest->getId(), 'dir' => dirname($manifestFile, 2),
                    'table' => $tierTable];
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
        $tier = \App\Core\Tier\Domain\Model\AppTier::tryFromProfile($profile);
        if ($tier === null) {
            return [];
        }
        $root = rtrim(self::normalizePath($projectRoot), '/');
        if ($tier->isControlPlane()) {
            $candidates = [
                $root . '/src/Modules/Admin/Fields/Infrastructure/Sql/02_picklists.sql',
                $root . '/src/Modules/Admin/LogsKsef/Infrastructure/Sql/02_sections.sql',
                $root . '/src/Modules/Admin/LogsKsef/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/Admin/LogsKsef/Infrastructure/Sql/04_filters.sql',
                $root . '/src/Modules/Integrations/Infrastructure/Sql/05_ksef_metadata.sql',
                $root . '/src/Modules/Shop/Catalog/Infrastructure/Sql/04_sections.sql',
                $root . '/src/Modules/Shop/Catalog/Infrastructure/Sql/05_fields.sql',
                $root . '/src/Modules/Shop/Newsletter/Infrastructure/Sql/03_sections.sql',
                $root . '/src/Modules/Shop/Newsletter/Infrastructure/Sql/04_fields.sql',
                $root . '/src/Modules/Shop/Newsletter/Infrastructure/Sql/06_filters.sql',
                $root . '/src/Modules/Shop/Leads/Infrastructure/Sql/02_picklists.sql',
                $root . '/src/Modules/Shop/Leads/Infrastructure/Sql/03_sections.sql',
                $root . '/src/Modules/Shop/Leads/Infrastructure/Sql/04_fields.sql',
                $root . '/src/Modules/Shop/Leads/Infrastructure/Sql/06_filters.sql',
                $root . '/src/Modules/User/Inquiries/Infrastructure/Sql/04_picklists.sql',
                $root . '/src/Modules/User/Inquiries/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/User/Partners/Infrastructure/Sql/05_relations.sql',
                $root . '/src/Modules/User/BankAccounts/Infrastructure/Sql/02_metadata.sql',
                $root . '/src/Modules/User/Calendar/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/User/Contacts/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/User/Contacts/Infrastructure/Sql/05_relations.sql',
                $root . '/src/Modules/User/Contacts/Infrastructure/Sql/06_filters.sql',
                $root . '/src/Modules/User/Contracts/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/User/Contracts/Infrastructure/Sql/05_relations.sql',
                $root . '/src/Modules/User/Documents/Infrastructure/Sql/04_picklists.sql',
                $root . '/src/Modules/User/Documents/Infrastructure/Sql/02_sections.sql',
                $root . '/src/Modules/User/Documents/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/User/Documents/Infrastructure/Sql/06_filters.sql',
                $root . '/src/Modules/User/InvoicePayments/Infrastructure/Sql/02_metadata.sql',
                $root . '/src/Modules/User/Invoices/Infrastructure/Sql/04_picklists.sql',
                $root . '/src/Modules/User/Invoices/Infrastructure/Sql/02_sections.sql',
                $root . '/src/Modules/User/Invoices/Infrastructure/Sql/03a_fields_invoices.sql',
                $root . '/src/Modules/User/Invoices/Infrastructure/Sql/03b_fields_portal_and_cost.sql',
                $root . '/src/Modules/User/Invoices/Infrastructure/Sql/03c_fields_related_modules.sql',
                $root . '/src/Modules/User/Invoices/Infrastructure/Sql/05_relations.sql',
                $root . '/src/Modules/User/Invoices/Infrastructure/Sql/06_filters.sql',
                $root . '/src/Modules/User/ProformaInvoices/Infrastructure/Sql/02_metadata.sql',
                $root . '/src/Modules/User/Quotes/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/User/Mail/Infrastructure/Sql/02_sections.sql',
                $root . '/src/Modules/User/Mail/Infrastructure/Sql/03_fields_mailboxes.sql',
                $root . '/src/Modules/User/Mail/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/User/Newsletter/Infrastructure/Sql/04_picklists.sql',
                $root . '/src/Modules/User/Newsletter/Infrastructure/Sql/02_sections.sql',
                $root . '/src/Modules/User/Newsletter/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/User/Newsletter/Infrastructure/Sql/05_relations.sql',
                $root . '/src/Modules/User/Newsletter/Infrastructure/Sql/06_filters.sql',
                $root . '/src/Modules/User/Campaigns/Infrastructure/Sql/04_picklists.sql',
                $root . '/src/Modules/User/Campaigns/Infrastructure/Sql/02_sections.sql',
                $root . '/src/Modules/User/Campaigns/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/User/Campaigns/Infrastructure/Sql/05_relations.sql',
                $root . '/src/Modules/User/Campaigns/Infrastructure/Sql/06_filters.sql',
                $root . '/src/Modules/User/Reviews/Infrastructure/Sql/04_picklists.sql',
                $root . '/src/Modules/User/Reviews/Infrastructure/Sql/02_sections.sql',
                $root . '/src/Modules/User/Reviews/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/User/Reviews/Infrastructure/Sql/05_relations.sql',
                $root . '/src/Modules/User/Reviews/Infrastructure/Sql/06_filters.sql',
            ];
        } else {
            $candidates = [
                $root . '/src/Modules/Menu/Infrastructure/Sql/02_fields.sql',
                $root . '/src/Modules/User/Categories/Infrastructure/Sql/02_sections.sql',
                $root . '/src/Modules/User/Categories/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/User/Invoices/Infrastructure/Sql/02_sections.sql',
                $root . '/src/Modules/User/Invoices/Infrastructure/Sql/03b_fields_portal_and_cost.sql',
                $root . '/src/Modules/User/Invoices/Infrastructure/Sql/06_filters.sql',
                $root . '/src/Modules/Admin/Logs/Infrastructure/Sql/02_metadata.sql',
                $root . '/src/Modules/Admin/Logs/Infrastructure/Sql/03_filters.sql',
                $root . '/src/Modules/Admin/MailServers/Infrastructure/Sql/06_filters.sql',
                $root . '/src/Modules/Admin/MailReputation/Infrastructure/Sql/04_picklists.sql',
                $root . '/src/Modules/Admin/MailReputation/Infrastructure/Sql/02_sections.sql',
                $root . '/src/Modules/Admin/MailReputation/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/Admin/MailReputation/Infrastructure/Sql/06_filters.sql',
                $root . '/src/Modules/Admin/Notifications/Infrastructure/Sql/02b_picklists.sql',
                $root . '/src/Modules/Admin/Notifications/Infrastructure/Sql/02_sections.sql',
                $root . '/src/Modules/Admin/Notifications/Infrastructure/Sql/03_fields.sql',
                $root . '/src/Modules/Admin/Notifications/Infrastructure/Sql/04_filters.sql',
                $root . '/src/Modules/Automation/Infrastructure/Sql/02_metadata.sql',
                $root . '/src/Modules/Automation/Infrastructure/Sql/02_metadata_cron_queue.sql',
                $root . '/src/Modules/Automation/Infrastructure/Sql/03_filters.sql',
                $root . '/src/Modules/Security/Infrastructure/Sql/02_metadata.sql',
                $root . '/src/Modules/Security/Infrastructure/Sql/03_filters.sql',
                $root . '/src/Modules/Security/Infrastructure/Sql/07_lockouts_metadata_panel.sql',
            ];
            $desc = \App\Core\Tier\Domain\Service\TierRegistry::descriptor($tier->value);
            if ($desc === null || !$desc->exposesGuestPlane()) {
                $candidates[] = $root . '/src/Modules/User/Mail/Infrastructure/Sql/03_fields.sql';
            }
            if ($desc !== null && $desc->exposesGuestPlane()) {
                array_push(
                    $candidates,
                    $root . '/src/Modules/Shop/Customer/Infrastructure/Sql/02_sections.sql',
                    $root . '/src/Modules/Shop/Customer/Infrastructure/Sql/03_fields.sql',
                    $root . '/src/Modules/Shop/Catalog/Infrastructure/Sql/04_sections.sql',
                    $root . '/src/Modules/Shop/Catalog/Infrastructure/Sql/05_fields.sql',
                    $root . '/src/Modules/Shop/Catalog/Infrastructure/Sql/06_view_templates.sql',
                    $root . '/src/Modules/Shop/Categories/Infrastructure/Sql/02_sections.sql',
                    $root . '/src/Modules/Shop/Categories/Infrastructure/Sql/03_fields.sql',
                    $root . '/src/Modules/Shop/Pages/Infrastructure/Sql/02_sections.sql',
                    $root . '/src/Modules/Shop/Pages/Infrastructure/Sql/03_fields.sql',
                    $root . '/src/Modules/Shop/PaymentMethods/Infrastructure/Sql/02_sections.sql',
                    $root . '/src/Modules/Shop/PaymentMethods/Infrastructure/Sql/03_fields.sql',
                    $root . '/src/Modules/Shop/PaymentMethods/Infrastructure/Sql/04_filters.sql',
                    $root . '/src/Modules/Shop/ShippingMethods/Infrastructure/Sql/02_sections.sql',
                    $root . '/src/Modules/Shop/ShippingMethods/Infrastructure/Sql/03_fields.sql',
                    $root . '/src/Modules/Shop/ShippingMethods/Infrastructure/Sql/04_filters.sql',
                    $root . '/src/Modules/Shop/Leads/Infrastructure/Sql/02_picklists.sql',
                    $root . '/src/Modules/Shop/Leads/Infrastructure/Sql/03_sections.sql',
                    $root . '/src/Modules/Shop/Leads/Infrastructure/Sql/04_fields.sql',
                    $root . '/src/Modules/Shop/Leads/Infrastructure/Sql/06_filters.sql'
                );
            }
        }

        return array_values(array_filter($candidates, 'is_file'));
    }
}
