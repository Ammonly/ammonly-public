<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Time\Infrastructure\Service\NtpTimeSyncService;
use App\Modules\Mail\Application\Service\SystemMailSenderService;
use App\Modules\Security\Application\Service\AccountLockoutManager;
use App\Modules\Security\Infrastructure\Repository\SqlAccountLockoutRepository;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAuthAuditService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerEmailVerificationService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerRegistrationMailerService;
use App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopCustomerEmailVerificationRepository;
use App\Modules\Shop\Customer\Presentation\Api\ShopCustomerAuthApiController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerAuthWebController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerEmailVerificationWebController;
use App\Modules\User\Application\Service\PasswordResetService;
use App\Modules\User\Infrastructure\Repository\SqlPasswordResetRepository;
use App\Modules\User\Infrastructure\Repository\SqlUserAuthAttemptLogger;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Closure;
use PDO;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Assembles Tier 4 (`shop`, prefix `s_`) account lockout, audit telemetry, and customer auth mailers.
 *
 * @package App\Modules\Shop\Presentation\Dispatcher
 */
final readonly class ShopCustomerAuthSecurityAssembler
{
    public static function createAuditService(PDO $pdo): ShopCustomerAuthAuditService
    {
        return new ShopCustomerAuthAuditService(new SqlUserAuthAttemptLogger($pdo, AppTier::shop()->prefix()));
    }

    /**
     * @return array{0: AccountLockoutManager, 1: Closure(string, string, ?string, ?int, int): void}
     */
    public static function create(PDO $pdo): array
    {
        $lockoutManager = new AccountLockoutManager(
            new SqlAccountLockoutRepository($pdo, AppTier::shop()->prefix()),
            new SqlUserRepository($pdo, AppTier::shop()->prefix()),
            new SqlSettingsRepository($pdo, AppTier::shop()->prefix())
        );
        $auditService = self::createAuditService($pdo);
        $attemptRecorder = static function (
            string $identifier,
            string $ipAddress,
            ?string $userAgent,
            ?int $userId,
            int $failureReason = ShopCustomerAuthAuditService::REASON_INVALID_CREDENTIALS
        ) use ($auditService): void {
            $auditService->recordFailure($identifier, $ipAddress, $userAgent, $userId, $failureReason);
        };

        return [$lockoutManager, $attemptRecorder];
    }

    /**
     * @return array{0: ShopCustomerRegistrationMailerService, 1: PasswordResetService}
     */
    public static function createMailAndPasswordResetServices(
        PDO $pdo,
        StorefrontConfigService $config,
        ?TranslatorInterface $translator = null
    ): array {
        $mailSender = new SystemMailSenderService($pdo, null, null, AppTier::shop()->prefix());
        $tokenRepo = new SqlPasswordResetRepository($pdo, AppTier::shop()->prefix());
        $timeSvc = new NtpTimeSyncService($pdo);
        $regMailer = new ShopCustomerRegistrationMailerService(
            mailSender: $mailSender,
            tokenRepository: $tokenRepo,
            timeService: $timeSvc,
            configService: $config,
            trustedDomainService: new TrustedDomainService(),
            translator: $translator,
            emailVerification: self::createEmailVerificationService($pdo)
        );
        $passwordReset = new PasswordResetService(
            pdo: $pdo,
            userRepository: new SqlUserRepository($pdo, AppTier::shop()->prefix()),
            timeService: $timeSvc,
            mailSender: $mailSender,
            tablePrefix: AppTier::shop()->prefix(),
            tokenRepository: $tokenRepo
        );

        return [$regMailer, $passwordReset];
    }

    public static function createEmailVerificationService(PDO $pdo): ShopCustomerEmailVerificationService
    {
        return new ShopCustomerEmailVerificationService(new SqlShopCustomerEmailVerificationRepository($pdo));
    }

    /**
     * @param array<string, mixed> $s
     * @param array<string, mixed> $auth
     */
    public static function createEmailVerificationWebController(
        array $s,
        array $auth
    ): ShopCustomerEmailVerificationWebController {
        $d = $s['d'];

        return new ShopCustomerEmailVerificationWebController(
            self::createEmailVerificationService($s['pdo']), $s['account'], $s['catalog'], $s['cart'], $d->twig,
            $d->psr17Factory, $s['sessionMgr'], $d->session, $auth['regMailer'] ?? null
        );
    }

    /**
     * @param array<string, mixed> $s
     * @param array<string, mixed> $auth
     */
    public static function createAuthApiController(array $s, array $auth): ShopCustomerAuthApiController
    {
        $d = $s['d'];
        [$lockoutManager, $attemptRecorder] = self::create($s['pdo']);
        $sso = $auth['sso'] ?? null;

        return new ShopCustomerAuthApiController(
            $d->psr17Factory, $s['account'], $s['sessionMgr'], $d->session, configService: $s['config'],
            newsletterService: $auth['newsletter'] ?? null, mfaService: $auth['mfa'] ?? null,
            mfaTicketIssuer: $sso?->mfaTicketIssuer, lockoutManager: $lockoutManager,
            failedAttemptRecorder: $attemptRecorder, registrationMailer: $auth['regMailer'] ?? null,
            cartService: $s['cart'], passwordResetService: $auth['passwordReset'] ?? null
        );
    }

    /**
     * @param array<string, mixed> $s
     * @param array<string, mixed> $auth
     */
    public static function createAuthWebController(array $s, array $auth): ShopCustomerAuthWebController
    {
        $d = $s['d'];
        [$lockoutManager, $attemptRecorder] = self::create($s['pdo']);
        $sso = $auth['sso'] ?? null;

        $ssoCatalog = $sso?->providerRepository !== null
            ? new \App\Core\Security\Sso\Application\Service\SsoPublicProviderCatalogService($sso->providerRepository)
            : null;

        return new ShopCustomerAuthWebController(
            $s['account'], $s['catalog'], $s['cart'], $d->twig, $d->psr17Factory, $s['sessionMgr'], $d->session,
            configService: $s['config'], newsletterService: $auth['newsletter'] ?? null,
            mfaService: $auth['mfa'] ?? null, mfaTicketIssuer: $sso?->mfaTicketIssuer,
            ssoProviderCatalog: $ssoCatalog, lockoutManager: $lockoutManager,
            failedAttemptRecorder: $attemptRecorder, registrationMailer: $auth['regMailer'] ?? null,
            translator: $auth['translator'] ?? null,
            emailVerification: self::createEmailVerificationService($s['pdo'])
        );
    }
}
