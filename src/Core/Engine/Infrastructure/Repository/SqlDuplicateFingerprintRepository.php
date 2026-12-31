<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Infrastructure SQL repository managing per-tier SHA-256 duplicate fingerprint indexes
 * (`{prefix}core_duplicate_fingerprints`) and executing `< 2 ms` ESR-indexed duplicate lookups.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlDuplicateFingerprintRepository
{
    private const string FINGERPRINTS_SUFFIX = 'core_duplicate_fingerprints';

    private string $defaultPrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $defaultPrefix = null,
    ) {
        $this->defaultPrefix = TierPrefixResolver::explicitOrActive($defaultPrefix);
    }

    /**
     * Synchronizes SHA-256 duplicate token hashes for a persisted record across configured fields.
     *
     * @param array<string, string|list<string>> $fieldTokenHashes Map of `field_key => sha256_hex|list<sha256_hex>`.
     */
    public function syncRecordFingerprints(
        ?string $prefix,
        int $moduleId,
        int $recordId,
        array $fieldTokenHashes,
        int $specialAccess = 1,
    ): void {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $fpTable = $resolvedPrefix . self::FINGERPRINTS_SUFFIX;
        if (
            $this->pdo === null
            || $moduleId <= 0
            || $recordId <= 0
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $fpTable) === []
        ) {
            return;
        }

        $quotedFp = SqlIdentifierValidator::quote($fpTable);
        try {
            $delStmt = $this->pdo->prepare(
                "DELETE FROM {$quotedFp} WHERE `module_id` = :mid AND `record_id` = :rid"
            );
            if ($delStmt !== false) {
                $delStmt->execute([':mid' => $moduleId, ':rid' => $recordId]);
            }

            $flatPairs = self::flattenFieldTokenPairs($fieldTokenHashes);
            if ($flatPairs === [] || $specialAccess === 3) {
                return;
            }
            $insStmt = $this->pdo->prepare(
                "INSERT INTO {$quotedFp} (`module_id`, `record_id`, `field_key`, `token_hash`, `special_access`) "
                . 'VALUES (:mid, :rid, :fk, :th, :sa)'
            );
            if ($insStmt === false) {
                return;
            }
            foreach ($flatPairs as [$fieldKey, $hash]) {
                $insStmt->execute([
                    ':mid' => $moduleId,
                    ':rid' => $recordId,
                    ':fk'  => $fieldKey,
                    ':th'  => $hash,
                    ':sa'  => $specialAccess,
                ]);
            }
        } catch (PDOException $e) {
            error_log('[SqlDuplicateFingerprintRepository::syncRecordFingerprints] ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, string|list<string>> $fieldTokenHashes
     * @return list<array{0: string, 1: string}>
     */
    private static function flattenFieldTokenPairs(array $fieldTokenHashes): array
    {
        $pairs = [];
        foreach ($fieldTokenHashes as $fieldKey => $rawHashes) {
            if ($fieldKey === '') {
                continue;
            }
            $list = is_array($rawHashes) ? $rawHashes : [$rawHashes];
            $seen = [];
            foreach ($list as $hash) {
                if (is_string($hash) && strlen($hash) === 64 && !isset($seen[$hash])) {
                    $seen[$hash] = true;
                    $pairs[] = [$fieldKey, $hash];
                }
            }
        }

        return $pairs;
    }

    /**
     * Queries matching active sibling rows using ESR fingerprint index plus direct column fallback.
     *
     * @param array<string, mixed> $cols
     * @param array{
     *     module_id: int,
     *     field_key: string,
     *     token_hashes: list<string>,
     *     normalized_value: string,
     *     exclude_id: int,
     *     title_col: ?string,
     *     company_id?: ?int
     * } $query
     * @return list<array<string, mixed>>
     */
    public function findMatchingRows(
        ?string $prefix,
        string $table,
        array $cols,
        array $query,
        bool $forShare = false,
    ): array {
        $fieldKey = $query['field_key'];
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($fieldKey)) {
            return [];
        }
        $lockClause = $this->resolveShareLockClause($forShare);
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $fpIds = $this->lookupIdsFromFingerprintIndex(
            $resolvedPrefix,
            $query['module_id'],
            $fieldKey,
            $query['token_hashes'],
            $query['exclude_id'],
            $lockClause
        );

        [$orClauses, $params] = $this->buildDuplicateOrClauses(
            $cols,
            $fieldKey,
            $fpIds,
            $query['normalized_value'],
            $query['exclude_id']
        );
        if ($orClauses === []) {
            return [];
        }

        $safeTable = SqlIdentifierValidator::quote($table);
        $selectSql = $this->buildSelectColumnList($table, $safeTable, $cols, $fieldKey, $query['title_col']);
        $saClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $companyClause = '';
        $scopedCompanyId = isset($query['company_id']) && is_int($query['company_id']) ? $query['company_id'] : 0;
        if ($scopedCompanyId > 0 && isset($cols['company_id'])) {
            $companyClause = ' AND `company_id` = :scoped_cid';
            $params[':scoped_cid'] = $scopedCompanyId;
        }
        $sql = "SELECT {$selectSql} FROM {$safeTable} "
            . 'WHERE `id` != :self_id' . $saClause . $companyClause . ' AND (' . implode(' OR ', $orClauses) . ') '
            . 'ORDER BY `id` ASC LIMIT 5' . $lockClause;

        $rows = [];
        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt !== false) {
                $stmt->execute($params);
                /** @var list<array<string, mixed>> $fetched */
                $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $rows = $fetched;
            }
        } catch (PDOException $e) {
            error_log('[SqlDuplicateFingerprintRepository::findMatchingRows] ' . $e->getMessage());
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<int>            $fpIds
     * @return array{0: list<string>, 1: array<string, int|string>}
     */
    private function buildDuplicateOrClauses(
        array $cols,
        string $fieldKey,
        array $fpIds,
        string $normalizedValue,
        int $excludeRecordId,
    ): array {
        $orClauses = [];
        $params = [':self_id' => $excludeRecordId];
        if ($fpIds !== []) {
            $idPlaceholders = [];
            foreach ($fpIds as $i => $candId) {
                $ph = ':fpid_' . $i;
                $idPlaceholders[] = $ph;
                $params[$ph] = $candId;
            }
            $orClauses[] = '`id` IN (' . implode(', ', $idPlaceholders) . ')';
        }
        if (isset($cols[$fieldKey]) && $normalizedValue !== '') {
            $quotedCol = SqlIdentifierValidator::quote($fieldKey);
            $orClauses[] = "LOWER({$quotedCol}) = LOWER(:norm_val)";
            $params[':norm_val'] = $normalizedValue;
        }

        return [$orClauses, $params];
    }

    /**
     * Batch-resolves human-readable owner names (`first_name last_name` or `username`) within the tier.
     *
     * @param list<int> $ownerIds
     * @return array<int, string>
     */
    public function resolveOwnerDisplayNames(?string $prefix, array $ownerIds): array
    {
        $cleanIds = array_values(array_unique(array_filter($ownerIds, static fn(int $id): bool => $id > 0)));
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $usersTable = $resolvedPrefix . 'mod_users_records';
        if (
            $this->pdo === null
            || $cleanIds === []
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $usersTable) === []
        ) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($cleanIds as $idx => $uid) {
            $ph = ':u_' . $idx;
            $placeholders[] = $ph;
            $params[$ph] = $uid;
        }
        $quotedUsers = SqlIdentifierValidator::quote($usersTable);

        $names = [];
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `first_name`, `last_name`, `username` FROM {$quotedUsers} "
                . 'WHERE `id` IN (' . implode(', ', $placeholders) . ')'
            );
            if ($stmt !== false) {
                $stmt->execute($params);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $uid = (int) ($row['id'] ?? 0);
                    $full = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
                    $names[$uid] = $full !== '' ? $full : (string) ($row['username'] ?? "#{$uid}");
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlDuplicateFingerprintRepository::resolveOwnerDisplayNames] ' . $e->getMessage());
        }

        return $names;
    }

    /**
     * @param list<string> $tokenHashes
     * @return list<int>
     */
    private function lookupIdsFromFingerprintIndex(
        string $prefix,
        int $moduleId,
        string $fieldKey,
        array $tokenHashes,
        int $excludeRecordId,
        string $lockClause = '',
    ): array {
        $fpTable = $prefix . self::FINGERPRINTS_SUFFIX;
        if (
            $this->pdo === null
            || $moduleId <= 0
            || $tokenHashes === []
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $fpTable) === []
        ) {
            return [];
        }

        $hashPh = [];
        $params = [':mid' => $moduleId, ':fk' => $fieldKey, ':self_id' => $excludeRecordId];
        foreach ($tokenHashes as $idx => $hash) {
            $ph = ':th_' . $idx;
            $hashPh[] = $ph;
            $params[$ph] = $hash;
        }
        $quotedFp = SqlIdentifierValidator::quote($fpTable);

        $ids = [];
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `record_id` FROM {$quotedFp} "
                . 'WHERE `module_id` = :mid AND `field_key` = :fk '
                . 'AND `token_hash` IN (' . implode(', ', $hashPh) . ') '
                . 'AND `special_access` = 1 AND `record_id` != :self_id LIMIT 10' . $lockClause
            );
            if ($stmt !== false) {
                $stmt->execute($params);
                $ids = array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
            }
        } catch (PDOException $e) {
            error_log('[SqlDuplicateFingerprintRepository::lookupIdsFromFingerprintIndex] ' . $e->getMessage());
        }

        return $ids;
    }

    /** @param array<string, mixed> $cols */
    private function buildSelectColumnList(
        string $table,
        string $safeTable,
        array $cols,
        string $fieldKey,
        ?string $titleCol,
    ): string {
        $coExpr = $this->pdo !== null
            ? (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $table, $safeTable)
            : null;
        $wanted = array_values(array_unique(array_filter([
            'id',
            'company_id',
            'address_city',
            'tax_identifier',
            'updated_at',
            $titleCol,
            $fieldKey,
            ...RecordSecurityRowReader::SECURITY_COLUMNS,
        ])));
        $exprs = [];
        foreach ($wanted as $c) {
            if ($c === CoOwnerSnapshotColumn::COLUMN && $coExpr !== null) {
                $exprs[] = $coExpr;
            } elseif (isset($cols[$c])) {
                $exprs[] = SqlIdentifierValidator::quote($c);
            }
        }

        return implode(', ', $exprs);
    }

    private function resolveShareLockClause(bool $forShare): string
    {
        if (!$forShare || $this->pdo === null || !$this->pdo->inTransaction()) {
            return '';
        }
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));

        return $driver === 'mysql' ? ' LOCK IN SHARE MODE' : '';
    }

    private function resolvePrefix(?string $prefix): string
    {
        $candidate = $prefix !== null ? trim($prefix) : '';

        return TierRegistry::isValidPrefix($candidate) ? $candidate : $this->defaultPrefix;
    }
}
