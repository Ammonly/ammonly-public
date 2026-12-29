<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * PDO repository managing immutable content version snapshots and atomic history pruning.
 *
 * @package App\Modules\Cms\Start\Pages\Infrastructure\Repository
 */
final readonly class SqlContentVersionRepository
{
    private string $quotedVersionsTable;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $defaultPrefix = CmsTierContext::prefix();
        $cleaned = preg_replace('/\W/', '', $tablePrefix ?? $defaultPrefix) ?? $defaultPrefix;
        $prefix = $cleaned !== '' ? $cleaned : $defaultPrefix;
        $this->quotedVersionsTable = SqlIdentifierValidator::quote($prefix . 'core_content_versions');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findLatestVersion(string $entityType, int $entityId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT `version_number`, `sha1_hash`, `snapshot_json` FROM {$this->quotedVersionsTable} "
            . 'WHERE `entity_type` = :type AND `entity_id` = :eid '
            . 'ORDER BY `version_number` DESC LIMIT 1'
        );
        $stmt->execute([
            ':type' => $entityType,
            ':eid'  => $entityId,
        ]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $decoded = json_decode((string) ($row['snapshot_json'] ?? '{}'), true);
        $row['snapshot_data'] = is_array($decoded) ? $decoded : [];

        return $row;
    }

    public function insertVersion(
        string $entityType,
        int $entityId,
        int $versionNumber,
        ?string $note,
        string $hash,
        string $json,
        int $createdBy
    ): void {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->quotedVersionsTable} "
            . '(`entity_type`, `entity_id`, `version_number`, `version_note`, '
            . '`sha1_hash`, `snapshot_json`, `keep_forever`, `special_access`, `owner`, `created_by`) '
            . 'VALUES (:type, :eid, :ver, :note, :hash, :json, 0, 1, :owner, :created_by)'
        );
        $stmt->execute([
            ':type'       => $entityType,
            ':eid'        => $entityId,
            ':ver'        => $versionNumber,
            ':note'       => $note,
            ':hash'       => $hash,
            ':json'       => $json,
            ':owner'      => max(1, $createdBy),
            ':created_by' => max(1, $createdBy),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findVersionHistory(string $entityType, int $entityId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `entity_type`, `entity_id`, `version_number`, `version_note`, '
            . '`sha1_hash`, `keep_forever`, `created_by`, `created_at` '
            . "FROM {$this->quotedVersionsTable} "
            . 'WHERE `entity_type` = :type AND `entity_id` = :eid AND `special_access` = 1 '
            . 'ORDER BY `version_number` DESC'
        );
        $stmt->execute([
            ':type' => $entityType,
            ':eid'  => $entityId,
        ]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findVersionById(int $versionId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `entity_type`, `entity_id`, `version_number`, `version_note`, '
            . '`sha1_hash`, `snapshot_json`, `keep_forever`, `created_by`, `created_at` '
            . "FROM {$this->quotedVersionsTable} "
            . 'WHERE `id` = :id AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':id' => $versionId]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $decoded = json_decode((string) ($row['snapshot_json'] ?? '{}'), true);
        $row['snapshot_data'] = is_array($decoded) ? $decoded : [];

        return $row;
    }

    public function updateKeepForever(int $versionId, bool $keepForever): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->quotedVersionsTable} SET `keep_forever` = :keep WHERE `id` = :id"
        );
        $stmt->execute([
            ':keep' => $keepForever ? 1 : 0,
            ':id'   => $versionId,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @return list<int>
     */
    public function findUnlockedVersionIds(string $entityType, int $entityId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$this->quotedVersionsTable} "
            . 'WHERE `entity_type` = :type AND `entity_id` = :eid '
            . 'AND `keep_forever` = 0 AND `special_access` = 1 '
            . 'ORDER BY `version_number` DESC'
        );
        $stmt->execute([
            ':type' => $entityType,
            ':eid'  => $entityId,
        ]);

        /** @var list<int|string> $rawIds */
        $rawIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $ids = [];
        foreach ($rawIds as $rawId) {
            $intId = (int) $rawId;
            if ($intId > 0) {
                $ids[] = $intId;
            }
        }

        return $ids;
    }

    /**
     * Deletes multiple unlocked version records in a single parameterized query (zero N+1 loop).
     *
     * @param list<int> $ids
     */
    public function deleteUnlockedVersionsByIds(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        $placeholders = [];
        $params = [];
        foreach (array_values($ids) as $idx => $id) {
            $key = ':id_' . $idx;
            $placeholders[] = $key;
            $params[$key] = $id;
        }

        $inClause = implode(', ', $placeholders);
        $stmt = $this->pdo->prepare(
            "DELETE FROM {$this->quotedVersionsTable} WHERE `id` IN ({$inClause}) AND `keep_forever` = 0"
        );
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /**
     * @param array<string, mixed> $columnValues Validated column => value assignments.
     */
    public function restoreEntityColumns(string $targetTable, int $entityId, array $columnValues): bool
    {
        if (!SqlIdentifierValidator::isValid($targetTable) || $entityId <= 0 || $columnValues === []) {
            return false;
        }

        $quotedTable = SqlIdentifierValidator::quote($targetTable);
        $setClauses = [];
        $params = [':id' => $entityId];

        foreach ($columnValues as $column => $value) {
            if (!SqlIdentifierValidator::isValid($column) || $column === 'id') {
                continue;
            }
            $quotedColumn = SqlIdentifierValidator::quote($column);
            $paramKey = ':col_' . $column;
            $setClauses[] = "{$quotedColumn} = {$paramKey}";
            $params[$paramKey] = $value;
        }

        if ($setClauses === []) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            "UPDATE {$quotedTable} SET " . implode(', ', $setClauses) . ' WHERE `id` = :id'
        );
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }
}
