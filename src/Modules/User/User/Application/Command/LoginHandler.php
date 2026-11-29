<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Application\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Security\Application\Service\AccountLockoutManager;
use App\Modules\Security\Domain\Exception\SecurityLockoutException;
use App\Modules\User\Domain\Model\AuthAttemptLog;
use App\Modules\User\Domain\Model\AuthFailureReason;
use App\Modules\User\Domain\Model\User;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;

/**
 * User Login Command Handler.
 *
 * Evaluates active account lockouts prior to credential outcome exposure (preventing 401 vs 423 oracles),
 * enforces SSO-only auth mode restrictions, and logs tier-accurate auth attempt records.
 *
 * @package App\Modules\User\Application\Command
 */
final readonly class LoginHandler
{
    private const string SYSTEM_USERNAME = 'system';
    private const string DUMMY_HASH =
        '$argon2id$v=19$m=65536,t=3,p=1$YWJjZGVmZ2hpamtsbW5vcA$6rY3h0Qk7jS1Vf0uP5Yk7g';

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private ?AccountLockoutManager $lockoutManager = null,
        private ?AppTier $tier = null
    ) {
    }

    /**
     * Handles authentication command, records audit log, and returns User entity if credentials match.
     *
     * @throws SecurityLockoutException When the account is actively locked.
     */
    public function handle(LoginCommand $command): ?User
    {
        $startedNs = hrtime(true);
        $user = $this->resolveAndValidateUser($command, $startedNs);
        if ($user === null) {
            return null;
        }

        $this->rehashPasswordIfNeeded($user, $command->password);
        $durationMs = (int) max(0, round((hrtime(true) - $startedNs) / 1_000_000.0));
        $this->logSuccess($user, $command, $durationMs);

        return $user;
    }

    private function resolveAndValidateUser(LoginCommand $command, int $startedNs): ?User
    {
        $preconditionFailure = $this->checkPreconditions($command);
        if ($preconditionFailure !== null) {
            password_verify($command->password, self::DUMMY_HASH);
            $durationMs = (int) max(0, round((hrtime(true) - $startedNs) / 1_000_000.0));
            $this->logFailure(null, $preconditionFailure, $command, $durationMs);
            return null;
        }

        $user = $this->userRepository->findByUsernameOrEmail($command->login)
            ?? $this->userRepository->findByEmail($command->login);

        $validatedUser = null;
        if ($this->enforceActiveLockoutBeforeCredentials($user, $command, $startedNs)) {
            $failureReason = $this->evaluateUserStatusAndCredentials($user, $command);
            if ($failureReason !== null) {
                $userId = ($user !== null && $user->isActive()) ? $user->getId() : null;
                $durationMs = (int) max(0, round((hrtime(true) - $startedNs) / 1_000_000.0));
                $this->logFailure($userId, $failureReason, $command, $durationMs);
                $this->lockoutManager?->recordFailedAttemptAndEvaluate(
                    loginIdentifier: $command->login,
                    ipAddress:       $command->ipAddress,
                    userAgent:       $command->userAgent,
                    knownUserId:     $userId
                );
            } else {
                $validatedUser = $user;
            }
        }

        return $validatedUser;
    }

    /**
     * Checks account lockout before revealing password verification outcome to prevent credential oracles.
     */
    private function enforceActiveLockoutBeforeCredentials(?User $user, LoginCommand $command, int $startedNs): bool
    {
        if ($this->lockoutManager !== null) {
            $activeLockout = $this->lockoutManager->checkAndExtendActiveLockout(
                loginIdentifier: $command->login,
                ipAddress:       $command->ipAddress,
                userAgent:       $command->userAgent,
                knownUserId:     $user?->getId()
            );
            if ($activeLockout !== null) {
                password_verify($command->password, self::DUMMY_HASH);
                $durationMs = (int) max(0, round((hrtime(true) - $startedNs) / 1_000_000.0));
                $this->logFailure($user?->getId(), AuthFailureReason::BLOCKED_ACCOUNT, $command, $durationMs);
                throw new SecurityLockoutException(
                    'Account is temporarily locked due to multiple failed login attempts.',
                    423
                );
            }

            return true;
        }

        if ($this->userRepository->countRecentFailedAttemptsByLogin($command->login, 900) >= 10) {
            password_verify($command->password, self::DUMMY_HASH);
            $durationMs = (int) max(0, round((hrtime(true) - $startedNs) / 1_000_000.0));
            $this->logFailure($user?->getId(), AuthFailureReason::BLOCKED_ACCOUNT, $command, $durationMs);
            return false;
        }

        return true;
    }

    private function checkPreconditions(LoginCommand $command): ?AuthFailureReason
    {
        $rateLimitReason = $this->checkRateLimit($command);
        if ($rateLimitReason !== null) {
            return $rateLimitReason;
        }

        if (strtolower(trim($command->login)) === self::SYSTEM_USERNAME) {
            return AuthFailureReason::BLOCKED_ACCOUNT;
        }

        return null;
    }

    private function evaluateUserStatusAndCredentials(?User $user, LoginCommand $command): ?AuthFailureReason
    {
        if ($user !== null && strtolower($user->getUsername()) === self::SYSTEM_USERNAME) {
            password_verify($command->password, self::DUMMY_HASH);
            return AuthFailureReason::BLOCKED_ACCOUNT;
        }

        return $this->determineFailureReason($user, $command->password);
    }

    private function checkRateLimit(LoginCommand $command): ?AuthFailureReason
    {
        if ($this->lockoutManager !== null) {
            return $this->lockoutManager->isIpBlocked($command->ipAddress) ? AuthFailureReason::BLOCKED_IP : null;
        }

        $failedIpAttempts = $this->userRepository->countRecentFailedAttempts($command->ipAddress, 900);
        if ($failedIpAttempts >= 10) {
            return AuthFailureReason::BLOCKED_IP;
        }

        return null;
    }

    private function rehashPasswordIfNeeded(User $user, string $plainPassword): void
    {
        $targetAlgo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        if (password_needs_rehash($user->getPasswordHash(), $targetAlgo)) {
            $newHash = password_hash($plainPassword, $targetAlgo);
            $this->userRepository->updatePassword($user->getId(), $newHash);
        }
    }

    private function determineFailureReason(?User $user, string $password): ?AuthFailureReason
    {
        if ($user === null || !$user->isActive()) {
            password_verify($password, self::DUMMY_HASH);
            return AuthFailureReason::INVALID_LOGIN;
        }

        if (!$user->allowsLocalPasswordLogin()) {
            password_verify($password, self::DUMMY_HASH);
            return AuthFailureReason::BLOCKED_ACCOUNT;
        }

        return password_verify($password, $user->getPasswordHash())
            ? null
            : AuthFailureReason::INVALID_PASSWORD;
    }

    private function logSuccess(User $user, LoginCommand $command, int $durationMs = 0): int
    {
        $tier = $this->resolveActiveTier();
        return $this->userRepository->logAuthAttempt(new AuthAttemptLog(
            userId:          $user->getId(),
            status:          true,
            failureReason:   AuthFailureReason::SUCCESS->value,
            ipAddress:       $command->ipAddress,
            userAgent:       $command->userAgent,
            httpProtocol:    $command->httpProtocol,
            requestId:       $command->requestId,
            loginIdentifier: $command->login,
            userType:        $this->canonicalUserType($tier),
            actorTierId:     $tier->tierId(),
            eventType:       'login',
            authMethod:      'password',
            authDurationMs:  $durationMs
        ));
    }

    private function logFailure(
        ?int $userId,
        AuthFailureReason $reason,
        LoginCommand $command,
        int $durationMs = 0,
    ): void {
        $tier = $this->resolveActiveTier();
        $this->userRepository->logAuthAttempt(new AuthAttemptLog(
            userId:          $userId,
            status:          false,
            failureReason:   $reason->value,
            ipAddress:       $command->ipAddress,
            userAgent:       $command->userAgent,
            httpProtocol:    $command->httpProtocol,
            requestId:       $command->requestId,
            loginIdentifier: $command->login,
            userType:        $this->canonicalUserType($tier),
            actorTierId:     $tier->tierId(),
            eventType:       'login',
            authMethod:      'password',
            authDurationMs:  $durationMs
        ));
    }

    private function resolveActiveTier(): AppTier
    {
        if ($this->tier !== null) {
            return $this->tier;
        }
        if (defined('AMMONLY_APP_PROFILE')) {
            return AppTier::fromProfile((string) AMMONLY_APP_PROFILE);
        }

        return (new TierPrefixResolver())->resolveTier();
    }

    private function canonicalUserType(AppTier $tier): string
    {
        return match ($tier) {
            AppTier::from('panel')    => 'administrator',
            AppTier::from('helpdesk') => 'helpdesk_user',
            AppTier::from('crm')      => 'crm_user',
            AppTier::from('shop')     => 'shop_customer',
            default             => $tier->value . '_user',
        };
    }
}
