<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Csp;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * CSP Nonce Manager Interface.
 *
 * Provides per-request cryptographically secure 128-bit random nonces for CSP Level 3.
 *
 * @package App\Core\Security\Csp
 */
interface CspNonceManagerInterface
{
    /**
     * Gets the active cryptographically random nonce for the current request.
     *
     * @return string Base64-encoded nonce string.
     */
    public function getNonce(): string;

    /**
     * Regenerates a new nonce for a fresh request lifecycle.
     *
     * @return string Newly generated base64-encoded nonce string.
     */
    public function regenerateNonce(): string;
}
