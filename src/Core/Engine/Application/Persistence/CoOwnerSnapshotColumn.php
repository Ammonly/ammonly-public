<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Persistence;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\Filter\CoOwnerClauseBuilder;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Builds the `co_owners` projection of a record snapshot from the co-owner table.
 *
 * The snapshot is what every access decision and every update diff reads, so the co-owner list in it must come
 * from the table that is the source of truth, never from the JSON copy kept in the record row. The expression
 * yields a JSON array of user ids followed by `"struct_<id>"` entries for co-owner structures (`[5,7,"struct_3"]`),
 * or NULL when the record has no co-owners, in the same statement that reads the record.
 *
 * @package App\Core\Engine\Application\Persistence
 */
final class CoOwnerSnapshotColumn
{
    public const string COLUMN = 'co_owners';

    /**
     * @param string $rowReference SQL reference of the outer record row (a quoted table name or alias).
     * @return string|null The select expression including its alias, or null when the tier has no co-owner table.
     */
    public function expression(PDO $pdo, ModuleMetadata $module, string $rowReference): ?string
    {
        $coTable = (new CoOwnerClauseBuilder($pdo))->resolveTable($module);
        if (!SqlIdentifierValidator::isValid($coTable) || !SqlTableSchemaHelper::tableExists($pdo, $coTable)) {
            return null;
        }
        $where = '`_sco`.`record_id` = ' . $rowReference . '.' . SqlIdentifierValidator::quote($module->primaryKey);
        if (SqlTableSchemaHelper::hasColumn($pdo, $coTable, 'module_name')) {
            $where = '`_sco`.`module_name` = ' . $pdo->quote($module->name) . ' AND ' . $where;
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
        $recordId = '`_sco`.`record_id` = ' . $rowReference . '.' . SqlIdentifierValidator::quote($primaryKey);
        $dedicated = $recordsTable . '_co_owners';
        if (SqlIdentifierValidator::isValid($dedicated) && SqlTableSchemaHelper::tableExists($pdo, $dedicated)) {
            return $this->listExpression($pdo, $dedicated, $recordId);
        }
        $prefix = (string) TierRegistry::extractTablePrefix($recordsTable);
        $central = $prefix . 'core_record_co_owners';
        $catalog = $prefix . 'core_module_records';
        $usable = $prefix !== ''
            && SqlTableSchemaHelper::hasColumn($pdo, $central, 'module_name')
            && SqlTableSchemaHelper::hasColumn($pdo, $catalog, 'table_name');
        if (!$usable) {
            return null;
        }
        $modules = 'SELECT `name` FROM ' . SqlIdentifierValidator::quote($catalog)
            . ' WHERE `table_name` = ' . $pdo->quote($recordsTable);

        return $this->listExpression($pdo, $central, '`_sco`.`module_name` IN (' . $modules . ') AND ' . $recordId);
    }

    private function listExpression(PDO $pdo, string $coTable, string $where): string
    {
        $sqlite = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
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
            . ' AND ' . $item . ' IS NOT NULL';
        $list = $sqlite
            ? "'[' || (SELECT group_concat(`item`, ',') FROM (SELECT {$item} AS `item` FROM {$from} ORDER BY {$order}))"
                . " || ']'"
            : "(SELECT CONCAT('[', GROUP_CONCAT({$item} ORDER BY {$order} SEPARATOR ','), ']') FROM {$from})";

        return $list . ' AS ' . SqlIdentifierValidator::quote(self::COLUMN);
    }
}
