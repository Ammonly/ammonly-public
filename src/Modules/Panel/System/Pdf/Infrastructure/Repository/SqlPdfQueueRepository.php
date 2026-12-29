<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfQueueRepositoryInterface;
use Exception;
use PDO;
use PDOException;

/**
 * SQL persistence implementation of batch PDF generation queue repository.
 */
final class SqlPdfQueueRepository implements PdfQueueRepositoryInterface
{
    private const string TS_FORMAT = 'Y-m-d H:i:s';

    private readonly string $rawTableName;
    private readonly string $quotedTableName;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $prefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
        $this->rawTableName = $prefix . 'mod_pdf_queue_records';
        $this->quotedTableName = SqlIdentifierValidator::quote($this->rawTableName);
    }

    /** {@inheritdoc} */
    public function enqueue(
        int $templateId,
        string $module,
        array $recordIds,
        int $totalCount,
        int $createdBy = 1,
        int $actorTierId = 3,
    ): int {
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$this->quotedTableName} ("
                . '`template_id`, `module_name`, `record_ids_json`, `status`, `total_count`, '
                . '`created_by`, `actor_tier_id`, `scheduled_at`'
                . ') VALUES (:tid, :mod, :json, :status, :tot, :uid, :tier, :now)'
            );
            $stmt->execute([
                ':tid'    => $templateId,
                ':mod'    => $module,
                ':json'   => json_encode($recordIds, JSON_THROW_ON_ERROR),
                ':status' => 'pending',
                ':tot'    => $totalCount,
                ':uid'    => max(1, $createdBy),
                ':tier'   => max(1, $actorTierId),
                ':now'    => gmdate(self::TS_FORMAT),
            ]);

            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $e) {
            error_log('Failed to enqueue PDF batch task: ' . $e->getMessage());

            return 0;
        }
    }

    /** {@inheritdoc} */
    public function findById(int $queueId): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `module_name`, `status`, `progress_percent`, `total_count`, `processed_count`, '
                . '`result_zip_path`, `download_hash`, `error_message`, `created_by`, `actor_tier_id` '
                . "FROM {$this->quotedTableName} WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $queueId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (Exception $e) {
            error_log('Failed to fetch PDF queue job: ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function findByDownloadHash(string $downloadHash): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/i', $downloadHash) !== 1) {
            return null;
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `module_name`, `status`, `progress_percent`, `total_count`, `processed_count`, '
                . '`result_zip_path`, `download_hash`, `error_message`, `created_by`, `actor_tier_id` '
                . "FROM {$this->quotedTableName} WHERE `download_hash` = :hash LIMIT 1"
            );
            $stmt->execute([':hash' => $downloadHash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (Exception $e) {
            error_log('Failed to fetch PDF queue job by hash: ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function fetchPendingBatch(int $batchLimit = 200): array
    {
        $boundedLimit = max(1, min(1000, $batchLimit));
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `template_id`, `module_name`, `record_ids_json`, `created_by`, `actor_tier_id` '
            . "FROM {$this->quotedTableName} "
            . 'WHERE `status` = :status ORDER BY `scheduled_at` ASC, `id` ASC LIMIT :batch_limit'
        );
        $stmt->bindValue(':status', 'pending', PDO::PARAM_STR);
        $stmt->bindValue(':batch_limit', $boundedLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return array_values(array_filter((array) $stmt->fetchAll(PDO::FETCH_ASSOC), 'is_array'));
    }

    /** {@inheritdoc} */
    public function claimPendingJob(int $queueId): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->quotedTableName} SET `status` = :status, `started_at` = :now "
            . "WHERE `id` = :id AND `status` = 'pending'"
        );
        $stmt->execute([
            ':status' => 'processing',
            ':now'    => gmdate(self::TS_FORMAT),
            ':id'     => $queueId,
        ]);

        return $stmt->rowCount() === 1;
    }

    /** {@inheritdoc} */
    public function recordJobProgress(int $queueId, int $processedCount, int $progressPercent): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->quotedTableName} SET `processed_count` = :proc, `progress_percent` = :pct WHERE `id` = :id"
        );
        $stmt->execute([':proc' => $processedCount, ':pct' => $progressPercent, ':id' => $queueId]);
    }

    /** {@inheritdoc} */
    public function finalizeClaimedJob(
        int $queueId,
        string $status,
        ?string $resultZipPath = null,
        ?string $downloadHash = null,
        ?string $errorMessage = null,
    ): void {
        if ($status === 'completed') {
            $stmt = $this->pdo->prepare(
                "UPDATE {$this->quotedTableName} SET `status` = :status, `progress_percent` = 100, "
                . '`result_zip_path` = :path, `download_hash` = :hash, `completed_at` = :now WHERE `id` = :id'
            );
            $stmt->execute([
                ':status' => 'completed',
                ':path'   => (string) $resultZipPath,
                ':hash'   => $downloadHash,
                ':now'    => gmdate(self::TS_FORMAT),
                ':id'     => $queueId,
            ]);

            return;
        }

        $stmt = $this->pdo->prepare(
            "UPDATE {$this->quotedTableName} SET `status` = :status, `error_message` = :err, "
            . '`completed_at` = :now WHERE `id` = :id'
        );
        $stmt->execute([
            ':status' => 'failed',
            ':err'    => mb_substr((string) $errorMessage, 0, 1000),
            ':now'    => gmdate(self::TS_FORMAT),
            ':id'     => $queueId,
        ]);
    }

    public function markProcessingIfExists(int $queueId): void
    {
        if ($queueId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $this->rawTableName)) {
            return;
        }
        $this->pdo->prepare(
            "UPDATE {$this->quotedTableName} SET `status` = 'processing', `started_at` = :now WHERE `id` = :id"
        )->execute([':now' => gmdate(self::TS_FORMAT), ':id' => $queueId]);
    }

    public function updateProgressIfExists(int $queueId, int $processed, int $percent): void
    {
        if ($queueId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $this->rawTableName)) {
            return;
        }
        $this->recordJobProgress($queueId, $processed, $percent);
    }

    public function markCompletedIfExists(int $queueId, string $zipPath, string $downloadHash): void
    {
        if ($queueId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $this->rawTableName)) {
            return;
        }
        $this->finalizeClaimedJob($queueId, 'completed', $zipPath, $downloadHash);
    }

    public function markFailedIfExists(int $queueId, string $error): void
    {
        if ($queueId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $this->rawTableName)) {
            return;
        }
        $this->finalizeClaimedJob($queueId, 'failed', errorMessage: $error);
    }
}
