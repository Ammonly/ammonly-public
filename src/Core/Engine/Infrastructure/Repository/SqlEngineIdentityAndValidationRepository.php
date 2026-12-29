<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineIdentityAndValidationRepositoryInterface;
use Exception;
use PDO;
use PDOException;

/**
 * SQL implementation of `EngineIdentityAndValidationRepositoryInterface`.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineIdentityAndValidationRepository implements
    EngineIdentityAndValidationRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function fetchUserStructureIds(string $relTable, int $userId): array
    {
        $table = SqlIdentifierValidator::quote($relTable);
        try {
            $stmt = $this->pdo->prepare("SELECT `structure_id` FROM {$table} WHERE `user_id` = :u");
            if ($stmt === false) {
                return [];
            }
            $stmt->execute([':u' => $userId]);
            /** @var array<int, int|string> $col */
            $col = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt->closeCursor();

            return array_values(array_map('intval', $col));
        } catch (Exception $e) {
            error_log($e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function fetchUserIdentityRow(int $userId, array $candidateQueries): array|null|false
    {
        foreach ($candidateQueries as $sql) {
            $row = $this->tryFetchUserRow($sql, $userId);
            if ($row !== false) {
                return $row;
            }
        }

        return false;
    }

    /** {@inheritdoc} */
    public function findModuleTableMetadata(string $modulesTable, string $moduleName): ?array
    {
        $table = SqlIdentifierValidator::quote($modulesTable);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `table_name`, `primary_key` FROM {$table} WHERE `name` = :name LIMIT 1"
        );
        $stmt->execute([':name' => $moduleName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id'          => (int) ($row['id'] ?? 0),
            'table_name'  => !empty($row['table_name']) ? trim((string) $row['table_name']) : null,
            'primary_key' => !empty($row['primary_key']) ? trim((string) $row['primary_key']) : 'id',
        ];
    }

    /** {@inheritdoc} */
    public function picklistExists(string $picklistsTable, int $picklistId): bool
    {
        $table = SqlIdentifierValidator::quote($picklistsTable);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$table} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $picklistId]);

        return $stmt->fetchColumn() !== false;
    }

    /** {@inheritdoc} */
    public function countStructureUsers(string $relTable, int $structureId): int
    {
        $quotedTable = SqlIdentifierValidator::quote($relTable);
        try {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$quotedTable} WHERE `structure_id` = :sid");
            $stmt->execute([':sid' => $structureId]);

            return (int) $stmt->fetchColumn();
        } catch (Exception $e) {
            error_log($e->getMessage());

            return 0;
        }
    }

    /** {@inheritdoc} */
    public function countMatchingFieldValues(
        string $table,
        string $column,
        mixed $value,
        ?int $excludeRecordId = null,
    ): int {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $quotedColumn = SqlIdentifierValidator::quote($column);
        $sql = sprintf('SELECT COUNT(*) FROM %s WHERE %s = :value', $quotedTable, $quotedColumn);
        $params = [':value' => $value];
        if ($excludeRecordId !== null) {
            $sql .= ' AND `id` != :id';
            $params[':id'] = $excludeRecordId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function findFirstBlockedTagLabel(string $tagValuesTable, int $moduleId, array $tags): ?string
    {
        $valTable = SqlIdentifierValidator::quote($tagValuesTable);
        $sql = "SELECT `label` FROM {$valTable} WHERE `module_id` = :mid AND `special_access` != 1 "
            . 'AND (LOWER(`label`) = LOWER(:lbl) OR LOWER(`value`) = LOWER(:val)) LIMIT 1';
        try {
            $stmt = $this->pdo->prepare($sql);
            foreach ($tags as $tagLabel) {
                $stmt->execute([':mid' => $moduleId, ':lbl' => $tagLabel, ':val' => $tagLabel]);
                $blockedLabel = $stmt->fetchColumn();
                if (is_string($blockedLabel) && $blockedLabel !== '') {
                    return $blockedLabel;
                }
            }
        } catch (PDOException $e) {
            error_log('[UniversalValidationEngine] validateTagsValue DB check skipped: ' . $e->getMessage());
        }

        return null;
    }

    /** @return array<string, mixed>|null|false */
    private function tryFetchUserRow(string $sql, int $userId): array|null|false
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt === false) {
                return false;
            }
            $stmt->execute([':u' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                $col = $stmt->fetchColumn();
                $row = ($col !== false && $col !== null) ? ['profile_id' => $col] : null;
            }
            $stmt->closeCursor();

            return is_array($row) ? $row : null;
        } catch (Exception $e) {
            $msg = $e->getMessage();
            if (!str_contains($msg, '42S22') && !str_contains(strtolower($msg), 'no such column')) {
                error_log($msg);
            }

            return false;
        }
    }
}
