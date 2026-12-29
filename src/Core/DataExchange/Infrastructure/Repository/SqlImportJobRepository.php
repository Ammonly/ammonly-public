<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\DataExchange\Domain\Model\ImportResultDto;
use App\Core\DataExchange\Domain\Repository\ImportJobRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * SQL persistence implementation of ImportJobRepositoryInterface.
 */
final class SqlImportJobRepository implements ImportJobRepositoryInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    private readonly string $tablePrefix;
    private readonly string $quotedTable;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
        $this->quotedTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_import_jobs_records');
    }

    public function findById(int $jobId): ?array
    {
        if ($jobId <= 0) {
            return null;
        }

        try {
            $sql = 'SELECT id, module_name, file_name, file_path, total_rows, processed_rows, imported_rows, '
                . 'updated_rows, skipped_rows, failed_rows, status, error_summary, created_by, created_at, updated_at '
                . "FROM {$this->quotedTable} WHERE id = :id LIMIT 1";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $jobId]);
            $job = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($job) ? $job : null;
        } catch (Exception $e) {
            error_log('Failed to fetch import job by ID: ' . $e->getMessage());

            return null;
        }
    }

    public function createJob(string $moduleName, string $filePath, ?int $userId): int
    {
        try {
            $sql = "INSERT INTO {$this->quotedTable} "
                . '(module_name, file_name, file_path, total_rows, processed_rows, imported_rows, '
                . 'updated_rows, skipped_rows, failed_rows, status, created_by, created_at, updated_at) '
                . "VALUES (:module, :fname, :fpath, 0, 0, 0, 0, 0, 0, 'pending', :uid, :created_at, :updated_at)";

            $now = date(self::DATETIME_FORMAT);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':module'     => $moduleName,
                ':fname'      => basename($filePath),
                ':fpath'      => $filePath,
                ':uid'        => $userId ?? 1,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);

            return (int) $this->pdo->lastInsertId();
        } catch (Exception $e) {
            error_log('Failed to create import job record: ' . $e->getMessage());

            return 0;
        }
    }

    public function updateProgress(int $jobId, int $processedRows): void
    {
        $sql = "UPDATE {$this->quotedTable} SET processed_rows = :processed, updated_at = :updated_at WHERE id = :id";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':processed'  => $processedRows,
            ':updated_at' => date(self::DATETIME_FORMAT),
            ':id'         => $jobId,
        ]);
    }

    public function updateCompletionStatus(
        int $jobId,
        string $status,
        ?ImportResultDto $result = null,
        array $fallbackErrors = [],
    ): void {
        $total = $result !== null ? $result->totalRows : 0;
        $errors = $result !== null ? $result->errors : $fallbackErrors;
        $errorSummary = $errors !== [] ? (string) json_encode(array_slice($errors, 0, 50)) : null;

        $sql = "UPDATE {$this->quotedTable} SET "
            . 'status = :status, total_rows = :total, processed_rows = :processed, '
            . 'imported_rows = :imported, updated_rows = :updated, skipped_rows = :skipped, '
            . 'failed_rows = :failed, error_summary = :error_summary, updated_at = :updated_at '
            . 'WHERE id = :id';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':status'        => $status,
            ':total'         => $total,
            ':processed'     => $total,
            ':imported'      => $result !== null ? $result->importedRows : 0,
            ':updated'       => $result !== null ? $result->updatedRows : 0,
            ':skipped'       => $result !== null ? $result->skippedRows : 0,
            ':failed'        => $result !== null ? $result->failedRows : 0,
            ':error_summary' => $errorSummary,
            ':updated_at'    => date(self::DATETIME_FORMAT),
            ':id'            => $jobId,
        ]);
    }

    public function findAuthoritativeActorRow(int $userId): ?array
    {
        $rawTable = $this->tablePrefix . 'mod_users_records';
        if ($userId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)) {
            return null;
        }

        $usersTable = SqlIdentifierValidator::quote($rawTable);
        $selectCols = 'id, is_superuser, profile_id, access_id, special_access';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'company_id')) {
            $selectCols .= ', company_id';
        }

        $stmt = $this->pdo->prepare("SELECT {$selectCols} FROM {$usersTable} WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : null;
    }

    public function hasProfileModulesTable(): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, $this->tablePrefix . 'core_profile_modules');
    }
}
