<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Optional domain contract for repositories capable of transparently upgrading a verified
 * legacy password digest (e.g., bcrypt -> Argon2id) during sign-in without revoking active sessions.
 */
interface PasswordHashUpgradableRepositoryInterface
{
    /**
     * Replaces a verified user's stored password digest without invalidating concurrent sessions.
     */
    public function upgradePasswordHash(int $userId, string $passwordHash): bool;
}
