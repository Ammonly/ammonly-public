<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Resolves active tier prefixes and expands multi-tier declarative table definitions across registered tiers.
 *
 * @phpstan-import-type ParsedTable from SqlTableDefinitionParser
 */
final class MultiTierSchemaExpansionHelper
{
    private const string FK_CONSTRAINT_PREFIX = 'CONSTRAINT `fk_';

    private const array SHARED_MULTI_TIER_SUFFIXES = [
        'core_module_records', 'core_section_records', 'core_field_records', 'core_filter_records',
        'core_prefix_records', 'core_prefix_series_counters', 'core_relation_grid_records',
        'core_relation_1m_records', 'core_relation_mm_records',
        'core_menu_records', 'core_tiers', 'core_settings_records', 'core_picklist_records',
        'core_picklist_value_records', 'core_tag_records', 'core_tag_value_records', 'core_uitype_records',
        'core_widget_records', 'core_record_view_records', 'core_action_records',
        'mod_access_records', 'core_access_modules', 'core_access_rules', 'mod_cron_records',
        'mod_integrations_records', 'mod_mail_template_records', 'core_view_template_records',
        'core_language_records', 'core_language_associations', 'core_system_requirements', 'core_system_version',
        'core_system_patches', 'core_api_methods', 'core_tier_api_methods', 'core_layout_records',
        'core_layout_assignments', 'core_data_mapping_records', 'mod_currencies_records', 'mod_discounts_records',
        'mod_tax_rates_records', 'mod_tax_groups_records', 'mod_tax_group_items', 'mod_tax_rules_records',
        'mod_pdf_template_records', 'mod_pdf_template_versions_records', 'mod_pdf_queue_records',
        'mod_pdf_verification_records', 'mod_workflows_records', 'mod_workflow_runs_records',
        'mod_checklist_records', 'rel_checklist_records', 'core_line_item_field_records',
        'core_record_co_owners', 'core_record_shared_emails', 'core_sharing_field_policies',
        'core_record_reads', 'core_grid_tab_records', 'core_external_id_map',
    ];

    private const array MODULE_SCOPED_MULTI_TIER_SUFFIXES = [
        'documents' => [
            'mod_document_folders_records',
            'mod_documents_records',
            'mod_documents_records_relations',
            'mod_document_files_records',
            'mod_document_versions_records',
        ],
        'quotes' => ['mod_quotes_line_items'],
        'orders' => ['mod_orders_line_items'],
        'carts' => ['mod_carts_line_items'],
        'invoices' => ['mod_invoices_line_items'],
        'cost_invoices' => ['mod_cost_invoices_line_items'],
    ];

    /**
     * @param array<string, ParsedTable> $tables
     * @param list<string>               $activePrefixes
     * @return array<string, ParsedTable>
     */
    public static function expandAndFilter(
        array $tables,
        array $activePrefixes,
        string $projectRoot,
    ): array {
        $allTierPrefixes = self::resolveRegisteredPrefixes($projectRoot);
        $targetPrefixes = $activePrefixes !== [] ? $activePrefixes : $allTierPrefixes;
        $allowedSet = array_fill_keys($targetPrefixes, true);
        $prefixGroup = implode('|', array_map(static fn(string $p): string => preg_quote($p, '/'), $allTierPrefixes));
        $prefixRegex = '/^(' . $prefixGroup . ')(.+)$/';
        $sharedSet = self::detectSharedMultiTierSuffixes($tables, $prefixRegex, count($allTierPrefixes));
        $moduleSuffixTargets = self::resolveModuleScopedSuffixTargets($targetPrefixes, $projectRoot);

        foreach (array_keys($tables) as $tableName) {
            if (!preg_match($prefixRegex, $tableName, $m)) {
                continue;
            }
            $suffixTargets = isset($sharedSet[$m[2]])
                ? $targetPrefixes
                : ($moduleSuffixTargets[$m[2]] ?? []);
            if ($suffixTargets === []) {
                continue;
            }
            $src = $tables[$tableName];
            $srcIsActive = isset($allowedSet[$m[1]]);
            foreach ($suffixTargets as $prefix) {
                $tierTable = $prefix . $m[2];
                $tables[$tierTable] = self::resolveExpandedTierTable(
                    $tables[$tierTable] ?? null,
                    $src,
                    $tableName,
                    $tierTable,
                    $srcIsActive
                );
            }
        }

        if (count($targetPrefixes) === count($allTierPrefixes)) {
            return $tables;
        }
        $filterRegex = '/^(' . $prefixGroup . ')/';
        $filtered = [];
        foreach ($tables as $name => $def) {
            if (!preg_match($filterRegex, $name, $m) || isset($allowedSet[$m[1]])) {
                $filtered[$name] = $def;
            }
        }

        return $filtered;
    }

    /** @return list<string> */
    private static function resolveRegisteredPrefixes(string $projectRoot): array
    {
        return TierRegistry::prefixes($projectRoot);
    }

