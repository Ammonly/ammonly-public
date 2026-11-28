<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Three-plane API isolation boundary (System, User, Guest).
 *
 * - `system`: Privileged control & one-way sync plane callable exclusively by Panel via Ed25519.
 * - `user`: Authenticated tier user / user-bound API account plane (zero public routes).
 * - `guest`: Sandboxed pre-auth & restricted public plane (login, pre-auth theme/locale, storefront guest).
 */
enum ApiPlane: string
{
    case System = 'system';
    case User   = 'user';
    case Guest  = 'guest';

    public function isSystem(): bool
    {
        return $this === self::System;
    }

    public function isUser(): bool
    {
        return $this === self::User;
    }

    public function isGuest(): bool
    {
        return $this === self::Guest;
    }

    /**
     * Returns maximum allowed HTTP request body size in bytes per OWASP ASVS 5.0 V4.2.
     */
    public function maxPayloadBytes(): int
    {
        return match ($this) {
            self::Guest  => 65_536,
            self::User   => 2_097_152,
            self::System => 10_485_760,
        };
    }

    public static function tryFromSegment(string $segment): ?self
    {
        return self::tryFrom(strtolower(trim($segment)));
    }
}
