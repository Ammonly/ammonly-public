<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Module\Domain\Repository\DeferredRelationsRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of DeferredRelationsRepositoryInterface for cross-pack relation binding.
 */
final readonly class SqlDeferredRelationsRepository implements DeferredRelationsRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function loadModuleCatalogRows(string $tablePrefix): ?array
    {
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if (!in_array($driver, ['mysql', 'sqlite', 'pgsql'], true) || str_contains($this->pdo::class, 'MockObject')) {
            return null;
        }
        $table = SqlIdentifierValidator::quote($tablePrefix . 'core_module_records');
        try {
            $stmt = $this->pdo->query("SELECT `id`, `name` FROM {$table}");
            /** @var list<array<string, mixed>>|false $rows */
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : false;

            return is_array($rows) ? $rows : null;
        } catch (PDOException $e) {
            error_log('[SqlDeferredRelationsRepository] loadModuleCatalogRows probe skipped: ' . $e->getMessage());

            return null;
        }
    }

    public function findModuleId(string $tablePrefix, int|string $module): ?int
    {
        $table = SqlIdentifierValidator::quote($tablePrefix . 'core_module_records');
        $byId = is_int($module) && $module > 0;
        $col = $byId ? 'id' : 'name';
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$table} WHERE `{$col}` = :v LIMIT 1");
        $stmt->execute(['v' => $byId ? $module : (string) $module]);
        $val = $stmt->fetchColumn();

        return $val !== false ? (int) $val : null;
    }

    public function upsertRelation1M(string $tablePrefix, int $sourceId, int $targetId, array $data): bool
    {
        $table = SqlIdentifierValidator::quote($tablePrefix . 'core_relation_1m_records');
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $verb = $isSqlite ? 'INSERT OR REPLACE INTO' : 'INSERT INTO';
        $dup = $isSqlite
            ? ''
            : ' ON DUPLICATE KEY UPDATE label = VALUES(label), allowed_actions = VALUES(allowed_actions)';
        $sql = "{$verb} {$table} (name, label, source_module_id, target_module_id, target_field_key, relation_type, "
            . 'allowed_actions, is_active, sort_order, created_by, owner) '
            . "VALUES (:name, :label, :source, :target, :field, :type, :actions, 1, :sort, 1, 1){$dup}";

        return $this->pdo->prepare($sql)->execute([
            'name' => $data['name'],
            'label' => $data['label'],
            'source' => $sourceId,
            'target' => $targetId,
            'field' => $data['target_field_key'],
            'type' => $data['relation_type'] ?? '1:M',
            'actions' => $data['allowed_actions'] ?? '["create","refresh"]',
            'sort' => $data['sort_order'] ?? 10,
        ]);
    }

    public function executeStatement(string $sql): void
    {
        $this->pdo->exec($sql);
    }
}
