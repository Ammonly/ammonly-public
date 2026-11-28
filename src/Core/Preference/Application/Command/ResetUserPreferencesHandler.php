<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Application\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;

/**
 * Command Handler for resetting user preferences.
 *
 * @package App\Core\Preference\Application\Command
 */
final readonly class ResetUserPreferencesHandler
{
    /**
     * ResetUserPreferencesHandler constructor.
     *
     * @param UserPreferenceRepositoryInterface $repository Preference repository.
     */
    public function __construct(
        private UserPreferenceRepositoryInterface $repository,
    ) {
    }

    /**
     * Handles ResetUserPreferencesCommand execution.
     *
     * @param ResetUserPreferencesCommand $command Command with scope and optional key.
     * @return int Number of deleted preference records.
     */
    public function handle(ResetUserPreferencesCommand $command): int
    {
        return $this->repository->deleteByScope($command->scope, $command->key);
    }
}
