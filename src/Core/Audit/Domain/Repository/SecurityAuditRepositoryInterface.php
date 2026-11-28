<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Domain\Model\SecurityEvent;

/**
 * Security Audit Repository Contract.
 *
 * Defines persistence and query operations for security incidents and audit events.
 *
 * @package App\Core\Audit\Domain\Repository
 */
interface SecurityAuditRepositoryInterface
{
    /**
     * Persists a security audit event.
     *
     * @param SecurityEvent $event Security incident to persist.
     * @return int Inserted record ID.
     */
    public function log(SecurityEvent $event): int;

    /**
     * Finds security audit events matching search criteria.
     *
     * @param array<string, mixed> $criteria Filter criteria (event_type, severity, actor_id, request_id, etc.).
     * @param int                  $limit    Maximum number of records to return.
     * @param int                  $offset   Pagination offset.
     * @return array<int, SecurityEvent> List of matching security events.
     */
    public function find(array $criteria = [], int $limit = 50, int $offset = 0): array;

    /**
     * Counts security audit events matching search criteria.
     *
     * @param array<string, mixed> $criteria Filter criteria.
     * @return int Total matching records.
     */
    public function count(array $criteria = []): int;

    /**
     * Prunes expired security logs older than the specified timestamp.
     *
     * @param string $cutoffDate ISO-8601 or MySQL datetime cutoff.
     * @return int Number of pruned records.
     */
    public function pruneOlderThan(string $cutoffDate): int;
}
