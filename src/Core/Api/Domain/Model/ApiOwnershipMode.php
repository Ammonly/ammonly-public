<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Record ownership isolation mode for an API account.
 *
 * - `user`: Standard record ownership bound to `bound_user_id` (`owner` / `co_owners` / `structure`).
 * - `ephemeral_token`: Shared guest/intake account requiring a per-record or per-session cryptographic token
 *   so Guest A can never enumerate or read Guest B's records.
 */
enum ApiOwnershipMode: string
{
    case User           = 'user';
    case EphemeralToken = 'ephemeral_token';

    public function requiresEphemeralToken(): bool
    {
        return $this === self::EphemeralToken;
    }

    public static function tryFromValue(?string $raw): self
    {
        if ($raw === null || trim($raw) === '') {
            return self::User;
        }

        return self::tryFrom(strtolower(trim($raw))) ?? self::User;
    }
}
