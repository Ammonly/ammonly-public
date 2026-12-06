<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Co-owner predicate for callers that know only the physical records table, not the module.
 *
 * Reads the co-owner table, never the JSON column of the record: the dedicated `{table}_co_owners` table when
 * the module has one, otherwise the tier table `{prefix}core_record_co_owners`, matched through the module
 * catalog by the records table name so no module name is written in code.
 *
 * @package App\Core\Engine\Application\Query\Clause\Filter
 */
final readonly class RecordsTableCoOwnerPredicate
{
    private const string USER_ROWS = " AND (`_rco`.`owner_type` = 'user' OR `_rco`.`owner_type` IS NULL)";

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param string               $recordIdSql SQL expression of the record id (qualified column or placeholder).
     * @param string               $paramKey    Unique placeholder stem inside the statement.
     * @param array<string, mixed> $params
     * @return string|null EXISTS predicate, or null when the tier has no co-owner table (nobody is a co-owner).
     */
    public function build(
        string $recordsTable,
        string $recordIdSql,
        string $paramKey,
        int $userId,
        array &$params,
    ): ?string {
        $userPlaceholder = ':' . $paramKey . '_uid';
        $dedicated = $recordsTable . '_co_owners';
        if (SqlIdentifierValidator::isValid($dedicated) && SqlTableSchemaHelper::tableExists($this->pdo, $dedicated)) {
            $params[$userPlaceholder] = $userId;

            return 'EXISTS (SELECT 1 FROM ' . SqlIdentifierValidator::quote($dedicated) . ' AS `_rco` '
                . 'WHERE `_rco`.`record_id` = ' . $recordIdSql . ' AND `_rco`.`user_id` = ' . $userPlaceholder
                . $this->userRowsClause($dedicated) . ')';
        }
        $prefix = (string) TierRegistry::extractTablePrefix($recordsTable);
        $central = $prefix . 'core_record_co_owners';
        $catalog = $prefix . 'core_module_records';
        if (
            $prefix === ''
            || !SqlTableSchemaHelper::tableExists($this->pdo, $central)
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $catalog, 'table_name')
        ) {
            return null;
        }
        $tablePlaceholder = ':' . $paramKey . '_tbl';
        $params[$tablePlaceholder] = $recordsTable;
        $params[$userPlaceholder] = $userId;

        return 'EXISTS (SELECT 1 FROM ' . SqlIdentifierValidator::quote($central) . ' AS `_rco` '
            . 'INNER JOIN ' . SqlIdentifierValidator::quote($catalog) . ' AS `_rmod` '
            . 'ON `_rmod`.`name` = `_rco`.`module_name` AND `_rmod`.`table_name` = ' . $tablePlaceholder
            . ' WHERE `_rco`.`record_id` = ' . $recordIdSql . ' AND `_rco`.`user_id` = ' . $userPlaceholder
            . $this->userRowsClause($central) . ')';
    }

    private function userRowsClause(string $coTable): string
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $coTable, 'owner_type') ? self::USER_ROWS : '';
    }
}
