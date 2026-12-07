<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Persistence;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\Filter\CoOwnerClauseBuilder;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Builds the `co_owners` projection of a record snapshot from the co-owner table.
 *
 * The snapshot is what every access decision and every update diff reads, so the co-owner list in it must come
 * from the table that is the source of truth, never from a JSON column on the record row. The expression
 * yields a JSON array of user ids followed by `"struct_<id>"` entries for co-owner structures (`[5,7,"struct_3"]`),
 * or NULL when the record has no co-owners, in the same statement that reads the record.
 *
 * @package App\Core\Engine\Application\Persistence
 */
final class CoOwnerSnapshotColumn implements ResettableCacheInterface
{
    public const string COLUMN = 'co_owners';
    private const int GROUP_CONCAT_MAX_BYTES = 1048576;
    private const string SQL_AND = ' AND ';

    /** @var array<int, true> Bounded per-PDO tracker ensuring `group_concat_max_len` is raised on MySQL/MariaDB. */
    private static array $concatCapacityPdos = [];

    public static function resetMemoryState(): void
    {
        self::$concatCapacityPdos = [];
    }

    /**
     * @param string $rowReference SQL reference of the outer record row (a quoted table name or alias).
     * @return string|null The select expression including its alias, or null when the tier has no co-owner table.
     */
    public function expression(PDO $pdo, ModuleMetadata $module, string $rowReference): ?string
    {
        $coTable = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== ''
            ? (new CoOwnerClauseBuilder($pdo))->resolveTable($module)
            : '';
        if (!SqlIdentifierValidator::isValid($coTable) || !SqlTableSchemaHelper::tableExists($pdo, $coTable)) {
            return null;
        }
        $where = '`_sco`.`record_id` = ' . $rowReference . '.' . SqlIdentifierValidator::quote($module->primaryKey);
        if (SqlTableSchemaHelper::hasColumn($pdo, $coTable, 'module_name')) {
            $safeMod = "'" . SqlIdentifierValidator::assertIdentifier($module->name, 'module_name') . "'";
            $where = '`_sco`.`module_name` = ' . $safeMod . self::SQL_AND . $where;
        }

        return $this->listExpression($pdo, $coTable, $where);
    }

