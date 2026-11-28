<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Cryptography;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * In-memory implementation of NonceCacheInterface with automated expiration pruning.
 *
 * @package App\Core\Security\Cryptography
 */
final class InMemoryNonceCache implements NonceCacheInterface
{
    /**
     * @var array<string, int> Map of nonce => expiry timestamp.
     */
    private array $entries = [];

    /**
     * {@inheritdoc}
     */
    public function recordNonce(string $nonce, int $ttlSeconds): bool
    {
        $this->prune();

        if (isset($this->entries[$nonce])) {
            return false;
        }

        $this->entries[$nonce] = time() + max(1, $ttlSeconds);

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function prune(): void
    {
        $now = time();
        foreach ($this->entries as $nonce => $expiresAt) {
            if ($expiresAt <= $now) {
                unset($this->entries[$nonce]);
            }
        }
    }

    /**
     * Returns count of currently active nonces in cache.
     *
     * @return int Active nonces count.
     */
    public function count(): int
    {
        $this->prune();

        return count($this->entries);
    }
}
