<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Documents\Domain\Repository\DocumentFolderRepositoryInterface;
use PDO;
use PDOException;

/**
 * MariaDB/SQLite repository for hierarchical Document Folders (`c_mod_document_folders_records` /
 * `h_mod_document_folders_records`) with `FOR UPDATE` transactional soft-delete and Helpdesk `company_id` isolation.
 */
final readonly class SqlDocumentFolderRepository implements DocumentFolderRepositoryInterface
{
    private const string DEFAULT_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?string $documentsPrefix = null,
    ) {
        $raw = $documentsPrefix ?? (new TierPrefixResolver())->resolvePrefix('documents');
        $this->prefix = SqlIdentifierValidator::assertIdentifier($raw);
    }

    /** {@inheritdoc} */
    public function listActiveFolders(?int $companyId = null): array
    {
        $table = $this->foldersTable();
        $quoted = SqlIdentifierValidator::quote($table);
        $where = '`special_access` = 1';
        $params = [];

        if (
            $companyId !== null && $companyId > 0
            && SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'company_id')
        ) {
            $where .= ' AND `company_id` = :cid';
            $params[':cid'] = $companyId;
        }

        $coSelect = (new \App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn())
            ->selectOrNull($this->pdo, $table, $quoted);
        $sql = "SELECT `id`, `folder_name`, `parent_id`, `color`, `icon_class`, `sort_order`, "
            . "`company_id`, `owner`, {$coSelect}, `created_by`, `created_at`, `updated_at`, `special_access` "
            . "FROM {$quoted} WHERE {$where} ORDER BY `sort_order` ASC, `folder_name` ASC, `id` ASC";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlDocumentFolderRepository] listActiveFolders: ' . $e->getMessage());
            return [];
        }
    }

    /** {@inheritdoc} */
    public function findById(int $folderId): ?array
    {
        if ($folderId <= 0) {
            return null;
        }
        $table = $this->foldersTable();
        $quoted = SqlIdentifierValidator::quote($table);
        $coSelect = (new \App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn())
            ->selectOrNull($this->pdo, $table, $quoted);
        $sql = "SELECT `id`, `folder_name`, `parent_id`, `color`, `icon_class`, `sort_order`, "
            . "`company_id`, `owner`, {$coSelect}, `created_by`, `created_at`, `updated_at`, `special_access` "
            . "FROM {$quoted} WHERE `id` = :id AND `special_access` = 1 LIMIT 1";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $folderId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlDocumentFolderRepository] findById: ' . $e->getMessage());
            return null;
        }
    }

    /** {@inheritdoc} */
    public function countDocumentsByFolder(?int $companyId = null, ?int $ownerOnlyUserId = null): array
    {
        $docTable = $this->documentsTable();
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $docTable, 'folder_id')) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($docTable);
        $where = '`special_access` = 1';
        $params = [];

        if (
            $companyId !== null && $companyId > 0
            && SqlTableSchemaHelper::hasColumn($this->pdo, $docTable, 'company_id')
        ) {
            $where .= ' AND `company_id` = :cid';
            $params[':cid'] = $companyId;
        }
        if ($ownerOnlyUserId !== null && $ownerOnlyUserId > 0) {
            $coTable = $this->prefix . 'core_record_co_owners';
            if (SqlTableSchemaHelper::getTableColumns($this->pdo, $coTable) !== []) {
                $coQuoted = SqlIdentifierValidator::quote($coTable);
                $where .= " AND (`owner` = :uid OR EXISTS (SELECT 1 FROM {$coQuoted} AS `co` "
                    . "WHERE `co`.`module_name` = 'documents' AND `co`.`record_id` = {$quoted}.`id` "
                    . 'AND `co`.`user_id` = :co_uid))';
                $params[':uid'] = $ownerOnlyUserId;
                $params[':co_uid'] = $ownerOnlyUserId;
            } else {
                $where .= ' AND `owner` = :uid';
                $params[':uid'] = $ownerOnlyUserId;
            }
        }

        $sql = "SELECT COALESCE(`folder_id`, 0) AS `fid`, COUNT(`id`) AS `cnt` "
            . "FROM {$quoted} WHERE {$where} GROUP BY COALESCE(`folder_id`, 0)";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $counts = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $counts[(int) $row['fid']] = (int) $row['cnt'];
            }

            return $counts;
        } catch (PDOException $e) {
            error_log('[SqlDocumentFolderRepository] countDocumentsByFolder: ' . $e->getMessage());
            return [];
        }
    }

    /** {@inheritdoc} */
    public function create(array $data): int
    {
        $quoted = SqlIdentifierValidator::quote($this->foldersTable());
        $now = date(self::DEFAULT_DATETIME_FORMAT);
        $sql = "INSERT INTO {$quoted} (`folder_name`, `parent_id`, `color`, `icon_class`, `sort_order`, "
            . "`company_id`, `created_by`, `owner`, `created_at`, `updated_at`, `special_access`) "
            . 'VALUES (:name, :pid, :color, :icon, :sort, :cid, :cby, :owner, :cat, :uat, 1)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':name'  => (string) $data['folder_name'],
            ':pid'   => isset($data['parent_id']) && (int) $data['parent_id'] > 0 ? (int) $data['parent_id'] : null,
            ':color' => (string) ($data['color'] ?? 'blue'),
            ':icon'  => (string) ($data['icon_class'] ?? 'bi bi-folder2'),
            ':sort'  => (int) ($data['sort_order'] ?? 10),
            ':cid'   => isset($data['company_id']) && (int) $data['company_id'] > 0 ? (int) $data['company_id'] : null,
            ':cby'   => (int) ($data['created_by'] ?? 1),
            ':owner' => (int) ($data['owner'] ?? 1),
            ':cat'   => $now,
            ':uat'   => $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** {@inheritdoc} */
    public function update(int $folderId, array $data): bool
    {
        $quoted = SqlIdentifierValidator::quote($this->foldersTable());
        $sql = "UPDATE {$quoted} SET `folder_name` = :name, `parent_id` = :pid, `color` = :color, "
            . "`icon_class` = :icon, `sort_order` = :sort, `updated_at` = :uat "
            . 'WHERE `id` = :id AND `special_access` = 1';

        $stmt = $this->pdo->prepare($sql);

        return $stmt->execute([
            ':name'  => (string) $data['folder_name'],
            ':pid'   => isset($data['parent_id']) && (int) $data['parent_id'] > 0 ? (int) $data['parent_id'] : null,
            ':color' => (string) ($data['color'] ?? 'blue'),
            ':icon'  => (string) ($data['icon_class'] ?? 'bi bi-folder2'),
            ':sort'  => (int) ($data['sort_order'] ?? 10),
            ':uat'   => date(self::DEFAULT_DATETIME_FORMAT),
            ':id'    => $folderId,
        ]);
    }

    /** {@inheritdoc} */
    public function softDeleteAndDetach(int $folderId, ?int $newParentId): bool
    {
        $foldersQuoted = SqlIdentifierValidator::quote($this->foldersTable());
        $docsTable = $this->documentsTable();
        $docsQuoted = SqlIdentifierValidator::quote($docsTable);
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $forUpdate = $driver === 'mysql' ? ' FOR UPDATE' : '';
        $startedTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();

        try {
            $lockStmt = $this->pdo->prepare(
                "SELECT `id` FROM {$foldersQuoted} WHERE `id` = :id AND `special_access` = 1{$forUpdate}"
            );
            $lockStmt->execute([':id' => $folderId]);
            if ($lockStmt->fetchColumn() === false) {
                if ($startedTx && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                return false;
            }

            $now = date(self::DEFAULT_DATETIME_FORMAT);
            $promote = $this->pdo->prepare(
                "UPDATE {$foldersQuoted} SET `parent_id` = :npid, `updated_at` = :uat "
                . 'WHERE `parent_id` = :fid AND `special_access` = 1'
            );
            $promote->execute([':npid' => $newParentId, ':uat' => $now, ':fid' => $folderId]);

            if (SqlTableSchemaHelper::hasColumn($this->pdo, $docsTable, 'folder_id')) {
                $detach = $this->pdo->prepare(
                    "UPDATE {$docsQuoted} SET `folder_id` = NULL, `updated_at` = :uat WHERE `folder_id` = :fid"
                );
                $detach->execute([':uat' => $now, ':fid' => $folderId]);
            }

            $del = $this->pdo->prepare(
                "UPDATE {$foldersQuoted} SET `special_access` = 3, `updated_at` = :uat WHERE `id` = :id"
            );
            $del->execute([':uat' => $now, ':id' => $folderId]);

            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return true;
        } catch (PDOException $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function assignDocumentsToFolder(array $documentIds, ?int $folderId): int
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $documentIds),
            static fn(int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return 0;
        }
        $docsQuoted = SqlIdentifierValidator::quote($this->documentsTable());
        $placeholders = [];
        $params = [
            ':fid' => $folderId !== null && $folderId > 0 ? $folderId : null,
            ':uat' => date(self::DEFAULT_DATETIME_FORMAT),
        ];
        foreach ($ids as $idx => $docId) {
            $key = ':doc_' . $idx;
            $placeholders[] = $key;
            $params[$key] = $docId;
        }
        $inSql = implode(', ', $placeholders);
        $stmt = $this->pdo->prepare(
            "UPDATE {$docsQuoted} SET `folder_id` = :fid, `updated_at` = :uat "
            . "WHERE `id` IN ({$inSql}) AND `special_access` = 1"
        );
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /** {@inheritdoc} */
    public function findDocumentSecurityRow(int $documentId): ?array
    {
        if ($documentId <= 0) {
            return null;
        }

        return (new \App\Core\Engine\Application\Persistence\RecordSecurityRowReader())
            ->fetch($this->pdo, $this->documentsTable(), $documentId);
    }

    private function foldersTable(): string
    {
        return $this->prefix . 'mod_document_folders_records';
    }

    private function documentsTable(): string
    {
        return $this->prefix . 'mod_documents_records';
    }
}
