<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Universal CRUD Service Interface.
 *
 * Contract for engine data operations orchestrating metadata, permissions, and persistence.
 *
 * @package App\Core\Engine\Application\Service
 */
interface UniversalCrudServiceInterface
{
    /**
     * Reads a single record by module name and primary key.
     *
     * @param string $moduleName Target module name.
     * @param int $recordId Target record ID.
     * @param PermissionContext $context Caller security context.
     * @return array<string, mixed> Record data attributes.
     */
    public function read(string $moduleName, int $recordId, PermissionContext $context): array;

    /**
     * Creates a new record in the target module table.
     *
     * @param string $moduleName Target module name.
     * @param array<string, mixed> $data Field values.
     * @param PermissionContext $context Caller security context.
     * @return int Primary key of created record.
     */
    public function create(string $moduleName, array $data, PermissionContext $context): int;

    /**
     * Updates an existing record in the target module table.
     *
     * @param string $moduleName Target module name.
     * @param int $recordId Target record ID.
     * @param array<string, mixed> $data Updated field values.
     * @param PermissionContext $context Caller security context.
     * @return void
     */
    public function update(string $moduleName, int $recordId, array $data, PermissionContext $context): void;

    /**
     * Updates record lifecycle status (special_access).
     *
     * @param string            $moduleName Module machine name.
     * @param int               $id         Record primary key.
     * @param int               $status     Target status code (1=Available, 2=Archived, 3=Deleted).
     * @param PermissionContext $context    Security context.
     */
    public function updateRecordStatus(
        string $moduleName,
        int $id,
        int $status,
        PermissionContext $context,
        ?string $level = null
    ): void;
}
