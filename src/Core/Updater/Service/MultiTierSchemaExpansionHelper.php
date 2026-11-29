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
    private const array SHARED_MULTI_TIER_SUFFIXES = [
        'core_module_records', 'core_section_records', 'core_field_records', 'core_filter_records',
        'core_prefix_records', 'core_prefix_series_counters', 'core_relation_grid_records',
        'core_relation_record_widget_records', 'core_relation_1m_records', 'core_relation_mm_records',
        'core_menu_records', 'core_tiers', 'core_settings_records', 'core_picklist_records',
        'core_picklist_value_records', 'core_tag_records', 'core_tag_value_records', 'core_uitype_records',
        'core_widget_records', 'core_record_widget_records', 'core_record_view_records', 'core_action_records',
        'mod_access_records', 'core_access_modules', 'core_access_rules', 'mod_cron_records',
        'mod_integrations_records', 'mod_mail_template_records', 'core_view_template_records',
        'core_language_records', 'core_language_associations', 'core_system_requirements', 'core_system_version',
        'core_system_patches', 'core_api_methods', 'core_tier_api_methods', 'core_layout_records',
        'core_layout_assignments', 'core_data_mapping_records', 'mod_currencies_records', 'mod_discounts_records',
        'mod_tax_rates_records', 'mod_tax_groups_records', 'mod_tax_group_items', 'mod_tax_rules_records',
        'mod_pdf_template_records', 'mod_workflows_records', 'mod_checklist_records', 'rel_checklist_records',
        'core_inventory_field_records', 'core_record_shared_emails', 'core_sharing_field_policies',
        'core_external_id_map',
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
        $allTierPrefixes = TierRegistry::prefixes($projectRoot);
        $targetPrefixes = $activePrefixes !== [] ? $activePrefixes : $allTierPrefixes;
        $allowedSet = array_fill_keys($targetPrefixes, true);
        $prefixGroup = implode('|', array_map(static fn(string $p): string => preg_quote($p, '/'), $allTierPrefixes));
        $prefixRegex = '/^(' . $prefixGroup . ')(.+)$/';
        $sharedSet = self::detectSharedMultiTierSuffixes($tables, $prefixRegex);

        foreach (array_keys($tables) as $tableName) {
            if (!preg_match($prefixRegex, $tableName, $m) || !isset($sharedSet[$m[2]])) {
                continue;
            }
            $src = $tables[$tableName];
            $srcIsActive = isset($allowedSet[$m[1]]);
            foreach ($targetPrefixes as $prefix) {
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
        if ($existing !== null) {
            if (!$srcIsActive && self::usesCreateTableLike($existing['create_sql'], $sourceTable)) {
                $existing['create_sql'] = str_replace(
                    '`' . $sourceTable . '`',
                    '`' . $tierTable . '`',
                    $src['create_sql']
                );
            }

            return $existing;
        }
        $clonedIndexes = [];
        foreach ($src['indexes'] as $idxName => $idxData) {
            $idxData['add_sql'] = str_replace('`' . $sourceTable . '`', '`' . $tierTable . '`', $idxData['add_sql']);
            $clonedIndexes[$idxName] = $idxData;
        }
        $createSql = $srcIsActive
            ? sprintf('CREATE TABLE IF NOT EXISTS `%s` LIKE `%s`;', $tierTable, $sourceTable)
            : str_replace('`' . $sourceTable . '`', '`' . $tierTable . '`', $src['create_sql']);

        return [
            'table_name' => $tierTable,
            'create_sql' => $createSql,
            'columns'    => $src['columns'],
            'indexes'    => $clonedIndexes,
        ];
    }

    private static function usesCreateTableLike(string $createSql, string $sourceTable): bool
    {
        return preg_match('/\bLIKE\s+`?' . preg_quote($sourceTable, '/') . '`?/i', $createSql) === 1;
    }

    /**
     * @param array<string, ParsedTable> $tables
     * @return array<string, bool>
     */
    private static function detectSharedMultiTierSuffixes(array $tables, string $prefixRegex): array
    {
        $sharedSet = array_fill_keys(self::SHARED_MULTI_TIER_SUFFIXES, true);
        $coreCounts = [];
        foreach (array_keys($tables) as $tableName) {
            if (preg_match($prefixRegex, $tableName, $m) === 1) {
                $coreCounts[$m[2]][$m[1]] = true;
            }
        }
        foreach ($coreCounts as $suffix => $seenPrefixes) {
            if (count($seenPrefixes) >= 4) {
                $sharedSet[$suffix] = true;
            }
        }

        return $sharedSet;
    }
}
