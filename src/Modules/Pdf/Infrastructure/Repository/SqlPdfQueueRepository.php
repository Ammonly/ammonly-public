<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Pdf\Domain\Repository\PdfQueueRepositoryInterface;
use PDO;
use Exception;

/**
 * SQL persistence implementation of batch PDF generation queue repository.
 *
 * @package App\Modules\Pdf\Infrastructure\Repository
 */
final class SqlPdfQueueRepository implements PdfQueueRepositoryInterface
{
    private readonly string $quotedTableName;

    /**
     * SqlPdfQueueRepository constructor.
     *
     * @param PDO         $pdo         Active database connection.
     * @param string|null $tablePrefix Optional tier table prefix.
     */
    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->quotedTableName = SqlIdentifierValidator::quote($prefix . 'mod_pdf_queue_records');
    }

    /**
     * {@inheritdoc}
     */
    public function enqueue(
        int $templateId,
        string $module,
        array $recordIds,
        int $totalCount,
        int $createdBy = 1,
        int $actorTierId = 3
    ): int {
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$this->quotedTableName} ("
                . '`template_id`, `module_name`, `record_ids_json`, `status`, `total_count`, '
                . '`created_by`, `actor_tier_id`, `scheduled_at`'
                . ') VALUES (:tid, :mod, :json, :status, :tot, :uid, :tier, NOW(6))'
            );
            $stmt->execute([
                ':tid'    => $templateId,
                ':mod'    => $module,
                ':json'   => json_encode($recordIds, JSON_THROW_ON_ERROR),
                ':status' => 'pending',
                ':tot'    => $totalCount,
                ':uid'    => max(1, $createdBy),
                ':tier'   => max(1, $actorTierId),
            ]);

            return (int) $this->pdo->lastInsertId();
        } catch (\PDOException $e) {
            error_log('Failed to enqueue PDF batch task: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * {@inheritdoc}
     */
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

    /**
     * {@inheritdoc}
     */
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
}
