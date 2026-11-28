<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Installer\Service\SqlPrefixTransformerService;
use App\Core\Installer\Service\SqlStatementSplitter;
use App\Core\Installer\Service\TierDmlPrefixGuard;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Manages deferred and asynchronous binding of cross-module relations.
 *
 * Ensures 1:M and M:M relations between modules are only deployed once both
 * source and target modules are registered and their schema tables exist.
 */
final class DeferredRelationsManager
{
    /** @var list<string> */
    private array $pendingSqlFiles = [];

    /**
     * Queues a module relations SQL file (e.g. 05_relations.sql) for deferred execution.
     */
    public function queueRelationSql(string $filePath): void
    {
        if (file_exists($filePath) && !in_array($filePath, $this->pendingSqlFiles, true)) {
            $this->pendingSqlFiles[] = $filePath;
        }
    }

    /**
     * Returns all queued relation SQL files.
     *
     * @return list<string>
     */
    public function getPendingSqlFiles(): array
    {
        return $this->pendingSqlFiles;
    }

    /**
     * Clears all pending relation SQL files.
     */
    public function clearQueue(): void
    {
        $this->pendingSqlFiles = [];
    }

    /**
     * Executes all deferred relation SQL files once target module schemas are ready.
     *
     * @param PDO $pdo Active database connection.
     * @param string|null $tablePrefix Optional target table prefix.
     * @return int Count of successfully executed relation files.
     */
    public function applyPendingRelations(PDO $pdo, ?string $tablePrefix = null): int
    {
        $prefix = SqlIdentifierValidator::assertIdentifier(
            $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix(),
            'table_prefix'
        );
        $transformer = new SqlPrefixTransformerService();
        $executed = 0;

        foreach ($this->pendingSqlFiles as $file) {
            $sql = file_get_contents($file);
            if ($sql === false || trim($sql) === '') {
                continue;
            }
            $cleanSql = SqlStatementSplitter::cleanComments($sql);
            $statements = SqlStatementSplitter::split($cleanSql);
            if ($statements === []) {
                continue;
            }
            try {
                foreach ($statements as $statement) {
                    $transformed = $transformer->transform($statement, $prefix);
                    TierDmlPrefixGuard::assertAllowed($transformed, $prefix, basename($file));
                    $pdo->exec($transformed);
                }
                $executed++;
            } catch (PDOException $e) {
                error_log(sprintf('[DeferredRelationsManager] Failed executing %s: %s', $file, $e->getMessage()));
            }
        }

        $this->pendingSqlFiles = [];

        return $executed;
    }

    /**
     * Checks if both source and target modules exist in core_module_records.
     */
    public function isModulePairReady(
        PDO $pdo,
        int|string $sourceModule,
        int|string $targetModule,
        ?string $tablePrefix = null
    ): bool {
        $sourceId = $this->resolveModuleId($pdo, $sourceModule, $tablePrefix);
        $targetId = $this->resolveModuleId($pdo, $targetModule, $tablePrefix);

        return $sourceId !== null && $targetId !== null;
    }

    /**
     * Resolves module ID by ID integer or module name string.
     */
    public function resolveModuleId(PDO $pdo, int|string $module, ?string $tablePrefix = null): ?int
    {
        $prefix = SqlIdentifierValidator::assertIdentifier(
            $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix(),
            'table_prefix'
        );
        $table = SqlIdentifierValidator::quote($prefix . 'core_module_records');

        if (is_int($module) && $module > 0) {
            $stmt = $pdo->prepare("SELECT `id` FROM {$table} WHERE `id` = :id LIMIT 1");
            $stmt->execute(['id' => $module]);
            $val = $stmt->fetchColumn();

            return $val !== false ? (int) $val : null;
        }

        $stmt = $pdo->prepare("SELECT `id` FROM {$table} WHERE `name` = :name LIMIT 1");
        $stmt->execute(['name' => (string) $module]);
        $val = $stmt->fetchColumn();

        return $val !== false ? (int) $val : null;
    }

    /**
     * Registers a single 1:M relation dynamically between two modules if both exist.
     *
     * @param PDO $pdo
     * @param array{
     *     name: string,
     *     label: string,
     *     source_module: int|string,
     *     target_module: int|string,
     *     target_field_key: string,
     *     relation_type?: string,
     *     allowed_actions?: string,
     *     sort_order?: int
     * } $data
     * @param string|null $tablePrefix
     * @return bool
     */
    public function registerRelation1M(PDO $pdo, array $data, ?string $tablePrefix = null): bool
    {
        $prefix = SqlIdentifierValidator::assertIdentifier(
            $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix(),
            'table_prefix'
        );
        $sourceId = $this->resolveModuleId($pdo, $data['source_module'], $prefix);
        if ($sourceId === null) {
            return false;
        }

        $targetId = $this->resolveModuleId($pdo, $data['target_module'], $prefix);
        if ($targetId === null) {
            return false;
        }

        $table = SqlIdentifierValidator::quote($prefix . 'core_relation_1m_records');
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $verb = $isSqlite ? 'INSERT OR REPLACE INTO' : 'INSERT INTO';
        $dupClause = $isSqlite
            ? ''
            : ' ON DUPLICATE KEY UPDATE label = VALUES(label), allowed_actions = VALUES(allowed_actions)';
        $sql = "{$verb} {$table} "
            . '(name, label, source_module_id, target_module_id, target_field_key, relation_type, '
            . 'allowed_actions, is_active, sort_order, created_by, owner) '
            . "VALUES (:name, :label, :source, :target, :field, :type, :actions, 1, :sort, 1, 1){$dupClause}";

        $stmt = $pdo->prepare($sql);

        return $stmt->execute([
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
}
