<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlEngineMetadataAndDdlRepository;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use InvalidArgumentException;
use PDO;

/**
 * Engine responsible for dynamically building and altering MariaDB tables
 * for module line-item records (e.g. `t2_mod_{module}_line_items`).
 */
final readonly class LineItemsSchemaEngine
{
    private const string SQL_TYPE_PATTERN =
        '/^(VARCHAR\(\d{1,4}\)|DECIMAL\(\d{1,2},\s*\d{1,2}\)'
        . '|(TINY|SMALL|MEDIUM|BIG)?INT(\(\d{1,2}\))?(\s+UNSIGNED)?'
        . '|INTEGER|(MEDIUM|LONG)?TEXT|FLOAT|DOUBLE|DATE|DATETIME(\(\d\))?|TIME|TIMESTAMP|JSON|BOOL(EAN)?)$/i';
    private const string RECORDS_SUFFIX = '_records';
    private const string LINE_ITEMS_SUFFIX = '_line_items';
    private const string DEFAULT_UNIT = 'pcs';
    private const string FALLBACK_CURRENCY = '';

    public function __construct(
        private PDO $pdo,
        private ?InstanceContextManagerInterface $instanceContext = null,
        private ?PDO $userPdo = null,
        private ?PermissionGuard $permissionGuard = null
    ) {
    }

    /**
     * Exposes the injected permission guard for sibling line-item services (null fails closed).
     */
    public function getPermissionGuard(): ?PermissionGuard
    {
        return $this->permissionGuard;
    }

    /**
     * Resolves the active database connection (honoring remote instance context when configured).
     */
    public function resolveConnection(): PDO
    {
        return $this->getPdo();
    }

    /**
     * Validates a base `*_records` table name and derives its canonical `*_line_items` table name.
     */
    public static function deriveLineItemsTableName(string $baseTableName): string
    {
        if ($baseTableName === '') {
            throw new InvalidArgumentException('Module does not have a base table.');
        }

        SqlIdentifierValidator::assertIdentifier($baseTableName, 'base table name');
        $hasValidSuffix = strlen($baseTableName) > strlen(self::RECORDS_SUFFIX)
            && str_ends_with($baseTableName, self::RECORDS_SUFFIX);
        if (!$hasValidSuffix) {
            throw new InvalidArgumentException(sprintf(
                'Base table "%s" must end with "%s" to derive a line items table.',
                $baseTableName,
                self::RECORDS_SUFFIX
            ));
        }

        $lineItemsTableName = (string) preg_replace('/_records$/', self::LINE_ITEMS_SUFFIX, $baseTableName);
        SqlIdentifierValidator::assertIdentifier($lineItemsTableName, 'line items table name');

        return $lineItemsTableName;
    }

    private function getPdo(): PDO
    {
        if ($this->instanceContext !== null && $this->instanceContext->isRemote() && $this->userPdo !== null) {
            return $this->userPdo;
        }

        return $this->pdo;
    }

    /**
     * Provisions the base line items table for a given module if it does not exist.
     */
    public function provisionBaseLineItemsTable(
        int $moduleId,
        string $moduleTableName,
        string $moduleName,
        ?PermissionContext $context = null
    ): void {
        $this->assertBuilderAuthorized($context);
        if ($moduleId <= 0) {
            return;
        }

        $lineItemsTableName = self::deriveLineItemsTableName($moduleTableName);
        $quotedInvTable = SqlIdentifierValidator::quote($lineItemsTableName);
        $quotedBaseTable = SqlIdentifierValidator::quote($moduleTableName);
        $safeModSlug = strtolower((string) preg_replace('/\W/', '_', $moduleName));
        $fkIdentifier = substr('fk_' . trim($safeModSlug, '_') . '_inv_record', 0, 64);
        $quotedFk = SqlIdentifierValidator::quote($fkIdentifier);
        $defaultUnit = self::DEFAULT_UNIT;
        $defaultCurrency = $this->resolveSafeSqlCurrencyDefault();

        $sql = "CREATE TABLE IF NOT EXISTS {$quotedInvTable} (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `record_id` INT UNSIGNED NOT NULL COMMENT 'FK to base module record',
            `item_id` INT UNSIGNED NULL DEFAULT NULL COMMENT 'FK to product/service record',
            `sort_order` INT UNSIGNED NOT NULL DEFAULT 10,
            `group_name` VARCHAR(128) NULL DEFAULT NULL,
            `item_type` VARCHAR(32) NOT NULL DEFAULT 'product',
            `item_name` VARCHAR(255) NOT NULL DEFAULT '',
            `unit` VARCHAR(32) NOT NULL DEFAULT '{$defaultUnit}',
            `currency` VARCHAR(10) NOT NULL DEFAULT '{$defaultCurrency}',
            `exchange_rate` DECIMAL(18, 8) NOT NULL DEFAULT 1.00000000,
            `currency_rate_date` DATE NULL DEFAULT NULL,
            `currency_table_no` VARCHAR(64) NULL DEFAULT NULL,
            `quantity` DECIMAL(18, 4) NOT NULL DEFAULT 1.0000,
            `unit_price` DECIMAL(28, 8) NOT NULL DEFAULT 0.00000000,
            `discount_percent` DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
            `discount_amount` DECIMAL(28, 8) NOT NULL DEFAULT 0.00000000,
            `discount_mode` VARCHAR(20) NOT NULL DEFAULT 'individual',
            `discount_type` VARCHAR(32) NOT NULL DEFAULT 'percentage',
            `discount_snapshot_json` JSON NULL DEFAULT NULL,
            `price_after_discount` DECIMAL(28, 8) NOT NULL DEFAULT 0.00000000,
            `purchase_cost` DECIMAL(28, 8) NOT NULL DEFAULT 0.00000000,
            `margin_percent` DECIMAL(8, 2) NOT NULL DEFAULT 0.00,
            `margin_amount` DECIMAL(28, 8) NOT NULL DEFAULT 0.00000000,
            `net_amount` DECIMAL(28, 8) NOT NULL DEFAULT 0.00000000,
            `tax_percent` DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
            `tax_amount` DECIMAL(28, 8) NOT NULL DEFAULT 0.00000000,
            `tax_mode` VARCHAR(20) NOT NULL DEFAULT 'individual',
            `tax_rate_id` INT UNSIGNED NULL DEFAULT NULL,
            `tax_code` VARCHAR(32) NULL DEFAULT NULL,
            `gross_amount` DECIMAL(28, 8) NOT NULL DEFAULT 0.00000000,
            `comment` TEXT NULL DEFAULT NULL,
            `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
            `created_by` INT UNSIGNED NOT NULL,
            `owner` INT UNSIGNED NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_inv_record_id` (`record_id`),
            KEY `idx_inv_item_id` (`item_id`),
            KEY `idx_inv_record_sort` (`record_id`, `sort_order`, `id`),
            KEY `idx_inv_record_group` (`record_id`, `group_name`),
            KEY `idx_inv_tax_rate` (`tax_rate_id`),
            CONSTRAINT {$quotedFk} FOREIGN KEY (`record_id`)
                REFERENCES {$quotedBaseTable} (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

        (new SqlEngineMetadataAndDdlRepository($this->getPdo()))->applySchemaDdl($sql);
    }

    /**
     * Adds a dynamic column to the line items table.
     */
    public function addLineItemsColumn(
        string $lineItemsTableName,
        string $columnName,
        string $sqlType,
        ?PermissionContext $context = null
    ): void {
        $this->assertBuilderAuthorized($context);
        $quotedTable = $this->quoteLineItemsTable($lineItemsTableName);
        $quotedColumn = SqlIdentifierValidator::quote($columnName);
        $safeType = $this->assertSafeSqlType($sqlType);

        $sql = "ALTER TABLE {$quotedTable} ADD COLUMN {$quotedColumn} {$safeType} NULL DEFAULT NULL;";
        (new SqlEngineMetadataAndDdlRepository($this->getPdo()))->applySchemaDdl($sql);
    }

    /**
     * Drops a dynamic column from the line items table.
     */
    public function dropLineItemsColumn(
        string $lineItemsTableName,
        string $columnName,
        ?PermissionContext $context = null
    ): void {
        $this->assertBuilderAuthorized($context);
        $quotedTable = $this->quoteLineItemsTable($lineItemsTableName);
        $quotedColumn = SqlIdentifierValidator::quote($columnName);

        $sql = "ALTER TABLE {$quotedTable} DROP COLUMN {$quotedColumn};";
        (new SqlEngineMetadataAndDdlRepository($this->getPdo()))->applySchemaDdl($sql);
    }

    private function assertBuilderAuthorized(?PermissionContext $context): void
    {
        if (
            $this->permissionGuard === null
            || $context === null
            || !$context->isAuthenticated()
            || !$this->permissionGuard->canTool($context, 'module_builder')
        ) {
            throw PermissionDeniedException::superuserRequired('module_builder');
        }
    }

    private function quoteLineItemsTable(string $lineItemsTableName): string
    {
        SqlIdentifierValidator::assertIdentifier($lineItemsTableName, 'line items table name');
        if (
            strlen($lineItemsTableName) <= strlen(self::LINE_ITEMS_SUFFIX)
            || !str_ends_with($lineItemsTableName, self::LINE_ITEMS_SUFFIX)
        ) {
            throw new InvalidArgumentException(
                sprintf('Line items table "%s" must end with "%s".', $lineItemsTableName, self::LINE_ITEMS_SUFFIX)
            );
        }

        return SqlIdentifierValidator::quote($lineItemsTableName);
    }

    private function resolveSafeSqlCurrencyDefault(): string
    {
        $resolved = LineItemExchangeRateResolver::resolveConfiguredBaseCurrency(null, $this->getPdo());

        return preg_match('/^[A-Z]{3}$/D', $resolved) === 1 ? $resolved : self::FALLBACK_CURRENCY;
    }

    private function assertSafeSqlType(string $sqlType): string
    {
        $trimmed = trim($sqlType);
        if ($trimmed === '' || preg_match(self::SQL_TYPE_PATTERN, $trimmed) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid or unsafe SQL column type "%s".', $sqlType));
        }

        return strtoupper($trimmed);
    }
}
