<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Shared PDO schema inspector, whitelisted upsert helper, and catalog/customer lookup helper
 * for CMS <-> Workspace Inquiries, Reviews, and Carts synchronization repositories.
 */
final class SqlCmsSalesSyncSchemaInspector
{
    private readonly SqlCmsCustomerSyncHelper $customerHelper;
    
    /** @return list<string> */
    private static function allowedTables(): array
    {
        $s = AppTier::cms();
        $c = AppTier::workspace();
        $p = AppTier::panel();

        return [
            $s->moduleTable('product_chats'), $s->moduleTable('product_chat_messages'),
            $s->moduleTable('cart'), $s->moduleTable('cart_items'),
            $s->moduleTable('reviews'), $s->moduleTable('orders'),
            $s->moduleTable('products'), $s->moduleTable('product_variants'),
            $s->moduleTable('services'), $s->usersTable(),
            $s->moduleTable('contacts'), $s->moduleTable('companies'),
            $c->moduleTable('inquiries'), $c->moduleTable('inquiry_messages'),
            $c->moduleTable('carts'), $c->moduleSubTable('carts_line_items'),
            $c->moduleTable('reviews'), $c->moduleTable('orders'),
            $c->moduleTable('products'), $c->moduleTable('services'),
            $c->coreTable('currencies'), $p->coreTable('currencies'),
            $p->coreTable('sync_identity_map'),
        ];
    }

