<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Domain\Model\SecurityEvent;
use App\Core\Audit\Domain\Model\SecurityEventSeverity;
use App\Core\Audit\Domain\Model\SecurityEventType;
use App\Core\Audit\Domain\Repository\SecurityAuditRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * SQL Security Audit Log Repository.
 *
 * Implements persistent storage and querying for security incidents and compliance audit logs.
 * Logs write failures explicitly (NIST AU-5), decodes unknown enum values gracefully without `ValueError`,
 * and prunes historical records in bounded non-locking batches.
 *
 * @package App\Core\Audit\Infrastructure\Repository
 */
final readonly class SqlSecurityAuditRepository implements SecurityAuditRepositoryInterface
{
    private const string TABLE_NAME = 'logs_security_records';
    private const int DELETE_BATCH_SIZE = 1000;
    private const int MAX_DELETE_BATCHES = 1000;

    private string $prefix;

    /**
     * SqlSecurityAuditRepository constructor.
     *
     * @param PDO         $pdo    Database connection.
     * @param string|null $prefix Database table prefix.
     */
    public function __construct(
        private PDO $pdo,
        ?string $prefix = null,
    ) {
        $resolvedPrefix = $prefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->prefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    /** {@inheritdoc} */
    public function log(SecurityEvent $event): int
    {
        try {
            $quotedTable = SqlIdentifierValidator::quote($this->prefix . self::TABLE_NAME);
            $sql = "INSERT INTO {$quotedTable}
                    (`event_type`, `severity`, `message`, `context`, `actor_id`,
                     `ip_address`, `user_agent`, `request_uri`, `request_method`, `request_id`)
                    VALUES (:event_type, :severity, :message, :context, :actor_id,
                            :ip_address, :user_agent, :request_uri, :request_method, :request_id)";

            $encodedContext = json_encode(
                $event->context,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':event_type'     => $event->eventType->value,
                ':severity'       => $event->severity->value,
                ':message'        => mb_substr($event->message, 0, 500),
                ':context'        => $encodedContext !== false ? $encodedContext : '{}',
                ':actor_id'       => $event->actorId,
                ':ip_address'     => $event->ipAddress,
                ':user_agent'     => $event->userAgent !== null ? mb_substr($event->userAgent, 0, 512) : null,
                ':request_uri'    => $event->requestUri !== null ? mb_substr($event->requestUri, 0, 255) : null,
                ':request_method' => $event->requestMethod,
                ':request_id'     => $event->requestId,
            ]);

            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $e) {
            error_log(sprintf(
                '[SqlSecurityAuditRepository] NIST AU-5 security audit write failed (%s): %s',
                $event->eventType->value,
                $e->getMessage()
            ));

            return 0;
        }
    }

    /** {@inheritdoc} */
    public function find(array $criteria = [], int $limit = 50, int $offset = 0): array
    {
        $quotedTable = SqlIdentifierValidator::quote($this->prefix . self::TABLE_NAME);
        [$whereSql, $params] = $this->buildWhereClause($criteria);

        $sql = "SELECT `id`, `event_type`, `severity`, `message`, `context`, `actor_id`,"
            . " `ip_address`, `user_agent`, `request_uri`, `request_method`, `request_id`, `created_at`"
            . " FROM {$quotedTable} {$whereSql} ORDER BY `id` DESC LIMIT :limit OFFSET :offset";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $events = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $events[] = $this->hydrateRow($row);
        }

        return $events;
    }

    /** {@inheritdoc} */
    public function count(array $criteria = []): int
    {
        $quotedTable = SqlIdentifierValidator::quote($this->prefix . self::TABLE_NAME);
        [$whereSql, $params] = $this->buildWhereClause($criteria);

        $sql = "SELECT COUNT(*) FROM {$quotedTable} {$whereSql}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function pruneOlderThan(string $cutoffDate): int
    {
        $quotedTable = SqlIdentifierValidator::quote($this->prefix . self::TABLE_NAME);
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $batchSize = self::DELETE_BATCH_SIZE;
        $sql = $isSqlite
            ? "DELETE FROM {$quotedTable} WHERE `id` IN ("
                . "SELECT `id` FROM {$quotedTable} WHERE `created_at` < :cutoff LIMIT {$batchSize})"
            : "DELETE FROM {$quotedTable} WHERE `created_at` < :cutoff LIMIT {$batchSize}";

        $totalDeleted = 0;
        $batches = 0;

        do {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':cutoff' => $cutoffDate]);
            $deleted = $stmt->rowCount();
            $totalDeleted += $deleted;
            $batches++;
        } while ($deleted === $batchSize && $batches < self::MAX_DELETE_BATCHES);

        return $totalDeleted;
    }

    /** @param array<string, mixed> $row */
    private function hydrateRow(array $row): SecurityEvent
    {
        $rawType = (string) ($row['event_type'] ?? '');
        $eventType = SecurityEventType::tryFrom($rawType);
        if ($eventType === null) {
            error_log('[SqlSecurityAuditRepository] Unknown security event_type in DB: ' . $rawType);
            $eventType = SecurityEventType::SYSTEM_ERROR;
        }

        $rawSeverity = (string) ($row['severity'] ?? '');
        $severity = SecurityEventSeverity::tryFrom($rawSeverity);
        if ($severity === null) {
            error_log('[SqlSecurityAuditRepository] Unknown security severity in DB: ' . $rawSeverity);
            $severity = SecurityEventSeverity::MEDIUM;
        }

        $decoded = is_string($row['context']) ? json_decode($row['context'], true) : [];
        $context = is_array($decoded) ? $decoded : [];

        return new SecurityEvent(
            eventType:     $eventType,
            severity:      $severity,
            message:       (string) ($row['message'] ?? ''),
            context:       $context,
            ipAddress:     (string) ($row['ip_address'] ?? '127.0.0.1'),
            actorId:       $row['actor_id'] !== null ? (int) $row['actor_id'] : null,
            userAgent:     is_string($row['user_agent'] ?? null) ? $row['user_agent'] : null,
            requestUri:    is_string($row['request_uri'] ?? null) ? $row['request_uri'] : null,
            requestMethod: is_string($row['request_method'] ?? null) ? $row['request_method'] : null,
            requestId:     is_string($row['request_id'] ?? null) ? $row['request_id'] : null,
            id:            (int) ($row['id'] ?? 0),
            createdAt:     (string) ($row['created_at'] ?? ''),
        );
    }

    /**
     * Builds WHERE clause and parameterized bindings for filter criteria.
     *
     * @param array<string, mixed> $criteria Filter map.
     * @return array{0: string, 1: array<string, mixed>} SQL WHERE string and parameter map.
     */
    private function buildWhereClause(array $criteria): array
    {
        $clauses = [];
        $params = [];

        if (!empty($criteria['event_type'])) {
            $clauses[] = '`event_type` = :event_type';
            $params[':event_type'] = $criteria['event_type'] instanceof SecurityEventType
                ? $criteria['event_type']->value
                : (string) $criteria['event_type'];
        }

        if (!empty($criteria['severity'])) {
            $clauses[] = '`severity` = :severity';
            $params[':severity'] = $criteria['severity'] instanceof SecurityEventSeverity
                ? $criteria['severity']->value
                : (string) $criteria['severity'];
        }

        if (isset($criteria['actor_id'])) {
            $clauses[] = '`actor_id` = :actor_id';
            $params[':actor_id'] = (int) $criteria['actor_id'];
        }

        if (!empty($criteria['request_id'])) {
            $clauses[] = '`request_id` = :request_id';
            $params[':request_id'] = (string) $criteria['request_id'];
        }

        $whereSql = $clauses !== [] ? 'WHERE ' . implode(' AND ', $clauses) : '';

        return [$whereSql, $params];
    }
}
