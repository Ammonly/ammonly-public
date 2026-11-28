<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Application\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Preference\Application\DTO\UserPreferenceDTO;

/**
 * Command for creating or updating a user preference.
 *
 * @package App\Core\Preference\Application\Command
 */
final readonly class SaveUserPreferenceCommand
{
    /**
     * SaveUserPreferenceCommand constructor.
     *
     * @param UserPreferenceDTO $dto Preference data transfer object.
     */
    public function __construct(
        public UserPreferenceDTO $dto,
    ) {
    }
}
