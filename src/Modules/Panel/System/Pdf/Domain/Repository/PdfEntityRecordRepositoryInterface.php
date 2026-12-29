<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain persistence contract for PDF actor verification, module record security lookups, and signature storage.
 *
 * @package App\Modules\Panel\System\Pdf\Domain\Repository
 */
interface PdfEntityRecordRepositoryInterface
{
    /**
     * Checks whether the active-tier users table (`{prefix}mod_users_records`) exists.
     */
    public function hasUsersTable(): bool;

    /**
     * Checks whether the active-tier profile modules authorization table (`{prefix}core_profile_modules`) exists.
     */
    public function hasProfilePermissionsSchema(): bool;

    /**
     * Loads an active (`special_access = 1`) user row by ID for batch PDF actor verification.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveUserRow(int $userId): ?array;

    /**
     * Checks whether the physical module table exists in the given or active tier prefix.
     */
    public function hasModuleTable(string $moduleName, ?string $prefixOverride = null): bool;

    /**
     * Checks whether `{prefix}mod_{module}_records` defines the `signature_data` physical column.
     */
    public function hasSignatureColumn(string $moduleName, ?string $prefixOverride = null): bool;

    /**
     * Reads security and co-owner columns of an available (`special_access = 1`) module record.
     *
     * @return array<string, mixed>|null
     */
    public function findAvailableModuleSecurityRow(
        string $moduleName,
        int $recordId,
        ?string $prefixOverride = null,
    ): ?array;

    /**
     * Updates `signature_data` on an available (`special_access = 1`) module record.
     */
    public function updateModuleRecordSignature(
        string $moduleName,
        int $recordId,
        string $signatureData,
        ?string $prefixOverride = null,
    ): bool;
}