    /**
     * The same projection for callers that know only the records table: the dedicated `{table}_co_owners` table
     * when it exists, otherwise the tier table matched through the module catalog by the records table name.
     *
     * @return string|null The select expression including its alias, or null when the tier has no co-owner table.
     */
    public function expressionForTable(
        PDO $pdo,
        string $recordsTable,
        string $rowReference,
        string $primaryKey = 'id',
    ): ?string {
        if (
            (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === ''
            || !SqlIdentifierValidator::isValid($recordsTable)
            || !SqlIdentifierValidator::isValid($primaryKey)
        ) {
            return null;
        }
        $recordId = '`_sco`.`record_id` = ' . $rowReference . '.' . SqlIdentifierValidator::quote($primaryKey);
        $dedicated = $recordsTable . '_co_owners';

        return (SqlIdentifierValidator::isValid($dedicated) && SqlTableSchemaHelper::tableExists($pdo, $dedicated))
            ? $this->listExpression($pdo, $dedicated, $recordId)
            : $this->resolveCentralTableExpression($pdo, $recordsTable, $recordId);
    }

    private function resolveCentralTableExpression(PDO $pdo, string $recordsTable, string $recordId): ?string
    {
        $prefix = TierRegistry::extractTablePrefix($recordsTable)
            ?? (preg_match('/^([a-z0-9]+_)(?:core_|mod_|rel_|sys_)/i', $recordsTable, $m) === 1
                ? strtolower($m[1])
                : '');
        $central = $prefix . 'core_record_co_owners';
        $catalog = $prefix . 'core_module_records';
        $hasCentral = $prefix !== '' && SqlTableSchemaHelper::hasColumn($pdo, $central, 'module_name');
        $hasCatalog = $hasCentral && SqlTableSchemaHelper::hasColumn($pdo, $catalog, 'table_name');
        $inferred = $hasCentral
            ? \App\Core\Engine\Infrastructure\Repository\CoOwnerTableWriter::inferFallbackModules($recordsTable)
            : [];
        if (!$hasCatalog && $inferred === []) {
            return null;
        }
        $safeTableLiteral = "'" . SqlIdentifierValidator::assertIdentifier($recordsTable, 'table_name') . "'";
        $modClauses = [];
        if ($hasCatalog) {
            $modClauses[] = '`_sco`.`module_name` IN (SELECT `name` FROM '
                . SqlIdentifierValidator::quote($catalog) . ' WHERE `table_name` = ' . $safeTableLiteral . ')';
        }
        if ($inferred !== []) {
            $quotedInf = implode(', ', array_map(
                static fn(string $m): string => "'" . SqlIdentifierValidator::assertIdentifier($m, 'module_name') . "'",
                $inferred
            ));
            $modClauses[] = '`_sco`.`module_name` IN (' . $quotedInf . ')';
        }
        $modWhere = count($modClauses) > 1 ? '(' . implode(' OR ', $modClauses) . ')' : $modClauses[0];

        return $this->listExpression($pdo, $central, $modWhere . self::SQL_AND . $recordId);
    }

    /**
     * Returns the correlated co-owner table SELECT expression, or `NULL AS co_owners` when no co-owner table exists.
     */
    public function selectOrNull(
        PDO $pdo,
        string $recordsTable,
        string $rowReference,
        string $primaryKey = 'id',
    ): string {
        return $this->expressionForTable($pdo, $recordsTable, $rowReference, $primaryKey)
            ?? ('NULL AS ' . SqlIdentifierValidator::quote(self::COLUMN));
    }

    private function listExpression(PDO $pdo, string $coTable, string $where): string
    {
        $sqlite = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        if (!$sqlite) {
            $this->ensureMysqlConcatCapacity($pdo);
        }
        $item = '`_sco`.`user_id`';
        $order = '`_sco`.`user_id`';
        if (
            SqlTableSchemaHelper::hasColumn($pdo, $coTable, 'owner_type')
            && SqlTableSchemaHelper::hasColumn($pdo, $coTable, 'structure_id')
        ) {
            $isStructure = "`_sco`.`owner_type` = 'structure'";
            $structure = $sqlite
                ? "'\"struct_' || `_sco`.`structure_id` || '\"'"
                : "CONCAT('\"struct_', `_sco`.`structure_id`, '\"')";
            $item = "CASE WHEN {$isStructure} THEN {$structure} ELSE `_sco`.`user_id` END";
            $order = "CASE WHEN {$isStructure} THEN 1 ELSE 0 END, COALESCE(`_sco`.`user_id`, `_sco`.`structure_id`)";
        }
        $from = SqlIdentifierValidator::quote($coTable) . ' AS `_sco` WHERE ' . $where
            . self::SQL_AND . $item . ' IS NOT NULL';
        $list = $sqlite
            ? "'[' || (SELECT group_concat(`item`, ',') FROM (SELECT {$item} AS `item` FROM {$from} ORDER BY {$order}))"
                . " || ']'"
            : "(SELECT CONCAT('[', GROUP_CONCAT({$item} ORDER BY {$order} SEPARATOR ','), ']') FROM {$from})";

        return $list . ' AS ' . SqlIdentifierValidator::quote(self::COLUMN);
    }

    private function ensureMysqlConcatCapacity(PDO $pdo): void
    {
        $pdoId = spl_object_id($pdo);
        if (isset(self::$concatCapacityPdos[$pdoId])) {
            return;
        }
        if (count(self::$concatCapacityPdos) >= 32) {
            self::$concatCapacityPdos = [];
        }
        self::$concatCapacityPdos[$pdoId] = true;
        RuntimeMemoryRegistry::register(self::class);
        try {
            $pdo->exec('SET SESSION group_concat_max_len = ' . self::GROUP_CONCAT_MAX_BYTES);
        } catch (PDOException $e) {
            error_log('[CoOwnerSnapshotColumn] ' . $e->getMessage());
        }
    }
}
