<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\RecordScopeIndex;
use App\Core\ModuleBuilder\Domain\Exception\ModuleBuilderException;
use App\Core\ModuleBuilder\Domain\Model\ModuleDefinitionDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFieldDto;
use App\Core\Sync\Domain\Policy\SharedRecordPolicy;
use PDO;

/**
 * Pure SQL DDL builder for ModuleBuilder physical tables, co-owner tables, and columns.
 *
 * Enforces MariaDB's 64-character identifier cap (max 54-char base table names so `_co_owners`
 * fits within 64 chars) and generates collision-free tier-prefixed hashed FK/index constraint names.
 *
 * @package App\Core\ModuleBuilder\Application\Service
 */
final readonly class PhysicalTableDdlBuilder
{
    public const int MAX_BASE_TABLE_NAME_LENGTH = 54;

    private const array SYSTEM_COLUMNS = [
        'id', 'created_at', 'updated_at', 'created_by', 'owner', 'co_owners', 'is_shared', 'special_access',
    ];

    private const string SQL_TYPE_PATTERN =
        '/^(VARCHAR\(\d{1,4}\)|DECIMAL\(\d{1,2},\s*\d{1,2}\)'
        . '|(TINY|SMALL|MEDIUM|BIG)?INT(\(\d{1,2}\))?(\s+UNSIGNED)?'
        . '|INTEGER|(MEDIUM|LONG)?TEXT|FLOAT|DOUBLE|DATE|DATETIME(\(\d\))?|TIME|TIMESTAMP|JSON|BOOL(EAN)?)$/i';

    /**
     * Validates base table identifier and enforces the 54-char limit required for `_co_owners`.
     *
     * @throws ModuleBuilderException On empty, invalid, or overly long table name.
     */
    public function assertValidBaseTableName(string $tableName): void
    {
        if ($tableName === '' || !SqlIdentifierValidator::isValid($tableName)) {
            throw new ModuleBuilderException('Cannot create table: invalid or empty table_name.');
        }

        if (strlen($tableName) > self::MAX_BASE_TABLE_NAME_LENGTH) {
            throw new ModuleBuilderException(sprintf(
                'Table name "%s" exceeds the maximum length of %d characters for _co_owners companion table.',
                $tableName,
                self::MAX_BASE_TABLE_NAME_LENGTH
            ));
        }
    }

    /**
     * Builds the CREATE TABLE DDL statement for a module base table.
     */
    public function buildCreateTableDdl(ModuleDefinitionDto $definition, bool $isSqlite, PDO $pdo): string
    {
        $tableName = $definition->basicInfo->tableName;
        $this->assertValidBaseTableName($tableName);

        $defaultShared = SharedRecordPolicy::resolveDefaultForTier($tableName);
        $columnDefs = $this->buildAuditColumnDefs($isSqlite, $defaultShared);

        foreach ($definition->fields as $field) {
            if (in_array(strtolower($field->fieldKey), self::SYSTEM_COLUMNS, true)) {
                continue;
            }
            $columnDefs[] = $this->buildColumnDefinition($field, $isSqlite, $pdo);
        }

        if (!$isSqlite) {
            $columnDefs[] = 'PRIMARY KEY (`id`)';
            $columnDefs[] = 'KEY `idx_owner` (`owner`)';
            $columnDefs[] = RecordScopeIndex::keyDefinition($tableName);
        }

        return sprintf(
            'CREATE TABLE IF NOT EXISTS %s (%s)%s',
            $isSqlite ? "\"{$tableName}\"" : "`{$tableName}`",
            implode(', ', $columnDefs),
            $isSqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /**
     * Builds the CREATE TABLE DDL for a module's companion `_co_owners` table.
     *
     * Uses tier prefix + slug + 8-char SHA-256 hash in FK/index constraint names to guarantee
     * database-wide uniqueness across tiers and similar module names (preventing MariaDB errno 121).
     */
    public function buildCreateCoOwnersTableDdl(string $tableName, bool $isSqlite): string
    {
        $this->assertValidBaseTableName($tableName);
        $coTable = $tableName . '_co_owners';
        if ($isSqlite) {
            return sprintf(
                'CREATE TABLE IF NOT EXISTS "%s" ('
                . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
                . 'record_id INTEGER NOT NULL, '
                . "owner_type TEXT NOT NULL DEFAULT 'user', "
                . 'user_id INTEGER NULL, '
                . 'structure_id INTEGER NULL, '
                . 'created_at DATETIME NOT NULL'
                . ')',
                $coTable
            );
        }

        $token = $this->buildCoOwnerConstraintToken($tableName);

        return sprintf(
            'CREATE TABLE IF NOT EXISTS `%s` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`record_id` INT UNSIGNED NOT NULL, '
            . "`owner_type` ENUM('user', 'structure') NOT NULL DEFAULT 'user', "
            . '`user_id` INT UNSIGNED NULL DEFAULT NULL, '
            . '`structure_id` INT UNSIGNED NULL DEFAULT NULL, '
            . '`created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), '
            . 'PRIMARY KEY (`id`), '
            . 'UNIQUE KEY `uk_%s_co_user` (`record_id`, `owner_type`, `user_id`), '
            . 'UNIQUE KEY `uk_%s_co_structure` (`record_id`, `owner_type`, `structure_id`), '
            . 'KEY `idx_%s_co_user` (`user_id`, `record_id`), '
            . 'KEY `idx_%s_co_structure` (`structure_id`, `record_id`), '
            . 'CONSTRAINT `fk_%s_co_rec` FOREIGN KEY (`record_id`) '
            . 'REFERENCES `%s` (`id`) ON DELETE CASCADE'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            $coTable,
            $token,
            $token,
            $token,
            $token,
            $token,
            $tableName
        );
    }

    /**
     * Generates a deterministic tier-scoped constraint token (<= 23 chars) including an 8-char SHA-256 hash.
     */
    public function buildCoOwnerConstraintToken(string $tableName): string
    {
        $lower = strtolower($tableName);
        $tierCode = preg_match('/^([a-z]+)_/', $lower, $m) === 1 ? substr($m[1], 0, 2) : 'g';
        $stripped = preg_replace('/^[a-z]+_(?:mod_)?/', '', $lower) ?? $lower;
        $stripped = preg_replace('/_records$/', '', $stripped) ?? $stripped;
        $slug = trim(substr(preg_replace('/[^a-z0-9_]/', '', $stripped) ?? '', 0, 10), '_');
        $hash = substr(hash('sha256', $lower), 0, 8);

        return $slug !== '' ? "{$tierCode}_{$slug}_{$hash}" : "{$tierCode}_{$hash}";
    }

    /**
     * Formats physical column definition string with strict identifier and SQL type validation.
     */
    public function buildColumnDefinition(ModuleFieldDto $field, bool $isSqlite, PDO $pdo): string
    {
        $name = $field->fieldKey;
        if (!SqlIdentifierValidator::isValid($name)) {
            throw new ModuleBuilderException("Invalid column identifier: {$name}");
        }
        $sqlType = $this->resolveSqlType($field->sqlType, $isSqlite);

        $defaultClause = '';
        if ($field->defaultValue !== null && $field->defaultValue !== '') {
            $defaultClause = ' DEFAULT ' . $pdo->quote($field->defaultValue);
        }

        return sprintf($isSqlite ? '"%s" %s NULL%s' : '`%s` %s NULL%s', $name, $sqlType, $defaultClause);
    }

    /**
     * Validates SQL column type against allowlist and maps to SQLite affinity when needed.
     */
    public function resolveSqlType(string $sqlType, bool $isSqlite): string
    {
        $trimmed = trim($sqlType);
        if (preg_match(self::SQL_TYPE_PATTERN, $trimmed) !== 1) {
            throw new ModuleBuilderException("Disallowed SQL column type: {$sqlType}");
        }

        return $isSqlite ? $this->mapToSqliteType(strtoupper($trimmed)) : $trimmed;
    }

    /** @return list<string> */
    private function buildAuditColumnDefs(bool $isSqlite, int $defaultShared): array
    {
        if ($isSqlite) {
            return [
                'id INTEGER PRIMARY KEY AUTOINCREMENT',
                'created_at DATETIME NOT NULL',
                'updated_at DATETIME NOT NULL',
                'created_by INTEGER NOT NULL DEFAULT 1',
                'owner INTEGER NOT NULL DEFAULT 1',
                'co_owners TEXT NULL',
                'is_shared INTEGER NOT NULL DEFAULT ' . $defaultShared,
                'special_access INTEGER NOT NULL DEFAULT 1',
            ];
        }

        return [
            '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT',
            '`created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)',
            '`updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)',
            '`created_by` INT UNSIGNED NOT NULL DEFAULT 1',
            '`owner` INT UNSIGNED NOT NULL DEFAULT 1',
            '`co_owners` JSON NULL DEFAULT NULL',
            '`is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT ' . $defaultShared,
            '`special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1',
        ];
    }

    private function mapToSqliteType(string $upper): string
    {
        if (str_contains($upper, 'INT')) {
            return 'INTEGER';
        }
        if (str_contains($upper, 'DECIMAL') || str_contains($upper, 'FLOAT') || str_contains($upper, 'DOUBLE')) {
            return 'NUMERIC';
        }

        return (str_contains($upper, 'DATE') || str_contains($upper, 'TIME')) ? 'DATETIME' : 'TEXT';
    }
}
