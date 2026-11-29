<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Manages central polymorphic relations stored in tier-isolated relation tables.
 *
 * Strictly confines reads and writes to the active tier's `{prefix}core_relations_records`
 * with zero cross-tier fallback and PDO-keyed table existence caching.
 *
 * @package App\Core\Engine\Application\Service
 */
final class PolymorphicRelationManager
{
    public const string TABLE_PANEL = 'p_core_relations_records';
    public const string TABLE_HELPDESK = 'h_core_relations_records';
    public const string TABLE_CRM = 'c_core_relations_records';
    public const string TABLE_SHOP = 's_core_relations_records';

    /** @var array<string, string> */
    private const array PREFIX_TABLE_MAP = [
        'p_' => self::TABLE_PANEL,
        'h_' => self::TABLE_HELPDESK,
        'c_' => self::TABLE_CRM,
        's_' => self::TABLE_SHOP,
    ];

    /** @var array<int, array<string, bool>> */
    private array $tableExistsCache = [];

    private readonly ?string $tablePrefix;

    /**
     * @param string|null $tablePrefix Optional canonical tier prefix.
     */
    public function __construct(?string $tablePrefix = null)
    {
        if ($tablePrefix !== null && !TierRegistry::isValidPrefix($tablePrefix)) {
            throw new InvalidArgumentException(sprintf('Unsupported tier prefix "%s".', $tablePrefix));
        }
        $this->tablePrefix = $tablePrefix;
    }

    /**
     * Resolves the strictly tier-scoped polymorphic relations table name without cross-tier fallback.
     *
     * @return string|null Validated table name if it exists in `$pdo`, or null if absent.
     */
    private function resolveTableName(PDO $pdo, ?string $tierContext = null): ?string
    {
        $prefix = $this->resolveActivePrefix($tierContext);
        if (!TierRegistry::isValidPrefix($prefix)) {
            throw new InvalidArgumentException(sprintf('Unsupported tier prefix "%s".', $prefix));
        }
        $table = self::PREFIX_TABLE_MAP[$prefix] ?? ($prefix . 'core_relations_records');

        return $this->tableExists($pdo, $table) ? $table : null;
    }

    private function resolveActivePrefix(?string $tierContext = null): string
    {
        if ($tierContext !== null && trim($tierContext) !== '') {
            return (new TierPrefixResolver())->resolvePrefix($tierContext);
        }
        if ($this->tablePrefix !== null) {
            return $this->tablePrefix;
        }

        return (new TierPrefixResolver())->resolvePrefix();
    }

    private function tableExists(PDO $pdo, string $tableName): bool
    {
        $pdoId = spl_object_id($pdo);
        if (isset($this->tableExistsCache[$pdoId][$tableName])) {
            return $this->tableExistsCache[$pdoId][$tableName];
        }

        $exists = false;
        try {
            $quoted = SqlIdentifierValidator::quote($tableName);
            $stmt = $pdo->query("SELECT 1 FROM {$quoted} LIMIT 1");
            $exists = $stmt !== false;
        } catch (Exception $e) {
            error_log('[PolymorphicRelationManager] Table check notice: ' . $e->getMessage());
            $exists = false;
        }

        $this->tableExistsCache[$pdoId][$tableName] = $exists;

        return $exists;
    }

    /**
     * Persists or updates a polymorphic relation link in the active tier table.
     */
    public function saveRelation(
        PDO $pdo,
        int $sourceModuleId,
        int $sourceRecordId,
        string $relationKey,
        int $targetModuleId,
        int $targetRecordId,
        ?string $tierContext = null,
    ): void {
        if (
            $sourceModuleId <= 0
            || $sourceRecordId <= 0
            || $relationKey === ''
            || $targetModuleId <= 0
            || $targetRecordId <= 0
        ) {
            return;
        }

        $table = $this->resolveTableName($pdo, $tierContext);
        if ($table === null) {
            return;
        }

        $quotedTable = SqlIdentifierValidator::quote($table);
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? sprintf(
                'INSERT INTO %s (`source_module_id`, `source_record_id`, `relation_key`, '
                . '`target_module_id`, `target_record_id`) '
                . 'VALUES (:src_mod, :src_rec, :rel_key, :tgt_mod, :tgt_rec) '
                . 'ON CONFLICT(`source_module_id`, `source_record_id`, `relation_key`) '
                . 'DO UPDATE SET `target_module_id` = excluded.`target_module_id`, '
                . '`target_record_id` = excluded.`target_record_id`',
                $quotedTable
            )
            : sprintf(
                'INSERT INTO %s (`source_module_id`, `source_record_id`, `relation_key`, '
                . '`target_module_id`, `target_record_id`) '
                . 'VALUES (:src_mod, :src_rec, :rel_key, :tgt_mod, :tgt_rec) '
                . 'ON DUPLICATE KEY UPDATE `target_module_id` = VALUES(`target_module_id`), '
                . '`target_record_id` = VALUES(`target_record_id`)',
                $quotedTable
            );

        $stmt = $pdo->prepare($sql);
        if ($stmt === false) {
            return;
        }
        $stmt->execute([
            ':src_mod' => $sourceModuleId,
            ':src_rec' => $sourceRecordId,
            ':rel_key' => $relationKey,
            ':tgt_mod' => $targetModuleId,
            ':tgt_rec' => $targetRecordId,
        ]);
    }

