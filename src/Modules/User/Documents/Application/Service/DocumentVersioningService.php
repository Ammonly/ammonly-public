<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Documents\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Documents\Domain\Exception\DocumentNotFoundException;
use App\Modules\Documents\Domain\Model\DocumentVersion;
use Exception;
use PDO;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Service managing document lifecycle versioning, snapshots, and rollback.
 *
 * @package App\Modules\Documents\Application\Service
 */
final readonly class DocumentVersioningService
{
    private const string SQL_UPDATE = 'UPDATE ';
    private const string DATE_FORMAT = 'Y-m-d H:i:s';
    private const string TRANSLATION_CATEGORY = 'app';

    private string $tableDocuments;
    private string $tableVersions;

    /**
     * DocumentVersioningService constructor.
     *
     * @param PDO                      $pdo             Database PDO connection.
     * @param string|null              $documentsPrefix Documents table prefix.
     * @param TranslatorInterface|null $translator      Optional translator for localized version labels.
     */
    public function __construct(
        private PDO $pdo,
        ?string $documentsPrefix = null,
        private ?TranslatorInterface $translator = null
    ) {
        $prefix = SqlIdentifierValidator::assertIdentifier(
            $documentsPrefix ?? (new TierPrefixResolver())->resolvePrefix('documents')
        );
        $this->tableDocuments = $prefix . 'mod_documents_records';
        $this->tableVersions = $prefix . 'mod_document_versions_records';
    }

    /**
     * Creates an initial version (1.0) snapshot for a newly created document.
     *
     * @param int                  $documentId Unique document identifier.
     * @param array<string, mixed> $data       Initial document field values.
     * @param int                  $userId     User identifier creating the document.
     * @return DocumentVersion Created version instance.
     */
    public function createInitialVersion(int $documentId, array $data, int $userId = 1): DocumentVersion
    {
        return $this->insertVersion(
            $documentId,
            '1.0',
            $data,
            $userId,
            [
                'type'    => 'initial',
                'tag'     => $this->translate('documents.version.initial_tag', 'Version 1.0'),
                'summary' => $this->translate(
                    'documents.version.initial_summary',
                    'Document created (initial version)'
                ),
            ]
        );
    }

    /**
     * Creates a new version (minor or major) snapshot for an existing document.
     *
     * @param int         $documentId   Unique document identifier.
     * @param string      $versionType  Type of version increment: 'minor' or 'major'.
     * @param string|null $versionTag   Optional semantic milestone label.
     * @param string|null $changeNotes  Summary of modifications made in this version.
     * @param int         $userId       User authoring the new revision.
     * @return DocumentVersion Created version entity.
     * @throws DocumentNotFoundException If document does not exist or is unavailable.
     */
    public function createNewVersion(
        int $documentId,
        string $versionType = 'minor',
        ?string $versionTag = null,
        ?string $changeNotes = null,
        int $userId = 1
    ): DocumentVersion {
        $quotedDocs = SqlIdentifierValidator::quote($this->tableDocuments);
        $accessSql = $this->buildDocumentSpecialAccessSql();

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $document = $this->fetchDocumentData($documentId, true);
            $currentVer = (string) ($document['current_version'] ?? '1.0');
            $nextVer = $this->computeNextVersion($currentVer, $versionType);
            $this->markAllVersionsNonCurrent($documentId);
            $version = $this->insertVersion(
                $documentId,
                $nextVer,
                $document,
                $userId,
                ['type' => $versionType, 'tag' => $versionTag, 'summary' => $changeNotes]
            );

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

    /**
     * Reverts document content and fields to a specific historical version snapshot.
     *
     * @param int $documentId Target document identifier.
     * @param int $versionId  Version identifier to rollback to.
     * @param int $userId     User executing the rollback.
     * @return DocumentVersion Newly created rollback snapshot version.
     * @throws DocumentNotFoundException If document or version is not found.
     */
    public function rollbackToVersion(int $documentId, int $versionId, int $userId = 1): DocumentVersion
    {
        $this->fetchDocumentData($documentId);
        $quotedVersions = SqlIdentifierValidator::quote($this->tableVersions);
        $stmt = $this->pdo->prepare(
            'SELECT `snapshot_data`, `version_number` FROM ' . $quotedVersions .
            ' WHERE `id` = :vid AND `document_id` = :did LIMIT 1'
        );
        $stmt->execute([':vid' => $versionId, ':did' => $documentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            throw DocumentNotFoundException::forId($documentId);
        }

        /** @var array<string, mixed> $snapshot */
        $snapshot = json_decode((string) $row['snapshot_data'], true) ?: [];
        $targetVer = (string) $row['version_number'];
        $quotedDocs = SqlIdentifierValidator::quote($this->tableDocuments);
        $accessSql = $this->buildDocumentSpecialAccessSql();

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $updateStmt = $this->pdo->prepare(
                self::SQL_UPDATE . $quotedDocs . ' SET ' .
                '`document_name` = :name, `description` = :desc, ' .
                '`expiry_date` = :expiry, `link_url` = :link, `extension` = :ext ' .
                "WHERE `id` = :id{$accessSql}"
            );
            $updateStmt->execute([
                ':name'   => $snapshot['document_name']
                    ?? $this->translate('documents.default_name', 'Document'),
                ':desc'   => $snapshot['description'] ?? null,
                ':expiry' => $snapshot['expiry_date'] ?? null,
                ':link'   => $snapshot['link_url'] ?? null,
                ':ext'    => $snapshot['extension'] ?? null,
                ':id'     => $documentId,
            ]);

            $tag = $this->translate(
                'documents.version.rollback_tag',
                "Rollback to {$targetVer}",
                ['version' => $targetVer]
            );
            $summary = $this->translate(
                'documents.version.rollback_summary',
                "Restored version {$targetVer}",
                ['version' => $targetVer]
            );

            $version = $this->createNewVersion($documentId, 'minor', $tag, $summary, $userId);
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

    /**
     * Retrieves the complete version history for a given document.
     *
     * @param int $documentId Target document identifier.
     * @return array<DocumentVersion> List of historical versions ordered newest first.
     */
    public function getVersionHistory(int $documentId): array
    {
        $quotedVersions = SqlIdentifierValidator::quote($this->tableVersions);
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `document_id`, `version_number`, `version_type`, `version_tag`, ' .
            '`change_summary`, `snapshot_data`, `is_current`, `created_by`, `created_at` ' .
            'FROM ' . $quotedVersions . ' ' .
            'WHERE `document_id` = :did ORDER BY `id` DESC'
        );
        $stmt->execute([':did' => $documentId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $versions = [];
        foreach ($rows as $row) {
            $versions[] = $this->hydrateVersion($row);
        }

        return $versions;
    }

    /**
     * Computes next semantic version number based on current version and increment type.
     *
     * @param string $current Current version string (e.g. '1.0' or '2.3').
     * @param string $type    Increment type: 'minor' or 'major'.
     * @return string Next version string (e.g. '1.1' or '2.0').
     */
    public function computeNextVersion(string $current, string $type): string
    {
        $parts = explode('.', $current);
        $major = isset($parts[0]) && is_numeric($parts[0]) ? (int) $parts[0] : 1;
        $minor = isset($parts[1]) && is_numeric($parts[1]) ? (int) $parts[1] : 0;

        return $type === 'major'
            ? ($major + 1) . '.0'
            : $major . '.' . ($minor + 1);
    }

    /**
     * @param array<string, mixed> $r
     */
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

    /**
     * Fetches current active document row data as an associative array.
     *
     * @param int $documentId Target document identifier.
     * @return array<string, mixed> Document data row.
     * @throws DocumentNotFoundException If document is not found or not available.
     */
    private function fetchDocumentData(int $documentId, bool $forUpdate = false): array
    {
        $quotedDocs = SqlIdentifierValidator::quote($this->tableDocuments);
        $accessSql = $this->buildDocumentSpecialAccessSql();
        $isSqlite = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $lockSql = ($forUpdate && !$isSqlite) ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `document_name`, `description`, `expiry_date`, `link_url`, `extension`, ' .
            '`current_version` FROM ' . $quotedDocs . " WHERE `id` = :id{$accessSql} LIMIT 1{$lockSql}"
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

    /**
     * Marks all versions of a document as non-current.
     *
     * @param int $documentId Document identifier.
     */
    private function markAllVersionsNonCurrent(int $documentId): void
    {
        $quotedVersions = SqlIdentifierValidator::quote($this->tableVersions);
        $stmt = $this->pdo->prepare(
            self::SQL_UPDATE . $quotedVersions . ' SET `is_current` = 0 WHERE `document_id` = :did'
        );
        $stmt->execute([':did' => $documentId]);
    }

    /**
     * @param array<string, mixed>                                                      $snapshot
     * @param array{type?: string, tag?: ?string, summary?: ?string, is_current?: bool} $meta
     */
    private function insertVersion(
        int $documentId,
        string $versionNum,
        array $snapshot,
        int $userId,
        array $meta = []
    ): DocumentVersion {
        $type = (string) ($meta['type'] ?? 'minor');
        $tag = isset($meta['tag']) ? (string) $meta['tag'] : null;
        $summary = isset($meta['summary']) ? (string) $meta['summary'] : null;
        $isCurrent = (bool) ($meta['is_current'] ?? true);
        $now = date(self::DATE_FORMAT);

        $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $quotedVersions = SqlIdentifierValidator::quote($this->tableVersions);

        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . $quotedVersions . ' ' .
            '(`document_id`, `version_number`, `version_type`, `version_tag`, `change_summary`, ' .
            '`snapshot_data`, `is_current`, `created_by`, `created_at`) ' .
            'VALUES (:did, :vnum, :vtype, :vtag, :vsum, :vsnap, :vcur, :cby, :cat)'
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

    /**
     * @param array<string, int|float|string|bool> $params
     */
    private function translate(string $key, string $default, array $params = []): string
    {
        if ($this->translator === null) {
            return $default;
        }
        $translated = $this->translator->translate($key, $params, self::TRANSLATION_CATEGORY);

        return ($translated !== '' && $translated !== $key) ? $translated : $default;
    }
}
