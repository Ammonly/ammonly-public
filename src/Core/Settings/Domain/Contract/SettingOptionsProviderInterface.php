<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain port providing dynamic select options for `#8 settings_parameters`
 * from `#87 currencies`, `#17 system_languages`, and `#19 system_picklists`.
 */
interface SettingOptionsProviderInterface
{
    /** @return list<array{value: string, label: string}> */
    public function getCurrencyOptions(): array;

    /** @return list<array{value: string, label: string}> */
    public function getLanguageOptions(): array;

    /** @return list<array{value: string, label: string}> */
    public function getPicklistOptions(string $picklistName): array;
}
