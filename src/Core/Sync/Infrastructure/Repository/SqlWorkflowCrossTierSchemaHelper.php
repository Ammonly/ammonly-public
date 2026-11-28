<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\NestedSetTreeService;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOStatement;

/**
 * Cached schema, prepared statement, and whitelist guard helper for cross-tier workflow SQL persistence.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final class SqlWorkflowCrossTierSchemaHelper
{
    private const array ALLOWED_TABLES = [
        'p_core_sync_identity_map',
        'p_mod_sync_monitor_records',
        's_core_view_template_records',
        'p_mod_workflows_records',
        'c_mod_workflows_records',
        'p_mod_workflow_runs_records',
        'c_mod_workflow_runs_records',
        'c_mod_companies_records',
        'h_mod_companies_records',
        'c_mod_contacts_records',
        'h_mod_contacts_records',
        'c_mod_contracts_records',
        'h_mod_contracts_records',
        'c_mod_sold_items_records',
        'h_mod_sold_items_records',
        'c_mod_tickets_records',
        'h_mod_tickets_records',
        'c_mod_comments_records',
        'h_mod_comments_records',
        'c_mod_suppliers_records',
        's_mod_suppliers_records',
        'c_mod_categories_records',
        's_mod_categories_records',
        'c_mod_products_records',
        's_mod_products_records',
        'c_mod_services_records',
        's_mod_services_records',
        'c_mod_orders_records',
        's_mod_orders_records',
        's_mod_order_items_records',
        'c_mod_orders_inventory',
        'c_mod_product_variants_records',
        's_mod_product_variants_records',
        'c_mod_product_attributes_records',
        's_mod_product_attributes_records',
        'c_mod_knowledge_base_records',
        's_mod_kb_articles_records',
        'c_mod_quotes_records',
        'c_mod_quotes_inventory',
        's_mod_quotes_records',
        's_mod_contracts_records',
        'c_mod_projects_records',
        's_mod_projects_records',
        's_mod_sold_items_records',
        'c_mod_digitals_records',
        's_mod_digital_deliveries_records',
        'c_mod_calendar_records',
        's_mod_calendar_appointments_records',
        's_mod_complaints_records',
        's_mod_complaint_comments_records',
        's_mod_stock_alerts_records',
    ];

    /** @var array<string, bool> */
    private array $tableCache = [];

    /** @var array<string, list<string>> */
    private array $columnCache = [];

    /** @var array<string, PDOStatement> */
    private array $stmtCache = [];

    private readonly PanelShopTierConnectionPool $pool;

    public function __construct(
        private readonly PDO $pdo,
        ?PanelShopTierConnectionPool $pool = null
    ) {
        $this->pool = $pool ?? PanelShopTierConnectionPool::fromEnvironment($pdo);
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function getPdoForTable(string $table): PDO
    {
        return $this->pool->pdoForTable($table);
    }

    public function assertAllowedTable(string $table): void
    {
        if (!in_array($table, self::ALLOWED_TABLES, true)) {
            throw new InvalidArgumentException(sprintf('Table "%s" is not whitelisted for cross-tier sync.', $table));
        }
    }

    public function assertValidIdentifier(string $identifier): void
    {
        if (preg_match('/^[a-zA-Z_]\w*$/', $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid SQL column identifier: "%s".', $identifier));
        }
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runInTransaction(callable $callback): mixed
    {
        $startedConns = [];
        foreach ($this->pool->uniqueConnections() as $conn) {
            if (!$conn->inTransaction()) {
                $conn->beginTransaction();
                $startedConns[] = $conn;
            }
        }
        try {
            $result = $callback();
            foreach ($startedConns as $conn) {
                if ($conn->inTransaction()) {
                    $conn->commit();
                }
            }
            return $result;
        } catch (Exception $e) {
            foreach ($startedConns as $conn) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
            }
            throw $e;
        }
    }

    public function tableExists(string $table): bool
    {
        $this->assertAllowedTable($table);
        if (array_key_exists($table, $this->tableCache)) {
            return $this->tableCache[$table];
        }

        $targetPdo = $this->pool->pdoForTable($table);
        $driver = (string) $targetPdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1"
            : 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1';
        $stmt = $targetPdo->prepare($sql);
        $stmt->execute([':t' => $table]);

        return $this->tableCache[$table] = ($stmt->fetchColumn() !== false);
    }

    /**
     * @return list<string>
     */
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
        $isSqlite = (string) $targetPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite ? "PRAGMA table_info(`{$table}`)" : "SHOW COLUMNS FROM `{$table}`";
        $colKey = $isSqlite ? 'name' : 'Field';
        $stmt = $targetPdo->query($sql);
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return $this->columnCache[$table] = array_values(
            array_map(static fn(array $r): string => (string) $r[$colKey], $rows)
        );
    }

    public function prepareCached(string $sql): PDOStatement
    {
        $targetPdo = $this->pool->pdoForSql($sql);
        $key = spl_object_id($targetPdo) . ':' . $sql;

        return $this->stmtCache[$key] ??= $targetPdo->prepare($sql);
    }

    public function resolveDefaultCategoryTemplateId(): ?int
    {
        if (!$this->tableExists('s_core_view_template_records')) {
            return null;
        }

        try {
            $stmt = $this->prepareCached(
                'SELECT `id` FROM `s_core_view_template_records` '
                . 'WHERE (`code` = :code OR `view_type` IN (:vt1, :vt2)) '
                . 'AND `is_default` = 1 AND `special_access` = 1 '
                . 'ORDER BY CASE WHEN `code` = :code2 THEN 0 ELSE 1 END, `id` ASC LIMIT 1'
            );
            $stmt->execute([
                ':code'  => 'universal_category_catalog',
                ':vt1'   => 'shop_category',
                ':vt2'   => 'category_blog',
                ':code2' => 'universal_category_catalog',
            ]);
            $id = $stmt->fetchColumn();

            return ($id !== false && (int) $id > 0) ? (int) $id : null;
        } catch (Exception $e) {
            error_log('[SqlWorkflowCrossTierSchemaHelper] Template lookup fallback: ' . $e->getMessage());

            return null;
        }
    }

    public function rebuildCategoryNestedSet(): void
    {
        (new NestedSetTreeService($this->pool->shop()))->rebuildTree('s_mod_categories_records');
    }
}