    /**
     * Removes a specific polymorphic relation link from the active tier table.
     */
    public function removeRelation(
        PDO $pdo,
        int $sourceModuleId,
        int $sourceRecordId,
        string $relationKey,
        ?string $tierContext = null,
    ): void {
        $table = $this->resolveTableName($pdo, $tierContext);
        if ($table === null) {
            return;
        }

        $sql = sprintf(
            'DELETE FROM %s WHERE `source_module_id` = :src_mod '
            . 'AND `source_record_id` = :src_rec AND `relation_key` = :rel_key',
            SqlIdentifierValidator::quote($table)
        );

        $stmt = $pdo->prepare($sql);
        if ($stmt === false) {
            return;
        }
        $stmt->execute([
            ':src_mod' => $sourceModuleId,
            ':src_rec' => $sourceRecordId,
            ':rel_key' => $relationKey,
        ]);
    }

    /**
     * Removes all polymorphic relations for a source record from the active tier table.
     */
    public function removeAllForRecord(
        PDO $pdo,
        int $sourceModuleId,
        int $sourceRecordId,
        ?string $tierContext = null,
    ): void {
        $table = $this->resolveTableName($pdo, $tierContext);
        if ($table === null) {
            return;
        }

        $sql = sprintf(
            'DELETE FROM %s WHERE `source_module_id` = :src_mod AND `source_record_id` = :src_rec',
            SqlIdentifierValidator::quote($table)
        );

        $stmt = $pdo->prepare($sql);
        if ($stmt === false) {
            return;
        }
        $stmt->execute([
            ':src_mod' => $sourceModuleId,
            ':src_rec' => $sourceRecordId,
        ]);
    }

    /**
     * Batch-fetches polymorphic relations for multiple records of a given module.
     *
     * @param PDO         $pdo             Database connection.
     * @param int         $sourceModuleId  Source module ID.
     * @param list<int>   $sourceRecordIds List of source record IDs.
     * @param string|null $tierContext     Optional explicit tier context (`panel`, `helpdesk`, `crm`, `shop`).
     * @return array<int, array<string, array{target_module_id: int, target_record_id: int}>>
     */
    public function batchFetchRelations(
        PDO $pdo,
        int $sourceModuleId,
        array $sourceRecordIds,
        ?string $tierContext = null,
    ): array {
        $uniqueIds = array_unique(array_map('intval', $sourceRecordIds));
        $cleanIds = array_values(array_filter($uniqueIds, static fn(int $id): bool => $id > 0));
        $table = ($cleanIds !== [] && $sourceModuleId > 0) ? $this->resolveTableName($pdo, $tierContext) : null;
        if ($table === null) {
            return [];
        }

        $inPlaceholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $sql = sprintf(
            'SELECT `source_record_id`, `relation_key`, `target_module_id`, `target_record_id` '
            . 'FROM %s '
            . 'WHERE `source_module_id` = ? AND `source_record_id` IN (%s)',
            SqlIdentifierValidator::quote($table),
            $inPlaceholders
        );

        $stmt = $pdo->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->execute(array_merge([$sourceModuleId], $cleanIds));

        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            /**
             * @var array{
             *     source_record_id: int|string,
             *     relation_key: string,
             *     target_module_id: int|string,
             *     target_record_id: int|string
             * } $row
             */
            $recId = (int) $row['source_record_id'];
            $relKey = (string) $row['relation_key'];
            $result[$recId][$relKey] = [
                'target_module_id' => (int) $row['target_module_id'],
                'target_record_id' => (int) $row['target_record_id'],
            ];
        }

        return $result;
    }
}