    public function __construct(
        private readonly PDO $pdo,
        ?SqlCmsCustomerSyncHelper $customerHelper = null,
    ) {
                $this->customerHelper = $customerHelper ?? new SqlCmsCustomerSyncHelper($pdo, null);
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function isSqlite(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    public function assertAllowedTable(string $table): void
    {
        if (!in_array($table, self::allowedTables(), true)) {
            throw new InvalidArgumentException(sprintf('Table "%s" is not allowed in CMS sales sync.', $table));
        }
    }

    public function tableExists(string $table): bool
    {
        $this->assertAllowedTable($table);

        return SqlTableSchemaHelper::tableExists($this->pdo, $table);
    }

    /** @return list<string> */
    public function getColumns(string $table): array
    {
        $this->assertAllowedTable($table);
        if (!$this->tableExists($table)) {
            return [];
        }

        return array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
    }

    public function hasColumn(string $table, string $column): bool
    {
        return in_array($column, $this->getColumns($table), true);
    }

    /**
     * Inserts or updates a row in an allowlisted table filtering strictly to existing columns.
     *
     * @param array<string, mixed> $data
     */
    public function upsertRow(string $table, array $data, ?int $existingId = null): int
    {
        $this->assertAllowedTable($table);
        $available = array_flip($this->getColumns($table));
        $filtered = array_intersect_key($data, $available);
        unset($filtered['id']);
        if ($filtered === []) {
            return 0;
        }

        if ($existingId !== null && $existingId > 0) {
            return $this->updateFilteredRow($table, $filtered, $existingId);
        }

        return $this->insertFilteredRow($table, $filtered);
    }

    public function resolveCrmProductId(?int $shopProductId): ?int
    {
        return $this->resolveMappedOrSkuTargetId(
            'cms', 'cms_products', $shopProductId, 'workspace', 'products',
            AppTier::cms()->moduleTable('products'), AppTier::workspace()->moduleTable('products')
        );
    }

    public function resolveCrmServiceId(?int $shopServiceId): ?int
    {
        return $this->resolveMappedOrSkuTargetId(
            'cms', 'cms_services', $shopServiceId, 'workspace', 'services',
            AppTier::cms()->moduleTable('services'), AppTier::workspace()->moduleTable('services')
        );
    }

    public function resolveCrmOrderId(?int $shopOrderId): ?int
    {
        if ($shopOrderId === null || $shopOrderId <= 0) {
            return null;
        }
        $mapped = (new SqlSyncIdentityMapRepository($this->pdo))
            ->resolveTargetId('cms', 'cms_orders', $shopOrderId, 'workspace', 'orders');
        if ($mapped !== null) {
            return $mapped;
        }

        return $this->resolveTargetIdBySharedColumn(
            AppTier::cms()->moduleTable('orders'),
            AppTier::workspace()->moduleTable('orders'),
            'order_number',
            $shopOrderId
        );
    }

    public function resolveShopProductId(?int $crmProductId): ?int
    {
        return $this->resolveMappedOrSkuTargetId(
            'workspace', 'products', $crmProductId, 'cms', 'cms_products',
            AppTier::workspace()->moduleTable('products'), AppTier::cms()->moduleTable('products')
        );
    }

    public function resolveShopServiceId(?int $crmServiceId): ?int
    {
        return $this->resolveMappedOrSkuTargetId(
            'workspace', 'services', $crmServiceId, 'cms', 'cms_services',
            AppTier::workspace()->moduleTable('services'), AppTier::cms()->moduleTable('services')
        );
    }

    private function resolveMappedOrSkuTargetId(
        string $srcTier, string $srcMod, ?int $srcId, string $dstTier, string $dstMod, string $srcTbl, string $dstTbl,
    ): ?int {
        if ($srcId === null || $srcId <= 0) {
            return null;
        }
        $mapped = (new SqlSyncIdentityMapRepository($this->pdo))
            ->resolveTargetId($srcTier, $srcMod, $srcId, $dstTier, $dstMod);
        if ($mapped !== null) {
            return $mapped;
        }

        return $this->resolveTargetIdBySharedColumn($srcTbl, $dstTbl, 'sku', $srcId);
    }

    private function resolveTargetIdBySharedColumn(
        string $srcTbl, string $dstTbl, string $col, int $srcId,
    ): ?int {
        if (
            !$this->tableExists($srcTbl) || !$this->tableExists($dstTbl)
            || !$this->hasColumn($srcTbl, $col) || !$this->hasColumn($dstTbl, $col)
        ) {
            return null;
        }
        $sStmt = $this->pdo->prepare("SELECT `{$col}` FROM `{$srcTbl}` WHERE `id` = :id LIMIT 1");
        $sStmt->execute([':id' => $srcId]);
        $keyVal = trim((string) ($sStmt->fetchColumn() ?: ''));
        if ($keyVal === '') {
            return null;
        }
        $dStmt = $this->pdo->prepare("SELECT `id` FROM `{$dstTbl}` WHERE `{$col}` = :val LIMIT 1");
        $dStmt->execute([':val' => $keyVal]);
        $found = $dStmt->fetchColumn();

        return ($found !== false && (int) $found > 0) ? (int) $found : null;
    }

    /** @return array<string, mixed>|null */
    public function findShopUserSummary(int $userId): ?array
    {
        $shopPrefix = AppTier::cms()->prefix();
        if ($userId <= 0 || !$this->tableExists(AppTier::cms()->moduleTable('users'))) {
            return null;
        }
        $wanted = ['id', 'email', 'first_name', 'last_name', 'phone', 'company_name', 'vat_id', 'status'];
        $cols = array_values(array_intersect($wanted, $this->getColumns(AppTier::cms()->moduleTable('users'))));
        if ($cols === []) {
            return null;
        }
        $sqlCols = implode(', ', array_map(static fn(string $c): string => '`' . $c . '`', $cols));
        $stmt = $this->pdo->prepare("SELECT {$sqlCols} FROM `{$shopPrefix}mod_users_records` "
            . "WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findShopCompanySummary(int $companyId): ?array
    {
        $shopPrefix = AppTier::cms()->prefix();
        if ($companyId <= 0 || !$this->tableExists(AppTier::cms()->moduleTable('companies'))) {
            return null;
        }
        $wanted = ['id', 'company_name', 'vat_id', 'email', 'phone'];
        $cols = array_values(array_intersect($wanted, $this->getColumns(AppTier::cms()->moduleTable('companies'))));
        if ($cols === []) {
            return null;
        }
        $sqlCols = implode(', ', array_map(static fn(string $c): string => '`' . $c . '`', $cols));
        $stmt = $this->pdo->prepare(
            "SELECT {$sqlCols} FROM `{$shopPrefix}mod_companies_records` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function enqueueRetryJob(
        string $sourceTier,
        string $targetTier,
        string $moduleName,
        int $sourceRecordId,
        string $operation,
        string $errorMessage,
    ): void {
        $this->customerHelper->enqueueRetryJob(
            $sourceTier,
            $targetTier,
            $moduleName,
            $sourceRecordId,
            $operation,
            $errorMessage
        );
    }

    /** @param array<string, mixed> $filtered */
    private function updateFilteredRow(string $table, array $filtered, int $existingId): int
    {
        $sets = [];
        $params = [':_id' => $existingId];
        $idx = 0;
        foreach ($filtered as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col, 'column');
            $ph = ':p' . $idx++;
            $sets[] = '`' . $col . '` = ' . $ph;
            $params[$ph] = $val;
        }
        $sql = 'UPDATE `' . $table . '` SET ' . implode(', ', $sets) . ' WHERE `id` = :_id';
        $this->pdo->prepare($sql)->execute($params);

        return $existingId;
    }

    /** @param array<string, mixed> $filtered */
    private function insertFilteredRow(string $table, array $filtered): int
    {
        $cols = [];
        $phs = [];
        $params = [];
        $idx = 0;
        foreach ($filtered as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col, 'column');
            $cols[] = '`' . $col . '`';
            $ph = ':p' . $idx++;
            $phs[] = $ph;
            $params[$ph] = $val;
        }
        $sql = 'INSERT INTO `' . $table . '` (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $phs) . ')';
        $targetPdo = $this->pdo;
        $targetPdo->prepare($sql)->execute($params);

        return (int) $targetPdo->lastInsertId();
    }
}
