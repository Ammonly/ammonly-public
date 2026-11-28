<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Transformer\TagsTransformer;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Handles physical per-module integer record-tag link tables ({prefix}mod_{module}_tags)
 * and canonical key-based cross-tier tag catalog synchronization (zero raw auto-increment ID mirroring).
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class TagLinkSynchronizer
{
    private const array TIER_PREFIXES = ['p_', 'h_', 'c_', 's_'];
    private const string TAG_VALUE_SUFFIX = 'core_tag_value_records';
    private const string MODULE_TABLE_SUFFIX = 'core_module_records';

    private string $tablePrefix;
    private CrossTierTagMirrorSynchronizer $mirrorSync;

    public function __construct(
        private PDO $pdo,
        string $tablePrefix,
        private TagsTransformer $transformer = new TagsTransformer(),
    ) {
        if (!in_array($tablePrefix, self::TIER_PREFIXES, true)) {
            throw new InvalidArgumentException('Invalid table prefix for tag link synchronizer.');
        }
        $this->tablePrefix = $tablePrefix;
        $this->mirrorSync = new CrossTierTagMirrorSynchronizer(
            $this->pdo,
            $this->tablePrefix,
            fn(string $t): bool => $this->linkTableExists($t),
            fn(string $p, int $m): string => $this->resolveModuleTagLinkTableForPrefix($p, $m),
            function (string $l, int $v, string $lbl): void {
                $this->purgeTagLinksAndRefreshRecords($l, $v, $lbl);
            },
        );
    }

    /**
     * Resolves the physical per-module tag link table name (e.g. `c_mod_companies_tags`).
     */
    public function resolveModuleTagLinkTable(int $moduleId): string
    {
        return $this->resolveModuleTagLinkTableForPrefix($this->tablePrefix, $moduleId);
    }

    /**
     * Checks whether the physical per-module tag link table already exists without executing DDL.
     */
    public function linkTableExists(string $linkTable): bool
    {
        if (!SqlIdentifierValidator::isValid($linkTable)) {
            return false;
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :tbl LIMIT 1"
            : 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :tbl LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':tbl' => $linkTable]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Ensures the physical per-module tag link table `{prefix}mod_{module}_tags` exists.
     */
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
        } catch (PDOException $e) {
            error_log('[TagLinkSynchronizer] ensureModuleTagLinkTable failed: ' . $e->getMessage());
        }
    }

    /**
     * Synchronizes integer links `(record_id, tag_id)` in `{linkTable}`.
     *
     * @param list<int> $tagIds
     */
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

    /**
     * @param list<mixed> $tagIds
     * @return array<int, int>
     */
    public function resolveTagUsageCounts(int $moduleId, array $tagIds): array
    {
        $linkTable = $this->resolveModuleTagLinkTable($moduleId);
        $ids = $this->filterPositiveIds($tagIds);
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
            error_log('[TagLinkSynchronizer] resolveTagUsageCounts skipped: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Resolves creator display names strictly from the active tier's own users table.
     * Never falls back to Panel users (`p_mod_users_records`) from non-Panel tiers.
     *
     * @param list<mixed> $userIds
     * @return array<int, string>
     */
    public function resolveCreatorNames(array $userIds): array
    {
        $ids = $this->filterPositiveIds($userIds);
        if ($ids === []) {
            return [];
        }

        $userTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_users_records');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `username`, `first_name`, `last_name` "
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
            error_log('[TagLinkSynchronizer] resolveCreatorNames lookup skipped: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Mirrors a newly created tag into sibling tiers strictly by canonical module name,
     * tag group name, and normalized tag value/label — never by raw auto-increment IDs.
     *
     * @param array<string, mixed> $tag
     */
    public function mirrorTagValueAcrossTiers(array $tag): void
    {
        $this->mirrorSync->mirrorTagValueAcrossTiers($tag);
    }

    /**
     * Updates a tag in the local tier by PK and synchronizes sibling tiers strictly by canonical key.
     *
     * @param array{label: string, value: string, color: string, special_access: int} $fields
     */
    public function updateTagAcrossTiers(
        int $groupId,
        int $valueId,
        array $fields,
        ?string $previousLabel = null,
        ?string $previousValue = null,
        ?int $moduleId = null,
    ): void {
        $existing = $this->fetchLocalTagRow($groupId, $valueId);
        $effectiveModuleId = $moduleId ?? (int) ($existing['module_id'] ?? 0);
        $matchLabel = $previousLabel ?? (string) ($existing['label'] ?? $fields['label']);
        $matchValue = $previousValue ?? (string) ($existing['value'] ?? $fields['value']);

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

        $this->mirrorSync->updateCanonicalTagAcrossSiblings(
            $effectiveModuleId,
            $groupId,
            $matchValue,
            $matchLabel,
            $fields
        );
    }

    public function deleteTagAcrossTiers(
        int $groupId,
        int $valueId,
        int $moduleId,
        string $deletedLabel,
        ?string $deletedValue = null,
    ): void {
        $existing = $this->fetchLocalTagRow($groupId, $valueId);
        $matchValue = $deletedValue ?? (string) ($existing['value'] ?? $deletedLabel);

        $linkTable = $this->resolveModuleTagLinkTable($moduleId);
        if ($linkTable !== '') {
            $this->purgeTagLinksAndRefreshRecords($linkTable, $valueId, $deletedLabel);
        }

        $localTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_VALUE_SUFFIX);
        $stmt = $this->pdo->prepare("DELETE FROM {$localTable} WHERE `id` = :id AND `tag_group_id` = :gid");
        $stmt->execute([':id' => $valueId, ':gid' => $groupId]);

        $this->mirrorSync->deleteCanonicalTagAcrossSiblings($moduleId, $groupId, $matchValue, $deletedLabel);
    }

    private function resolveModuleTagLinkTableForPrefix(string $prefix, int $moduleId): string
    {
        $modTable = SqlIdentifierValidator::quote($prefix . self::MODULE_TABLE_SUFFIX);
        try {
            $stmt = $this->pdo->prepare("SELECT `table_name` FROM {$modTable} WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $moduleId]);
            $tableName = (string) ($stmt->fetchColumn() ?: '');
        } catch (PDOException $e) {
            error_log('[TagLinkSynchronizer] resolveModuleTagLinkTable failed: ' . $e->getMessage());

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

    /** @return array<string, mixed>|null */
    private function fetchLocalTagRow(int $groupId, int $valueId): ?array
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
            error_log('[TagLinkSynchronizer] fetchLocalTagRow failed: ' . $e->getMessage());

            return null;
        }
    }

    private function purgeTagLinksAndRefreshRecords(string $linkTable, int $valueId, string $deletedLabel): void
    {
        $quotedLink = SqlIdentifierValidator::quote($linkTable);
        try {
            $stmt = $this->pdo->prepare("DELETE FROM {$quotedLink} WHERE `tag_id` = :tid");
            $stmt->execute([':tid' => $valueId]);
        } catch (PDOException $e) {
            error_log('[TagLinkSynchronizer] purgeTagLinks failed: ' . $e->getMessage());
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
                    $this->transformer->parseList($row['tags'] ?? ''),
                    static fn(string $t): bool => mb_strtolower($t) !== mb_strtolower($deletedLabel)
                ));
                $upd->execute([':tags' => implode(', ', $remaining), ':id' => (int) $row['id']]);
            }
        } catch (PDOException $e) {
            error_log('[TagLinkSynchronizer] refreshRecords after delete skipped: ' . $e->getMessage());
        }
    }

    /**
     * @param list<mixed> $rawIds
     * @return list<int>
     */
    private function filterPositiveIds(array $rawIds): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $rawIds),
            static fn(int $id): bool => $id > 0
        )));
    }
}
