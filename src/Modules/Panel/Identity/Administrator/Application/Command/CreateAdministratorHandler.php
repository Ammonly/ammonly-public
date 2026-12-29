<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Application\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Password\PasswordStrengthValidator;
use App\Core\Security\Password\PasswordTimingEqualizer;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Administrator\Domain\Model\Administrator;
use App\Modules\Panel\Identity\Administrator\Domain\Repository\AdministratorRepositoryInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Command Handler executing the creation of a platform administrator with NIST SP 800-63B
 * password strength enforcement (`auth_min_password_length` >= 12).
 *
 * @package App\Modules\Panel\Identity\Administrator\Application\Command
 */
final readonly class CreateAdministratorHandler
{
    private PasswordStrengthValidator $passwordValidator;

    public function __construct(
        private AdministratorRepositoryInterface $repository,
        ?PasswordStrengthValidator $passwordValidator = null,
        private ?PDO $pdo = null,
    ) {
        $this->passwordValidator = $passwordValidator ?? new PasswordStrengthValidator();
    }

    /**
     * Handles the administrator creation use case.
     *
     * @throws InvalidArgumentException If validation fails or account already exists.
     */
    public function handle(CreateAdministratorCommand $command): int
    {
        $trimmedUsername = trim($command->username);
        $trimmedEmail = trim($command->email);

        if ($trimmedUsername === '' || strlen($trimmedUsername) < 3) {
            throw new InvalidArgumentException('Username must contain at least 3 characters.');
        }

        if (!filter_var($trimmedEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid email address provided.');
        }

        $minLength = max(
            PasswordStrengthValidator::MIN_PASSWORD_LENGTH,
            RuntimeSettingResolver::getInt('auth_min_password_length', $this->pdo, AppTier::panel()->prefix(), 128)
        );
        if (mb_strlen($command->plainPassword) < $minLength) {
            throw new InvalidArgumentException(
                sprintf('Password must be at least %d characters long.', $minLength)
            );
        }

        $strengthError = $this->passwordValidator->validate(
            $command->plainPassword,
            $trimmedUsername,
            $trimmedEmail
        );
        if ($strengthError !== null) {
            throw new InvalidArgumentException($strengthError);
        }

        if ($this->repository->findByUsername($trimmedUsername) !== null) {
            throw new InvalidArgumentException('Administrator username already in use.');
        }

        if ($this->repository->findByEmail($trimmedEmail) !== null) {
            throw new InvalidArgumentException('Administrator email already in use.');
        }

        $passwordHash = PasswordTimingEqualizer::hash($command->plainPassword);
        $now = new DateTimeImmutable();

        $admin = new Administrator(
            id: null,
            username: $trimmedUsername,
            email: $trimmedEmail,
            passwordHash: $passwordHash,
            isActive: true,
            isSuperuser: $command->isSuperuser,
            locale: $command->locale,
            createdAt: $now,
            updatedAt: $now,
            createdBy: 1,
            owner: 1,
            isMfaEnabled: false,
            status: 'active',
            specialAccess: 1
        );

        return $this->repository->save($admin);
    }
}
