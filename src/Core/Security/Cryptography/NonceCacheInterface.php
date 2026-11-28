<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Cryptography;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for tracking cryptographic request nonces to prevent replay attacks.
 *
 * @package App\Core\Security\Cryptography
 */
interface NonceCacheInterface
{
    /**
     * Checks if a nonce has been used, and records it if it has not.
     *
     * @param string $nonce      Nonce identifier.
     * @param int    $ttlSeconds Time-to-live in seconds.
     * @return bool True if nonce was newly recorded, false if already seen (replay attempt).
     */
    public function recordNonce(string $nonce, int $ttlSeconds): bool;

    /**
     * Clears expired nonces from storage.
     */
    public function prune(): void;
}
