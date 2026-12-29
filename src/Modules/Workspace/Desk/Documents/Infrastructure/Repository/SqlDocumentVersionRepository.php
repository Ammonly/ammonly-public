<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Documents\Domain\Exception\DocumentNotFoundException;
use App\Modules\Workspace\Desk\Documents\Domain\Model\DocumentVersion;
use App\Modules\Workspace\Desk\Documents\Domain\Repository\DocumentVersionRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation of DocumentVersionRepositoryInterface with InnoDB row locking and atomic rollbacks.
 */
final readonly class SqlDocumentVersionRepository implements DocumentVersionRepositoryInterface
{
    private const string SQL_UPDATE = 'UPDATE ';
    private const string DATE_FORMAT = 'Y-m-d H:i:s';

    private string $tableDocuments;
    private string $tableVersions;

    public function __construct(
        private PDO $pdo,
        ?string $documentsPrefix = null,
    ) {
        $prefix = SqlIdentifierValidator::assertIdentifier(
            $documentsPrefix ?? (new TierPrefixResolver())->resolvePrefix('documents')
        );
        $this->tableDocuments = $prefix . 'mod_documents_records';
        $this->tableVersions = $prefix . 'mod_document_versions_records';
    }

    public function insertVersion(
        int $documentId,
        string $versionNum,
        array $snapshot,
        int $userId,
        array $meta = [],
    ): DocumentVersion {
        $type = (string) ($meta['type'] ?? 'minor');
        $tag = isset($meta['tag']) ? (string) $meta['tag'] : null;
        $summary = isset($meta['summary']) ? (string) $meta['summary'] : null;
        $isCurrent = (bool) ($meta['is_current'] ?? true);
        $now = date(self::DATE_FORMAT);
        $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $quotedVersions = SqlIdentifierValidator::quote($this->tableVersions);

        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . $quotedVersions . ' '
            . '(`document_id`, `version_number`, `version_type`, `version_tag`, `change_summary`, '
            . '`snapshot_data`, `is_current`, `created_by`, `created_at`) '
            . 'VALUES (:did, :vnum, :vtype, :vtag, :vsum, :vsnap, :vcur, :cby, :cat)'
        );
        $stmt->execute([
            ':did'   => $documentId,
            ':vnum'  => $versionNum,
            ':vtype' => $type,
            ':vtag'  => $tag,
            ':vsum'  => $summary,
            ':vsnap' => $json,
            ':vcur'  => $isCurrent ? 1 : 0,
            ':cby'   => $userId,
            ':cat'   => $now,
        ]);

        return new DocumentVersion(
            (int) $this->pdo->lastInsertId(),
            $documentId,
            $versionNum,
            $type,
            $tag,
            $summary,
            $snapshot,
            $isCurrent,
            $userId,
            $now
        );
    }

    public function createNextVersionTransactionally(
        int $documentId,
        int $userId,
        callable $nextVersionResolver,
        array $meta,
    ): DocumentVersion {
        $quotedDocs = SqlIdentifierValidator::quote($this->tableDocuments);
        $accessSql = $this->buildDocumentSpecialAccessSql();
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $document = $this->fetchDocumentData($documentId, true);
            $nextVer = $nextVersionResolver((string) ($document['current_version'] ?? '1.0'));
            $this->markAllVersionsNonCurrent($documentId);
            $version = $this->insertVersion($documentId, $nextVer, $document, $userId, $meta);

            $stmt = $this->pdo->prepare(
                self::SQL_UPDATE . $quotedDocs . " SET `current_version` = :ver WHERE `id` = :id{$accessSql}"
            );
            $stmt->execute([':ver' => $nextVer, ':id' => $documentId]);

            if ($startedTx) {
                $this->pdo->commit();
            }

            return $version;
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function findVersionSnapshotOrFail(int $documentId, int $versionId): array
    {
        $this->fetchDocumentData($documentId);
        $quotedVersions = SqlIdentifierValidator::quote($this->tableVersions);
        $stmt = $this->pdo->prepare(
            'SELECT `snapshot_data`, `version_number` FROM ' . $quotedVersions
            . ' WHERE `id` = :vid AND `document_id` = :did LIMIT 1'
        );
        $stmt->execute([':vid' => $versionId, ':did' => $documentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw DocumentNotFoundException::forId($documentId);
        }

        /** @var array<string, mixed> $snapshot */
        $snapshot = json_decode((string) $row['snapshot_data'], true) ?: [];

        return ['snapshot' => $snapshot, 'version_number' => (string) $row['version_number']];
    }

    public function restoreDocumentFieldsAndRecordRollback(
        int $documentId,
        array $restoredFields,
        callable $createRollbackVersion,
    ): DocumentVersion {
        $quotedDocs = SqlIdentifierValidator::quote($this->tableDocuments);
        $accessSql = $this->buildDocumentSpecialAccessSql();
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $updateStmt = $this->pdo->prepare(
                self::SQL_UPDATE . $quotedDocs . ' SET '
                . '`document_name` = :name, `description` = :desc, '
                . '`expiry_date` = :expiry, `link_url` = :link, `extension` = :ext '
                . "WHERE `id` = :id{$accessSql}"
            );
            $updateStmt->execute([
                ':name'   => $restoredFields['document_name'] ?? 'Document',
                ':desc'   => $restoredFields['description'] ?? null,
                ':expiry' => $restoredFields['expiry_date'] ?? null,
                ':link'   => $restoredFields['link_url'] ?? null,
                ':ext'    => $restoredFields['extension'] ?? null,
                ':id'     => $documentId,
            ]);

            $version = $createRollbackVersion();
            if ($startedTx) {
                $this->pdo->commit();
            }

            return $version;
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function findVersionHistory(int $documentId): array
    {
        $quotedVersions = SqlIdentifierValidator::quote($this->tableVersions);
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `document_id`, `version_number`, `version_type`, `version_tag`, '
            . '`change_summary`, `snapshot_data`, `is_current`, `created_by`, `created_at` '
            . 'FROM ' . $quotedVersions . ' WHERE `document_id` = :did ORDER BY `id` DESC'
        );
        $stmt->execute([':did' => $documentId]);

        $versions = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $versions[] = $this->hydrateVersion($row);
        }

        return $versions;
    }

    /** @param array<string, mixed> $r */
    private function hydrateVersion(array $r): DocumentVersion
    {
        $snap = json_decode((string) ($r['snapshot_data'] ?? '{}'), true) ?: [];

        return new DocumentVersion(
            (int) $r['id'],
            (int) $r['document_id'],
            (string) $r['version_number'],
            (string) $r['version_type'],
            $r['version_tag'] !== null ? (string) $r['version_tag'] : null,
            $r['change_summary'] !== null ? (string) $r['change_summary'] : null,
            $snap,
            (bool) $r['is_current'],
            (int) $r['created_by'],
            (string) $r['created_at']
        );
    }

    /** @return array<string, mixed> */
    private function fetchDocumentData(int $documentId, bool $forUpdate = false): array
    {
        $quotedDocs = SqlIdentifierValidator::quote($this->tableDocuments);
        $accessSql = $this->buildDocumentSpecialAccessSql();
        $isSqlite = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $lockSql = ($forUpdate && !$isSqlite) ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `document_name`, `description`, `expiry_date`, `link_url`, `extension`, '
            . '`current_version` FROM ' . $quotedDocs . " WHERE `id` = :id{$accessSql} LIMIT 1{$lockSql}"
        );
        $stmt->execute([':id' => $documentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw DocumentNotFoundException::forId($documentId);
        }

        return $row;
    }

    private function buildDocumentSpecialAccessSql(): string
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $this->tableDocuments, 'special_access')
            ? ' AND `special_access` = 1'
            : '';
    }

    private function markAllVersionsNonCurrent(int $documentId): void
    {
        $quotedVersions = SqlIdentifierValidator::quote($this->tableVersions);
        $this->pdo->prepare(
            self::SQL_UPDATE . $quotedVersions . ' SET `is_current` = 0 WHERE `document_id` = :did'
        )->execute([':did' => $documentId]);
    }
}
