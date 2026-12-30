<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Infrastructure SQL probe repository for `CmsCatalogReplicationPostProcessor` delta & stock guards.
 */
final readonly class SqlCmsCatalogReplicationProbeRepository
{
    private const array CATALOG_MODULES = [
        'products', 'cms_products', 'services', 'cms_services',
        'categories', 'cms_categories', 'suppliers', 'cms_suppliers',
    ];

    public static function hasPendingCmsOrderOutbox(?PDO $pdo): bool
    {
        $outboxTable = AppTier::cms()->coreTable('sync_outbox');
        $cols = $pdo instanceof PDO ? SqlTableSchemaHelper::getTableColumns($pdo, $outboxTable) : [];
        if (!$pdo instanceof PDO || !isset($cols['module_name'], $cols['status'])) {
            return false;
        }
        $quoted = SqlIdentifierValidator::quote($outboxTable);
        $stmt = $pdo->query(
            "SELECT 1 FROM {$quoted} "
            . "WHERE `status` IN ('pending', 'claimed') "
            . "AND `module_name` IN ('cms_order', 'cms_orders', 'orders') LIMIT 1"
        );
        $found = $stmt !== false && $stmt->fetchColumn() !== false;
        if ($stmt !== false) {
            $stmt->closeCursor();
        }

        return $found;
    }

    public static function hasIndexedSearchDocuments(PDO $cmsPdo): bool
    {
        $table = AppTier::cms()->prefix() . 'mod_search_documents';
        if (!SqlTableSchemaHelper::tableExists($cmsPdo, $table)) {
            return true;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $cmsPdo->query("SELECT 1 FROM {$quoted} LIMIT 1");
        $hasRow = $stmt === false || $stmt->fetchColumn() !== false;
        if ($stmt !== false) {
            $stmt->closeCursor();
        }

        return $hasRow;
    }

    public static function isCmsCatalogUnseeded(PDO $pdo): bool
    {
        $wsProducts = AppTier::workspace()->moduleTable('products');
        $cmsProducts = AppTier::cms()->moduleTable('products');
        $tablesReady = SqlTableSchemaHelper::tableExists($pdo, $wsProducts)
            && SqlTableSchemaHelper::tableExists($pdo, $cmsProducts);
        if (!$tablesReady) {
            return false;
        }
        $qCms = SqlIdentifierValidator::quote($cmsProducts);
        $cmsStmt = $pdo->query("SELECT 1 FROM {$qCms} LIMIT 1");
        $cmsHasAny = $cmsStmt !== false && $cmsStmt->fetchColumn() !== false;
        if ($cmsStmt !== false) {
            $cmsStmt->closeCursor();
        }
        if ($cmsHasAny) {
            return false;
        }
        $qWs = SqlIdentifierValidator::quote($wsProducts);
        $wsCols = SqlTableSchemaHelper::getTableColumns($pdo, $wsProducts);
        $where = isset($wsCols['is_for_sale']) ? ' WHERE `is_for_sale` = 1' : '';
        $wsStmt = $pdo->query("SELECT 1 FROM {$qWs}{$where} LIMIT 1");
        $wsHasSale = $wsStmt !== false && $wsStmt->fetchColumn() !== false;
        if ($wsStmt !== false) {
            $wsStmt->closeCursor();
        }

        return $wsHasSale;
    }

    public static function hasRecentWorkspaceCatalogOutbox(PDO $pdo, int $windowSeconds = 180): bool
    {
        $outbox = AppTier::workspace()->coreTable('sync_outbox');
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $outbox);
        if (!isset($cols['module_name'], $cols['created_at'])) {
            return false;
        }
        $quoted = SqlIdentifierValidator::quote($outbox);
        $ph = implode(', ', array_fill(0, count(self::CATALOG_MODULES), '?'));
        $cutoff = gmdate('Y-m-d H:i:s', time() - max(30, $windowSeconds));
        $stmt = $pdo->prepare(
            "SELECT 1 FROM {$quoted} WHERE `module_name` IN ({$ph}) AND `created_at` >= ? LIMIT 1"
        );
        $stmt->execute([...self::CATALOG_MODULES, $cutoff]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }
}
