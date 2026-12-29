<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Domain\Repository\BaseCurrencyQueryRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of `BaseCurrencyQueryRepositoryInterface` scoped to `{prefix}mod_currencies_records`.
 *
 * @package App\Core\Settings\Infrastructure\Repository
 */
final readonly class SqlBaseCurrencyQueryRepository implements BaseCurrencyQueryRepositoryInterface
{
    private const string CURRENCIES_TABLE_SUFFIX = 'mod_currencies_records';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function findActiveBaseCurrencyCode(string $tablePrefix): ?string
    {
        if (!$this->isQueryablePdo()) {
            return null;
        }
        $table = $tablePrefix . self::CURRENCIES_TABLE_SUFFIX;
        $cols = SqlIdentifierValidator::isValid($table)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if (!isset($cols['code'], $cols['is_base'])) {
            return null;
        }

        $conditions = ['`is_base` = 1'];
        if (isset($cols['is_active'])) {
            $conditions[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $conditions[] = '`special_access` = 1';
        }

        $quotedTable = SqlIdentifierValidator::quote($table);
        $whereSql = 'WHERE ' . implode(' AND ', $conditions);
        $orderSql = isset($cols['id']) ? ' ORDER BY `id` ASC' : '';
        $resolved = null;

        try {
            $stmt = $this->pdo->query("SELECT `code` FROM {$quotedTable} {$whereSql}{$orderSql} LIMIT 1");
            $code = $stmt !== false ? trim((string) $stmt->fetchColumn()) : '';
            if ($code !== '') {
                $resolved = strtoupper($code);
            }
        } catch (PDOException $e) {
            error_log('[SqlBaseCurrencyQueryRepository] Module base currency query skipped: ' . $e->getMessage());
        }

        return $resolved;
    }

    private function isQueryablePdo(): bool
    {
        try {
            $driver = strtolower(trim((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)));

            return in_array($driver, ['mysql', 'sqlite', 'pgsql'], true);
        } catch (PDOException $e) {
            error_log('[SqlBaseCurrencyQueryRepository] PDO driver inspection skipped: ' . $e->getMessage());

            return false;
        }
    }
}
