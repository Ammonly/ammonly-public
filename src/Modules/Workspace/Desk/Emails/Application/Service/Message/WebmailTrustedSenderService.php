<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Message;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Mail\MailReputation\Application\Service\MailReputationEvaluatorService;
use App\Modules\Panel\Mail\MailReputation\Infrastructure\Repository\SqlMailReputationRepository;
use Exception;
use PDO;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Webmail Trusted Sender & Reputation Bridge Service.
 *
 * Bridges Webmail image-trust interactions with `#58 mail_reputation` and `#59 mail_reputation_events`
 * (rolling 90-day incident evaluation + Panel administrator overrides), while retaining PSR-16 cache
 * fallback for lightweight unit tests without a database connection.
 */
final readonly class WebmailTrustedSenderService
{
    public const string TRUSTED_IMAGES_CACHE_PREFIX = 'webmail_trusted_img_';
    public const int TRUSTED_IMAGES_CACHE_TTL = 604800;

    public const array PUBLIC_FREEMAIL_DOMAINS = [
        'gmail.com', 'googlemail.com', 'yahoo.com', 'ymail.com', 'outlook.com',
        'hotmail.com', 'live.com', 'msn.com', 'icloud.com', 'me.com', 'mac.com',
        'wp.pl', 'onet.pl', 'interia.pl', 'o2.pl', 'gazeta.pl',
        'proton.me', 'protonmail.com', 'zoho.com', 'aol.com',
    ];

    public function __construct(
        private ?CacheInterface $cache = null,
        private ?string $tierPrefix = null,
        private ?MailReputationEvaluatorService $reputationEvaluator = null,
        private ?PDO $pdo = null,
        private ?SessionInterface $session = null,
    ) {
    }

    public function normalizeSenderEmail(string $rawEmail): string
    {
        $clean = trim($rawEmail);
        if (preg_match('/<([^>]+)>/', $clean, $matches) === 1) {
            $clean = trim($matches[1]);
        }

        return strtolower($clean);
    }

    public function extractDomainFromEmail(string $email): string
    {
        $atPos = strrpos($email, '@');
        return $atPos === false ? '' : strtolower(substr($email, $atPos + 1));
    }

    /** Records sender trust in `#58 mail_reputation` + `#59 mail_reputation_events` (and L1 PSR-16 cache). */
    public function trustSenderImages(
        int $userId,
        string $cleanEmail,
        int $ttl = self::TRUSTED_IMAGES_CACHE_TTL,
        ?int $mailboxId = null,
        ?string $messageUid = null,
        ?string $senderIp = null,
    ): void {
        if ($userId <= 0 || $cleanEmail === '') {
            return;
        }

        $domain = $this->extractDomainFromEmail($cleanEmail);
        $isFreemail = in_array($domain, self::PUBLIC_FREEMAIL_DOMAINS, true);
        $evaluator = $this->resolveEvaluator();
        if ($evaluator !== null) {
            try {
                $target = ($isFreemail || $domain === '') ? $cleanEmail : $domain;
                $evaluator->recordUserTrust($target, $userId, $mailboxId, $cleanEmail, $messageUid, $senderIp);
            } catch (Exception $e) {
                error_log('[WebmailTrustedSenderService] Reputation trust fallback: ' . $e->getMessage());
            }
        }

        $this->persistCacheTrust($userId, $cleanEmail, $domain, $isFreemail, $ttl);
    }

    public function isSenderImagesTrusted(int $userId, string $cleanEmail, ?string $senderIp = null): bool
    {
        if ($userId <= 0 || $cleanEmail === '') {
            return false;
        }

        $evaluator = $this->resolveEvaluator();
        if ($evaluator !== null) {
            try {
                if ($evaluator->isRemoteImagesAllowed($cleanEmail, $senderIp)) {
                    return true;
                }
            } catch (Exception $e) {
                error_log('[WebmailTrustedSenderService] Reputation check fallback: ' . $e->getMessage());
            }
        }

        return $this->checkCacheTrust($userId, $cleanEmail);
    }

    public function forgetTrustedSenderImages(int $userId, string $cleanEmail): void
    {
        if ($userId <= 0 || $cleanEmail === '') {
            return;
        }

        $domain = $this->extractDomainFromEmail($cleanEmail);
        $isFreemail = in_array($domain, self::PUBLIC_FREEMAIL_DOMAINS, true);
        $evaluator = $this->resolveEvaluator();
        if ($evaluator !== null) {
            try {
                $evaluator->revokeUserTrust(($isFreemail || $domain === '') ? $cleanEmail : $domain, $userId);
            } catch (Exception $e) {
                error_log('[WebmailTrustedSenderService] Reputation revoke fallback: ' . $e->getMessage());
            }
        }

        $this->forgetCacheOnly($userId, $cleanEmail, $domain);
    }

    /**
     * @param array{senderIp?: ?string, details?: array<string, mixed>} $context
     */
    public function recordSenderSecurityIncident(
        string $cleanEmail,
        string $eventType,
        string $summary,
        int $actorUserId = 1,
        ?int $mailboxId = null,
        ?string $messageUid = null,
        array $context = [],
    ): void {
        $domain = $this->extractDomainFromEmail($cleanEmail);
        $targetType = ($domain !== '' && !in_array($domain, self::PUBLIC_FREEMAIL_DOMAINS, true))
            ? 'domain'
            : 'email';
        $targetVal = $targetType === 'domain' ? $domain : $cleanEmail;
        if ($targetVal === '') {
            return;
        }

        $evaluator = $this->resolveEvaluator();
        if ($evaluator !== null) {
            try {
                $evaluator->recordSecurityIncident(
                    $targetType,
                    $targetVal,
                    $eventType,
                    $summary,
                    $actorUserId,
                    [
                        'mailboxId'   => $mailboxId,
                        'sourceEmail' => $cleanEmail,
                        'messageUid'  => $messageUid,
                        'relatedIp'   => $context['senderIp'] ?? null,
                        'details'     => $context['details'] ?? [],
                    ]
                );
            } catch (Exception $e) {
                error_log('[WebmailTrustedSenderService] Incident record fallback: ' . $e->getMessage());
            }
        }

        if ($this->cache !== null && $actorUserId > 0) {
            $this->forgetCacheOnly($actorUserId, $cleanEmail, $domain);
        }
    }

    /**
     * Promotes confirmed threats from `EmailSecurityScanner::scanEmail()` into `#58 mail_reputation`.
     *
     * @param array<string, mixed> $security
     */
    public function promoteScanThreatsToReputation(
        array $security,
        string $cleanEmail,
        ?string $senderIp,
        int $actorUserId,
        int $mailboxId,
        string $messageUid
    ): void {
        if (!empty($security['is_safe'])) {
            return;
        }
        $evaluator = $this->resolveEvaluator();
        if ($evaluator === null) {
            return;
        }
        $ctx = [
            'mailboxId'   => $mailboxId,
            'sourceEmail' => $cleanEmail !== '' ? $cleanEmail : null,
            'messageUid'  => $messageUid,
            'relatedIp'   => $senderIp,
        ];

        $this->promoteDomainAndIpScanResults($evaluator, $security, $cleanEmail, $senderIp, $actorUserId, $ctx);
        $this->promoteUrlScanResults($evaluator, $security, $cleanEmail, $actorUserId, $ctx);
    }

    /**
     * @param array<string, mixed> $security
     * @param array<string, mixed> $ctx
     */
    private function promoteDomainAndIpScanResults(
        MailReputationEvaluatorService $evaluator,
        array $security,
        string $cleanEmail,
        ?string $senderIp,
        int $actorUserId,
        array $ctx
    ): void {
        $dom = is_array($security['domain_result'] ?? null) ? $security['domain_result'] : [];
        if (($dom['is_safe'] ?? true) === false && ($dom['status'] ?? '') !== 'suspicious') {
            $domEvent = match ((string) ($dom['type'] ?? '')) {
                'cert_pl_warning'        => 'cert_pl_hit',
                'domain_dbl', 'ip_rbl'   => 'rbl_hit',
                default                  => 'spf_dmarc_fail',
            };
            if ($cleanEmail !== '') {
                $this->recordSenderSecurityIncident(
                    $cleanEmail, $domEvent, (string) ($dom['summary'] ?? 'Domain threat'),
                    $actorUserId, $ctx['mailboxId'], $ctx['messageUid'], ['senderIp' => $senderIp, 'details' => $dom]
                );
            }
        }

        $ipRes = is_array($security['ip_result'] ?? null) ? $security['ip_result'] : [];
        if ($senderIp !== null && ($ipRes['is_safe'] ?? true) === false) {
            $ipEvent = ($ipRes['type'] ?? '') === 'ip_rbl' ? 'rbl_hit' : 'ip_abuse';
            try {
                $evaluator->recordSecurityIncident(
                    'ip', $senderIp, $ipEvent, (string) ($ipRes['summary'] ?? 'IP threat'),
                    $actorUserId, $ctx + ['details' => $ipRes]
                );
            } catch (Exception $e) {
                error_log('[WebmailTrustedSenderService] IP promotion skipped: ' . $e->getMessage());
            }
        }
    }

    /**
     * @param array<string, mixed> $security
     * @param array<string, mixed> $ctx
     */
    private function promoteUrlScanResults(
        MailReputationEvaluatorService $evaluator,
        array $security,
        string $cleanEmail,
        int $actorUserId,
        array $ctx
    ): void {
        foreach ((array) ($security['url_results'] ?? []) as $uRes) {
            if (!is_array($uRes) || ($uRes['is_safe'] ?? true) !== false) {
                continue;
            }
            $isCert = ($uRes['type'] ?? '') === 'cert_pl_warning';
            $urlSummary = (string) ($uRes['summary'] ?? 'Malicious URL detected');
            $linkTarget = trim((string) ($uRes['target'] ?? ''));
            if ($isCert && $linkTarget !== '') {
                try {
                    $evaluator->recordSecurityIncident(
                        'domain', $linkTarget, 'cert_pl_hit', $urlSummary, $actorUserId, $ctx + ['details' => $uRes]
                    );
                } catch (Exception $e) {
                    error_log('[WebmailTrustedSenderService] URL domain promotion skipped: ' . $e->getMessage());
                }
            }
            if ($cleanEmail !== '') {
                $this->recordSenderSecurityIncident(
                    $cleanEmail, $isCert ? 'cert_pl_hit' : 'url_threat', $urlSummary,
                    $actorUserId, $ctx['mailboxId'], $ctx['messageUid'],
                    ['senderIp' => $ctx['relatedIp'] ?? null, 'details' => $uRes]
                );
            }
        }
    }

    private function resolveEvaluator(): ?MailReputationEvaluatorService
    {
        if ($this->reputationEvaluator !== null) {
            return $this->reputationEvaluator;
        }
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if (!$pdo instanceof PDO) {
            return null;
        }

        $prefix = (new TierPrefixResolver())->resolvePrefix($this->tierPrefix);
        $lookback = RuntimeSettingResolver::getInt('mail.reputation_lookback_days', $pdo, $prefix, 90);
        $rawCid = $this->session?->get('company_id');
        $companyId = (
            TierAccessPolicy::hasCompanyIsolationForPrefix($prefix) && is_numeric($rawCid) && (int) $rawCid > 0
        ) ? (int) $rawCid : null;

        return new MailReputationEvaluatorService(
            new SqlMailReputationRepository($pdo, $prefix, $companyId),
            $lookback
        );
    }

    private function resolveCachePrefix(): string
    {
        return (new TierPrefixResolver())->resolvePrefix($this->tierPrefix) . self::TRUSTED_IMAGES_CACHE_PREFIX;
    }

    private function persistCacheTrust(
        int $userId,
        string $cleanEmail,
        string $domain,
        bool $isFreemail,
        int $ttl
    ): void {
        if ($this->cache === null) {
            return;
        }
        try {
            $psr = $this->cache->psr();
            $prefix = $this->resolveCachePrefix();
            $psr->set($prefix . $userId . '_email_' . hash('sha256', $cleanEmail), true, $ttl);
            if ($domain !== '' && !$isFreemail) {
                $psr->set($prefix . $userId . '_domain_' . hash('sha256', $domain), true, $ttl);
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    private function checkCacheTrust(int $userId, string $cleanEmail): bool
    {
        if ($this->cache === null) {
            return false;
        }
        try {
            $psr = $this->cache->psr();
            $prefix = $this->resolveCachePrefix();
            $emailKey = $prefix . $userId . '_email_' . hash('sha256', $cleanEmail);
            $domain = $this->extractDomainFromEmail($cleanEmail);
            $domainKey = ($domain !== '' && !in_array($domain, self::PUBLIC_FREEMAIL_DOMAINS, true))
                ? $prefix . $userId . '_domain_' . hash('sha256', $domain)
                : null;

            return (bool) $psr->get($emailKey, false)
                || ($domainKey !== null && (bool) $psr->get($domainKey, false));
        } catch (Exception $e) {
            error_log('[WebmailTrustedSenderService] Cache read error: ' . $e->getMessage());
            return false;
        }
    }

    private function forgetCacheOnly(int $userId, string $cleanEmail, string $domain): void
    {
        if ($this->cache === null) {
            return;
        }
        try {
            $psr = $this->cache->psr();
            $prefix = $this->resolveCachePrefix();
            $psr->delete($prefix . $userId . '_email_' . hash('sha256', $cleanEmail));
            if ($domain !== '') {
                $psr->delete($prefix . $userId . '_domain_' . hash('sha256', $domain));
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }
}
