<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Application\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Preference\Domain\Model\PreferenceScope;
use App\Core\Preference\Domain\Model\UserPreference;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use InvalidArgumentException;

/**
 * Command Handler for saving user preferences.
 *
 * @package App\Core\Preference\Application\Command
 */
final readonly class SaveUserPreferenceHandler
{
    /**
     * SaveUserPreferenceHandler constructor.
     *
     * @param UserPreferenceRepositoryInterface $repository Preference repository.
     */
    public function __construct(
        private UserPreferenceRepositoryInterface $repository,
    ) {
    }

    /**
     * Handles SaveUserPreferenceCommand execution.
     *
     * @param SaveUserPreferenceCommand $command The command containing preference DTO.
     * @return void
     * @throws InvalidArgumentException If key or user ID is missing.
     */
    public function handle(SaveUserPreferenceCommand $command): void
    {
        $dto = $command->dto;
        if ($dto->userId <= 0) {
            throw new InvalidArgumentException('User ID must be a positive integer.');
        }

        if (trim($dto->key) === '') {
            throw new InvalidArgumentException('Preference key cannot be empty.');
        }

        $this->assertValidUiPreferenceValue($dto->key, $dto->value);

        $scope = new PreferenceScope(
            userId: $dto->userId,
            deviceFingerprint: $dto->deviceFingerprint,
            moduleName: $dto->moduleName,
            entityType: $dto->entityType,
            entityId: $dto->entityId,
        );

        $preference = UserPreference::create($scope, $dto->key, $dto->value);
        $this->repository->save($preference);
    }

    private function assertValidUiPreferenceValue(string $key, mixed $value): void
    {
        $isValid = match ($key) {
            'ui_theme', 'theme' => UiPreferencesContract::isValidTheme($value),
            'theme_mode' => UiPreferencesContract::isValidThemeMode($value),
            'ui_mode', 'device' => UiPreferencesContract::isValidDevice($value),
            'font_size' => UiPreferencesContract::isValidFontSize($value),
            'locale' => UiPreferencesContract::isValidLocale($value, []),
            default => true,
        };

        if (!$isValid) {
            throw new InvalidArgumentException(sprintf('Invalid value for reserved UI preference "%s".', $key));
        }
    }
}
