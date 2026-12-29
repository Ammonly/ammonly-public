<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Preference\Application\Command\ResetUserPreferencesCommand;
use App\Core\Preference\Application\Command\ResetUserPreferencesHandler;
use App\Core\Preference\Application\Command\SaveUserPreferenceCommand;
use App\Core\Preference\Application\Command\SaveUserPreferenceHandler;
use App\Core\Preference\Application\DTO\UserPreferenceDTO;
use App\Core\Preference\Domain\Model\PreferenceScope;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Preference\Domain\Service\ConfigurationCascadeResolverInterface;
use App\Core\Preference\Infrastructure\Repository\SqlUserPreferenceRepository;
use InvalidArgumentException;
use PDO;

/**
 * Application facade orchestrating hierarchical user preference reads, saves, and cache resets
 * so `UserPreferencesApiController` remains 100% free of persistence and repository contracts.
 *
 * @package App\Core\Preference\Application\Service
 */
final readonly class UserPreferencesApiService
{
    private SaveUserPreferenceHandler $saveHandler;
    private ResetUserPreferencesHandler $resetHandler;

    public function __construct(
        private UserPreferenceRepositoryInterface $repository,
        private ?ConfigurationCascadeResolverInterface $resolver = null,
        ?SaveUserPreferenceHandler $saveHandler = null,
        ?ResetUserPreferencesHandler $resetHandler = null,
    ) {
        $this->saveHandler = $saveHandler ?? new SaveUserPreferenceHandler($this->repository);
        $this->resetHandler = $resetHandler ?? new ResetUserPreferencesHandler($this->repository);
    }

    public static function fromSource(
        object $source,
        ?ConfigurationCascadeResolverInterface $resolver = null,
        ?SaveUserPreferenceHandler $saveHandler = null,
        ?ResetUserPreferencesHandler $resetHandler = null,
    ): self {
        if ($source instanceof self) {
            return $source;
        }
        $repo = match (true) {
            $source instanceof UserPreferenceRepositoryInterface => $source,
            $source instanceof PDO => new SqlUserPreferenceRepository($source),
            default => throw new InvalidArgumentException(
                'Expected UserPreferencesApiService, UserPreferenceRepositoryInterface, or PDO.'
            ),
        };

        return new self($repo, $resolver, $saveHandler, $resetHandler);
    }

    /** @return array<string, mixed> */
    public function listForUser(int $userId, ?string $module = null, ?string $device = null): array
    {
        if ($userId <= 0) {
            return [];
        }

        return $this->repository->findAllByUser($userId, $module, $device);
    }

    public function resolveScopedValue(PreferenceScope $scope, string $key): mixed
    {
        $cleanKey = trim($key);
        if ($cleanKey === '' || $this->resolver === null) {
            return null;
        }

        return $this->resolver->resolve($scope, $cleanKey);
    }

    /** @return array<string, mixed> */
    public function savePreference(UserPreferenceDTO $dto): array
    {
        $this->saveHandler->handle(new SaveUserPreferenceCommand($dto));

        return $dto->toArray();
    }

    public function resetScopedPreferences(PreferenceScope $scope, ?string $key = null): int
    {
        return $this->resetHandler->handle(new ResetUserPreferencesCommand($scope, $key));
    }

    public function clearAllForUser(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        return $this->repository->deleteByScope(new PreferenceScope(userId: $userId));
    }

    /** @param list<int> $userIds */
    public function bulkResetForUsers(array $userIds): int
    {
        $validIds = array_values(array_filter($userIds, static fn(int $id): bool => $id > 0));
        if ($validIds === []) {
            return 0;
        }

        return $this->repository->deleteByUserIds($validIds);
    }
}
