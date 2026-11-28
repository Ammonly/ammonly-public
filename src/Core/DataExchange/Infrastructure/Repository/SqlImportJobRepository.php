<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\DataExchange\Domain\Repository\ImportJobRepositoryInterface;
use PDO;
use Exception;

/**
 * SQL persistence implementation of ImportJobRepositoryInterface.
 *
 * @package App\Core\DataExchange\Infrastructure\Repository
 */
final class SqlImportJobRepository implements ImportJobRepositoryInterface
{
    private string $tableName;

    private readonly string $tablePrefix;

    /**
     * SqlImportJobRepository constructor.
     *
     * @param PDO         $pdo         Active database connection.
     * @param string|null $tablePrefix Prefix for tables.
     */
    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tableName = $this->tablePrefix . 'mod_import_jobs_records';
    }

    /**
     * {@inheritdoc}
     */
    public function findById(int $jobId): ?array
    {
        if ($jobId <= 0) {
            return null;
        }

        try {
            $sql = 'SELECT id, module_name, file_name, file_path, total_rows, processed_rows, imported_rows, '
                . 'updated_rows, skipped_rows, failed_rows, status, error_summary, created_by, created_at, updated_at '
                . "FROM `{$this->tableName}` WHERE id = :id LIMIT 1";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $jobId]);
            $job = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($job) ? $job : null;
        } catch (Exception $e) {
            error_log('Failed to fetch import job by ID: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function createJob(string $moduleName, string $filePath, ?int $userId): int
    {
        try {
            $sql = "INSERT INTO `{$this->tableName}` "
                . '(module_name, file_name, file_path, total_rows, processed_rows, imported_rows, '
                . 'updated_rows, skipped_rows, failed_rows, status, created_by, created_at, updated_at) '
                . "VALUES (:module, :fname, :fpath, 0, 0, 0, 0, 0, 0, 'pending', :uid, :created_at, :updated_at)";

            $now = date('Y-m-d H:i:s');
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':module'     => $moduleName,
                ':fname'      => basename($filePath),
                ':fpath'      => $filePath,
                ':uid'        => $userId,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);

            return (int) $this->pdo->lastInsertId();
        } catch (Exception $e) {
            error_log('Failed to create import job record: ' . $e->getMessage());

            return 0;
        }
    }
}
