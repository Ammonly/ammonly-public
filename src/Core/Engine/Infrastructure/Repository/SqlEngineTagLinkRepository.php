<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Domain\Repository\EngineTagLinkRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * PDO-backed implementation of {@see EngineTagLinkRepositoryInterface} using cached
 * {@see SqlTableSchemaHelper} introspection.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineTagLinkRepository implements EngineTagLinkRepositoryInterface
{
    private const string TAG_VALUE_SUFFIX = 'core_tag_value_records';
    private const string MODULE_TABLE_SUFFIX = 'core_module_records';

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
    ) {
        if (!TierRegistry::isValidPrefix($tablePrefix)) {
            throw new InvalidArgumentException('Invalid table prefix for tag link repository.');
        }
    }

    /** {@inheritdoc} */
    public function resolveModuleTagLinkTableForPrefix(string $prefix, int $moduleId): string
    {
        $modTable = SqlIdentifierValidator::quote($prefix . self::MODULE_TABLE_SUFFIX);
        try {
            $stmt = $this->pdo->prepare("SELECT `table_name` FROM {$modTable} WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $moduleId]);
            $tableName = (string) ($stmt->fetchColumn() ?: '');
        } catch (PDOException $e) {
            error_log('[SqlEngineTagLinkRepository] resolveModuleTagLinkTable failed: ' . $e->getMessage());

            return '';
        }

        if ($tableName === '' || !SqlIdentifierValidator::isValid($tableName)) {
            return '';
        }

        $linkTable = (string) preg_replace('/_records$/', '_tags', $tableName);
        if ($linkTable === $tableName) {
            $linkTable = $tableName . '_tags';
        }

        return SqlIdentifierValidator::isValid($linkTable) ? $linkTable : '';
    }

    /** {@inheritdoc} */
    public function linkTableExists(string $linkTable): bool
    {
        return SqlIdentifierValidator::isValid($linkTable)
            && SqlTableSchemaHelper::tableExists($this->pdo, $linkTable);
    }

    /** {@inheritdoc} */
    public function ensureModuleTagLinkTable(string $linkTable): void
    {
        if (!SqlIdentifierValidator::isValid($linkTable) || $this->linkTableExists($linkTable)) {
            return;
        }
        $quotedLink = SqlIdentifierValidator::quote($linkTable);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? "CREATE TABLE IF NOT EXISTS {$quotedLink} ("
                . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
                . 'record_id INTEGER NOT NULL, '
                . 'tag_id INTEGER NOT NULL, '
                . 'created_by INTEGER NOT NULL DEFAULT 1, '
                . 'created_at TEXT DEFAULT CURRENT_TIMESTAMP, '
                . 'UNIQUE (record_id, tag_id))'
            : "CREATE TABLE IF NOT EXISTS {$quotedLink} ("
                . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, '
                . '`record_id` INT UNSIGNED NOT NULL, '
                . '`tag_id` INT UNSIGNED NOT NULL, '
                . '`created_by` INT UNSIGNED NOT NULL DEFAULT 1, '
                . '`created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), '
                . 'PRIMARY KEY (`id`), '
                . 'UNIQUE KEY `uk_record_tag` (`record_id`, `tag_id`), '
                . 'KEY `idx_tag_record` (`tag_id`, `record_id`), '
                . 'KEY `idx_record_id` (`record_id`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        try {
            $this->pdo->exec($sql);
            SqlTableSchemaHelper::resetCache();
        } catch (PDOException $e) {
            error_log('[SqlEngineTagLinkRepository] ensureModuleTagLinkTable failed: ' . $e->getMessage());
        }
    }

    /** {@inheritdoc} */
    public function syncRecordTagIds(string $linkTable, int $recordId, array $tagIds, int $actorUserId): void
    {
        $quotedLink = SqlIdentifierValidator::quote($linkTable);
        if ($tagIds === []) {
            $stmt = $this->pdo->prepare("DELETE FROM {$quotedLink} WHERE `record_id` = :rid");
            $stmt->execute([':rid' => $recordId]);

            return;
        }

        $placeholders = implode(',', array_fill(0, count($tagIds), '?'));
        $delStmt = $this->pdo->prepare(
            "DELETE FROM {$quotedLink} WHERE `record_id` = ? AND `tag_id` NOT IN ({$placeholders})"
        );
        $delStmt->execute([$recordId, ...$tagIds]);

        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $insVerb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
        $insStmt = $this->pdo->prepare(
            "{$insVerb} {$quotedLink} (`record_id`, `tag_id`, `created_by`) VALUES (:rid, :tid, :uid)"
        );
        $userId = $actorUserId > 0 ? $actorUserId : 1;
        foreach ($tagIds as $tid) {
            $insStmt->execute([':rid' => $recordId, ':tid' => $tid, ':uid' => $userId]);
        }
    }

    /** {@inheritdoc} */
    public function fetchTagUsageCounts(string $linkTable, array $ids): array
    {
        if ($linkTable === '' || $ids === []) {
            return [];
        }
        $quotedLink = SqlIdentifierValidator::quote($linkTable);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `tag_id`, COUNT(*) AS `cnt` FROM {$quotedLink} "
                . "WHERE `tag_id` IN ({$placeholders}) GROUP BY `tag_id`"
            );
            $stmt->execute($ids);
            $counts = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $counts[(int) $row['tag_id']] = (int) $row['cnt'];
            }

            return $counts;
        } catch (PDOException $e) {
            error_log('[SqlEngineTagLinkRepository] fetchTagUsageCounts skipped: ' . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function fetchTierCreatorNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $userTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_users_records');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `username`, `first_name`, `last_name` '
                . "FROM {$userTable} WHERE `id` IN ({$placeholders})"
            );
            $stmt->execute($ids);
            $map = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $user) {
                $full = trim(((string) ($user['first_name'] ?? '')) . ' ' . ((string) ($user['last_name'] ?? '')));
                $uname = (string) ($user['username'] ?? '');
                $map[(int) $user['id']] = $full !== '' ? "{$full} ({$uname})" : $uname;
            }

            return $map;
        } catch (PDOException $e) {
            error_log('[SqlEngineTagLinkRepository] fetchTierCreatorNames lookup skipped: ' . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function findLocalTagSummaryRow(int $groupId, int $valueId): ?array
    {
        $localTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_VALUE_SUFFIX);
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `tag_group_id`, `module_id`, `value`, `label` FROM {$localTable} "
                . 'WHERE `id` = :id AND `tag_group_id` = :gid LIMIT 1'
            );
            $stmt->execute([':id' => $valueId, ':gid' => $groupId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlEngineTagLinkRepository] findLocalTagSummaryRow failed: ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function updateLocalTagValue(int $groupId, int $valueId, array $fields): void
    {
        $localTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_VALUE_SUFFIX);
        $stmt = $this->pdo->prepare(
            "UPDATE {$localTable} SET `label` = :lbl, `value` = :val, `color` = :clr, `special_access` = :acc "
            . 'WHERE `id` = :id AND `tag_group_id` = :gid'
        );
        $stmt->execute([
            ':lbl' => $fields['label'],
            ':val' => $fields['value'],
            ':clr' => $fields['color'],
            ':acc' => $fields['special_access'],
            ':id'  => $valueId,
            ':gid' => $groupId,
        ]);
    }

    /** {@inheritdoc} */
    public function deleteLocalTagValue(int $groupId, int $valueId): void
    {
        $localTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_VALUE_SUFFIX);
        $stmt = $this->pdo->prepare("DELETE FROM {$localTable} WHERE `id` = :id AND `tag_group_id` = :gid");
        $stmt->execute([':id' => $valueId, ':gid' => $groupId]);
    }

    /** {@inheritdoc} */
    public function purgeTagLinksAndRefreshRecords(
        string $linkTable,
        int $valueId,
        string $deletedLabel,
        callable $parseList,
    ): void {
        $quotedLink = SqlIdentifierValidator::quote($linkTable);
        try {
            $stmt = $this->pdo->prepare("DELETE FROM {$quotedLink} WHERE `tag_id` = :tid");
            $stmt->execute([':tid' => $valueId]);
        } catch (PDOException $e) {
            error_log('[SqlEngineTagLinkRepository] purgeTagLinks failed: ' . $e->getMessage());
        }

        $recordTable = (string) preg_replace('/_tags$/', '_records', $linkTable);
        if (!SqlIdentifierValidator::isValid($recordTable)) {
            return;
        }
        $quotedRecords = SqlIdentifierValidator::quote($recordTable);
        $escapedLike = '%' . SqlParameterSanitizer::escapeLikeWildcards($deletedLabel) . '%';
        try {
            $stmt = $this->pdo->prepare("SELECT `id`, `tags` FROM {$quotedRecords} WHERE `tags` LIKE :like");
            $stmt->execute([':like' => $escapedLike]);
            $upd = $this->pdo->prepare("UPDATE {$quotedRecords} SET `tags` = :tags WHERE `id` = :id");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $remaining = array_values(array_filter(
                    $parseList($row['tags'] ?? ''),
                    static fn(string $t): bool => mb_strtolower($t) !== mb_strtolower($deletedLabel)
                ));
                $upd->execute([':tags' => implode(', ', $remaining), ':id' => (int) $row['id']]);
            }
        } catch (PDOException $e) {
            error_log('[SqlEngineTagLinkRepository] refreshRecords after delete skipped: ' . $e->getMessage());
        }
    }
}
