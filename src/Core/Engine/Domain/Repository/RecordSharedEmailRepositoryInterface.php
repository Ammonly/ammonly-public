<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Relational persistence contract for external record shared emails (`*_core_record_shared_emails`).
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface RecordSharedEmailRepositoryInterface
{
    /**
     * Retrieves normalized shared email entries for a module record.
     *
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Target record primary key.
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    public function findSharedEmails(string $moduleName, int $recordId): array;

    /**
     * Synchronizes normalized shared email entries for a module record.
     *
     * @param string                                                            $moduleName Module machine name.
     * @param int                                                               $recordId   Target record primary key.
     * @param list<array{first_name: string, last_name: string, email: string}> $entries    Desired shared entries.
     */
    public function syncSharedEmails(string $moduleName, int $recordId, array $entries): void;

    /**
     * Checks whether the given actor email is explicitly listed on a module record.
     *
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Target record primary key.
     * @param string $email      Actor email address.
     */
    public function hasSharedEmail(string $moduleName, int $recordId, string $email): bool;

    /**
     * Deletes all shared email index rows associated with a module record.
     *
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Target record primary key.
     */
    public function deleteForRecord(string $moduleName, int $recordId): void;
}
