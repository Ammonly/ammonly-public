<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Infrastructure\Schema\RecordScopeIndex;
use App\Core\ModuleBuilder\Domain\Exception\ModuleBuilderException;
use App\Core\ModuleBuilder\Domain\Model\ModuleDefinitionDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFieldDto;
use App\Core\Sync\Domain\Policy\SharedRecordPolicy;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Pure SQL DDL builder for ModuleBuilder physical tables, companion tables, and columns.
 * Enforces MariaDB's 64-character identifier cap (max 54-char base table names) and hashed FK tokens.
 */
final readonly class PhysicalTableDdlBuilder
{
    public const int MAX_BASE_TABLE_NAME_LENGTH = 54;
    private const string SQL_INT_UNSIGNED = 'INT UNSIGNED';
    private const string SQL_BIGINT_UNSIGNED = 'BIGINT UNSIGNED';
    private const string SQLITE_CREATE_PREFIX = 'CREATE TABLE IF NOT EXISTS "%s" (';
    private const string SQLITE_RECORD_ID_COL = 'record_id INTEGER NOT NULL, ';
    private const string MYSQL_CREATE_PREFIX = 'CREATE TABLE IF NOT EXISTS `%s` (';
    private const string MYSQL_RECORD_ID_COL = '`record_id` %s NOT NULL, ';
    private const string MYSQL_USER_ID_PREFIX = '`user_id` ';
    private const string MYSQL_CREATED_AT_COL = '`created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), ';
    private const string MYSQL_FK_CASCADE = 'REFERENCES `%s` (`id`) ON DELETE CASCADE';
    private const string MYSQL_INNODB_TAIL = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    private const array SYSTEM_COLUMNS = [
        'id', 'created_at', 'updated_at', 'created_by', 'owner', 'co_owners', 'is_shared', 'special_access',
    ];

    public function isNonPhysicalField(ModuleFieldDto $field): bool
    {
        $byId = UiTypeId::tryFrom((int) ($field->uitypeId ?? 0));
        $resolved = $byId ?? UiTypeId::tryFromSlugOrCode($field->uitypeName);

        return $resolved !== null && !$resolved->isPhysicalColumn();
    }

    private const string SQL_TYPE_PATTERN =
        '/^(VARCHAR\(\d{1,4}\)|DECIMAL\(\d{1,2},\s*\d{1,2}\)'
        . '|(TINY|SMALL|MEDIUM|BIG)?INT(\(\d{1,2}\))?(\s+UNSIGNED)?'
        . '|INTEGER|(MEDIUM|LONG)?TEXT|FLOAT|DOUBLE|DATE|DATETIME(\(\d\))?|TIME|TIMESTAMP|JSON|BOOL(EAN)?)$/i';

    /** Validates base table identifier and enforces the 54-char limit required for companion tables. */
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

    /** Builds the CREATE TABLE DDL statement for a module base table. */
    public function buildCreateTableDdl(
        ModuleDefinitionDto $definition,
        bool $isSqlite,
        PDO|\Closure|null $pdo = null,
    ): string {
        $tableName = $definition->basicInfo->tableName;
        $this->assertValidBaseTableName($tableName);

        $defaultShared = SharedRecordPolicy::resolveDefaultForTier($tableName);
        $columnDefs = $this->buildAuditColumnDefs($isSqlite, $defaultShared);

        foreach ($definition->fields as $field) {
            if (
                in_array(strtolower($field->fieldKey), self::SYSTEM_COLUMNS, true)
                || $this->isNonPhysicalField($field)
            ) {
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

    /** Builds the CREATE TABLE DDL for a module's companion `_co_owners` table. */
    public function buildCreateCoOwnersTableDdl(
        string $tableName, bool $isSqlite, string $recordIdSqlType = self::SQL_INT_UNSIGNED,
    ): string {
        $this->assertValidBaseTableName($tableName);
        $coTable = $tableName . '_co_owners';
        if ($isSqlite) {
            return sprintf(
                self::SQLITE_CREATE_PREFIX . 'id INTEGER PRIMARY KEY AUTOINCREMENT, ' . self::SQLITE_RECORD_ID_COL
                . "owner_type TEXT NOT NULL DEFAULT 'user', user_id INTEGER NULL, "
                . 'structure_id INTEGER NULL, created_at DATETIME NOT NULL)',
                $coTable
            );
        }
        $t = $this->buildCoOwnerConstraintToken($tableName);
        return sprintf(
            self::MYSQL_CREATE_PREFIX . '`id` ' . self::SQL_BIGINT_UNSIGNED . ' NOT NULL AUTO_INCREMENT, '
            . self::MYSQL_RECORD_ID_COL . "`owner_type` ENUM('user', 'structure') NOT NULL DEFAULT 'user', "
            . self::MYSQL_USER_ID_PREFIX . self::SQL_INT_UNSIGNED . ' NULL DEFAULT NULL, '
            . '`structure_id` ' . self::SQL_INT_UNSIGNED . ' NULL DEFAULT NULL, ' . self::MYSQL_CREATED_AT_COL
            . 'PRIMARY KEY (`id`), UNIQUE KEY `uk_%s_co_user` (`record_id`, `owner_type`, `user_id`), '
            . 'UNIQUE KEY `uk_%s_co_structure` (`record_id`, `owner_type`, `structure_id`), '
            . 'KEY `idx_%s_co_user` (`user_id`, `record_id`), KEY `idx_%s_co_structure` (`structure_id`, `record_id`), '
            . 'CONSTRAINT `fk_%s_co_rec` FOREIGN KEY (`record_id`) '
            . self::MYSQL_FK_CASCADE . self::MYSQL_INNODB_TAIL,
            $coTable, $this->normalizeRecordIdSqlType($recordIdSqlType), $t, $t, $t, $t, $t, $tableName
        );
    }

    /** Builds the CREATE TABLE DDL for a module's dedicated `_relations` table (`UIType 7008`). */
    public function buildCreateRelationsTableDdl(
        string $tableName, bool $isSqlite, string $recordIdSqlType = self::SQL_INT_UNSIGNED,
    ): string {
        $this->assertValidBaseTableName($tableName);
        $relTable = $tableName . '_relations';
        if ($isSqlite) {
            return sprintf(
                self::SQLITE_CREATE_PREFIX . self::SQLITE_RECORD_ID_COL . 'field_key TEXT NOT NULL, '
                . 'target_module_id INTEGER NOT NULL, target_record_id INTEGER NOT NULL, '
                . 'PRIMARY KEY (record_id, field_key))',
                $relTable
            );
        }
        $t = $this->buildCoOwnerConstraintToken($tableName);
        return sprintf(
            self::MYSQL_CREATE_PREFIX . self::MYSQL_RECORD_ID_COL . '`field_key` VARCHAR(32) NOT NULL, '
            . '`target_module_id` SMALLINT UNSIGNED NOT NULL, `target_record_id` '
            . self::SQL_BIGINT_UNSIGNED . ' NOT NULL, PRIMARY KEY (`record_id`, `field_key`), '
            . 'KEY `idx_rel_%s_tgt` (`target_module_id`, `target_record_id`, `record_id`), '
            . 'KEY `idx_rel_%s_fld` (`field_key`, `target_module_id`, `target_record_id`, `record_id`), '
            . 'CONSTRAINT `fk_rel_%s_rec` FOREIGN KEY (`record_id`) '
            . self::MYSQL_FK_CASCADE . self::MYSQL_INNODB_TAIL,
            $relTable, $this->normalizeRecordIdSqlType($recordIdSqlType), $t, $t, $t, $tableName
        );
    }

    /** Builds the CREATE TABLE DDL for a module's dedicated `_favorites` table (`UIType 5002`). */
    public function buildCreateFavoritesTableDdl(
        string $tableName, bool $isSqlite, string $recordIdSqlType = self::SQL_INT_UNSIGNED,
    ): string {
        $this->assertValidBaseTableName($tableName);
        $favTable = $tableName . '_favorites';
        if ($isSqlite) {
            return sprintf(
                self::SQLITE_CREATE_PREFIX . self::SQLITE_RECORD_ID_COL . 'user_id INTEGER NOT NULL, '
                . 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (record_id, user_id))',
                $favTable
            );
        }
        $t = $this->buildCoOwnerConstraintToken($tableName);
        return sprintf(
            self::MYSQL_CREATE_PREFIX . self::MYSQL_RECORD_ID_COL
            . self::MYSQL_USER_ID_PREFIX . self::SQL_INT_UNSIGNED . ' NOT NULL, '
            . self::MYSQL_CREATED_AT_COL . 'PRIMARY KEY (`record_id`, `user_id`), '
            . 'KEY `idx_%s_fav_usr` (`user_id`, `record_id`), '
            . 'CONSTRAINT `fk_%s_fav_rec` FOREIGN KEY (`record_id`) '
            . self::MYSQL_FK_CASCADE . self::MYSQL_INNODB_TAIL,
            $favTable, $this->normalizeRecordIdSqlType($recordIdSqlType), $t, $t, $tableName
        );
    }

    /** Builds the CREATE TABLE DDL for a module's dedicated `_reads` timeline read-watermark table. */
    public function buildCreateReadsTableDdl(
        string $tableName, bool $isSqlite, string $recordIdSqlType = self::SQL_INT_UNSIGNED,
    ): string {
        $this->assertValidBaseTableName($tableName);
        $readsTable = $tableName . '_reads';
        if ($isSqlite) {
            return sprintf(
                self::SQLITE_CREATE_PREFIX . self::SQLITE_RECORD_ID_COL . 'user_id INTEGER NOT NULL, '
                . 'last_read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (record_id, user_id))',
                $readsTable
            );
        }
        $t = $this->buildCoOwnerConstraintToken($tableName);
        return sprintf(
            self::MYSQL_CREATE_PREFIX . self::MYSQL_RECORD_ID_COL
            . self::MYSQL_USER_ID_PREFIX . self::SQL_INT_UNSIGNED . ' NOT NULL, '
            . '`last_read_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), '
            . 'PRIMARY KEY (`record_id`, `user_id`), '
            . 'KEY `idx_%s_rd_usr` (`user_id`, `record_id`), '
            . 'CONSTRAINT `fk_%s_rd_rec` FOREIGN KEY (`record_id`) '
            . self::MYSQL_FK_CASCADE . self::MYSQL_INNODB_TAIL,
            $readsTable, $this->normalizeRecordIdSqlType($recordIdSqlType), $t, $t, $tableName
        );
    }

    /** Builds the CREATE TABLE DDL for a module's dedicated `_shared` emails table (`UIType 7009`). */
    public function buildCreateSharedEmailsTableDdl(
        string $tableName, bool $isSqlite, string $recordIdSqlType = self::SQL_INT_UNSIGNED,
    ): string {
        $this->assertValidBaseTableName($tableName);
        $sharedTable = $tableName . '_shared';
        if ($isSqlite) {
            return sprintf(
                self::SQLITE_CREATE_PREFIX . 'id INTEGER PRIMARY KEY AUTOINCREMENT, ' . self::SQLITE_RECORD_ID_COL
                . "email TEXT NOT NULL, first_name TEXT NOT NULL DEFAULT '', last_name TEXT NOT NULL DEFAULT '', "
                . 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE (record_id, email))',
                $sharedTable
            );
        }
        $t = $this->buildCoOwnerConstraintToken($tableName);
        return sprintf(
            self::MYSQL_CREATE_PREFIX . '`id` ' . self::SQL_BIGINT_UNSIGNED . ' NOT NULL AUTO_INCREMENT, '
            . self::MYSQL_RECORD_ID_COL . '`email` VARCHAR(190) NOT NULL, '
            . "`first_name` VARCHAR(128) NOT NULL DEFAULT '', `last_name` VARCHAR(128) NOT NULL DEFAULT '', "
            . self::MYSQL_CREATED_AT_COL . 'PRIMARY KEY (`id`), UNIQUE KEY `uk_%s_shr` (`record_id`, `email`), '
            . 'KEY `idx_%s_shr_eml` (`email`, `record_id`), '
            . 'CONSTRAINT `fk_%s_shr_rec` FOREIGN KEY (`record_id`) '
            . self::MYSQL_FK_CASCADE . self::MYSQL_INNODB_TAIL,
            $sharedTable, $this->normalizeRecordIdSqlType($recordIdSqlType), $t, $t, $t, $tableName
        );
    }

    private function normalizeRecordIdSqlType(string $recordIdSqlType): string
    {
        $upper = strtoupper(trim($recordIdSqlType));
        if ($upper === '') {
            return self::SQL_INT_UNSIGNED;
        }
        $width = match (true) {
            str_contains($upper, 'TINYINT')   => 'TINYINT',
            str_contains($upper, 'SMALLINT')  => 'SMALLINT',
            str_contains($upper, 'MEDIUMINT') => 'MEDIUMINT',
            str_contains($upper, 'BIGINT')    => 'BIGINT',
            default                           => 'INT',
        };

        return str_contains($upper, 'UNSIGNED') ? ($width . ' UNSIGNED') : $width;
    }

    /**
     * Generates a deterministic tier-scoped constraint token (<= 23 chars) including an 8-char SHA-256 hash.
     */
    public function buildCoOwnerConstraintToken(string $tableName): string
    {
        $lower = strtolower($tableName);
        $parsed = TierRegistry::parseTableName($lower);
        $prefix = $parsed !== null ? $parsed['prefix'] : TierRegistry::extractTablePrefix($lower);
        $tierCode = $prefix !== null ? rtrim($prefix, '_') : 'g';
        $rest = $prefix !== null ? substr($lower, strlen($prefix)) : $lower;
        if (str_starts_with($rest, 'mod_')) {
            $rest = substr($rest, 4);
        }
        $stripped = preg_replace('/_records$/', '', $rest) ?? $rest;
        $hash = substr(hash('sha256', $lower), 0, 8);
        $maxSlugLen = min(10, max(1, 23 - strlen($tierCode) - strlen($hash) - 2));
        $slug = trim(substr(preg_replace('/[^a-z0-9_]/', '', $stripped) ?? '', 0, $maxSlugLen), '_');

        return $slug !== '' ? "{$tierCode}_{$slug}_{$hash}" : "{$tierCode}_{$hash}";
    }

    /**
     * Formats physical column definition string with strict identifier and SQL type validation.
     */
    public function buildColumnDefinition(
        ModuleFieldDto $field,
        bool $isSqlite,
        PDO|\Closure|null $pdo = null,
    ): string {
        $name = $field->fieldKey;
        if (!SqlIdentifierValidator::isValid($name)) {
            throw new ModuleBuilderException("Invalid column identifier: {$name}");
        }
        $sqlType = $this->resolveSqlType($field->sqlType, $isSqlite);

        $defaultClause = '';
        if ($field->defaultValue !== null && $field->defaultValue !== '') {
            $quoted = match (true) {
                $pdo instanceof PDO => (string) $pdo->quote($field->defaultValue),
                $pdo instanceof \Closure => (string) $pdo($field->defaultValue),
                default => "'" . str_replace("'", "''", $field->defaultValue) . "'",
            };
            $defaultClause = ' DEFAULT ' . $quoted;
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
