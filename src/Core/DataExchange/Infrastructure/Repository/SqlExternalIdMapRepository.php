<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\DataExchange\Domain\Repository\ExternalIdMapRepositoryInterface;
use App\Core\Installer\Service\TierPhysicalTableSynchronizer;
use App\Core\Search\Application\Service\SearchIndexOptimizer;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * PDO-backed repository managing `<prefix>_core_external_id_map` rows across MySQL/MariaDB and SQLite.
 */
final readonly class SqlExternalIdMapRepository implements ExternalIdMapRepositoryInterface
{
    private const string MAP_SUFFIX = 'core_external_id_map';
    private const array ALL_PREFIXES = ['p_', 'h_', 'c_', 's_'];
    private const string WHERE_SOURCE_ENTITY = 'WHERE `source_system` = :sys AND `source_entity` = :ent ';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function ensureSchemaExists(): void
    {
        $isSqlite = $this->isSqlite();
        foreach (self::ALL_PREFIXES as $prefix) {
            $table = $prefix . self::MAP_SUFFIX;
            if ($isSqlite) {
                $this->pdo->exec(
                    "CREATE TABLE IF NOT EXISTS `{$table}` ("
                    . '`id` INTEGER PRIMARY KEY AUTOINCREMENT, '
                    . '`source_system` VARCHAR(64) NOT NULL, '
                    . '`source_entity` VARCHAR(96) NOT NULL, '
                    . '`source_id` VARCHAR(128) NOT NULL, '
                    . "`target_tier` VARCHAR(16) NOT NULL DEFAULT 'crm', "
                    . '`target_module` VARCHAR(96) NOT NULL, '
                    . '`target_id` INTEGER NOT NULL, '
                    . '`payload_hash` CHAR(64) NULL DEFAULT NULL, '
                    . '`special_access` INTEGER NOT NULL DEFAULT 1, '
                    . '`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
                    . '`updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
                    . 'UNIQUE (`source_system`, `source_entity`, `source_id`, `target_tier`)'
                    . ')'
                );
                continue;
            }
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS `{$table}` ("
                . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
                . '`source_system` VARCHAR(64) NOT NULL, '
                . '`source_entity` VARCHAR(96) NOT NULL, '
                . '`source_id` VARCHAR(128) NOT NULL, '
                . "`target_tier` VARCHAR(16) NOT NULL DEFAULT 'crm', "
                . '`target_module` VARCHAR(96) NOT NULL, '
                . '`target_id` BIGINT UNSIGNED NOT NULL, '
                . '`payload_hash` CHAR(64) NULL DEFAULT NULL, '
                . '`special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1, '
                . '`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
                . '`updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, '
                . 'PRIMARY KEY (`id`), '
                . 'UNIQUE KEY `uk_ext_id_map_source` (`source_system`, `source_entity`, `source_id`, `target_tier`), '
                . 'KEY `idx_ext_id_map_target` (`target_tier`, `target_module`, `target_id`), '
                . 'KEY `idx_ext_id_map_access` (`special_access`, `source_system`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        }
    }

    public function findTargetId(
        string $sourceSystem,
        string $sourceEntity,
        string $sourceId,
        string $targetTier = 'crm',
    ): ?int {
        $table = $this->resolveMapTable($targetTier);
        $stmt = $this->pdo->prepare(
            "SELECT `target_id` FROM `{$table}` "
            . self::WHERE_SOURCE_ENTITY
            . 'AND `source_id` = :sid AND `target_tier` = :tier AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([
            ':sys' => $sourceSystem,
            ':ent' => $sourceEntity,
            ':sid' => $sourceId,
            ':tier' => strtolower(trim($targetTier)),
        ]);
        $val = $stmt->fetchColumn();

        return $val !== false ? (int) $val : null;
    }

    public function fetchEntityMap(
        string $sourceSystem,
        string $sourceEntity,
        string $targetTier = 'crm',
    ): array {
        $table = $this->resolveMapTable($targetTier);
        $stmt = $this->pdo->prepare(
            "SELECT `source_id`, `target_id` FROM `{$table}` "
            . self::WHERE_SOURCE_ENTITY
            . 'AND `target_tier` = :tier AND `special_access` = 1'
        );
        $stmt->execute([
            ':sys' => $sourceSystem,
            ':ent' => $sourceEntity,
            ':tier' => strtolower(trim($targetTier)),
        ]);

        $map = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (is_array($row) && isset($row['source_id'], $row['target_id'])) {
                $map[(string) $row['source_id']] = (int) $row['target_id'];
            }
        }

        return $map;
    }

    public function upsertMapping(
        string $sourceSystem,
        string $sourceEntity,
        string $sourceId,
        string $targetTier,
        string $targetModule,
        int $targetId,
        ?string $payloadHash = null,
    ): void {
        $normTier = strtolower(trim($targetTier));
        $tierTable = $this->resolveMapTable($normTier);
        $tables = array_values(array_unique(['p_' . self::MAP_SUFFIX, $tierTable]));
        $params = [
            ':sys' => $sourceSystem,
            ':ent' => $sourceEntity,
            ':sid' => $sourceId,
            ':tier' => $normTier,
            ':mod' => $targetModule,
            ':tid' => $targetId,
            ':hash' => $payloadHash,
        ];

        foreach ($tables as $table) {
            $this->upsertIntoSingleTable($table, $params);
        }
    }

    public function purgeMappingsForStep(
        string $sourceSystem,
        array $sourceEntities,
        array $targetTables = [],
    ): int {
        $this->truncateTargetTables($targetTables);
        if ($sourceEntities === []) {
            return 0;
        }

        $placeholders = [];
        $params = [':sys' => $sourceSystem];
        foreach (array_values($sourceEntities) as $idx => $entity) {
            $ph = ':ent_' . $idx;
            $placeholders[] = $ph;
            $params[$ph] = $entity;
        }
        $inList = implode(', ', $placeholders);

        $deleted = 0;
        foreach (self::ALL_PREFIXES as $prefix) {
            $table = $prefix . self::MAP_SUFFIX;
            if (!$this->tableExists($table)) {
                continue;
            }
            $stmt = $this->pdo->prepare(
                "DELETE FROM `{$table}` WHERE `source_system` = :sys AND `source_entity` IN ({$inList})"
            );
            $stmt->execute($params);
            if ($prefix === 'p_') {
                $deleted = $stmt->rowCount();
            }
        }

        return $deleted;
    }

    public function countMappings(
        string $sourceSystem,
        ?string $sourceEntity = null,
        string $targetTier = 'crm',
    ): int {
        $table = $this->resolveMapTable($targetTier);
        if (!$this->tableExists($table)) {
            return 0;
        }
        if ($sourceEntity === null || trim($sourceEntity) === '') {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(`id`) FROM `{$table}` WHERE `source_system` = :sys AND `special_access` = 1"
            );
            $stmt->execute([':sys' => $sourceSystem]);

            return (int) $stmt->fetchColumn();
        }

        $stmt = $this->pdo->prepare(
            "SELECT COUNT(`id`) FROM `{$table}` "
            . self::WHERE_SOURCE_ENTITY
            . 'AND `target_tier` = :tier AND `special_access` = 1'
        );
        $stmt->execute([
            ':sys' => $sourceSystem,
            ':ent' => $sourceEntity,
            ':tier' => strtolower(trim($targetTier)),
        ]);

        return (int) $stmt->fetchColumn();
    }

    public function optimizePostMigrationIndexes(array $tierPrefixes = ['p_', 'c_']): void
    {
        try {
            TierPhysicalTableSynchronizer::synchronize($this->pdo);
            $optimizer = new SearchIndexOptimizer($this->pdo);
            foreach ($tierPrefixes as $prefix) {
                $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');
                $optimizer->synchronizeAllGlobalSearchIndexes($safePrefix);
            }
        } catch (Exception $e) {
            error_log('[SqlExternalIdMapRepository] Post-migration index sync notice: ' . $e->getMessage());
        }
    }

    /** @param array<string, int|string|null> $params */
    private function upsertIntoSingleTable(string $table, array $params): void
    {
        $sql = $this->isSqlite()
            ? "INSERT INTO `{$table}` "
                . '(`source_system`, `source_entity`, `source_id`, `target_tier`, `target_module`, '
                . '`target_id`, `payload_hash`, `special_access`) '
                . 'VALUES (:sys, :ent, :sid, :tier, :mod, :tid, :hash, 1) '
                . 'ON CONFLICT(`source_system`, `source_entity`, `source_id`, `target_tier`) DO UPDATE SET '
                . '`target_module` = excluded.`target_module`, '
                . '`target_id` = excluded.`target_id`, '
                . '`payload_hash` = excluded.`payload_hash`, '
                . '`special_access` = 1, '
                . '`updated_at` = CURRENT_TIMESTAMP'
            : "INSERT INTO `{$table}` "
                . '(`source_system`, `source_entity`, `source_id`, `target_tier`, `target_module`, '
                . '`target_id`, `payload_hash`, `special_access`) '
                . 'VALUES (:sys, :ent, :sid, :tier, :mod, :tid, :hash, 1) '
                . 'ON DUPLICATE KEY UPDATE '
                . '`target_module` = VALUES(`target_module`), '
                . '`target_id` = VALUES(`target_id`), '
                . '`payload_hash` = VALUES(`payload_hash`), '
                . '`special_access` = 1, '
                . '`updated_at` = CURRENT_TIMESTAMP';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    /** @param list<string> $targetTables */
    private function truncateTargetTables(array $targetTables): void
    {
        if ($targetTables === []) {
            return;
        }
        $isSqlite = $this->isSqlite();
        if (!$isSqlite) {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0;');
        }
        try {
            foreach ($targetTables as $rawTable) {
                $safeTable = SqlIdentifierValidator::assertIdentifier($rawTable, 'target_table');
                if (!$this->tableExists($safeTable)) {
                    continue;
                }
                $quoted = SqlIdentifierValidator::quote($safeTable);
                $this->pdo->exec($isSqlite ? "DELETE FROM {$quoted};" : "TRUNCATE TABLE {$quoted};");
            }
        } finally {
            if (!$isSqlite) {
                $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
            }
        }
    }

    private function resolveMapTable(string $targetTier): string
    {
        $prefix = AppTier::tryFromProfile(strtolower(trim($targetTier)))?->prefix() ?? 'p_';

        return $prefix . self::MAP_SUFFIX;
    }

    private function tableExists(string $tableName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }
        $sql = $this->isSqlite()
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :tbl LIMIT 1"
            : 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':tbl' => $tableName]);

        return $stmt->fetchColumn() !== false;
    }

    private function isSqlite(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }
}
