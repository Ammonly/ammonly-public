<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Documents\Domain\Repository\DocumentRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL-backed Implementation of DocumentRepositoryInterface.
 *
 * Handles document record retrieval, settings lookup and uploaded file attachments.
 *
 * @package App\Modules\Workspace\Desk\Documents\Infrastructure\Repository
 */
final readonly class SqlDocumentRepository implements DocumentRepositoryInterface
{
    private const string DEFAULT_DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string DEFAULT_EXTENSIONS = 'pdf,doc,docx,xls,xlsx,ppt,pptx,odt,ods,odp,rtf,txt,csv,' .
        'json,xml,zip,7z,tar,gz,png,jpg,jpeg,webp,svg,gif';

    private const array FILE_PROJECTION_COLUMNS = [
        'id', 'document_id', 'version_id', 'file_name', 'file_path', 'file_size',
        'file_extension', 'mime_type', 'sort_order', 'created_by', 'created_at',
    ];

    private string $settingsTablePrefix;
    private string $documentsTablePrefix;
    private string $filesTable;

    /**
     * SqlDocumentRepository constructor.
     *
     * @param PDO         $pdo                  Database PDO connection.
     * @param string|null $settingsTablePrefix  Settings table prefix.
     * @param string|null $documentsTablePrefix Documents table prefix.
     */
    public function __construct(
        private PDO $pdo,
        ?string $settingsTablePrefix = null,
        ?string $documentsTablePrefix = null
    ) {
        $this->settingsTablePrefix = SqlIdentifierValidator::assertIdentifier(
            $settingsTablePrefix ?? AppTier::PREFIX_PANEL
        );
        $this->documentsTablePrefix = SqlIdentifierValidator::assertIdentifier(
            $documentsTablePrefix ?? (new TierPrefixResolver())->resolvePrefix('documents')
        );
        $this->filesTable = SqlIdentifierValidator::assertIdentifier(
            $this->documentsTablePrefix . 'mod_document_files_records'
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getSettings(): array
    {
        $table = $this->resolveSettingsTable();
        $rows = $this->fetchSettingsRows($table);

        $extRaw = (string) ($rows['documents_allowed_extensions'] ?? self::DEFAULT_EXTENSIONS);
        $allowed = array_values(array_filter(array_map('trim', explode(',', strtolower($extRaw)))));

        $allowOther = (string) ($rows['documents_allow_other_extensions'] ?? '0') === '1';
        $maxMb = max(1, (int) ($rows['documents_max_file_size_mb'] ?? 50));

        return [
            'allowed_extensions' => $allowed,
            'allow_other'        => $allowOther,
            'max_size_mb'        => $maxMb,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function fetchSettingsRows(string $table): array
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        try {
            $sql = sprintf(
                'SELECT setting_key, setting_value FROM %s WHERE category = :cat AND setting_key IN (' .
                "'documents_allowed_extensions', 'documents_allow_other_extensions', 'documents_max_file_size_mb')",
                $quotedTable
            );
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':cat' => 'documents']);
            return (array) $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $e) {
            error_log('SqlDocumentRepository fetchSettingsRows error: ' . $e->getMessage());
            return [];
        }
    }

    private function resolveSettingsTable(): string
    {
        $primary = $this->settingsTablePrefix . 'core_settings_records';
        $quotedPrimary = SqlIdentifierValidator::quote($primary);
        $fallback = AppTier::panel()->coreTable('settings_records');
        try {
            if ($this->pdo->query("SELECT 1 FROM {$quotedPrimary} LIMIT 1") !== false) {
                return $primary;
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }
        return $fallback;
    }

    /**
     * {@inheritdoc}
     */
    public function findDocumentById(int $id): ?array
    {
        $table = $this->documentsTablePrefix . 'mod_documents_records';
        $quotedTable = SqlIdentifierValidator::quote($table);
        $accessSql = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access')
            ? ' AND `special_access` = 1'
            : '';
        $sql = sprintf('SELECT `id`, `extension` FROM %s WHERE `id` = :id%s LIMIT 1', $quotedTable, $accessSql);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /**
     * {@inheritdoc}
     */
    public function insertDocument(array $data): int
    {
        $table = SqlIdentifierValidator::quote($this->documentsTablePrefix . 'mod_documents_records');
        $sql = sprintf(
            'INSERT INTO %s (`document_name`, `document_type`, `document_status`, `extension`, ' .
            '`current_version`, `company_id`, `project_id`, `special_access`, ' .
            '`created_by`, `owner`, `created_at`, `updated_at`) ' .
            "VALUES (:name, 'internal', 'draft', :ext, '1.0', :cid, :pid, 1, :cby, :owner, :cat, :uat)",
            $table
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':name'  => (string) $data['document_name'],
            ':ext'   => (string) $data['extension'],
            ':cid'   => isset($data['company_id']) ? (int) $data['company_id'] : null,
            ':pid'   => isset($data['project_id']) ? (int) $data['project_id'] : null,
            ':cby'   => (int) ($data['created_by'] ?? 1),
            ':owner' => (int) ($data['owner'] ?? 1),
            ':cat'   => (string) ($data['created_at'] ?? date(self::DEFAULT_DATETIME_FORMAT)),
            ':uat'   => (string) ($data['updated_at'] ?? date(self::DEFAULT_DATETIME_FORMAT)),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * {@inheritdoc}
     */
    public function insertDocumentFile(array $fileData): int
    {
        $table = $this->documentsTablePrefix . 'mod_document_files_records';
        $sql = sprintf(
            'INSERT INTO `%s` (`document_id`, `version_id`, `file_name`, `file_path`, `file_size`, ' .
            '`file_extension`, `mime_type`, `sort_order`, `created_by`, `created_at`) ' .
            'VALUES (:did, :vid, :fname, :fpath, :fsize, :ext, :mime, :sort, :cby, :cat)',
            $table
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':did'   => (int) $fileData['document_id'],
            ':vid'   => isset($fileData['version_id']) ? (int) $fileData['version_id'] : null,
            ':fname' => (string) $fileData['file_name'],
            ':fpath' => (string) $fileData['file_path'],
            ':fsize' => (int) $fileData['file_size'],
            ':ext'   => (string) $fileData['file_extension'],
            ':mime'  => (string) $fileData['mime_type'],
            ':sort'  => (int) ($fileData['sort_order'] ?? 0),
            ':cby'   => (int) ($fileData['created_by'] ?? 1),
            ':cat'   => (string) ($fileData['created_at'] ?? date(self::DEFAULT_DATETIME_FORMAT)),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * {@inheritdoc}
     */
    public function findAttachedFiles(int $documentId): array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->filesTable);
        if ($cols === []) {
            return [];
        }
        $selectSql = $this->buildFileSelectProjection($cols);
        $orderSql = isset($cols['sort_order']) ? '`sort_order` ASC, `id` ASC' : '`id` ASC';
        $quotedTable = SqlIdentifierValidator::quote($this->filesTable);
        $stmt = $this->pdo->prepare(
            "SELECT {$selectSql} FROM {$quotedTable} WHERE `document_id` = :did ORDER BY {$orderSql}"
        );
        $stmt->execute([':did' => $documentId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * {@inheritdoc}
     */
    public function findFile(int $documentId, int $fileId): ?array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->filesTable);
        if ($cols === []) {
            return null;
        }
        $selectSql = $this->buildFileSelectProjection($cols);
        $quotedTable = SqlIdentifierValidator::quote($this->filesTable);
        $stmt = $this->pdo->prepare(
            "SELECT {$selectSql} FROM {$quotedTable} WHERE `id` = :fid AND `document_id` = :did LIMIT 1"
        );
        $stmt->execute([':fid' => $fileId, ':did' => $documentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /**
     * @param array<string, mixed> $cols
     */
    private function buildFileSelectProjection(array $cols): string
    {
        $parts = [];
        foreach (self::FILE_PROJECTION_COLUMNS as $col) {
            $quoted = SqlIdentifierValidator::quote($col);
            $parts[] = isset($cols[$col]) ? $quoted : "NULL AS {$quoted}";
        }

        return implode(', ', $parts);
    }

    /**
     * {@inheritdoc}
     */
    public function deleteFileRecord(int $fileId, ?int $documentId = null): bool
    {
        $table = \App\Core\Database\Security\SqlIdentifierValidator::quote(
            $this->documentsTablePrefix . 'mod_document_files_records'
        );
        $params = [':id' => $fileId];
        $docClause = '';
        if ($documentId !== null) {
            $docClause = ' AND `document_id` = :did';
            $params[':did'] = $documentId;
        }
        $stmt = $this->pdo->prepare("DELETE FROM {$table} WHERE `id` = :id{$docClause}");

        return $stmt->execute($params) && $stmt->rowCount() > 0;
    }
}
