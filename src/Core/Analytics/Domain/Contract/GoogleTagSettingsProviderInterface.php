<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Analytics\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Port providing trusted administrator-configured Google Tag / Tag Manager script & beacon origins
 * for the active tier (`1..N`).
 */
interface GoogleTagSettingsProviderInterface
{
    public function googleTagScriptBaseUrl(): string;

    public function googleTagConnectOrigins(): string;
}
