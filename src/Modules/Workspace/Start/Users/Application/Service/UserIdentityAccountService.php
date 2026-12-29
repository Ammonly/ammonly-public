<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mfa\WebAuthn\WebAuthnCredentialRepositoryInterface;
use App\Core\Security\Password\PasswordTimingEqualizer;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthAttemptLog;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthFailureReason;
use App\Modules\Workspace\Start\Users\Domain\Model\User;
use App\Modules\Workspace\Start\Users\Domain\Repository\PasswordHashUpgradableRepositoryInterface;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use App\Modules\Workspace\Start\Users\Domain\Security\PasswordVerifierInterface;
use Exception;
use InvalidArgumentException;
use Yiisoft\Session\SessionInterface;

/**
 * Cohesive Application service orchestrating user identity lookups, password verification & hash upgrades,
 * MFA factor capability resolution, auth attempt telemetry, and profile/locale updates.
 */
final readonly class UserIdentityAccountService
{
    private const string SYSTEM_USERNAME = 'system';

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private ?WebAuthnCredentialRepositoryInterface $webAuthnRepository = null,
    ) {
    }

    public static function fromSource(
        object $userSource,
        mixed $webAuthnSource = null,
    ): self {
        if ($userSource instanceof self) {
            return $userSource;
        }
        if (!$userSource instanceof UserRepositoryInterface) {
            throw new InvalidArgumentException('Unsupported user identity source.');
        }
        $webAuthn = $webAuthnSource instanceof WebAuthnCredentialRepositoryInterface ? $webAuthnSource : null;

        return new self($userSource, $webAuthn);
    }

    public static function fromOptionalSource(mixed $userSource): ?self
    {
        if ($userSource instanceof self) {
            return $userSource;
        }

        return $userSource instanceof UserRepositoryInterface ? new self($userSource) : null;
    }

    public function userRepository(): UserRepositoryInterface
    {
        return $this->userRepository;
    }

    public function findLoginCandidate(string $loginInput): ?User
    {
        $normalized = strtolower(trim($loginInput));
        if ($normalized === '' || $normalized === self::SYSTEM_USERNAME || $normalized === 'system@localhost.invalid') {
            return null;
        }

        return $this->userRepository->findByEmail($loginInput)
            ?? $this->userRepository->findByUsernameOrEmail($loginInput);
    }

    public function findById(int $userId): ?User
    {
        return $userId > 0 ? $this->userRepository->findById($userId) : null;
    }

    public function findActiveAuthenticatedUser(int $userId): ?User
    {
        $user = $this->findById($userId);
        if ($user === null || strtolower($user->getUsername()) === self::SYSTEM_USERNAME || !$user->isActive()) {
            return null;
        }

        return $user;
    }

    public function resolveUserProfileId(int $userId, ?SessionInterface $session = null): ?int
    {
        $user = $this->findById($userId);
        if ($user !== null) {
            return $user->getProfileId();
        }
        $sessionUser = $session?->get('user');

        return is_array($sessionUser) && isset($sessionUser['profile_id']) && is_numeric($sessionUser['profile_id'])
            ? (int) $sessionUser['profile_id']
            : null;
    }

    public function updateLocale(int $userId, string $locale): bool
    {
        return $this->userRepository->updateLocale($userId, $locale);
    }

    public function logAuthAttempt(AuthAttemptLog $log): int
    {
        return $this->userRepository->logAuthAttempt($log);
    }

    public function resolvePasswordFingerprint(int $userId, string $fallbackLogin = ''): ?string
    {
        $user = $this->findById($userId) ?? ($fallbackLogin !== '' ? $this->findLoginCandidate($fallbackLogin) : null);
        $hash = $user?->getPasswordHash() ?? '';

        return $hash !== '' ? hash('sha256', $hash) : null;
    }

    /** @return list<string>|null Null when MFA factor state cannot be verified (fail-close). */
    public function resolveEnrolledMfaMethods(User $user, ?UserMfaDeviceServiceInterface $mfaService): ?array
    {
        $userId = (int) $user->getId();
        if ($user->isMfaEnabled() && $mfaService === null && $this->webAuthnRepository === null) {
            return null;
        }
        try {
            $methods = [];
            if ($mfaService !== null && $mfaService->hasActiveMfa($userId)) {
                $methods[] = 'totp';
            }
            if ($this->webAuthnRepository !== null && $this->webAuthnRepository->hasActiveCredentials($userId)) {
                $methods[] = 'webauthn';
            }

            return ($user->isMfaEnabled() && $methods === []) ? null : $methods;
        } catch (Exception $e) {
            error_log('[UserIdentityAccountService] MFA factor lookup failed (fail-close): ' . $e->getMessage());
            return null;
        }
    }

    public function determineLoginFailureReason(
        string $password,
        ?User $user,
        ?PasswordVerifierInterface $passwordHasher = null,
    ): ?AuthFailureReason {
        if ($user === null) {
            $this->verifyDummyPassword($password, $passwordHasher);
            return AuthFailureReason::INVALID_LOGIN;
        }
        if (
            strtolower($user->getUsername()) === self::SYSTEM_USERNAME
            || !$user->isActive()
            || !$user->allowsLocalPasswordLogin()
        ) {
            $this->verifyDummyPassword($password, $passwordHasher);
            return AuthFailureReason::BLOCKED_ACCOUNT;
        }

        $verified = $user->verifyPassword($password, $passwordHasher);
        if (
            $verified
            && $passwordHasher === null
            && $this->userRepository instanceof PasswordHashUpgradableRepositoryInterface
            && (int) $user->getId() > 0
            && PasswordTimingEqualizer::needsRehash($user->getPasswordHash())
        ) {
            $this->userRepository->upgradePasswordHash((int) $user->getId(), PasswordTimingEqualizer::hash($password));
        }

        return $verified ? null : AuthFailureReason::INVALID_PASSWORD;
    }

    public function verifyDummyPassword(string $password, ?PasswordVerifierInterface $passwordHasher = null): void
    {
        if ($passwordHasher !== null) {
            $passwordHasher->validate($password, PasswordTimingEqualizer::ARGON2ID_DIGEST);
            return;
        }
        PasswordTimingEqualizer::equalize($password, PasswordTimingEqualizer::ARGON2ID_DIGEST);
    }
}
