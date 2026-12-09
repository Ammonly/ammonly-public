<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Shared PDO schema inspector, whitelisted upsert helper, and Shop catalog/customer lookup helper
 * for Shop <-> CRM Inquiries and Carts synchronization repositories.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final class SqlShopSalesSyncSchemaInspector
{
    /** @var array<string, bool> */
    private array $tableCache = [];

    /** @var array<string, list<string>> */
    private array $columnCache = [];

    private readonly SqlShopCustomerSyncHelper $customerHelper;
    private readonly PanelShopTierConnectionPool $pool;

    /** @return list<string> */
    private static function allowedTables(): array
    {
        $s = AppTier::shop();
        $c = AppTier::crm();
        $p = AppTier::panel();

        return [
            $s->moduleTable('product_chats'), $s->moduleTable('product_chat_messages'),
            $s->moduleTable('cart'), $s->moduleTable('cart_items'),
            $s->moduleTable('reviews'), $s->moduleTable('orders'),
            $s->moduleTable('products'), $s->moduleTable('product_variants'),
            $s->moduleTable('services'), $s->usersTable(),
            $s->moduleTable('contacts'), $s->moduleTable('companies'),
            $c->moduleTable('inquiries'), $c->moduleTable('inquiry_messages'),
            $c->moduleTable('carts'), $c->moduleSubTable('carts_inventory'),
            $c->moduleTable('reviews'), $c->moduleTable('orders'),
            $c->moduleTable('products'), $c->coreTable('currencies'), $p->coreTable('currencies'),
        ];
    }

    public function __construct(
        private readonly PDO $pdo,
        ?SqlShopCustomerSyncHelper $customerHelper = null,
        ?PanelShopTierConnectionPool $pool = null,
    ) {
        $this->pool = $pool ?? PanelShopTierConnectionPool::fromEnvironment($pdo);
        $this->customerHelper = $customerHelper ?? new SqlShopCustomerSyncHelper($pdo, null, $this->pool);
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function getPool(): PanelShopTierConnectionPool
    {
        return $this->pool;
    }

    public function pdoForTable(string $table): PDO
    {
        return $this->pool->pdoForTable($table);
    }

    public function isSqlite(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    public function assertAllowedTable(string $table): void
    {
        if (!in_array($table, self::allowedTables(), true)) {
            throw new InvalidArgumentException(sprintf('Table "%s" is not allowed in Shop sales sync.', $table));
        }
    }

    public function tableExists(string $table): bool
    {
        $this->assertAllowedTable($table);
        if (isset($this->tableCache[$table])) {
            return $this->tableCache[$table];
        }

        $targetPdo = $this->pool->pdoForTable($table);
        $isSqlite = (string) $targetPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1"
            : 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1';
        $stmt = $targetPdo->prepare($sql);
        $stmt->execute([':t' => $table]);

        return $this->tableCache[$table] = ($stmt->fetchColumn() !== false);
    }

    /** @return list<string> */
    public function getColumns(string $table): array
    {
        $this->assertAllowedTable($table);
        if (isset($this->columnCache[$table])) {
            return $this->columnCache[$table];
        }
        if (!$this->tableExists($table)) {
            return $this->columnCache[$table] = [];
        }

        $targetPdo = $this->pool->pdoForTable($table);
        $cols = (string) $targetPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? $this->fetchSqliteColumns($table, $targetPdo)
            : $this->fetchMysqlColumns($table, $targetPdo);

        return $this->columnCache[$table] = $cols;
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
        return $this->lookupShopIdColumn(
            AppTier::shop()->moduleTable('products'),
            'crm_product_id',
            'id',
            $shopProductId
        );
    }

    public function resolveCrmServiceId(?int $shopServiceId): ?int
    {
        return $this->lookupShopIdColumn(
            AppTier::shop()->moduleTable('services'),
            'crm_service_id',
            'id',
            $shopServiceId
        );
    }

    public function resolveCrmOrderId(?int $shopOrderId): ?int
    {
        return $this->lookupShopIdColumn(
            AppTier::shop()->moduleTable('orders'),
            'crm_order_id',
            'id',
            $shopOrderId
        );
    }

    public function resolveShopProductId(?int $crmProductId): ?int
    {
        return $this->lookupShopIdColumn(
            AppTier::shop()->moduleTable('products'),
            'id',
            'crm_product_id',
            $crmProductId
        );
    }

    public function resolveShopServiceId(?int $crmServiceId): ?int
    {
        return $this->lookupShopIdColumn(
            AppTier::shop()->moduleTable('services'),
            'id',
            'crm_service_id',
            $crmServiceId
        );
    }

    private function lookupShopIdColumn(string $table, string $selectCol, string $whereCol, ?int $value): ?int
    {
        if (
            $value === null
            || $value <= 0
            || !$this->tableExists($table)
            || !$this->hasColumn($table, $selectCol)
            || !$this->hasColumn($table, $whereCol)
        ) {
            return null;
        }
        SqlIdentifierValidator::assertIdentifier($selectCol, 'column');
        SqlIdentifierValidator::assertIdentifier($whereCol, 'column');
        $stmt = $this->pool->shop()->prepare(
            "SELECT `{$selectCol}` FROM `{$table}` WHERE `{$whereCol}` = :val LIMIT 1"
        );
        $stmt->execute([':val' => $value]);
        $found = $stmt->fetchColumn();

        return ($found !== false && (int) $found > 0) ? (int) $found : null;
    }

    /** @return array<string, mixed>|null */
    public function findShopUserSummary(int $userId): ?array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($userId <= 0 || !$this->tableExists(AppTier::shop()->moduleTable('users'))) {
            return null;
        }
        $wanted = ['id', 'email', 'first_name', 'last_name', 'phone', 'company_name', 'vat_id', 'status'];
        $cols = array_values(array_intersect($wanted, $this->getColumns(AppTier::shop()->moduleTable('users'))));
        if ($cols === []) {
            return null;
        }
        $sqlCols = implode(', ', array_map(static fn(string $c): string => '`' . $c . '`', $cols));
        $stmt = $this->pool->shop()->prepare("SELECT {$sqlCols} FROM `{$shopPrefix}mod_users_records` "
            . "WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findShopCompanySummary(int $companyId): ?array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($companyId <= 0 || !$this->tableExists(AppTier::shop()->moduleTable('companies'))) {
            return null;
        }
        $wanted = ['id', 'crm_company_id', 'company_name', 'vat_id', 'email', 'phone'];
        $cols = array_values(array_intersect($wanted, $this->getColumns(AppTier::shop()->moduleTable('companies'))));
        if ($cols === []) {
            return null;
        }
        $sqlCols = implode(', ', array_map(static fn(string $c): string => '`' . $c . '`', $cols));
        $stmt = $this->pool->shop()->prepare(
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

    /** @return list<string> */
    private function fetchSqliteColumns(string $table, PDO $targetPdo): array
    {
        SqlIdentifierValidator::assertIdentifier($table, 'table');
        $stmt = $targetPdo->query('PRAGMA table_info(`' . $table . '`)');
        if ($stmt === false) {
            return [];
        }
        $cols = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = (string) ($row['name'] ?? '');
            if ($name !== '' && SqlIdentifierValidator::isValid($name)) {
                $cols[] = $name;
            }
        }

        return $cols;
    }

    /** @return list<string> */
    private function fetchMysqlColumns(string $table, PDO $targetPdo): array
    {
        SqlIdentifierValidator::assertIdentifier($table, 'table');
        $stmt = $targetPdo->query('SHOW COLUMNS FROM `' . $table . '`');
        if ($stmt === false) {
            return [];
        }
        $cols = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = (string) ($row['Field'] ?? '');
            if ($name !== '' && SqlIdentifierValidator::isValid($name)) {
                $cols[] = $name;
            }
        }

        return $cols;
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
        $this->pool->pdoForTable($table)->prepare($sql)->execute($params);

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
        $targetPdo = $this->pool->pdoForTable($table);
        $targetPdo->prepare($sql)->execute($params);

        return (int) $targetPdo->lastInsertId();
    }
}
