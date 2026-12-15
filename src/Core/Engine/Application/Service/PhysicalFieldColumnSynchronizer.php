<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Service\PhysicalFieldColumnSynchronizerInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Ensures physical database table columns exist when new field definitions are created.
 *
 * Enforces strict SQL column type allowlisting, centralized identifier quoting, and CBAC
 * authorization checks before executing ALTER TABLE DDL statements.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class PhysicalFieldColumnSynchronizer implements PhysicalFieldColumnSynchronizerInterface
{
    private const string MODULE_SYSTEM_MODULES = 'system_modules';
    private const string ACTION_MANAGE_FIELDS = 'manage_fields';
    private const string TOOL_MODULE_BUILDER = 'module_builder';
    private const string SIMPLE_TYPES_PATTERN =
        '/^(?:(?:MEDIUM|LONG)?TEXT|DATE|(?:DATETIME|TIME|TIMESTAMP)(?:\([0-6]\))?|JSON|BOOL(?:EAN)?)$/D';
    private const string INTEGER_TYPES_PATTERN =
        '/^(?:TINY|SMALL|MEDIUM|BIG)?INT(?:\((\d{1,2})\))?(?:\s+UNSIGNED)?$/D';

    private string $tablePrefix;

    /**
     * PhysicalFieldColumnSynchronizer constructor.
     *
     * @param PDO                  $pdo             Database connection.
     * @param string|null          $tablePrefix     Optional canonical tier table prefix (p_, h_, c_, s_).
     * @param PermissionGuard|null $permissionGuard Optional CBAC guard enforcing field schema permissions.
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolved);
        if ($tier === null || $tier->prefix() !== $resolved) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Allowed prefixes: p_, h_, c_, s_.', $resolved)
            );
        }

        $this->tablePrefix = $tier->prefix();
    }

    /**
     * Validates a SQL column type string against a strict allowlist with safe numeric bounds.
     *
     * @throws InvalidArgumentException When the SQL column type is malformed, out of bounds, or unsafe.
     */
    public static function assertSafeSqlType(string $dbType): string
    {
        if (preg_match('/[\r\n\0;]/', $dbType) === 1) {
            throw new InvalidArgumentException(sprintf('Invalid or unsafe SQL column type "%s".', $dbType));
        }

        $normalized = (string) preg_replace('/\s+/', ' ', strtoupper(trim($dbType)));
        if ($normalized === '' || !self::isAllowedSqlType($normalized)) {
            throw new InvalidArgumentException(sprintf('Invalid or unsafe SQL column type "%s".', $dbType));
        }

        return $normalized;
    }

    /**
     * Synchronizes physical column definition in module table for a new field.
     *
     * @param int                    $moduleId     Target module ID.
     * @param string                 $fieldKey     Field machine key / column name.
     * @param int                    $uitypeId     Field UiType ID.
     * @param string|null            $defaultValue Optional default value.
     * @param PermissionContext|null $context      Optional actor security context.
     * @return bool True if column was created or already existed.
     */
    public function ensureColumnExists(
        int $moduleId,
        string $fieldKey,
        int $uitypeId,
        ?string $defaultValue = null,
        ?PermissionContext $context = null
    ): bool {
        $this->assertAuthorized($context);

        if (in_array($uitypeId, [1010, 7010], true)) {
            return true;
        }

        $tableName = SqlIdentifierValidator::isValid($fieldKey) ? $this->resolveModuleTableName($moduleId) : '';
        if ($tableName === '' || !SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }

        if ($uitypeId === 6013) {
            $linkSync = new TagLinkSynchronizer($this->pdo, $this->tablePrefix);
            $linkTable = $linkSync->resolveModuleTagLinkTable($moduleId);
            if ($linkTable !== '') {
                $linkSync->ensureModuleTagLinkTable($linkTable);
            }
        }

        return SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $fieldKey)
            || $this->executeAlterTableAddColumn(
                $tableName,
                $fieldKey,
                $this->resolveDbTypeForUiType($uitypeId),
                $defaultValue
            );
    }

    /**
     * Synchronizes physical column definition from field payload.
     *
     * @param array<string, mixed>   $fieldData Field metadata payload.
     * @param PermissionContext|null $context   Optional actor security context.
     * @return bool True if column was created or already existed.
     */
    public function synchronizeColumn(array $fieldData, ?PermissionContext $context = null): bool
    {
        $moduleId = (int) ($fieldData['module_id'] ?? 0);
        $fieldKey = (string) ($fieldData['field_key'] ?? '');
        $uitypeId = (int) ($fieldData['uitype_id'] ?? 0);
        $default = isset($fieldData['default_value']) ? (string) $fieldData['default_value'] : null;

        return $this->ensureColumnExists($moduleId, $fieldKey, $uitypeId, $default, $context);
    }

    private function assertAuthorized(?PermissionContext $context): void
    {
        if ($this->permissionGuard === null && $context === null) {
            return;
        }

        if ($context === null || !$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired(self::MODULE_SYSTEM_MODULES);
        }

        $guard = $this->permissionGuard ?? new PermissionGuard(
            profileRepo: new SqlProfilePermissionRepository($this->pdo, tablePrefix: $this->tablePrefix)
        );
        $allowed = $guard->canAction($context, self::ACTION_MANAGE_FIELDS, self::MODULE_SYSTEM_MODULES)
            || $guard->canTool($context, self::TOOL_MODULE_BUILDER);

        if (!$allowed) {
            throw PermissionDeniedException::superuserRequired(self::MODULE_SYSTEM_MODULES);
        }
    }

    private static function isAllowedSqlType(string $upper): bool
    {
        if (preg_match(self::SIMPLE_TYPES_PATTERN, $upper) === 1) {
            return true;
        }
        if (preg_match(self::INTEGER_TYPES_PATTERN, $upper, $intMatch) === 1) {
            $width = $intMatch[1] ?? '';

            return $width === '' || ((int) $width >= 1 && (int) $width <= 20);
        }

        return self::isAllowedParameterizedType($upper);
    }

    private static function isAllowedParameterizedType(string $upper): bool
    {
        $isAllowed = false;
        if (preg_match('/^VARCHAR\((\d{1,5})\)$/D', $upper, $m) === 1) {
            $len = (int) $m[1];
            $isAllowed = $len >= 1 && $len <= 16383;
        } elseif (preg_match('/^CHAR\((\d{1,3})\)$/D', $upper, $m) === 1) {
            $len = (int) $m[1];
            $isAllowed = $len >= 1 && $len <= 255;
        } elseif (preg_match('/^DECIMAL\((\d{1,2}),\s*(\d{1,2})\)$/D', $upper, $m) === 1) {
            $precision = (int) $m[1];
            $scale = (int) $m[2];
            $isAllowed = $precision >= 1 && $precision <= 65 && $scale >= 0 && $scale <= 30 && $scale <= $precision;
        }

        return $isAllowed;
    }

    /**
     * Resolves physical table name for target module.
     */
    private function resolveModuleTableName(int $moduleId): string
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $stmt = $this->pdo->prepare("SELECT `table_name` FROM {$table} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $moduleId]);
        $name = $stmt->fetchColumn();

        return ($name !== false && is_string($name)) ? trim($name) : '';
    }

    /**
     * Resolves physical SQL data type from core UiType metadata.
     */
    private function resolveDbTypeForUiType(int $uitypeId): string
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_uitype_records');
        $stmt = $this->pdo->prepare("SELECT `db_type` FROM {$table} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $uitypeId]);
        $type = $stmt->fetchColumn();

        if ($type !== false && is_string($type) && trim($type) !== '') {
            return self::assertSafeSqlType($type);
        }

        return match ($uitypeId) {
            1002, 6011, 6013 => 'TEXT',
            2001, 7001, 7002, 7003, 7004, 7005, 7007 => 'INT UNSIGNED',
            2002, 3001 => 'DECIMAL(15,2)',
            4001 => 'DATE',
            4002 => 'DATETIME',
            5001, 5002, 5003, 5004 => 'TINYINT(1)',
            default => 'VARCHAR(255)',
        };
    }

    /**
     * Executes the ALTER TABLE statement adding the new column.
     */
    private function executeAlterTableAddColumn(
        string $tableName,
        string $columnName,
        string $dbType,
        ?string $defaultValue
    ): bool {
        $safeDbType = self::assertSafeSqlType($dbType);
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safeCol = SqlIdentifierValidator::quote($columnName);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sqlType = $driver === 'sqlite' ? $this->mapSqliteType($safeDbType) : $safeDbType;

        $defaultClause = '';
        if ($defaultValue !== null && $defaultValue !== '') {
            $defaultClause = ' DEFAULT ' . $this->pdo->quote($defaultValue);
        }

        $sql = sprintf('ALTER TABLE %s ADD COLUMN %s %s NULL%s', $safeTable, $safeCol, $sqlType, $defaultClause);

        try {
            $this->pdo->exec($sql);
            SqlTableSchemaHelper::resetCache();

            return true;
        } catch (PDOException $e) {
            error_log('[PhysicalFieldColumnSynchronizer] Column creation failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Maps MySQL data type to SQLite affinity.
     */
    private function mapSqliteType(string $type): string
    {
        $upper = strtoupper($type);

        return match (true) {
            str_contains($upper, 'INT'),
            str_contains($upper, 'BOOL') => 'INTEGER',
            str_contains($upper, 'DECIMAL') => 'NUMERIC',
            str_contains($upper, 'DATE'),
            str_contains($upper, 'TIME') => 'DATETIME',
            default => 'TEXT',
        };
    }
}
