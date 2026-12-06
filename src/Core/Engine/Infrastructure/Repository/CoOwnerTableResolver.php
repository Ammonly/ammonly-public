<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;
use PDO;

/**
 * Resolves target co-owner table names strictly within the active tier prefix
 * and generates dialect-safe INSERT statements.
 */
final class CoOwnerTableResolver implements ResettableCacheInterface
{
    private readonly ?string $tablePrefix;
    private readonly ?string $recordsTable;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
        ?string $recordsTable = null,
    ) {
        if ($tablePrefix !== null && !TierRegistry::isValidPrefix($tablePrefix)) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix "%s".', $tablePrefix));
        }
        $this->tablePrefix = $tablePrefix;
        $this->recordsTable = $recordsTable;
    }

    public static function clearTableCache(): void
    {
        SqlTableSchemaHelper::resetCache();
    }

    public static function resetMemoryState(): void
    {
        self::clearTableCache();
    }

    /**
     * Resolves whether a dedicated co-owners table exists for the module in the active tier,
     * or falls back to the active tier's central co-owners table (zero cross-tier fallback).
     *
     * @param string      $moduleName      Module machine name.
     * @param string|null $preferredPrefix Optional preferred tier table prefix ('p_', 'h_', 'c_', 's_').
     * @param string|null $recordsTable    Optional physical records table name checked first (`{table}_co_owners`).
     * @return array{table: string|null, isDedicated: bool}
     */
    public function resolveTarget(
        string $moduleName,
        ?string $preferredPrefix = null,
        ?string $recordsTable = null,
    ): array {
        $effectiveRecordsTable = $recordsTable ?? $this->recordsTable;
        $prefix = $preferredPrefix
            ?? ($effectiveRecordsTable !== null ? TierRegistry::extractTablePrefix($effectiveRecordsTable) : null)
            ?? $this->tablePrefix
            ?? (new TierPrefixResolver())->resolvePrefix($moduleName);
        if (!TierRegistry::isValidPrefix((string) $prefix)) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix "%s".', $prefix));
        }

        $baseModule = str_contains($moduleName, '.') ? explode('.', $moduleName, 2)[1] : $moduleName;
        $hasValidRecordsTable = $effectiveRecordsTable !== null
            && $effectiveRecordsTable !== ''
            && SqlIdentifierValidator::isValid($effectiveRecordsTable);
        $hasValidBaseModule = SqlIdentifierValidator::isValid($baseModule);
        if (!$hasValidRecordsTable && !$hasValidBaseModule) {
            return ['table' => null, 'isDedicated' => false];
        }

        $candidates = [];
        if ($hasValidRecordsTable) {
            $candidates[] = $effectiveRecordsTable . '_co_owners';
        }
        if ($hasValidBaseModule) {
            $candidates[] = $prefix . 'mod_' . $baseModule . '_records_co_owners';
            $candidates[] = $prefix . 'mod_' . $baseModule . '_co_owners';
            if (!$hasValidRecordsTable) {
                $candidates[] = $baseModule . '_co_owners';
            }
        }

        foreach (array_values(array_unique($candidates)) as $candidate) {
            if ($this->tableExists($candidate)) {
                return ['table' => $candidate, 'isDedicated' => true];
            }
        }

        $centralTable = $prefix . 'core_record_co_owners';

        return ['table' => $this->tableExists($centralTable) ? $centralTable : null, 'isDedicated' => false];
    }

    /**
     * Builds insert SQL statement supporting SQLite and MySQL dialects.
     *
     * @param string $table       Target table name.
     * @param bool   $isDedicated Whether table is dedicated to module.
     * @param bool   $isStructure Whether owner is structure or user.
     * @return string
     */
    public function buildInsertSql(string $table, bool $isDedicated, bool $isStructure = false): string
    {
        $safeTable = SqlIdentifierValidator::quote($table);
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $clause = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';

        if ($isDedicated) {
            if (!$this->hasColumn($table, 'owner_type')) {
                return sprintf('%s %s (`record_id`, `user_id`) VALUES (:record_id, :user_id)', $clause, $safeTable);
            }
            $type = $isStructure ? "'structure'" : "'user'";
            $userCol = $isStructure ? 'NULL' : ':user_id';
            $structCol = $isStructure ? ':structure_id' : 'NULL';
            return sprintf(
                '%s %s (`record_id`, `owner_type`, `user_id`, `structure_id`) VALUES (:record_id, %s, %s, %s)',
                $clause,
                $safeTable,
                $type,
                $userCol,
                $structCol
            );
        }

        $valuesSql = $isStructure
            ? "(:module_name, :record_id, 'structure', NULL, :structure_id)"
            : "(:module_name, :record_id, 'user', :user_id, NULL)";

        return sprintf(
            '%s %s (`module_name`, `record_id`, `owner_type`, `user_id`, `structure_id`) VALUES %s',
            $clause,
            $safeTable,
            $valuesSql
        );
    }

    public function tableExists(string $tableName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }

        return SqlTableSchemaHelper::tableExists($this->pdo, $tableName);
    }

    public function hasColumn(string $tableName, string $column): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName) || !SqlIdentifierValidator::isValid($column)) {
            return false;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);

        return $cols === [] || isset($cols[$column]);
    }
}
