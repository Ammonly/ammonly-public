<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\{TierCapability, TierDescriptor};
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
        'warehouses' => ['mod_warehouse_stock_records', 'logs_stock_ledger_records'],
        'goods_receipts' => ['mod_goods_receipts_line_items', 'rel_goods_receipts_contacts_records'],
        'goods_issues' => [
            'mod_goods_issues_line_items', 'mod_goods_issues_records_relations', 'rel_goods_issues_contacts_records',
        ],
        'internal_receipts' => ['mod_internal_receipts_line_items', 'rel_internal_receipts_contacts_records'],
        'internal_issues' => ['mod_internal_issues_line_items', 'rel_internal_issues_contacts_records'],
        'warehouse_returns' => [
            'mod_warehouse_returns_line_items', 'mod_warehouse_returns_records_relations',
            'rel_warehouse_returns_contacts_records',
        ],
        'warehouse_transfers_out' => ['mod_warehouse_transfers_out_line_items', 'rel_transfers_out_contacts_records'],
        'warehouse_transfers_in' => ['mod_warehouse_transfers_in_line_items', 'rel_transfers_in_contacts_records'],
        'purchase_orders' => [
            'mod_purchase_orders_line_items', 'mod_purchase_orders_records_relations',
            'rel_purchase_orders_contacts_records', 'rel_purchase_orders_payments_records',
        ],
    ];

    private const array CAPABILITY_SCOPED_MULTI_TIER_SUFFIXES = [
        TierCapability::ContentPublishing->value => [
            'mod_pages_records', 'core_redirect_records', 'core_content_versions', 'mod_categories_records',
            'mod_form_submissions_records', 'mod_form_submissions_records_co_owners',
            'mod_form_tokens', 'mod_form_stats_daily',
        ],
        TierCapability::CommerceStorefront->value => [
            'mod_categories_records', 'mod_suppliers_records', 'mod_products_records',
            'mod_product_attributes_records', 'mod_product_variants_records', 'mod_product_media_records',
            'mod_price_history_records', 'mod_product_translations_records', 'mod_product_price_tiers_records',
            'mod_stock_alerts_records', 'mod_search_documents', 'mod_search_synonyms_records',
            'mod_search_zero_results_records', 'mod_analytics_counters_records', 'mod_reviews_records',
            'mod_services_records', 'mod_service_translations_records', 'mod_shop_wishlist_records',
            'mod_cart_records', 'mod_cart_items_records', 'mod_saved_cart_items_records',
            'mod_ewallet_accounts_records', 'mod_ewallet_ledger_records', 'mod_gift_cards_records',
            'mod_payment_methods_records', 'mod_shipping_methods_records',
            'mod_orders_records', 'mod_order_items_records', 'mod_order_payment_transactions_records',
        ],
        TierCapability::B2bCommerce->value => [
            'mod_shared_carts_records', 'mod_b2b_cart_approvals_records', 'mod_b2b_contract_prices_records',
            'mod_companies_records', 'mod_companies_tags', 'mod_contacts_records', 'mod_contacts_tags',
            'mod_quotes_records',
        ],
        TierCapability::SelfServicePortal->value => [
            'mod_customer_addresses_records', 'mod_shopping_lists_records', 'mod_shopping_list_items_records',
            'mod_contracts_records', 'mod_sold_items_records', 'mod_projects_records',
            'mod_calendar_appointments_records', 'mod_kb_articles_records', 'mod_digital_deliveries_records',
            'mod_product_chats_records', 'mod_product_chat_messages_records', 'mod_public_product_faq_records',
            'mod_invoices_records', 'mod_orders_records', 'mod_order_items_records',
            'mod_order_payment_transactions_records', 'mod_returns_records', 'mod_return_items_records',
            'mod_complaints_records', 'mod_complaint_items_records', 'mod_complaint_comments_records',
            'mod_tickets_records', 'mod_ticket_comments_records', 'mod_tickets_tags',
        ],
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
            foreach (self::collectDescriptorSuffixes($desc, $projectRoot) as $sfx) {
                $map[$sfx][] = $desc->prefix;
            }
        }

        return $map;
    }

    /** @return list<string> */
    private static function collectDescriptorSuffixes(TierDescriptor $desc, string $projectRoot): array
    {
        $found = [];
        foreach (self::MODULE_SCOPED_MULTI_TIER_SUFFIXES as $modName => $suffixes) {
            if ($desc->allowsOperationalModule($modName)
                || TierRegistry::ownsTierModule($desc->name, $modName, $projectRoot)
            ) {
                array_push($found, ...$suffixes);
            }
        }
        foreach (self::CAPABILITY_SCOPED_MULTI_TIER_SUFFIXES as $capability => $suffixes) {
            if ($desc->hasCapability($capability)) {
                array_push($found, ...$suffixes);
            }
        }

        return array_values(array_unique($found));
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
