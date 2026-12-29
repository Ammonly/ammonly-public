<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for mail cron table existence checks, system SMTP server lookup,
 * and row-scoped AES-GCM AAD credential rebinding.
 */
interface MailInfrastructureProbeRepositoryInterface
{
    /**
     * Checks whether a physical tier table exists via centralized schema inspection.
     */
    public function hasTierTable(string $tableName): bool;

    /**
     * Resolves the highest-priority active SMTP server row for the given tier prefix.
     *
     * @return array<string, mixed>|null
     */
    public function findDefaultActiveSmtpRow(string $prefix): ?array;

    /**
     * Reads candidate secret columns for a record and persists any values transformed by `$valueRebinder`.
     *
     * @param list<string>                $candidateColumns
     * @param callable(string): (?string) $valueRebinder
     */
    public function rebindRecordSecretColumns(
        string $tableName,
        int $recordId,
        array $candidateColumns,
        callable $valueRebinder,
    ): void;
}
