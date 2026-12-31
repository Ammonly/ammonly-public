<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Start\Users\Domain\Model\User;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use InvalidArgumentException;

use App\Core\Security\Password\CompromisedPasswordValidatorInterface;
use App\Core\Security\Password\HibpCompromisedPasswordValidator;
use App\Core\Security\Password\PasswordTimingEqualizer;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;

/**
 * User Profile Application Service.
 *
 * Provides operations for querying user profile and securely changing passwords.
 *
 * @package App\Modules\Workspace\Start\Users\Application\Service
 */
final readonly class UserProfileService
{
    private const int MIN_PASSWORD_LENGTH = 12;
    private const int MAX_PASSWORD_LENGTH = 128;
    private const string SYSTEM_USERNAME = 'system';
    private CompromisedPasswordValidatorInterface $compromisedValidator;

    public function __construct(
        private UserRepositoryInterface $userRepository,
        ?CompromisedPasswordValidatorInterface $compromisedValidator = null,
        private ?AccountLockoutManager $lockoutManager = null,
    ) {
        $this->compromisedValidator = $compromisedValidator ?? new HibpCompromisedPasswordValidator();
    }

    /**
     * Fetches user profile data for the given user ID.
     *
     * @param int $userId Primary user ID.
     * @return array<string, mixed> Profile details.
     * @throws InvalidArgumentException When user is not found.
     */
    public function getProfile(int $userId): array
    {
        $profile = $this->userRepository->getUserProfile($userId);
        if ($profile === null) {
            throw new InvalidArgumentException(sprintf('User with ID %d not found.', $userId));
        }

        $firstName = (string)($profile['first_name'] ?? '');
        $lastName = (string)($profile['last_name'] ?? '');
        $fullName = trim($firstName . ' ' . $lastName);
        if ($fullName === '') {
            $fullName = (string)($profile['c_cn'] ?? $profile['username'] ?? 'User');
        }

        $profile['full_name'] = $fullName;
        $profile['initial'] = mb_strtoupper(mb_substr($fullName, 0, 1, 'UTF-8'), 'UTF-8');

        return $profile;
    }

    /**
     * Verifies old password, validates new password, and updates password hash.
     *
     * @param int $userId Primary user ID.
     * @param string $currentPassword Current plain password.
     * @param string $newPassword New plain password.
     * @param string $confirmPassword Repeated new plain password.
     * @return array{success: bool, message: string, password_fingerprint?: string} Result structure.
     */
    /**
     * @param array{ip?: string, ua?: string} $clientMeta
     * @return array{success: bool, message: string, locked?: bool, password_fingerprint?: string}
     */
    public function changePassword(
        int $userId,
        string $currentPassword,
        string $newPassword,
        string $confirmPassword,
        ?string $keepSessionToken = null,
        array $clientMeta = [],
    ): array {
        $user = $this->userRepository->findById($userId);
        if ($user !== null) {
            $activeLockout = $this->lockoutManager?->checkActiveLockout($user->getUsername(), (int) $user->getId());
            if ($activeLockout !== null) {
                return [
                    'success' => false,
                    'locked'  => true,
                    'message' => 'Account is temporarily locked due to multiple failed password attempts.',
                ];
            }
        }
        $validationError = $this->checkPasswordChangeEligibility(
            $user,
            $currentPassword,
            $newPassword,
            $confirmPassword,
            $clientMeta
        );
        if ($validationError !== null) {
            return ['success' => false, 'message' => $validationError];
        }

        $newHash = PasswordTimingEqualizer::hash($newPassword);
        $updated = $this->userRepository->updatePassword($userId, $newHash, $keepSessionToken);

        $response = [
            'success' => $updated,
            'message' => $updated ? 'Password updated successfully.' : 'Failed to update password in database.',
        ];
        if ($updated) {
            $response['password_fingerprint'] = hash('sha256', $newHash);
        }

        return $response;
    }

    /** @param array{ip?: string, ua?: string} $clientMeta */
    private function checkPasswordChangeEligibility(
        ?User $user,
        string $currentPassword,
        string $newPassword,
        string $confirmPassword,
        array $clientMeta = [],
    ): ?string {
        $precheckError = match (true) {
            $user === null => 'User account not found.',
            strtolower($user->getUsername()) === self::SYSTEM_USERNAME => 'System account password cannot be modified.',
            !$user->allowsLocalPasswordLogin() => 'Password change is not available for SSO-only accounts.',
            default => null,
        };

        return $precheckError ?? $this->validatePasswordChange(
            $user, $currentPassword, $newPassword, $confirmPassword, $clientMeta
        );
    }

    /**
     * Updates user profile avatar.
     *
     * @param int $userId Primary user ID.
     * @param string $avatarUrl Avatar URL or asset path.
     * @return array{success: bool, message: string, password_fingerprint?: string} Result structure.
     */
    public function updateAvatar(int $userId, string $avatarUrl): array
    {
        $trimmedAvatar = trim($avatarUrl);
        if ($trimmedAvatar === '') {
            return ['success' => false, 'message' => 'Avatar URL cannot be empty.'];
        }

        if (!preg_match('#^/assets/images/avatars/avatar-(?:[1-9]|1[0-2])\.svg$#', $trimmedAvatar)) {
            return ['success' => false, 'message' => 'Invalid avatar selection.'];
        }

        $updated = $this->userRepository->updateAvatar($userId, $trimmedAvatar);

        return [
            'success' => $updated,
            'message' => $updated ? 'Avatar updated successfully.' : 'Failed to update avatar in database.',
        ];
    }

    /**
     * Validates current password and match with confirmation.
     */
    /** @param array{ip?: string, ua?: string} $clientMeta */
    private function validatePasswordChange(
        User $user,
        string $currentPassword,
        string $newPassword,
        string $confirmPassword,
        array $clientMeta = [],
    ): ?string {
        if (!$user->verifyPassword($currentPassword)) {
            $ipAddress = $clientMeta['ip'] ?? '127.0.0.1';
            $userAgent = $clientMeta['ua'] ?? '';
            $this->lockoutManager?->logAndEvaluateFailedPasswordCheck(
                $user->getUsername(), $ipAddress, $userAgent, (int) $user->getId()
            );
            return 'Current password is incorrect.';
        }
        if ($newPassword !== $confirmPassword) {
            return 'New password and confirmation do not match.';
        }
        return $this->validateNewPasswordPolicy($currentPassword, $newPassword);
    }

    /**
     * Validates new password policy, difference from current password, and breach status.
     */
    private function validateNewPasswordPolicy(string $currentPassword, string $newPassword): ?string
    {
        $length = mb_strlen($newPassword, 'UTF-8');
        if ($length < self::MIN_PASSWORD_LENGTH || $length > self::MAX_PASSWORD_LENGTH) {
            return $length < self::MIN_PASSWORD_LENGTH
                ? sprintf('New password must be at least %d characters long.', self::MIN_PASSWORD_LENGTH)
                : sprintf('New password cannot exceed %d characters.', self::MAX_PASSWORD_LENGTH);
        }
        if ($newPassword === $currentPassword) {
            return 'New password must be different from current password.';
        }

        return $this->compromisedValidator->isCompromised($newPassword)
            ? 'The chosen password has appeared in a data breach. Please choose a different password.'
            : null;
    }

    /**
     * Updates user preference for hiding pinned menu.
     *
     * @param int $userId Primary user ID.
     * @param bool $hide Whether to hide the pinned menu.
     * @return array{success: bool, message: string, password_fingerprint?: string} Result structure.
     */
    public function updateHidePinnedMenu(int $userId, bool $hide): array
    {
        $updated = $this->userRepository->updateHidePinnedMenu($userId, $hide);

        return [
            'success' => $updated,
            'message' => $updated
                ? 'Pinned menu visibility preference updated.'
                : 'Failed to update preference in database.',
        ];
    }
}
