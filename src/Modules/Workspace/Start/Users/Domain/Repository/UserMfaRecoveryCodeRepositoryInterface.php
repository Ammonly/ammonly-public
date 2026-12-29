<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain persistence contract for single-use MFA emergency recovery backup codes.
 *
 * @package App\Modules\Workspace\Start\Users\Domain\Repository
 */
interface UserMfaRecoveryCodeRepositoryInterface
{
    public function hasUnusedCodes(int $userId): bool;

    /**
     * @param list<string> $codeHashes SHA-256 hashes of recovery codes.
     */
    public function storeCodeHashes(int $userId, array $codeHashes): void;

    /**
     * Atomically replaces all recovery codes for a user with a fresh batch of hashes.
     *
     * @param list<string> $codeHashes SHA-256 hashes of recovery codes.
     */
    public function replaceCodeHashes(int $userId, array $codeHashes): void;

    /**
     * Atomically consumes a single unused recovery code hash.
     */
    public function consumeCodeHash(int $userId, string $codeHash): bool;
}
