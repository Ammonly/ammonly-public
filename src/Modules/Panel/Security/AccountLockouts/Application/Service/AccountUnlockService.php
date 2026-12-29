<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Mail\Infrastructure\Repository\SqlSystemMailTemplateRepository;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Template\Application\Service\TemplateCompilerService;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderServiceInterface;
use App\Modules\Panel\Security\AccountLockouts\Domain\Exception\InactiveAccountCannotBeUnlockedException;
use App\Modules\Panel\Security\AccountLockouts\Domain\Exception\InvalidUnlockTokenException;
use App\Modules\Panel\Security\AccountLockouts\Domain\Exception\SecurityLockoutException;
use App\Modules\Panel\Security\AccountLockouts\Domain\Model\AccountLockout;
use App\Modules\Panel\Security\AccountLockouts\Domain\Model\AccountUnlockToken;
use App\Modules\Panel\Security\AccountLockouts\Domain\Repository\AccountLockoutRepositoryInterface;
use App\Modules\Panel\Security\AccountLockouts\Domain\Repository\AccountUnlockTokenRepositoryInterface;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use DateTimeImmutable;
use Exception;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * AccountUnlockService Application Service.
 *
 * Coordinates self-service unlock requests, token generation (`auth_unlock_token_ttl_seconds`),
 * `#22 ACCOUNT_UNLOCK` email rendering, GET validation, POST consumption, and reset unlocking.
 */
