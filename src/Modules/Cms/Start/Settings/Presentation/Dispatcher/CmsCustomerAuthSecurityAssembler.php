<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Core\Time\Infrastructure\Service\NtpTimeSyncService;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderService;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Panel\Security\AccountLockouts\Infrastructure\Repository\SqlAccountLockoutRepository;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAuthAuditService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerEmailVerificationService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerRegistrationMailerService;
use App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\SqlCmsCustomerEmailVerificationRepository;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Api\CmsCustomerAuthApiController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerAuthWebController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerEmailVerificationWebController;
use App\Modules\Workspace\Start\Users\Application\Service\PasswordResetService;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlPasswordResetRepository;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserAuthAttemptLogger;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Closure;
use PDO;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Assembles Tier 4 (`shop`, prefix `s_`) account lockout, audit telemetry, and customer auth mailers.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Dispatcher
 */
final readonly class CmsCustomerAuthSecurityAssembler
{
    public static function createAuditService(PDO $pdo): CmsCustomerAuthAuditService
    {
        return new CmsCustomerAuthAuditService(new SqlUserAuthAttemptLogger($pdo, CmsTierContext::prefix()));
    }

    /**
     * @return array{0: AccountLockoutManager, 1: Closure(string, string, ?string, ?int, int): void}
     */
    public static function create(PDO $pdo): array
    {
        $lockoutManager = new AccountLockoutManager(
            new SqlAccountLockoutRepository($pdo, CmsTierContext::prefix()),
            new SqlUserRepository($pdo, CmsTierContext::prefix()),
            new SqlSettingsRepository($pdo, CmsTierContext::prefix())
        );
        $auditService = self::createAuditService($pdo);
        $attemptRecorder = static function (
            string $identifier,
            string $ipAddress,
            ?string $userAgent,
            ?int $userId,
            int $failureReason = CmsCustomerAuthAuditService::REASON_INVALID_CREDENTIALS
        ) use ($auditService): void {
            $auditService->recordFailure($identifier, $ipAddress, $userAgent, $userId, $failureReason);
        };

        return [$lockoutManager, $attemptRecorder];
    }

    /**
     * @return array{0: CmsCustomerRegistrationMailerService, 1: PasswordResetService}
     */
    public static function createMailAndPasswordResetServices(
        PDO $pdo,
        CmsConfigService $config,
        ?TranslatorInterface $translator = null
    ): array {
        $mailSender = new SystemMailSenderService($pdo, null, null, CmsTierContext::prefix());
        $tokenRepo = new SqlPasswordResetRepository($pdo, CmsTierContext::prefix());
        $timeSvc = new NtpTimeSyncService($pdo);
        $regMailer = new CmsCustomerRegistrationMailerService(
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
            userRepository: new SqlUserRepository($pdo, CmsTierContext::prefix()),
            timeService: $timeSvc,
            mailSender: $mailSender,
            tablePrefix: CmsTierContext::prefix(),
            tokenRepository: $tokenRepo
        );

        return [$regMailer, $passwordReset];
    }

    public static function createEmailVerificationService(PDO $pdo): CmsCustomerEmailVerificationService
    {
        return new CmsCustomerEmailVerificationService(new SqlCmsCustomerEmailVerificationRepository($pdo));
    }

    /**
     * @param array<string, mixed> $s
     * @param array<string, mixed> $auth
     */
    public static function createEmailVerificationWebController(
        array $s,
        array $auth
    ): CmsCustomerEmailVerificationWebController {
        $d = $s['d'];

        return new CmsCustomerEmailVerificationWebController(
            self::createEmailVerificationService($s['pdo']), $s['account'], $s['catalog'], $s['cart'], $d->twig,
            $d->psr17Factory, $s['sessionMgr'], $d->session, $auth['regMailer'] ?? null
        );
    }

    /**
     * @param array<string, mixed> $s
     * @param array<string, mixed> $auth
     */
    public static function createAuthApiController(array $s, array $auth): CmsCustomerAuthApiController
    {
        $d = $s['d'];
        [$lockoutManager, $attemptRecorder] = self::create($s['pdo']);
        $sso = $auth['sso'] ?? null;

        return new CmsCustomerAuthApiController(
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
    public static function createAuthWebController(array $s, array $auth): CmsCustomerAuthWebController
    {
        $d = $s['d'];
        [$lockoutManager, $attemptRecorder] = self::create($s['pdo']);
        $sso = $auth['sso'] ?? null;

        $ssoCatalog = $sso?->providerRepository !== null
            ? new \App\Core\Security\Sso\Application\Service\SsoPublicProviderCatalogService($sso->providerRepository)
            : null;

        return new CmsCustomerAuthWebController(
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
