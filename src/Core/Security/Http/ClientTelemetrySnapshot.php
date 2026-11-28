<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable snapshot of normalized client device, browser, operating system, and locale telemetry.
 *
 * @package App\Core\Security\Http
 */
final readonly class ClientTelemetrySnapshot
{
    public function __construct(
        public string $deviceType = 'unknown',
        public string $browserFamily = 'Other',
        public string $osFamily = 'Other',
        public ?string $acceptLanguage = null,
        public bool $isBot = false,
    ) {
    }
}
