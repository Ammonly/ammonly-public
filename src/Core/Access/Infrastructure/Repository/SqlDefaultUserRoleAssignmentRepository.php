<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Application\Service\DefaultUserRoleAssignmentResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * SQL reader and active-row validator for default user role parameters (`{prefix}core_settings_records`).
 *
 * @package App\Core\Access\Infrastructure\Repository
 */
final readonly class SqlDefaultUserRoleAssignmentRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return array<string, string> */
    public function readConfiguredSettings(string $prefix): array
    {
        $settingsTable = $prefix . 'core_settings_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $settingsTable) === []) {
            return [];
        }
        try {
            $quoted = SqlIdentifierValidator::quote($settingsTable);
            $stmt = $this->pdo->prepare(
                "SELECT `setting_key`, `setting_value` FROM {$quoted} WHERE `setting_key` IN (:k1, :k2, :k3)"
            );
            $stmt->execute([
                ':k1' => DefaultUserRoleAssignmentResolver::KEY_PROFILE_ID,
                ':k2' => DefaultUserRoleAssignmentResolver::KEY_ACCESS_ID,
                ':k3' => DefaultUserRoleAssignmentResolver::KEY_STRUCTURE_ID,
            ]);
            $rows = [];
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (is_array($row) && isset($row['setting_key']) && is_string($row['setting_key'])) {
                    $rows[$row['setting_key']] = (string) ($row['setting_value'] ?? '');
                }
            }

            return $rows;
        } catch (PDOException $e) {
            error_log('[SqlDefaultUserRoleAssignmentRepository] Settings read error: ' . $e->getMessage());

            return [];
        }
    }

    public function validateTargetId(string $tableName, ?int $candidateId): ?int
    {
        $cols = ($candidateId !== null && $candidateId > 0)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName) : null;
        if ($cols === null || $cols === []) {
            return ($cols === [] && $candidateId !== null && $candidateId > 0) ? $candidateId : null;
        }
        $resolved = null;
        try {
            $quoted = SqlIdentifierValidator::quote($tableName);
            $conds = ['`id` = :id'];
            if (isset($cols['special_access'])) {
                $conds[] = '`special_access` = 1';
            }
            if (isset($cols['status'])) {
                $conds[] = "`status` = 'active'";
            }
            $stmt = $this->pdo->prepare(
                "SELECT `id` FROM {$quoted} WHERE " . implode(' AND ', $conds) . ' LIMIT 1'
            );
            $stmt->execute([':id' => $candidateId]);
            $found = $stmt->fetchColumn();
            $stmt->closeCursor();
            $resolved = $found !== false ? (int) $found : null;
        } catch (PDOException $e) {
            error_log('[SqlDefaultUserRoleAssignmentRepository] Target validation error: ' . $e->getMessage());
        }

        return $resolved;
    }

    public function resolveDefaultTargetId(string $tableName, ?int $fallbackId = null): ?int
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        if ($cols === []) {
            return ($fallbackId !== null && $fallbackId > 0) ? $fallbackId : null;
        }
        if (isset($cols['is_default'])) {
            $defaultId = $this->queryDefaultRowId($tableName, $cols);
            if ($defaultId !== null) {
                return $defaultId;
            }
        }

        return ($fallbackId !== null && $fallbackId > 0)
            ? $this->validateTargetId($tableName, $fallbackId)
            : null;
    }

    /** @param array<string, mixed> $cols */
    private function queryDefaultRowId(string $tableName, array $cols): ?int
    {
        try {
            $quoted = SqlIdentifierValidator::quote($tableName);
            $conds = ['`is_default` = 1'];
            if (isset($cols['special_access'])) {
                $conds[] = '`special_access` = 1';
            }
            if (isset($cols['status'])) {
                $conds[] = "`status` = 'active'";
            }
            $stmt = $this->pdo->query(
                "SELECT `id` FROM {$quoted} WHERE " . implode(' AND ', $conds) . ' ORDER BY `id` ASC LIMIT 1'
            );
            if ($stmt === false) {
                return null;
            }
            $found = $stmt->fetchColumn();
            $stmt->closeCursor();

            return $found !== false ? (int) $found : null;
        } catch (PDOException $e) {
            error_log('[SqlDefaultUserRoleAssignmentRepository] Default lookup error: ' . $e->getMessage());

            return null;
        }
    }
}
