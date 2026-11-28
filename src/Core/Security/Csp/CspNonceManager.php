<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Csp;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;

/**
 * Standard In-Memory CSP Nonce Manager.
 *
 * Implements CspNonceManagerInterface producing cryptographically secure 128-bit
 * base64-encoded nonces per request in accordance with OWASP ASVS v5 V14.4.3.
 *
 * @package App\Core\Security\Csp
 */
final class CspNonceManager implements CspNonceManagerInterface, RequestMemoryResettableInterface
{
    private const int NONCE_BYTE_LENGTH = 16;

    private ?string $currentNonce = null;

    /**
     * {@inheritdoc}
     */
    public function getNonce(): string
    {
        if ($this->currentNonce === null || $this->currentNonce === '') {
            $this->currentNonce = $this->generateNonce();
        }

        return $this->currentNonce;
    }

    /**
     * {@inheritdoc}
     */
    public function regenerateNonce(): string
    {
        $this->currentNonce = $this->generateNonce();
        return $this->currentNonce;
    }

    /**
     * {@inheritdoc}
     */
    public function resetRequestMemory(): void
    {
        $this->currentNonce = null;
    }

    /**
     * Generates a cryptographically strong 16-byte base64-encoded string.
     */
    private function generateNonce(): string
    {
        return base64_encode(random_bytes(self::NONCE_BYTE_LENGTH));
    }
}