    /**
     * @param list<string> $targetPrefixes
     * @return array<string, list<string>> Map of table suffix => target tier prefixes.
     */
    private static function resolveModuleScopedSuffixTargets(array $targetPrefixes, string $projectRoot): array
    {
        $targetSet = array_fill_keys($targetPrefixes, true);
        $map = [];
        foreach (TierRegistry::all($projectRoot) as $desc) {
            if (!isset($targetSet[$desc->prefix]) || $desc->hasCapability('control_plane')) {
                continue;
            }
            foreach (self::MODULE_SCOPED_MULTI_TIER_SUFFIXES as $modName => $suffixes) {
                $owns = TierRegistry::ownsTierModule($desc->name, $modName, $projectRoot);
                $allows = $desc->allowsOperationalModule($modName);
                if ($allows || $owns) {
                    foreach ($suffixes as $sfx) {
                        $map[$sfx][] = $desc->prefix;
                    }
                }
            }
        }

        return $map;
    }

    /**
     * @param ParsedTable|null $existing
     * @param ParsedTable      $src
     * @return ParsedTable
     */
    private static function resolveExpandedTierTable(
        ?array $existing,
        array $src,
        string $sourceTable,
        string $tierTable,
        bool $srcIsActive,
    ): array {
        $clonedIndexes = [];
        foreach ($src['indexes'] as $idxName => $idxData) {
            $idxData['add_sql'] = str_replace('`' . $sourceTable . '`', '`' . $tierTable . '`', $idxData['add_sql']);
            $clonedIndexes[$idxName] = $idxData;
        }
        if ($existing !== null) {
            if (self::usesCreateTableLike($existing['create_sql'], $sourceTable)) {
                if (!$srcIsActive) {
                    $existing['create_sql'] = self::rewriteCreateSqlPrefix(
                        $src['create_sql'],
                        $sourceTable,
                        $tierTable
                    );
                }
                if ($existing['columns'] === []) {
                    $existing['columns'] = $src['columns'];
                }
                if ($existing['indexes'] === []) {
                    $existing['indexes'] = $clonedIndexes;
                }
            }

            return $existing;
        }
        $createSql = $srcIsActive
            ? sprintf('CREATE TABLE IF NOT EXISTS `%s` LIKE `%s`;', $tierTable, $sourceTable)
            : self::rewriteCreateSqlPrefix($src['create_sql'], $sourceTable, $tierTable);

        return [
            'table_name' => $tierTable,
            'create_sql' => $createSql,
            'columns'    => $src['columns'],
            'indexes'    => $clonedIndexes,
        ];
    }

    private static function rewriteCreateSqlPrefix(
        string $createSql,
        string $sourceTable,
        string $tierTable,
    ): string {
        $rewritten = str_replace('`' . $sourceTable . '`', '`' . $tierTable . '`', $createSql);
        $srcParsed = TierRegistry::parseTableName($sourceTable);
        $dstParsed = TierRegistry::parseTableName($tierTable);
        $srcSep = strpos($sourceTable, '_');
        $dstSep = strpos($tierTable, '_');
        $srcPrefix = $srcParsed['prefix'] ?? ($srcSep !== false ? substr($sourceTable, 0, $srcSep + 1) : '');
        $dstPrefix = $dstParsed['prefix'] ?? ($dstSep !== false ? substr($tierTable, 0, $dstSep + 1) : '');
        if ($srcPrefix === '' || $dstPrefix === '') {
            return $rewritten;
        }
        $rewritten = str_replace(
            [self::FK_CONSTRAINT_PREFIX . $srcPrefix, 'REFERENCES `' . $srcPrefix],
            [self::FK_CONSTRAINT_PREFIX . $dstPrefix, 'REFERENCES `' . $dstPrefix],
            $rewritten
        );

        return (string) preg_replace(
            '/CONSTRAINT\s+`fk_(?!' . preg_quote($dstPrefix, '/') . ')(\w+)`/i',
            self::FK_CONSTRAINT_PREFIX . $dstPrefix . '$1`',
            $rewritten
        );
    }

    private static function usesCreateTableLike(string $createSql, string $sourceTable): bool
    {
        return preg_match('/\bLIKE\s+`?' . preg_quote($sourceTable, '/') . '`?/i', $createSql) === 1;
    }

    /**
     * @param array<string, ParsedTable> $tables
     * @return array<string, bool>
     */
    private static function detectSharedMultiTierSuffixes(
        array $tables,
        string $prefixRegex,
        int $registeredTierCount = 3,
    ): array {
        $sharedSet = array_fill_keys(self::SHARED_MULTI_TIER_SUFFIXES, true);
        $threshold = min(3, max(2, $registeredTierCount));
        $coreCounts = [];
        foreach (array_keys($tables) as $tableName) {
            if (preg_match($prefixRegex, $tableName, $m) === 1) {
                $coreCounts[$m[2]][$m[1]] = true;
            }
        }
        foreach ($coreCounts as $suffix => $seenPrefixes) {
            if (count($seenPrefixes) >= $threshold) {
                $sharedSet[$suffix] = true;
            }
        }

        return $sharedSet;
    }
}
