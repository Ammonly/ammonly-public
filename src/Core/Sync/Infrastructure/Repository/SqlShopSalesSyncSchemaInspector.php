<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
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
    private const array ALLOWED_TABLES = [
        's_mod_product_chats_records',
        's_mod_product_chat_messages_records',
        's_mod_cart_records',
        's_mod_cart_items_records',
        's_mod_products_records',
        's_mod_product_variants_records',
        's_mod_services_records',
        's_mod_users_records',
        's_mod_contacts_records',
        's_mod_companies_records',
        'c_mod_inquiries_records',
        'c_mod_inquiry_messages_records',
        'c_mod_carts_records',
        'c_mod_carts_inventory',
        'c_mod_products_records',
        'c_core_currencies',
        'p_core_currencies',
    ];

    /** @var array<string, bool> */
    private array $tableCache = [];

    /** @var array<string, list<string>> */
    private array $columnCache = [];

    private readonly SqlShopCustomerSyncHelper $customerHelper;
    private readonly PanelShopTierConnectionPool $pool;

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
        if (!in_array($table, self::ALLOWED_TABLES, true)) {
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
        if ($shopProductId === null || $shopProductId <= 0 || !$this->tableExists('s_mod_products_records')) {
            return null;
        }
        if (!$this->hasColumn('s_mod_products_records', 'crm_product_id')) {
            return null;
        }
        $stmt = $this->pool->shop()->prepare(
            'SELECT `crm_product_id` FROM `s_mod_products_records` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $shopProductId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && (int) $val > 0) ? (int) $val : null;
    }

    public function resolveCrmServiceId(?int $shopServiceId): ?int
    {
        if ($shopServiceId === null || $shopServiceId <= 0 || !$this->tableExists('s_mod_services_records')) {
            return null;
        }
        if (!$this->hasColumn('s_mod_services_records', 'crm_service_id')) {
            return null;
        }
        $stmt = $this->pool->shop()->prepare(
            'SELECT `crm_service_id` FROM `s_mod_services_records` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $shopServiceId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && (int) $val > 0) ? (int) $val : null;
    }

    /** @return array<string, mixed>|null */
    public function findShopUserSummary(int $userId): ?array
    {
        if ($userId <= 0 || !$this->tableExists('s_mod_users_records')) {
            return null;
        }
        $wanted = ['id', 'email', 'first_name', 'last_name', 'phone', 'company_name', 'vat_id', 'status'];
        $cols = array_values(array_intersect($wanted, $this->getColumns('s_mod_users_records')));
        if ($cols === []) {
            return null;
        }
        $sqlCols = implode(', ', array_map(static fn(string $c): string => '`' . $c . '`', $cols));
        $stmt = $this->pool->shop()->prepare("SELECT {$sqlCols} FROM `s_mod_users_records` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findShopCompanySummary(int $companyId): ?array
    {
        if ($companyId <= 0 || !$this->tableExists('s_mod_companies_records')) {
            return null;
        }
        $wanted = ['id', 'crm_company_id', 'company_name', 'vat_id', 'email', 'phone'];
        $cols = array_values(array_intersect($wanted, $this->getColumns('s_mod_companies_records')));
        if ($cols === []) {
            return null;
        }
        $sqlCols = implode(', ', array_map(static fn(string $c): string => '`' . $c . '`', $cols));
        $stmt = $this->pool->shop()->prepare(
            "SELECT {$sqlCols} FROM `s_mod_companies_records` WHERE `id` = :id LIMIT 1"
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