final readonly class AccountUnlockService
{
    private TrustedDomainService $trustedDomainService;
    private SqlSystemMailTemplateRepository $mailTemplateRepo;
    private TemplateCompilerService $compiler;

    public function __construct(
        private AccountLockoutRepositoryInterface $lockoutRepository,
        private AccountUnlockTokenRepositoryInterface $tokenRepository,
        private UserRepositoryInterface $userRepository,
        private AccountLockoutManager $lockoutManager,
        private ?SystemMailSenderServiceInterface $mailSender = null,
        ?TrustedDomainService $trustedDomainService = null,
        private ?AppTier $tier = null,
        private ?PDO $pdo = null,
        ?SqlSystemMailTemplateRepository $mailTemplateRepo = null,
        ?TemplateCompilerService $compiler = null,
    ) {
        $this->trustedDomainService = $trustedDomainService ?? new TrustedDomainService();
        $prefix = $this->tier?->prefix() ?? (new TierPrefixResolver())->resolvePrefix();
        $this->mailTemplateRepo = $mailTemplateRepo ?? new SqlSystemMailTemplateRepository($this->pdo, $prefix);
        $this->compiler = $compiler ?? new TemplateCompilerService();
    }

    /**
     * Issues an unlock token and dispatches notification email if account is active and locked.
     */
    public function requestUnlockToken(
        string $loginIdentifier,
        string $subjectType = 'user',
        ?DateTimeImmutable $now = null,
        ?ServerRequestInterface $request = null
    ): ?string {
        $lockout = $this->lockoutManager->isSelfUnlockAllowed()
            ? $this->lockoutManager->getActiveLockoutByIdentifier($loginIdentifier, $now)
            : null;
        if ($lockout === null || $lockout->getId() === null) {
            return null;
        }

        $subjectId = $lockout->getSubjectId();
        $user = ($subjectId !== null && $subjectId > 0) ? $this->userRepository->findById($subjectId) : null;
        if ($user === null || !$user->isActive() || $user->isAiAgent() || $subjectId === null) {
            return null;
        }

        $this->tokenRepository->invalidateTokensForLockout($lockout->getId());
        $prefix = $this->tier?->prefix();
        $ttlSeconds = RuntimeSettingResolver::getInt('auth_unlock_token_ttl_seconds', $this->pdo, $prefix, 86400);

        [$tokenEntity, $rawToken] = AccountUnlockToken::createWithRawToken(
            subjectType: $subjectType,
            subjectId:   $subjectId,
            lockoutId:   $lockout->getId(),
            ttlSeconds:  $ttlSeconds,
            now:         $now
        );

        $this->tokenRepository->save($tokenEntity);

        if ($this->mailSender !== null && $user->getEmail() !== '') {
            $unlockUrl = $this->buildUnlockUrl($rawToken, $request);
            $this->dispatchUnlockEmail($user->getEmail(), $unlockUrl, $ttlSeconds, $user->getLocale());
        }

        return $rawToken;
    }

    /**
     * Builds an absolute, Host-header-validated self-unlock URL via `AppUrlResolver` + `TrustedDomainService`.
     */
    public function buildUnlockUrl(
        string $rawToken,
        ?ServerRequestInterface $request = null,
        ?AppTier $tier = null
    ): string {
        $safeRequest = $this->filterTrustedRequest($request);
        $reqAttr = $safeRequest?->getAttribute('app_tier')
            ?? $safeRequest?->getAttribute('tier')
            ?? $safeRequest?->getAttribute('request_tier');
        $attrTier = $reqAttr instanceof AppTier ? $reqAttr : null;
        if ($attrTier === null && is_string($reqAttr) && $reqAttr !== '') {
            $attrTier = AppTier::tryFromProfile($reqAttr);
        }
        $effectiveTier = $tier
            ?? $attrTier
            ?? $this->tier
            ?? (new TierPrefixResolver())->resolveTier((string) ($safeRequest?->getUri()->getPath() ?? ''));

        $resolvedBase = AppUrlResolver::resolveTierUrl(
            $effectiveTier,
            $safeRequest,
            true,
            true,
            $this->trustedDomainService
        ) ?? AppUrlResolver::resolveBaseUrl($safeRequest, false, true, $this->trustedDomainService);
        $host = SafeUriParser::extractHost($resolvedBase) ?? '';

        if ($resolvedBase === '' || $host === '' || !$this->trustedDomainService->isHostTrusted($host, true)) {
            $fallbackHost = $this->resolveFallbackAllowedHost();
            $resolvedBase = 'https://' . $fallbackHost . $effectiveTier->baseUri($fallbackHost);
        }

        return rtrim($resolvedBase, '/') . '/unlock-account?token=' . rawurlencode(trim($rawToken));
    }

    /**
     * Validates a raw unlock token WITHOUT consuming it (safe for idempotent `GET /unlock-account` confirmation).
     */
    public function validateUnlockToken(string $rawToken, ?DateTimeImmutable $now = null): bool
    {
        try {
            $this->resolveValidTokenAndLockout($rawToken, $now);
            return true;
        } catch (SecurityLockoutException) {
            return false;
        }
    }

    /**
     * Unlocks an account and consumes the single-use cryptographic raw token (called on `POST /unlock-account`).
     */
    public function unlockWithToken(string $rawToken, ?DateTimeImmutable $now = null): AccountLockout
    {
        $trimmed = trim($rawToken);
        if ($trimmed === '') {
            throw new InvalidUnlockTokenException();
        }

        $currentTime = $now ?? new DateTimeImmutable();
        $tokenHash = hash('sha256', $trimmed);
        $token = $this->tokenRepository->consumeTokenByHash($tokenHash, $currentTime);
        if ($token === null || !hash_equals($token->getTokenHash(), $tokenHash)) {
            throw new InvalidUnlockTokenException();
        }

        $lockout = $this->lockoutRepository->findById($token->getLockoutId());
        if ($lockout === null || !$lockout->isCurrentlyActive($currentTime)) {
            throw new InvalidUnlockTokenException();
        }

        $lockout->unlockByUser('Self-service unlock via email verification', $currentTime);
        $this->lockoutRepository->save($lockout);

        return $lockout;
    }

    /**
     * Automatically clears any active lockout when a password reset is completed successfully.
     */
    public function unlockOnPasswordReset(
        int $userId,
        string $subjectType = 'user',
        ?DateTimeImmutable $now = null
    ): void {
        $normalizedType = $subjectType === 'administrator' ? 'admin' : $subjectType;
        $candidates = [$this->lockoutManager->getActiveLockout($normalizedType, $userId, $now)];
        if ($normalizedType !== 'user') {
            $candidates[] = $this->lockoutManager->getActiveLockout('user', $userId, $now);
        }

        $user = $this->userRepository->findById($userId);
        if ($user !== null) {
            if ($user->getUsername() !== '') {
                $candidates[] = $this->lockoutManager->getActiveLockoutByIdentifier($user->getUsername(), $now);
            }
            if ($user->getEmail() !== '') {
                $candidates[] = $this->lockoutManager->getActiveLockoutByIdentifier($user->getEmail(), $now);
            }
        }

        $unlockedIds = [];
        foreach ($candidates as $lockout) {
            $id = $lockout?->getId();
            if ($lockout === null || $id === null || isset($unlockedIds[$id])) {
                continue;
            }
            $unlockedIds[$id] = true;
            $this->tokenRepository->invalidateTokensForLockout($id);
            $lockout->unlockByUser('Automatic unlock on password reset', $now);
            $this->lockoutRepository->save($lockout);
        }
    }

    /**
     * @return array{0: AccountUnlockToken, 1: AccountLockout}
     */
    private function resolveValidTokenAndLockout(string $rawToken, ?DateTimeImmutable $now): array
    {
        $cleanToken = trim($rawToken);
        if (strlen($cleanToken) !== 64 || !ctype_xdigit($cleanToken)) {
            throw new InvalidUnlockTokenException();
        }

        $token = $this->tokenRepository->findByTokenHash(hash('sha256', $cleanToken));
        if ($token === null || !$token->isValid($now)) {
            throw new InvalidUnlockTokenException();
        }

        $lockout = $this->lockoutRepository->findById($token->getLockoutId());
        if ($lockout === null) {
            throw new SecurityLockoutException('Associated lockout record was not found.', 404);
        }

        $subjectId = $lockout->getSubjectId();
        $user = ($subjectId !== null && $subjectId > 0) ? $this->userRepository->findById($subjectId) : null;
        if ($user === null || !$user->isActive() || $user->isAiAgent()) {
            throw new InactiveAccountCannotBeUnlockedException();
        }

        return [$token, $lockout];
    }

    private function filterTrustedRequest(?ServerRequestInterface $request): ?ServerRequestInterface
    {
        if ($request === null) {
            return null;
        }
        $host = ClientIpResolver::fromEnvironment()->resolveHost($request);
        if ($host === '' || !$this->trustedDomainService->isHostTrusted($host, true)) {
            return null;
        }

        return $request;
    }

    private function resolveFallbackAllowedHost(): string
    {
        foreach ($this->trustedDomainService->getAllowedDomains() as $domain) {
            $clean = strtolower(trim($domain));
            if ($clean !== '' && !str_starts_with($clean, '*.')) {
                return $clean;
            }
        }

        return 'localhost';
    }

    private function dispatchUnlockEmail(
        string $recipientEmail,
        string $unlockUrl,
        int $ttlSeconds,
        ?string $locale = null
    ): void {
        $lang = ($locale !== null && trim($locale) !== '') ? $locale : 'en';
        $prefix = $this->tier?->prefix();
        $appName = RuntimeSettingResolver::getString('app_name', $this->pdo, $prefix, 'Ammonly');
        $tpl = $this->mailTemplateRepo->resolveTemplateWithDefaults('ACCOUNT_UNLOCK', $lang);
        if ($tpl === null) {
            error_log('[AccountUnlockService] Missing ACCOUNT_UNLOCK mail template.');

            return;
        }
        $vars = [
            'app_name'    => $appName,
            'unlock_url'  => $unlockUrl,
            'ttl_minutes' => (string) max(1, (int) round($ttlSeconds / 60)),
        ];
        $subject = trim(html_entity_decode($this->compiler->render($tpl['subject'], $vars), ENT_QUOTES, 'UTF-8'));
        $htmlBody = $this->compiler->render($tpl['body_html'], $vars);
        $textBody = $tpl['body_text'] !== null && $tpl['body_text'] !== ''
            ? trim(html_entity_decode($this->compiler->render($tpl['body_text'], $vars), ENT_QUOTES, 'UTF-8'))
            : strip_tags($htmlBody);

        try {
            $this->mailSender?->sendRawEmail($recipientEmail, 'User', $subject, $htmlBody, $textBody);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }
}
