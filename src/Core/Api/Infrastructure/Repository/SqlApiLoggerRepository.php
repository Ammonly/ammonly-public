<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Api\Domain\Model\ApiLogDetail;
use App\Core\Api\Domain\Model\ApiLogEntry;
use App\Core\Api\Domain\Repository\ApiLoggerInterface;
use DateTimeImmutable;
use PDO;
use Exception;

/**
 * SQL Implementation of API Request Logger Repository.
 *
 * Persists high-throughput API access logs and detailed payload dumps using prepared PDO statements.
 *
 * @package App\Core\Api\Infrastructure\Repository
 */
final readonly class SqlApiLoggerRepository implements ApiLoggerInterface
{
    private const string DATETIME_MS_FORMAT = 'Y-m-d H:i:s.v';

    private string $tablePrefix;

    /**
     * SqlApiLoggerRepository constructor.
     *
     * @param PDO         $pdo         Active PDO database connection.
     * @param string|null $tablePrefix Optional database table prefix.
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
    }

    /** {@inheritdoc} */
    public function logRequest(ApiLogEntry $entry, ?ApiLogDetail $detail = null): void
    {
        try {
            $reqTable = $this->tablePrefix . 'logs_api_requests_records';
            $tierId = AppTier::requireFromPrefix($this->tablePrefix)->tierId();
            $sql = "INSERT INTO `{$reqTable}` (
                `request_id`, `user_instance_id`, `user_id`, `api_key_id`, `api_plane`, `actor_tier_id`,
                `http_method`, `route_pattern`, `request_uri`, `status_code`,
                `duration_ms`, `memory_peak_bytes`, `response_bytes`,
                `ip_address`, `user_agent`, `log_level`,
                `is_slow`, `is_error`, `is_aborted`, `has_payload_dump`, `tier_id`, `created_at`
            ) VALUES (
                :request_id, :user_instance_id, :user_id, :api_key_id, :api_plane, :actor_tier_id,
                :http_method, :route_pattern, :request_uri, :status_code,
                :duration_ms, :memory_peak_bytes, :response_bytes,
                :ip_address, :user_agent, :log_level,
                :is_slow, :is_error, :is_aborted, :has_payload_dump, :tier_id, :created_at
            )";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':request_id'        => $entry->requestId,
                ':user_instance_id'  => $entry->clientInstanceId,
                ':user_id'           => $entry->userId,
                ':api_key_id'        => $entry->apiKeyId,
                ':api_plane'         => $entry->apiPlane,
                ':actor_tier_id'     => $entry->actorTierId ?? $tierId,
                ':http_method'       => $entry->httpMethod,
                ':route_pattern'     => $entry->routePattern,
                ':request_uri'       => mb_substr($entry->requestUri, 0, 500, 'UTF-8'),
                ':status_code'       => $entry->statusCode,
                ':duration_ms'       => number_format($entry->durationMs, 3, '.', ''),
                ':memory_peak_bytes' => $entry->memoryPeakBytes,
                ':response_bytes'    => $entry->responseBytes,
                ':ip_address'        => $entry->ipAddress,
                ':user_agent'        => mb_substr($entry->userAgent, 0, 255, 'UTF-8'),
                ':log_level'         => $entry->logLevel,
                ':is_slow'           => $entry->isSlow ? 1 : 0,
                ':is_error'          => $entry->isError ? 1 : 0,
                ':is_aborted'        => $entry->isAborted ? 1 : 0,
                ':has_payload_dump'  => ($detail !== null || $entry->hasPayloadDump) ? 1 : 0,
                ':tier_id'           => $tierId,
                ':created_at'        => $entry->createdAt->format(self::DATETIME_MS_FORMAT),
            ]);

            $logId = (int) $this->pdo->lastInsertId();

            if ($detail !== null && $logId > 0) {
                $detTable = $this->tablePrefix . 'logs_api_details_records';
                $detailSql = "INSERT INTO `{$detTable}` (
                    `id`, `request_id`, `request_headers`, `request_payload`,
                    `response_headers`, `response_payload`,
                    `exception_class`, `exception_message`, `exception_trace`, `created_at`
                ) VALUES (
                    :id, :request_id, :request_headers, :request_payload,
                    :response_headers, :response_payload,
                    :exception_class, :exception_message, :exception_trace, :created_at
                )";

                $detailStmt = $this->pdo->prepare($detailSql);
                $detailStmt->execute([
                    ':id'                => $logId,
                    ':request_id'        => $detail->requestId,
                    ':request_headers'   => $detail->requestHeaders,
                    ':request_payload'   => $detail->requestPayload,
                    ':response_headers'  => $detail->responseHeaders,
                    ':response_payload'  => $detail->responsePayload,
                    ':exception_class'   => $detail->exceptionClass,
                    ':exception_message' => $detail->exceptionMessage,
                    ':exception_trace'   => $detail->exceptionTrace,
                    ':created_at'        => $entry->createdAt->format(self::DATETIME_MS_FORMAT),
                ]);
            }
        } catch (Exception $e) {
            error_log(sprintf('[SqlApiLoggerRepository] Failed to insert API log: %s', $e->getMessage()));
        }
    }

    /** {@inheritdoc} */
    public function purgeExpiredLogs(int $standardRetentionDays = 14, int $errorRetentionDays = 90): int
    {
        $deleted = 0;

        try {
            $reqTable = $this->tablePrefix . 'logs_api_requests_records';
            $detTable = $this->tablePrefix . 'logs_api_details_records';
            $now = new DateTimeImmutable();
            $stdCutoff = $now->modify('-' . max(1, $standardRetentionDays) . ' days')
                ->format(self::DATETIME_MS_FORMAT);
            $errCutoff = $now->modify('-' . max(1, $errorRetentionDays) . ' days')
                ->format(self::DATETIME_MS_FORMAT);

            // 1. Purge fast standard success logs older than standard retention days
            $sql1 = "DELETE FROM `{$reqTable}`
                     WHERE `is_slow` = 0
                       AND `is_error` = 0
                       AND `is_aborted` = 0
                       AND `created_at` < :std_cutoff";
            $stmt1 = $this->pdo->prepare($sql1);
            $stmt1->execute([':std_cutoff' => $stdCutoff]);
            $deleted += $stmt1->rowCount();

            // 2. Purge remaining error/slow logs older than error retention days
            $sql2 = "DELETE FROM `{$reqTable}`
                     WHERE `created_at` < :err_cutoff";
            $stmt2 = $this->pdo->prepare($sql2);
            $stmt2->execute([':err_cutoff' => $errCutoff]);
            $deleted += $stmt2->rowCount();

            // 3. Explicitly purge orphaned detail rows (h_/c_/s_ worker tables lack ON DELETE CASCADE FKs)
            $detailCutoff = $stdCutoff >= $errCutoff ? $stdCutoff : $errCutoff;
            $sql3 = "DELETE FROM `{$detTable}`
                     WHERE `created_at` < :detail_cutoff
                       AND NOT EXISTS (
                           SELECT 1 FROM `{$reqTable}` r WHERE r.`id` = `{$detTable}`.`id`
                       )";
            $stmt3 = $this->pdo->prepare($sql3);
            $stmt3->execute([':detail_cutoff' => $detailCutoff]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $deleted;
    }
}
