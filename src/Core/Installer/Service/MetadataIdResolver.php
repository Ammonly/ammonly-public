<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use PDO;

/**
 * Resolves instance-local metadata surrogate IDs strictly by unique logical `name`.
 *
 * Used during installation, updates, and catalog reconciliation so modules and UiTypes
 * never depend on hardcoded numeric IDs or artificial `>= 10000` floors.
 *
 * @package App\Core\Installer\Service
 */
final readonly class MetadataIdResolver
{
    /**
     * Resolves a module's local primary key by its unique machine name.
     */
    public static function resolveModuleId(PDO $pdo, string $tablePrefix, string $moduleName): ?int
    {
        return self::resolveByName($pdo, $tablePrefix . 'core_module_records', 'name', $moduleName);
    }

    /**
     * Resolves a UiType's local primary key by its unique machine name.
     */
    public static function resolveUiTypeId(PDO $pdo, string $tablePrefix, string $uitypeName): ?int
    {
        return self::resolveByName($pdo, $tablePrefix . 'core_uitype_records', 'name', $uitypeName);
    }

    /**
     * Resolves a picklist's local primary key by its unique machine name.
     */
    public static function resolvePicklistId(PDO $pdo, string $tablePrefix, string $picklistName): ?int
    {
        return self::resolveByName($pdo, $tablePrefix . 'core_picklist_records', 'name', $picklistName);
    }

    private static function resolveByName(PDO $pdo, string $table, string $column, string $name): ?int
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            return null;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $quotedColumn = SqlIdentifierValidator::quote($column);
        $stmt = $pdo->prepare("SELECT `id` FROM {$quotedTable} WHERE {$quotedColumn} = :name LIMIT 1");
        $stmt->execute([':name' => $trimmed]);
        $val = $stmt->fetchColumn();

        return $val !== false ? (int) $val : null;
    }
}
