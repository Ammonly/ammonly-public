<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Comments\Domain\Repository\CommentTargetMetadataRepositoryInterface;
use Exception;
use PDO;

/**
 * Fail-closed SQL repository loading active target-record authorization metadata
 * (`id`, `owner`, `co_owners`, `special_access`, `company_id`, `shared_with`) across all 4 tiers.
 *
 * @package App\Modules\Comments\Infrastructure\Repository
 */
final readonly class SqlCommentTargetMetadataRepository implements CommentTargetMetadataRepositoryInterface
{
    private const array ACL_COLUMNS = ['owner', 'co_owners', 'special_access', 'company_id', 'shared_with'];
    private const string COL_ID = 'id';
    private const string COL_SPECIAL_ACCESS = 'special_access';
    private const string SQL_SELECT = 'SELECT ';
    private const string SQL_FROM = ' FROM ';
    private const string SQL_WHERE = ' WHERE ';

    public function __construct(
        private ?PDO $pdo = null,
        private ?string $defaultTablePrefix = null,
    ) {
    }

    /** {@inheritdoc} */
    public function findActiveRecordMetadata(
        string $module,
        int $recordId,
        ?string $tablePrefix = null,
        ?int $actorTierId = null
    ): ?array {
        $result = null;
        if ($this->pdo === null || $recordId <= 0 || preg_match('/^[a-z0-9_]+$/', $module) !== 1) {
            return null;
        }

        $table = $this->resolveTargetTable($module, $tablePrefix, $actorTierId);
        if ($table !== null && SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_ID)) {
            try {
                $safeTable = SqlIdentifierValidator::quote($table);
                $cols = $this->buildProjectedColumns($table, null);
                $accessClause = $this->buildSpecialAccessClause($table);
                $sql = self::SQL_SELECT . implode(', ', $cols) . self::SQL_FROM . $safeTable
                    . self::SQL_WHERE . SqlIdentifierValidator::quote(self::COL_ID) . ' = :id'
                    . $accessClause . ' LIMIT 1';
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([':id' => $recordId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $result = is_array($row) ? $row : null;
            } catch (Exception $e) {
                error_log('[SqlCommentTargetMetadataRepository] Metadata lookup failed: ' . $e->getMessage());
            }
        }

        return $result;
    }

    /** {@inheritdoc} */
    public function findActiveRecordsMetadataBatch(
        string $module,
        array $recordIds,
        ?string $tablePrefix = null,
        ?string $titleColumn = null,
        ?int $actorTierId = null
    ): array {
        $uniqueIds = array_values(array_unique(array_filter(
            array_map('intval', $recordIds),
            static fn(int $id): bool => $id > 0
        )));
        if (
            $this->pdo === null
            || $uniqueIds === []
            || preg_match('/^[a-z0-9_]+$/', $module) !== 1
        ) {
            return [];
        }

        $table = $this->resolveTargetTable($module, $tablePrefix, $actorTierId);
        if ($table === null || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_ID)) {
            return [];
        }

        return $this->queryBatchRows($table, $uniqueIds, $titleColumn);
    }

    /** {@inheritdoc} */
    public function findAuthorDisplayName(int $userId, int $actorTierId): string
    {
        $displayName = '';
        if ($this->pdo === null || $userId <= 0) {
            return $displayName;
        }

        $tier = AppTier::tryFromTierId($actorTierId)
            ?? (new TierPrefixResolver(pdo: $this->pdo))->resolveTier();
        $table = $tier->usersTable();
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_ID)) {
            try {
                $row = $this->fetchUserDisplayRow($table, $userId);
                if ($row !== null) {
                    $full = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
                    $displayName = $full !== '' ? $full : trim((string) ($row['username'] ?? ''));
                }
            } catch (Exception $e) {
                error_log('[SqlCommentTargetMetadataRepository] Author lookup failed: ' . $e->getMessage());
            }
        }

        return $displayName;
    }

    /**
     * @param list<int> $uniqueIds
     * @return array<int, array<string, mixed>>
     */
    private function queryBatchRows(string $table, array $uniqueIds, ?string $titleColumn): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $results = [];
        try {
            $safeTable = SqlIdentifierValidator::quote($table);
            $cols = $this->buildProjectedColumns($table, $titleColumn);
            $accessClause = $this->buildSpecialAccessClause($table);
            $placeholders = [];
            $params = [];
            foreach ($uniqueIds as $idx => $id) {
                $paramKey = ':id_' . $idx;
                $placeholders[] = $paramKey;
                $params[$paramKey] = $id;
            }
            $sql = self::SQL_SELECT . implode(', ', $cols) . self::SQL_FROM . $safeTable
                . self::SQL_WHERE . SqlIdentifierValidator::quote(self::COL_ID)
                . ' IN (' . implode(', ', $placeholders) . ')' . $accessClause;
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row) && isset($row[self::COL_ID])) {
                    $results[(int) $row[self::COL_ID]] = $row;
                }
            }
        } catch (Exception $e) {
            error_log('[SqlCommentTargetMetadataRepository] Batch metadata lookup failed: ' . $e->getMessage());
        }

        return $results;
    }

    /** @return array<string, mixed>|null */
    private function fetchUserDisplayRow(string $table, int $userId): ?array
    {
        if ($this->pdo === null) {
            return null;
        }
        $cols = [SqlIdentifierValidator::quote(self::COL_ID)];
        foreach (['username', 'first_name', 'last_name'] as $col) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, $col)) {
                $cols[] = SqlIdentifierValidator::quote($col);
            }
        }
        $safeTable = SqlIdentifierValidator::quote($table);
        $sql = self::SQL_SELECT . implode(', ', $cols) . self::SQL_FROM . $safeTable
            . self::SQL_WHERE . SqlIdentifierValidator::quote(self::COL_ID) . ' = :id LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function resolveTargetTable(string $module, ?string $tablePrefix, ?int $actorTierId): ?string
    {
        $prefix = $this->resolveEffectivePrefix($module, $tablePrefix, $actorTierId);
        $candidate = $prefix . 'mod_' . $module . '_records';

        return SqlIdentifierValidator::isValid($candidate) ? $candidate : null;
    }

    private function resolveEffectivePrefix(string $module, ?string $tablePrefix, ?int $actorTierId): string
    {
        $explicitPrefix = ($tablePrefix !== null && $tablePrefix !== '') ? $tablePrefix : $this->defaultTablePrefix;
        if ($explicitPrefix !== null && $explicitPrefix !== '') {
            return $explicitPrefix;
        }
        $tier = ($actorTierId !== null && in_array($actorTierId, [2, 3, 4], true))
            ? AppTier::tryFromTierId($actorTierId)
            : null;
        if ($tier !== null) {
            return $tier->prefix();
        }

        return (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix($module);
    }

    /** @return list<string> */
    private function buildProjectedColumns(string $table, ?string $titleColumn): array
    {
        $cols = [SqlIdentifierValidator::quote(self::COL_ID)];
        if ($this->pdo === null) {
            return $cols;
        }
        foreach (self::ACL_COLUMNS as $col) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, $col)) {
                $cols[] = SqlIdentifierValidator::quote($col);
            }
        }
        if (
            $titleColumn !== null
            && $titleColumn !== ''
            && SqlIdentifierValidator::isValid($titleColumn)
            && !in_array($titleColumn, self::ACL_COLUMNS, true)
            && $titleColumn !== self::COL_ID
            && SqlTableSchemaHelper::hasColumn($this->pdo, $table, $titleColumn)
        ) {
            $cols[] = SqlIdentifierValidator::quote($titleColumn);
        }

        return $cols;
    }

    private function buildSpecialAccessClause(string $table): string
    {
        if ($this->pdo === null || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_SPECIAL_ACCESS)) {
            return '';
        }

        return ' AND ' . SqlIdentifierValidator::quote(self::COL_SPECIAL_ACCESS) . ' = 1';
    }
}
