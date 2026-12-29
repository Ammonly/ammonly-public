<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineTagCatalogRepositoryInterface;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * PDO-backed implementation of {@see EngineTagCatalogRepositoryInterface}.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineTagCatalogRepository implements EngineTagCatalogRepositoryInterface
{
    private const string SELECT_TAG_COLS = 'SELECT `id`, `tag_group_id`, `module_id`, `value`, `label`, `color`, '
        . '`sort_order`, `special_access`, `created_by`, `created_at`, `updated_at`';
    private const string TAG_VALUE_SUFFIX = 'core_tag_value_records';
    private const string TAG_GROUP_SUFFIX = 'core_tag_records';
    private const string MODULE_SUFFIX = 'core_module_records';

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
    ) {
        if (!TierRegistry::isValidPrefix($tablePrefix)) {
            throw new InvalidArgumentException('Invalid table prefix for tag catalog repository.');
        }
    }

    /** {@inheritdoc} */
    public function fetchTagsByGroupId(int $groupId): array
    {
        $valTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_VALUE_SUFFIX);
        $stmt = $this->pdo->prepare(
            self::SELECT_TAG_COLS
            . " FROM {$valTable} WHERE `tag_group_id` = :gid ORDER BY `sort_order` ASC, `id` ASC"
        );
        $stmt->execute([':gid' => $groupId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function fetchActiveTagsByModuleId(int $moduleId): array
    {
        $valTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_VALUE_SUFFIX);
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `tag_group_id`, `module_id`, `value`, `label`, `color`, `special_access` '
                . "FROM {$valTable} WHERE `module_id` = :mid AND `special_access` = 1 "
                . 'ORDER BY `sort_order` ASC, `label` ASC'
            );
            $stmt->execute([':mid' => $moduleId]);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlEngineTagCatalogRepository] fetchActiveTagsByModuleId failed: ' . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function fetchRecordLinkedTags(string $linkTable, int $recordId): array
    {
        $quotedLink = SqlIdentifierValidator::quote($linkTable);
        $valTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_VALUE_SUFFIX);
        try {
            $stmt = $this->pdo->prepare(
                'SELECT tv.`id`, tv.`value`, tv.`label`, tv.`color`, tv.`special_access` '
                . "FROM {$quotedLink} rt INNER JOIN {$valTable} tv ON tv.`id` = rt.`tag_id` "
                . 'WHERE rt.`record_id` = :rid ORDER BY rt.`id` ASC'
            );
            $stmt->execute([':rid' => $recordId]);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlEngineTagCatalogRepository] fetchRecordLinkedTags failed: ' . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function insertTagValue(
        int $targetGroupId,
        int $moduleId,
        string $shortVal,
        string $shortLbl,
        string $safeColor,
        int $userId,
    ): array {
        $valTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_VALUE_SUFFIX);
        $nextSort = $this->fetchNextSortOrder($targetGroupId);
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$valTable} (`tag_group_id`, `module_id`, `value`, `label`, `color`, "
            . '`sort_order`, `special_access`, `created_by`, `owner`) '
            . 'VALUES (:gid, :mid, :val, :lbl, :clr, :sort, 1, :uid, :owner)'
        );
        $stmt->execute([
            ':gid'   => $targetGroupId,
            ':mid'   => $moduleId,
            ':val'   => $shortVal,
            ':lbl'   => $shortLbl,
            ':clr'   => $safeColor,
            ':sort'  => $nextSort,
            ':uid'   => $userId,
            ':owner' => $userId,
        ]);

        return [
            'id'             => (int) $this->pdo->lastInsertId(),
            'tag_group_id'   => $targetGroupId,
            'module_id'      => $moduleId,
            'value'          => $shortVal,
            'label'          => $shortLbl,
            'color'          => $safeColor,
            'sort_order'     => $nextSort,
            'special_access' => 1,
            'created_by'     => $userId,
            'created_at'     => date('Y-m-d H:i:s'),
        ];
    }

    /** {@inheritdoc} */
    public function ensureModuleTagGroup(
        int $moduleId,
        string $modName,
        string $modLabel,
        int $userId,
    ): int {
        $tagTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_GROUP_SUFFIX);
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$tagTable} WHERE `module_id` = :mid ORDER BY `id` ASC LIMIT 1"
        );
        $stmt->execute([':mid' => $moduleId]);
        $existingId = $stmt->fetchColumn();
        if ($existingId !== false && (int) $existingId > 0) {
            return (int) $existingId;
        }

        $ins = $this->pdo->prepare(
            "INSERT INTO {$tagTable} (`module_id`, `name`, `label`, `description`, "
            . '`is_system`, `status`, `special_access`, `created_by`, `owner`) '
            . "VALUES (:mid, :name, :lbl, :desc, 1, 'active', 1, :uid, :owner)"
        );
        $ins->execute([
            ':mid'   => $moduleId,
            ':name'  => mb_substr("{$modName}_tags", 0, 64),
            ':lbl'   => mb_substr("Tags ({$modLabel})", 0, 128),
            ':desc'  => "User tags catalog for {$modLabel}",
            ':uid'   => $userId,
            ':owner' => $userId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** {@inheritdoc} */
    public function findTagValueById(int $groupId, int $valueId): ?array
    {
        $valTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_VALUE_SUFFIX);
        $stmt = $this->pdo->prepare(
            self::SELECT_TAG_COLS . " FROM {$valTable} WHERE `id` = :id AND `tag_group_id` = :gid LIMIT 1"
        );
        $stmt->execute([':id' => $valueId, ':gid' => $groupId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function findTagValueByLabel(int $groupId, int $moduleId, string $label): ?array
    {
        $valTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_VALUE_SUFFIX);
        $stmt = $this->pdo->prepare(
            self::SELECT_TAG_COLS . " FROM {$valTable} WHERE (`tag_group_id` = :gid OR `module_id` = :mid) "
            . 'AND (LOWER(`label`) = LOWER(:lbl) OR LOWER(`value`) = LOWER(:val)) LIMIT 1'
        );
        $stmt->execute([':gid' => $groupId, ':mid' => $moduleId, ':lbl' => $label, ':val' => $label]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function findModuleMetadataRow(int $moduleId): ?array
    {
        $modTable = SqlIdentifierValidator::quote($this->tablePrefix . self::MODULE_SUFFIX);
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `name`, `label`, `table_name` FROM {$modTable} WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $moduleId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlEngineTagCatalogRepository] findModuleMetadataRow failed: ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function findTagGroupModuleId(int $groupId): int
    {
        $grpTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_GROUP_SUFFIX);
        try {
            $stmt = $this->pdo->prepare("SELECT `module_id` FROM {$grpTable} WHERE `id` = :gid LIMIT 1");
            $stmt->execute([':gid' => $groupId]);

            return (int) ($stmt->fetchColumn() ?: 0);
        } catch (PDOException $e) {
            error_log('[SqlEngineTagCatalogRepository] findTagGroupModuleId failed: ' . $e->getMessage());

            return 0;
        }
    }

    /** {@inheritdoc} */
    public function resolveCanonicalSourceContext(int $moduleId, int $groupId): ?array
    {
        if ($moduleId <= 0 || $groupId <= 0) {
            return null;
        }
        $modTable = SqlIdentifierValidator::quote($this->tablePrefix . self::MODULE_SUFFIX);
        $grpTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_GROUP_SUFFIX);
        try {
            $modStmt = $this->pdo->prepare("SELECT `name` FROM {$modTable} WHERE `id` = :mid LIMIT 1");
            $modStmt->execute([':mid' => $moduleId]);
            $moduleName = trim((string) ($modStmt->fetchColumn() ?: ''));

            $grpStmt = $this->pdo->prepare("SELECT `name` FROM {$grpTable} WHERE `id` = :gid LIMIT 1");
            $grpStmt->execute([':gid' => $groupId]);
            $groupName = trim((string) ($grpStmt->fetchColumn() ?: ''));
        } catch (PDOException $e) {
            error_log('[SqlEngineTagCatalogRepository] resolveCanonicalSourceContext failed: ' . $e->getMessage());

            return null;
        }

        return ($moduleName !== '' && $groupName !== '')
            ? ['module_name' => $moduleName, 'group_name' => $groupName]
            : null;
    }

    private function fetchNextSortOrder(int $groupId): int
    {
        $valTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_VALUE_SUFFIX);
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(MAX(`sort_order`), 0) + 10 FROM {$valTable} WHERE `tag_group_id` = :gid"
        );
        $stmt->execute([':gid' => $groupId]);

        return (int) $stmt->fetchColumn();
    }
}
