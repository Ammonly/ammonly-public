<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\NestedSetTreeService;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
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
    /** @var array<string, bool> */
    private array $tableCache = [];

    /** @var array<string, list<string>> */
    private array $columnCache = [];

    /** @var array<string, PDOStatement> */
    private array $stmtCache = [];

    
    /** @return list<string> */
    private static function allowedTables(): array
    {
        [$p, $c, $s] = [AppTier::panel(), AppTier::workspace(), AppTier::cms()];

        return [
            $p->coreTable('sync_identity_map'), $p->moduleTable('sync_monitor'),
            $c->moduleTable('sync_monitor'), $s->moduleTable('sync_monitor'),
            $s->coreTable('view_template_records'),
            $p->moduleTable('workflows'), $c->moduleTable('workflows'),
            $p->moduleTable('workflow_runs'), $c->moduleTable('workflow_runs'),
            $c->moduleTable('companies'), $s->moduleTable('companies'),
            $c->moduleTable('contacts'), $s->moduleTable('contacts'),
            $c->moduleTable('contracts'), $c->moduleTable('sold_items'),
            $c->moduleTable('tickets'), $s->moduleTable('tickets'),
            $c->moduleTable('comments'),
            $c->moduleTable('suppliers'), $s->moduleTable('suppliers'),
            $c->moduleTable('categories'), $s->moduleTable('categories'),
            $c->moduleTable('products'), $s->moduleTable('products'),
            $c->moduleTable('services'), $s->moduleTable('services'),
            $c->moduleTable('warehouses'), $c->moduleTable('warehouse_stock'),
            $c->moduleTable('orders'), $s->moduleTable('orders'),
            $s->moduleTable('order_items'), $c->moduleSubTable('orders_line_items'),
            $c->moduleTable('product_variants'), $s->moduleTable('product_variants'),
            $c->moduleTable('product_attributes'), $s->moduleTable('product_attributes'),
            $c->moduleTable('knowledge_base'), $s->moduleTable('kb_articles'),
            $c->moduleTable('quotes'), $c->moduleSubTable('quotes_line_items'),
            $s->moduleTable('quotes'), $s->moduleTable('contracts'),
            $c->moduleTable('projects'), $s->moduleTable('projects'),
            $s->moduleTable('sold_items'),
            $c->moduleTable('digitals'), $s->moduleTable('digital_deliveries'),
            $c->moduleTable('calendar'), $s->moduleTable('calendar_appointments'),
            $s->moduleTable('complaints'), $s->moduleTable('complaint_comments'),
            $s->moduleTable('stock_alerts'),
        ];
    }

    public function __construct(
        private readonly PDO $pdo
    ) {
            }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function getPdoForTable(string $table): PDO
    {
        return $this->pdo;
    }

    public function assertAllowedTable(string $table): void
    {
        if (!in_array($table, self::allowedTables(), true)) {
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
        foreach ([$this->pdo] as $conn) {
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

        return $this->tableCache[$table] = SqlTableSchemaHelper::tableExists($this->pdo, $table);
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

        return $this->columnCache[$table] = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
    }

    public function prepareCached(string $sql): PDOStatement
    {
        $targetPdo = $this->pdo;
        $key = spl_object_id($targetPdo) . ':' . $sql;

        return $this->stmtCache[$key] ??= $targetPdo->prepare($sql);
    }

    public function resolveDefaultCategoryTemplateId(): ?int
    {
        $shopPrefix = AppTier::cms()->prefix();
        if (!$this->tableExists(AppTier::cms()->coreTable('view_template_records'))) {
            return null;
        }

        try {
            $stmt = $this->prepareCached(
                "SELECT `id` FROM `{$shopPrefix}core_view_template_records` "
                . 'WHERE (`code` = :code OR `view_type` IN (:vt1, :vt2)) '
                . 'AND `is_default` = 1 AND `special_access` = 1 '
                . 'ORDER BY CASE WHEN `code` = :code2 THEN 0 ELSE 1 END, `id` ASC LIMIT 1'
            );
            $stmt->execute([
                ':code'  => 'universal_category_catalog',
                ':vt1'   => 'cms_category',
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
        (new NestedSetTreeService($this->pdo))->rebuildTree(AppTier::cms()->moduleTable('categories'));
    }
}
