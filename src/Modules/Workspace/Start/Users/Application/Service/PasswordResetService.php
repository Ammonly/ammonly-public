<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Password\CompromisedPasswordValidatorInterface;
use App\Core\Security\Password\HibpCompromisedPasswordValidator;
use App\Core\Security\Password\PasswordStrengthValidator;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Time\Domain\Contract\NtpTimeSyncServiceInterface;
use App\Core\Time\Infrastructure\Service\NtpTimeSyncService;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderServiceInterface;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountUnlockService;
use App\Modules\Workspace\Start\Users\Domain\Model\User;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlPasswordResetRepository;
use App\Shared\Http\SafeUriParser;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use PDO;

/**
 * Enterprise Password Reset Service compliant with OWASP ASVS 5.0 and NIST SP 800-63B.
 *
 * Enforces strict tier isolation, SSO-only local password blocking, anti-enumeration,
 * SHA-256 token hashing, NTP-adjusted 15-minute expiration, and session revocation.
 *
 * @package App\Modules\Workspace\Start\Users\Application\Service
 */
final readonly class PasswordResetService implements PasswordResetServiceInterface
{
    /** @var int Strict token lifetime in minutes (OWASP ASVS standard). */
    public const TOKEN_LIFETIME_MINUTES = 15;

    /** @var int Minimum password character length according to NIST SP 800-63B. */
    public const MIN_PASSWORD_LENGTH = 12;

    /** @var string Generic anti-enumeration success message. */
    public const GENERIC_SUCCESS_MESSAGE = 'If the provided username or email exists, password reset '
        . 'instructions have been sent to the associated email address.';

    private const string SYSTEM_USERNAME = 'system';

    private NtpTimeSyncServiceInterface $timeService;
    private SystemMailSenderServiceInterface $mailSender;
    private SqlPasswordResetRepository $tokenRepository;
    private PasswordStrengthValidator $strengthValidator;
    private string $tablePrefix;
    private PDO $pdo;

    public function __construct(
        PDO $pdo,
        private UserRepositoryInterface $userRepository,
        ?NtpTimeSyncServiceInterface $timeService = null,
        ?SystemMailSenderServiceInterface $mailSender = null,
        ?string $tablePrefix = null,
        ?CompromisedPasswordValidatorInterface $compromisedValidator = null,
        ?SqlPasswordResetRepository $tokenRepository = null,
        ?PasswordStrengthValidator $strengthValidator = null,
        private ?AccountUnlockService $unlockService = null
    ) {
        $this->pdo = $pdo;
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->timeService = $timeService ?? new NtpTimeSyncService($pdo);
        $this->mailSender = $mailSender ?? new SystemMailSenderService($pdo, null, null, $this->tablePrefix);
        $this->tokenRepository = $tokenRepository ?? new SqlPasswordResetRepository($pdo, $this->tablePrefix);
        $this->strengthValidator = $strengthValidator ?? new PasswordStrengthValidator(
            $compromisedValidator ?? new HibpCompromisedPasswordValidator()
        );
    }

    /** {@inheritdoc} */
    public function requestPasswordReset(
        string $loginOrEmail,
        string $ipAddress,
        string $userAgent,
        string $appBaseUrl,
        string $requestLocale = 'pl'
    ): array {
        unset($requestLocale);
        $cleanInput = trim($loginOrEmail);
        $genericMessage = self::GENERIC_SUCCESS_MESSAGE;

        if ($cleanInput === '' || strtolower($cleanInput) === self::SYSTEM_USERNAME) {
            return ['success' => true, 'message' => $genericMessage];
        }

        $activeTier = $this->resolveActiveTier();
        $userType = $this->canonicalUserTypeForTier($activeTier);
        $user = $this->userRepository->findByUsernameOrEmail($cleanInput);
        $now = $this->timeService->getAdjustedDateTime();

        if (
            $user === null
            || !$user->isActive()
            || strtolower($user->getUsername()) === self::SYSTEM_USERNAME
            || !$user->allowsLocalPasswordLogin()
            || $this->isAccountResetThrottled((int) $user->getId(), $now)
        ) {
            return ['success' => true, 'message' => $genericMessage];
        }

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $ttlMinutes = $this->resolveTokenTtlMinutes();
        $expiresAt = $now->add(new DateInterval('PT' . $ttlMinutes . 'M'));

        $this->tokenRepository->insertResetToken(
            userId: (int) $user->getId(),
            tokenHash: $tokenHash,
            expiresAt: $expiresAt,
            ipAddress: $ipAddress,
            userAgent: substr(strip_tags($userAgent), 0, 512),
            userType: $userType,
            actorTierId: $activeTier->tierId()
        );

        $tierUrl = $this->resolveTierUrl($appBaseUrl, $activeTier);
        $encodedToken = urlencode($rawToken);
        $this->dispatchResetEmail($user, [
            'app_name'               => $this->tokenRepository->resolveTierAppName($activeTier),
            'tier_url'               => $tierUrl,
            'reset_token'            => $encodedToken,
            'user_name'              => $user->getUsername(),
            'reset_url'              => $tierUrl . '/reset-password?token=' . $encodedToken,
            'token_lifetime_minutes' => (string) $ttlMinutes,
            'expires_at'             => $expiresAt->format('Y-m-d H:i:s'),
            'ip_address'             => $ipAddress,
        ]);

        return ['success' => true, 'message' => $genericMessage];
    }

    /**
     * Dispatches reset email after flushing the FastCGI response so SMTP latency cannot reveal account existence.
     *
     * Note: `{prefix}mod_mail_queue_records` + `ProcessMailQueueTask` exist for durable async queueing once
     * `SystemMailSenderServiceInterface` exposes a template-enqueueing method.
     *
     * @param array<string, scalar> $variables
     */
    private function dispatchResetEmail(User $user, array $variables): void
    {
        $sender = $this->mailSender;
        $email = $user->getEmail();
        $name = $user->getUsername();
        $locale = $user->getLocale();
        $send = static fn(): bool => $sender->sendTemplateEmail($email, $name, 'PASSWORD_RESET', $variables, $locale);
        if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
            register_shutdown_function(static function () use ($send): void {
                fastcgi_finish_request();
                $send();
            });
            return;
        }

        $send();
    }

    private function resolveTokenTtlMinutes(): int
    {
        $configured = RuntimeSettingResolver::getInt(
            'auth.password_reset_token_ttl_minutes', $this->pdo, $this->tablePrefix, 120
        );

        return max(5, min(120, $configured));
    }

    private function isAccountResetThrottled(int $userId, DateTimeImmutable $now): bool
    {
        $maxPerHour = max(1, RuntimeSettingResolver::getInt(
            'auth.password_reset_max_per_hour', $this->pdo, $this->tablePrefix, 50
        ));
        try {
            return $this->tokenRepository->countRecentRequestsForUser(
                $userId, $now->sub(new DateInterval('PT1H'))
            ) >= $maxPerHour;
        } catch (Exception $e) {
            error_log('[PasswordResetService] Reset throttle probe failed: ' . $e->getMessage());
            return false;
        }
    }

    /** {@inheritdoc} */
    public function validateToken(string $rawToken): array
    {
        $clean = trim($rawToken);
        if (strlen($clean) !== 64 || !ctype_xdigit($clean)) {
            return ['valid' => false, 'error' => 'Invalid or missing password reset token.'];
        }

        $record = $this->tokenRepository->findTokenRecord(hash('sha256', $clean));
        $error = $this->checkTokenRecordValidity($record);
        if ($error !== null) {
            return ['valid' => false, 'error' => $error];
        }

        $defaultUserType = $this->canonicalUserTypeForTier($this->resolveActiveTier());

        return [
            'valid'     => true,
            'user_id'   => (int) $record['user_id'],
            'user_type' => (string) ($record['user_type'] ?? $defaultUserType),
            'email'     => (string) ($record['email'] ?? ''),
            'username'  => (string) ($record['username'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed>|null $record
     */
    private function checkTokenRecordValidity(?array $record): ?string
    {
        if ($record === null) {
            return 'Password reset token not found or already invalidated.';
        }
        if ($record['used_at'] !== null) {
            return 'This password reset token has already been consumed.';
        }

        $expiresAt = new DateTimeImmutable((string) $record['expires_at']);

        return $this->timeService->isTokenExpired($expiresAt)
            ? 'Password reset token has expired (15-minute validity window).'
            : null;
    }

    /** {@inheritdoc} */
    public function completePasswordReset(
        string $rawToken,
        string $newPassword,
        string $ipAddress,
        string $userAgent
    ): array {
        unset($userAgent);
        $validation = $this->validateToken($rawToken);
        if (!$validation['valid']) {
            return ['success' => false, 'message' => $validation['error'] ?? 'Invalid token.'];
        }

        $activeTier = $this->resolveActiveTier();
        $userType = $this->canonicalUserTypeForTier($activeTier);
        $targetUserId = (int) $validation['user_id'];
        $user = $this->userRepository->findById($targetUserId)
            ?? $this->tokenRepository->findVirtualUserForActivation($targetUserId);
        $accountError = $this->validateAccountForReset($user);
        if ($accountError !== null) {
            return ['success' => false, 'message' => $accountError];
        }

        /** @var User $user */
        return $this->executePasswordReset($user, $rawToken, $newPassword, $ipAddress, $userType);
    }

    private function validateAccountForReset(?User $user): ?string
    {
        $isVirtualActivatable = $user !== null
            && !$user->isAiAgent()
            && $user->getSpecialAccess() === 1
            && in_array($user->getStatus(), ['virtual', 'unverified_guest'], true);
        if (
            $user === null
            || (!$user->isActive() && !$isVirtualActivatable)
            || strtolower($user->getUsername()) === self::SYSTEM_USERNAME
        ) {
            return 'Associated user account not found.';
        }

        return $user->allowsLocalPasswordLogin()
            ? null
            : 'Password reset is not available for SSO-only accounts.';
    }

    private function executePasswordReset(
        User $user,
        string $rawToken,
        string $newPassword,
        string $ipAddress,
        string $userType
    ): array {
        $strengthError = $this->strengthValidator->validate($newPassword, $user->getUsername(), $user->getEmail());
        if ($strengthError !== null) {
            return ['success' => false, 'message' => $strengthError];
        }

        $userId = (int) $user->getId();
        $tokenHash = hash('sha256', trim($rawToken));
        $now = $this->timeService->getAdjustedDateTime();

        $this->tokenRepository->updateUserPasswordAndInvalidate(
            userId: $userId,
            newPassword: $newPassword,
            tokenHash: $tokenHash,
            consumedAt: $now,
            userType: $userType
        );

        if ($this->unlockService !== null) {
            try {
                $subjectType = ($userType === 'administrator') ? 'administrator' : 'user';
                $this->unlockService->unlockOnPasswordReset($userId, $subjectType, $now);
            } catch (Exception $e) {
                error_log('[PasswordResetService] unlockOnPasswordReset failed: ' . $e->getMessage());
            }
        }

        $this->sendPasswordChangedNotification($user, $ipAddress, $now);

        return [
            'success' => true,
            'message' => 'Your password has been successfully updated. Please log in with your new password.',
        ];
    }

    private function sendPasswordChangedNotification(
        User $user,
        string $ipAddress,
        DateTimeInterface $now
    ): void {
        $activeTier = $this->resolveActiveTier();
        $this->mailSender->sendTemplateEmail(
            recipientEmail: $user->getEmail(),
            recipientName: $user->getUsername(),
            templateCode: 'PASSWORD_CHANGED',
            variables: [
                'app_name'   => $this->tokenRepository->resolveTierAppName($activeTier),
                'user_name'  => $user->getUsername(),
                'ip_address' => $ipAddress,
                'changed_at' => $now->format('Y-m-d H:i:s'),
            ],
            locale: $user->getLocale()
        );
    }

    private function resolveActiveTier(): AppTier
    {
        return AppTier::tryFromPrefix($this->tablePrefix)
            ?? (new TierPrefixResolver())->resolveTier($this->tablePrefix);
    }

    private function canonicalUserTypeForTier(AppTier $tier): string
    {
        return match (true) {
            $tier === AppTier::from('panel')     => 'administrator',
            $tier === AppTier::from('workspace') => 'crm_user',
            $tier === AppTier::from('cms')       => 'cms_customer',
            default                              => $tier->value . '_user',
        };
    }

    private function resolveTierUrl(string $appBaseUrl, AppTier $activeTier): string
    {
        $cleanBase = rtrim(trim($appBaseUrl), '/');
        if ($cleanBase === '') {
            return $activeTier->baseUri();
        }

        foreach (AppTier::cases() as $tier) {
            $suffix = '/' . $tier->value;
            if (str_ends_with(strtolower($cleanBase), $suffix)) {
                $cleanBase = substr($cleanBase, 0, -strlen($suffix));
                break;
            }
        }

        $host = SafeUriParser::extractHost($cleanBase) ?? '';

        return $cleanBase . $activeTier->baseUri($host);
    }
}
