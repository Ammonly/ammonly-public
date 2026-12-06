<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Read-only report of co-owner table rows whose record carries no co-owners in its legacy JSON column.
 *
 * Until the fix that empties the table together with the field, clearing every co-owner of a record left its
 * rows in the co-owner table. Such rows still grant access. They cannot be told apart automatically from
 * modules that legitimately keep co-owners in the table only, so this class only lists the candidates per
 * module; it never changes data. A person reviews the list before anything is removed.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final class CoOwnerStaleRowReport
{
    private const string EMPTY_JSON = "(r.`co_owners` IS NULL OR r.`co_owners` IN ('', '[]', 'null'))";

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param list<string> $excludedModules Modules that keep co-owners in the table only.
     * @return list<array{
     *     module: string,
     *     table: string,
     *     record_id: int,
     *     owner_type: string,
     *     user_id: int|null,
     *     structure_id: int|null
     * }>
     */
    public function findCandidates(string $prefix, array $excludedModules = [], int $limitPerModule = 500): array
    {
        $catalog = $prefix . 'core_module_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $catalog, 'table_name')) {
            return [];
        }
        $stmt = $this->pdo->query(
            'SELECT `name`, `table_name` FROM ' . SqlIdentifierValidator::quote($catalog)
            . " WHERE `type` = 'crud' AND `table_name` <> '' ORDER BY `name` ASC"
        );
        $resolver = new CoOwnerTableResolver($this->pdo, $prefix);
        $candidates = [];
        /** @var array{name: string, table_name: string} $module */
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $module) {
            $name = (string) $module['name'];
            $table = (string) $module['table_name'];
            if (in_array($name, $excludedModules, true) || !$this->isAuditable($prefix, $table)) {
                continue;
            }
            array_push($candidates, ...$this->findForModule($resolver, $name, $table, max(1, $limitPerModule)));
        }

        return $candidates;
    }

    private function isAuditable(string $prefix, string $table): bool
    {
        if (!str_starts_with($table, $prefix) || !SqlIdentifierValidator::isValid($table)) {
            return false;
        }
        $columns = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);

        return isset($columns['id'], $columns['co_owners']);
    }

    /**
     * @return list<array{
     *     module: string,
     *     table: string,
     *     record_id: int,
     *     owner_type: string,
     *     user_id: int|null,
     *     structure_id: int|null
     * }>
     */
    private function findForModule(CoOwnerTableResolver $resolver, string $module, string $table, int $limit): array
    {
        $target = $resolver->resolveTarget($module, null, $table);
        if ($target['table'] === null || !$resolver->hasColumn($target['table'], 'user_id')) {
            return [];
        }
        $coTable = $target['table'];
        $hasStructureCols = $resolver->hasColumn($coTable, 'owner_type')
            && $resolver->hasColumn($coTable, 'structure_id');
        $moduleSql = $target['isDedicated'] ? '' : 'co.`module_name` = :module AND ';
        $selectSql = $hasStructureCols
            ? "co.`record_id`, COALESCE(co.`owner_type`, 'user') AS `owner_type`, co.`user_id`, co.`structure_id`"
            : "co.`record_id`, 'user' AS `owner_type`, co.`user_id`, NULL AS `structure_id`";
        $ownerCond = $hasStructureCols
            ? "(((co.`owner_type` = 'user' OR co.`owner_type` IS NULL) AND co.`user_id` IS NOT NULL) "
                . "OR (co.`owner_type` = 'structure' AND co.`structure_id` IS NOT NULL))"
            : 'co.`user_id` IS NOT NULL';
        $orderSql = $hasStructureCols
            ? "co.`record_id` ASC, CASE WHEN co.`owner_type` = 'structure' THEN 1 ELSE 0 END ASC, "
                . 'COALESCE(co.`user_id`, co.`structure_id`) ASC'
            : 'co.`record_id` ASC, co.`user_id` ASC';

        $stmt = $this->pdo->prepare(
            'SELECT ' . $selectSql . ' FROM ' . SqlIdentifierValidator::quote($coTable) . ' AS co '
            . 'INNER JOIN ' . SqlIdentifierValidator::quote($table) . ' AS r ON r.`id` = co.`record_id` '
            . 'WHERE ' . $moduleSql . $ownerCond . ' AND ' . self::EMPTY_JSON
            . ' ORDER BY ' . $orderSql . ' LIMIT ' . $limit
        );
        $stmt->execute($target['isDedicated'] ? [] : [':module' => $module]);

        return array_map(
            static fn(array $row): array => [
                'module'       => $module,
                'table'        => $table,
                'record_id'    => (int) $row['record_id'],
                'owner_type'   => (string) ($row['owner_type'] ?? 'user'),
                'user_id'      => $row['user_id'] !== null ? (int) $row['user_id'] : null,
                'structure_id' => $row['structure_id'] !== null ? (int) $row['structure_id'] : null,
            ],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }
}
