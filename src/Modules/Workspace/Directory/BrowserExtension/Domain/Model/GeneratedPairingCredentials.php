<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable credentials tuple generated during browser extension enrollment.
 *
 * The raw pairing key is delivered once inside the one-time download archive and immediately discarded
 * on the server; only the HKDF-derived `derivedHmacKeyHex` (`K_mac`) is persisted encrypted at rest.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Domain\Model
 */
final readonly class GeneratedPairingCredentials
{
    public function __construct(
        public string $pairingId,
        public string $rawPairingKey,
        public string $keyHint,
        public string $derivedHmacKeyHex,
    ) {
    }
}
