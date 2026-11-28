<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Domain Repository Contract for Record-Level Password Updates.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface RecordPasswordRepositoryInterface
{
    /**
     * Updates hashed password for record in given module.
     *
     * @param string      $module             Module identifier.
     * @param int         $id                 Record primary key.
     * @param string      $hash               Hashed password string.
     * @param string|null $retainSessionToken Optional session ID token to retain (when user changes own password).
     * @return bool True if updated or record exists.
     */
    public function updatePassword(string $module, int $id, string $hash, ?string $retainSessionToken = null): bool;

    /**
     * Verifies candidate current password against the stored hash for the given record.
     *
     * @param string $module        Module identifier.
     * @param int    $id            Record primary key.
     * @param string $plainPassword Plaintext password to verify.
     * @return bool True if current password matches stored hash.
     */
    public function verifyCurrentPassword(string $module, int $id, string $plainPassword): bool;

    /**
     * Checks if record exists in the module's underlying table.
     *
     * @param string $module Module identifier.
     * @param int    $id     Record primary key.
     * @return bool True if record exists.
     */
    public function recordExists(string $module, int $id): bool;

    /**
     * Logs redacted password change audit event.
     *
     * @param string            $module  Module identifier.
     * @param int               $id      Record primary key.
     * @param PermissionContext $context Security permission context.
     */
    public function logPasswordAudit(string $module, int $id, PermissionContext $context): void;
}
