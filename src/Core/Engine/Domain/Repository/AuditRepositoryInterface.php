<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Audit Repository Interface.
 *
 * Defines the contract for writing audit log entries to persistent storage.
 * Implemented by SqlAuditRepository (Infrastructure).
 * Called by audit event listeners registered with Yii3 EventDispatcher.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface AuditRepositoryInterface
{
    /**
     * Logs a record creation operation.
     *
     * @param string               $moduleName Module where the record was created.
     * @param int                  $recordId   Primary key of the new record.
     * @param array<string, mixed> $payload    Full snapshot of the created data.
     * @param PermissionContext     $context    Security context of the actor.
     */
    public function logCreate(
        string            $moduleName,
        int               $recordId,
        array             $payload,
        PermissionContext  $context,
    ): void;

    /**
     * Logs a record read or list operation.
     *
     * @param string                    $moduleName Module where records were read.
     * @param int|null                  $recordId   Single record ID or null for list.
     * @param array<string, mixed>|null $filters    Active filters snapshot.
     * @param PermissionContext          $context    Security context of the actor.
     */
    public function logRead(
        string            $moduleName,
        ?int              $recordId,
        ?array            $filters,
        PermissionContext  $context,
    ): void;

    /**
     * Logs a field-level diff for a record update operation.
     *
     * @param string               $moduleName Module where the record was updated.
     * @param int                  $recordId   Primary key of the updated record.
     * @param array<string, array{old: mixed, new: mixed}> $diff Field diff map.
     * @param PermissionContext     $context    Security context of the actor.
     */
    public function logUpdate(
        string            $moduleName,
        int               $recordId,
        array             $diff,
        PermissionContext  $context,
    ): void;

    /**
     * Logs a record deletion with a full snapshot of the deleted data.
     *
     * @param string               $moduleName Module where the record was deleted.
     * @param int                  $recordId   Primary key of the deleted record.
     * @param array<string, mixed> $snapshot   Full snapshot before deletion.
     * @param PermissionContext     $context    Security context of the actor.
     */
    public function logDelete(
        string            $moduleName,
        int               $recordId,
        array             $snapshot,
        PermissionContext  $context,
    ): void;

    /**
     * Retrieves unified chronological audit timeline events for a specific record.
     *
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Record primary key.
     * @return list<array<string, mixed>> Chronologically sorted timeline events (newest first).
     */
    public function getTimeline(string $moduleName, int $recordId): array;
}

