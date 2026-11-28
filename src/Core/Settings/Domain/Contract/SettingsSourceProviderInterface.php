<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for in-process settings value lookup providers.
 *
 * @package App\Core\Settings\Domain\Contract
 */
interface SettingsSourceProviderInterface
{
    /**
     * Fetches setting value by key.
     *
     * @param string $key Setting key.
     * @return string|null Setting string value or null if not found.
     */
    public function getSettingFromDb(string $key): ?string;
}
