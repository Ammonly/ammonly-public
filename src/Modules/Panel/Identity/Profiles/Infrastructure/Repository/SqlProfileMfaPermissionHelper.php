<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Panel\Identity\Profiles\Domain\Model\ProfileModulePermission;
use PDO;

/**
 * Schema-aware SQL helper for declarative MFA step-up columns in `*_core_profile_modules`
 * (`mfa_create`, `mfa_edit`, `mfa_delete`) and `*_core_profile_actions` (`require_mfa`).
 *
 * @package App\Modules\Panel\Identity\Profiles\Infrastructure\Repository
 */
final readonly class SqlProfileMfaPermissionHelper
{
    private const string SQL_UPDATE_TS = '`updated_at` = CURRENT_TIMESTAMP(6)';
    private const string SQL_ON_DUP_CAN = 'ON DUPLICATE KEY UPDATE `can_view` = VALUES(`can_view`), '
        . '`can_create` = VALUES(`can_create`), `can_edit` = VALUES(`can_edit`), `can_delete` = VALUES(`can_delete`)';
    private const string SQL_ON_DUP_MFA = ', `mfa_create` = VALUES(`mfa_create`), '
        . '`mfa_edit` = VALUES(`mfa_edit`), `mfa_delete` = VALUES(`mfa_delete`)';

    public static function hasModuleMfaColumns(PDO $pdo, string $modulesTable): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $modulesTable);

        return isset($cols['mfa_create'], $cols['mfa_edit'], $cols['mfa_delete']);
    }

    public static function hasActionMfaColumn(PDO $pdo, string $actionsTable): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $actionsTable);

        return isset($cols['require_mfa']);
    }

    public static function hasTierIdColumn(PDO $pdo, string $table): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);

        return isset($cols['tier_id']);
    }

    public static function buildModuleSelectSql(PDO $pdo, string $modulesTable): string
    {
        $quotedTable = SqlIdentifierValidator::quote($modulesTable);
        $tierCol = self::hasTierIdColumn($pdo, $modulesTable) ? ', `tier_id`' : '';
        $mfaCols = self::hasModuleMfaColumns($pdo, $modulesTable)
            ? ', `mfa_create`, `mfa_edit`, `mfa_delete`'
            : '';

        return 'SELECT `profile_id`, `module_name`, `can_view`, `can_create`, `can_edit`, `can_delete`'
            . "{$tierCol}{$mfaCols} FROM {$quotedTable} WHERE `profile_id` = :pid";
    }

    /**
     * @return array<string, ProfileModulePermission>
     */
    public static function fetchModulePermissions(
        PDO $pdo,
        string $modulesTable,
        int $profileId,
        ?int $preferredTierId = null,
    ): array {
        $stmt = $pdo->prepare(self::buildModuleSelectSql($pdo, $modulesTable));
        $stmt->execute([':pid' => $profileId]);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        $result = [];
        $matchedPreferred = [];
        foreach ($rows as $row) {
            $name = (string) $row['module_name'];
            $rowMatchesTier = $preferredTierId !== null
                && isset($row['tier_id'])
                && (int) $row['tier_id'] === $preferredTierId;
            if (($matchedPreferred[$name] ?? false) && !$rowMatchesTier) {
                continue;
            }
            if ($rowMatchesTier) {
                $matchedPreferred[$name] = true;
            }
            $result[$name] = new ProfileModulePermission(
                (int) $row['profile_id'],
                $name,
                (bool) $row['can_view'],
                (bool) $row['can_create'],
                (bool) $row['can_edit'],
                (bool) $row['can_delete'],
                !empty($row['mfa_create']),
                !empty($row['mfa_edit']),
                !empty($row['mfa_delete']),
            );
        }

        return $result;
    }

    public static function buildModuleMatrixUpsertSql(PDO $pdo, string $modulesTable): string
    {
        $quotedTable = SqlIdentifierValidator::quote($modulesTable);
        $isSqlite = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $verb = $isSqlite ? 'INSERT OR REPLACE INTO' : 'INSERT INTO';
        if (!self::hasModuleMfaColumns($pdo, $modulesTable)) {
            return "{$verb} {$quotedTable} "
                . '(`profile_id`, `tier_id`, `module_name`, `can_view`, `can_create`, `can_edit`, `can_delete`) '
                . 'VALUES (:pid, :tid, :mod, :v, :c, :e, :d)'
                . ($isSqlite ? '' : ' ' . self::SQL_ON_DUP_CAN . ', ' . self::SQL_UPDATE_TS);
        }

        return "{$verb} {$quotedTable} (`profile_id`, `tier_id`, `module_name`, "
            . '`can_view`, `can_create`, `can_edit`, `can_delete`, `mfa_create`, `mfa_edit`, `mfa_delete`) '
            . 'VALUES (:pid, :tid, :mod, :v, :c, :e, :d, :mc, :me, :md)'
            . ($isSqlite ? '' : ' ' . self::SQL_ON_DUP_CAN . self::SQL_ON_DUP_MFA . ', ' . self::SQL_UPDATE_TS);
    }

    /**
     * @param array<string, mixed> $m
     * @return array<string, int|string>
     */
    public static function buildModuleMatrixUpsertParams(
        PDO $pdo,
        string $modulesTable,
        int $profileId,
        int $tierId,
        array $m,
    ): array {
        $params = [
            ':pid' => $profileId,
            ':tid' => $tierId,
            ':mod' => (string) ($m['module_name'] ?? ''),
            ':v'   => (int) ($m['can_view'] ?? false),
            ':c'   => (int) ($m['can_create'] ?? false),
            ':e'   => (int) ($m['can_edit'] ?? false),
            ':d'   => (int) ($m['can_delete'] ?? false),
        ];
        if (self::hasModuleMfaColumns($pdo, $modulesTable)) {
            $params[':mc'] = (int) ($m['mfa_create'] ?? false);
            $params[':me'] = (int) ($m['mfa_edit'] ?? false);
            $params[':md'] = (int) ($m['mfa_delete'] ?? false);
        }

        return $params;
    }

    /**
     * @param array{create: bool, edit: bool, delete: bool} $mfaFlags
     */
    public static function updateModuleMfaFlags(
        PDO $pdo,
        string $modulesTable,
        int $profileId,
        int $tierId,
        string $moduleName,
        array $mfaFlags,
    ): void {
        if (!self::hasModuleMfaColumns($pdo, $modulesTable)) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($modulesTable);
        $sql = "INSERT INTO {$quotedTable} "
            . '(`profile_id`, `tier_id`, `module_name`, `can_view`, `can_create`, `can_edit`, `can_delete`, '
            . '`mfa_create`, `mfa_edit`, `mfa_delete`) '
            . 'VALUES (:pid, :tid, :mod, 0, 0, 0, 0, :mc, :me, :md) '
            . 'ON DUPLICATE KEY UPDATE `mfa_create` = VALUES(`mfa_create`), '
            . '`mfa_edit` = VALUES(`mfa_edit`), `mfa_delete` = VALUES(`mfa_delete`), ' . self::SQL_UPDATE_TS;
        $pdo->prepare($sql)->execute([
            ':pid' => $profileId, ':tid' => $tierId, ':mod' => $moduleName,
            ':mc' => (int) $mfaFlags['create'], ':me' => (int) $mfaFlags['edit'], ':md' => (int) $mfaFlags['delete'],
        ]);
    }

    public static function buildCopyModulesSql(PDO $pdo, string $modTable): string
    {
        $quotedTable = SqlIdentifierValidator::quote($modTable);
        $isSqlite = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $verb = $isSqlite ? 'INSERT OR REPLACE INTO' : 'INSERT INTO';
        if (!self::hasModuleMfaColumns($pdo, $modTable)) {
            return "{$verb} {$quotedTable} "
                . '(`profile_id`, `tier_id`, `module_name`, `can_view`, `can_create`, `can_edit`, `can_delete`) '
                . 'SELECT :target_id, :tid, `module_name`, `can_view`, `can_create`, `can_edit`, `can_delete` '
                . "FROM {$quotedTable} WHERE `profile_id` = :source_id"
                . ($isSqlite ? '' : ' ' . self::SQL_ON_DUP_CAN);
        }

        return "{$verb} {$quotedTable} (`profile_id`, `tier_id`, `module_name`, "
            . '`can_view`, `can_create`, `can_edit`, `can_delete`, `mfa_create`, `mfa_edit`, `mfa_delete`) '
            . 'SELECT :target_id, :tid, `module_name`, `can_view`, `can_create`, `can_edit`, `can_delete`, '
            . "`mfa_create`, `mfa_edit`, `mfa_delete` FROM {$quotedTable} WHERE `profile_id` = :source_id"
            . ($isSqlite ? '' : ' ' . self::SQL_ON_DUP_CAN . self::SQL_ON_DUP_MFA);
    }
}
