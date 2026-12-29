<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\Widget\Domain\Repository\WidgetMapQueryRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of WidgetMapQueryRepositoryInterface for map geo queries and process-rhythm row queries.
 */
final readonly class SqlWidgetMapQueryRepository implements WidgetMapQueryRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function isSqliteDriver(): bool
    {
        return strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
    }

    public function hasTableColumn(string $tableName, string $columnName): bool
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $columnName);
    }

    public function isTableReadable(string $tableName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }
        try {
            $quoted = SqlIdentifierValidator::quote($tableName);

            return $this->pdo->query("SELECT 1 FROM {$quoted} LIMIT 0") !== false;
        } catch (PDOException $e) {
            error_log('[SqlWidgetMapQueryRepository::isTableReadable] ' . $e->getMessage());

            return false;
        }
    }

    public function executeMapPointQuery(string $sql, array $bindings, int $limit): array
    {
        $stmt = $this->pdo->prepare($sql);
        foreach ($bindings as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':query_limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function queryScopedModuleRows(
        string $table,
        array $selectColumns,
        string $whereSql,
        array $params,
        int $limit,
    ): array {
        $unique = array_values(array_unique($selectColumns));
        $coSelect = (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $table, '`t`');
        $selectExprs = [];
        foreach ($unique as $c) {
            $selectExprs[] = $c === CoOwnerSnapshotColumn::COLUMN
                ? $coSelect
                : '`t`.' . SqlIdentifierValidator::quote($c);
        }
        $sql = sprintf(
            'SELECT %s FROM %s AS `t`%s ORDER BY `t`.`id` DESC LIMIT %d',
            implode(', ', $selectExprs),
            SqlIdentifierValidator::quote($table),
            $whereSql,
            $limit
        );

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlWidgetMapQueryRepository::queryScopedModuleRows] ' . $e->getMessage());

            return [];
        }
    }
}
