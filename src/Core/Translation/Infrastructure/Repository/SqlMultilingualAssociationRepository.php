<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use PDO;

/**
 * SQL Repository handling physical entity row cloning and `association_key` column synchronization
 * for `MultilingualAssociationService`.
 *
 * @package App\Core\Translation\Infrastructure\Repository
 */
final readonly class SqlMultilingualAssociationRepository
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function runInTransaction(callable $operation): mixed
    {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $result = $operation();
            if ($ownTx) {
                $this->pdo->commit();
            }

            return $result;
        } catch (\Exception|\Error $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, int> $languageEntityMap
     */
    public function syncEntityAssociationColumn(
        string $tableName,
        array $languageEntityMap,
        string $associationKey
    ): void {
        $safeTable = $this->sanitizeIdentifier($tableName);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$safeTable}` SET `association_key` = :akey, `language_code` = :lang WHERE `id` = :id"
        );
        foreach ($languageEntityMap as $lang => $entityId) {
            $stmt->execute([
                ':akey' => $associationKey,
                ':lang' => strtolower(trim($lang)),
                ':id'   => (int) $entityId,
            ]);
        }
    }

    /**
     * @param list<int>    $ids
     * @param list<string> $columns
     * @return list<array<string, mixed>>
     */
    public function fetchRowsByIds(string $tableName, array $ids, array $columns): array
    {
        $safeTable = $this->sanitizeIdentifier($tableName);
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id) => $id > 0)));
        if ($cleanIds === []) {
            return [];
        }

        $safeCols = implode(
            ', ',
            array_map(fn(string $c): string => '`' . $this->sanitizeIdentifier($c) . '`', $columns)
        );
        $placeholders = [];
        $params = [];
        foreach ($cleanIds as $idx => $id) {
            $key = ':id_' . $idx;
            $placeholders[] = $key;
            $params[$key] = $id;
        }

        $inClause = implode(', ', $placeholders);
        $sql = "SELECT {$safeCols} FROM `{$safeTable}` WHERE `id` IN ({$inClause}) ORDER BY `id` ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $cloneData
     */
    public function insertRow(string $tableName, array $cloneData): int
    {
        $safeTable = $this->sanitizeIdentifier($tableName);
        $columns = array_keys($cloneData);
        $quotedCols = array_map(fn(string $c): string => '`' . $this->sanitizeIdentifier($c) . '`', $columns);
        $placeholders = array_map(static fn(string $c): string => ':' . $c, $columns);

        $sql = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s)',
            $safeTable,
            implode(', ', $quotedCols),
            implode(', ', $placeholders)
        );
        $stmt = $this->pdo->prepare($sql);
        $params = [];
        foreach ($cloneData as $col => $val) {
            $params[':' . $col] = $val;
        }
        $stmt->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    public function sanitizeIdentifier(string $identifier): string
    {
        return SqlIdentifierValidator::assertIdentifier($identifier);
    }
}
