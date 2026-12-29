<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Exception\RecordConversionException;
use App\Core\Engine\Domain\Repository\EngineBulkAndConversionRepositoryInterface;
use Exception;
use PDO;
use PDOException;

/**
 * SQL implementation of `EngineBulkAndConversionRepositoryInterface`.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineBulkAndConversionRepository implements EngineBulkAndConversionRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function fetchBulkEditLimitSetting(string $settingsTable, int $defaultLimit): int
    {
        try {
            $quoted = SqlIdentifierValidator::quote($settingsTable);
            $stmt = $this->pdo->prepare("SELECT `setting_value` FROM {$quoted} WHERE `setting_key` = :k LIMIT 1");
            $stmt->execute([':k' => 'bulk_edit_limit']);
            $val = $stmt->fetchColumn();

            return ($val !== false && is_numeric($val) && (int) $val > 0) ? (int) $val : $defaultLimit;
        } catch (Exception $e) {
            error_log('Failed to fetch bulk edit limit: ' . $e->getMessage());

            return $defaultLimit;
        }
    }

    /** {@inheritdoc} */
    public function applyBulkMutationStatement(string $sql, array $bindings): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bindings);

        return $stmt->rowCount();
    }

    /** {@inheritdoc} */
    public function fetchCatalogPricingBatch(
        string $selectHeadSql,
        string $filterTailSql,
        array $entityIds,
        int $chunkSize = 500,
    ): array {
        $rowsById = [];
        try {
            foreach (array_chunk($entityIds, max(1, $chunkSize)) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
                $stmt = $this->pdo->prepare($selectHeadSql . "({$placeholders})" . $filterTailSql);
                if ($stmt === false) {
                    continue;
                }
                $stmt->execute($chunk);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $id = (int) ($row['id'] ?? 0);
                    if ($id > 0) {
                        $rowsById[$id] = $row;
                    }
                }
                $stmt->closeCursor();
            }
        } catch (PDOException $e) {
            error_log('[CartConversionCatalogPricer] catalog batch lookup failed: ' . $e->getMessage());
            throw new RecordConversionException('Failed to verify catalog pricing.', 0, $e);
        }

        return $rowsById;
    }

    /** {@inheritdoc} */
    public function fetchLockedConversionSourceRow(
        string $tableName,
        string $primaryKey,
        array $lockColumns,
        int $sourceRecordId,
    ): ?array {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $quotedCols = implode(', ', array_map(SqlIdentifierValidator::quote(...), $lockColumns));
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $quotedPk = SqlIdentifierValidator::quote($primaryKey);
        $suffix = in_array(strtolower(trim($driver)), ['mysql', 'mariadb', 'pgsql'], true) ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            "SELECT {$quotedCols} FROM {$quotedTable} WHERE {$quotedPk} = :id LIMIT 1{$suffix}"
        );
        $stmt->execute([':id' => $sourceRecordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function findLineItemParentRecordId(string $lineItemsTable, int $itemId): ?int
    {
        $quotedTable = SqlIdentifierValidator::quote($lineItemsTable);
        $resolved = null;
        try {
            $stmt = $this->pdo->prepare("SELECT `record_id` FROM {$quotedTable} WHERE `id` = :item_id LIMIT 1");
            if ($stmt !== false) {
                $stmt->bindValue(':item_id', $itemId, PDO::PARAM_INT);
                $stmt->execute();
                $recordId = $stmt->fetchColumn();
                if ($recordId !== false && (int) $recordId > 0) {
                    $resolved = (int) $recordId;
                }
            }
        } catch (PDOException $e) {
            error_log('[LineItemParentAccessGuard] Inventory item parent lookup failed: ' . $e->getMessage());
        }

        return $resolved;
    }

    /** {@inheritdoc} */
    public function hasFallbackFavoriteRow(
        string $favoritesTable,
        string $moduleName,
        int $recordId,
        int $actorUserId,
    ): bool {
        $favTable = SqlIdentifierValidator::quote($favoritesTable);
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$favTable} WHERE `module_name` = :m AND `record_id` = :r AND `user_id` = :u LIMIT 1"
        );
        $stmt->execute([':m' => $moduleName, ':r' => $recordId, ':u' => $actorUserId]);

        return $stmt->fetchColumn() !== false;
    }
}
