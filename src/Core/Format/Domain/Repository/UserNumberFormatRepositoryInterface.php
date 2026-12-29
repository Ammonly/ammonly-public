<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Format\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Format\Domain\Model\UserNumberFormatSettings;

/**
 * Pure domain contract loading persisted user number and currency formatting preferences.
 */
interface UserNumberFormatRepositoryInterface
{
    /**
     * Resolves persisted formatting settings for the given user ID on the active tier.
     */
    public function findUserSettings(int $userId): ?UserNumberFormatSettings;
}
