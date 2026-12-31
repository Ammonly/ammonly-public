<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Forms\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Content\Forms\Application\DTO\CmsNewsletterSubscribeDto;
use App\Core\Content\Forms\Domain\Repository\CmsNewsletterRepositoryInterface;
use App\Core\Content\Forms\Domain\Service\CampaignPublicNameListParser;
use App\Core\Content\Forms\Domain\Service\NewsletterPluginConsentSpecParser;

/**
 * Storefront Newsletter subscription & 24h Double Opt-In confirmation service backed by
 * the per-user owned `s_mod_newsletter_records` CRUD event ledger and `s_mod_newsletter_tokens`.
 */
final readonly class CmsNewsletterService
{
    public const string PURPOSE_DOI = 'doi_confirm';
    public const string CONSENT_VERSION = '2026.2';
    private const string TS_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private CmsNewsletterRepositoryInterface $repository,
        private CmsNewsletterTokenService $tokenService,
        private CmsNewsletterMailerService $mailerService,
        private CmsConfigService $configService,
        private ?CmsSyncOutboxService $outboxService = null,
        private ?TierResidencyPolicy $residencyPolicy = null,
    ) {
    }

    /** @return list<array{code: string, label: string, raw_label: string, is_default: bool, icon_class: string}> */
    public function getAvailableCategories(string $locale = 'en'): array
    {
        $effectiveLocale = $this->resolveEffectiveLocale('', $locale);
        $out = [];
        foreach ($this->repository->fetchAllowedCampaignCatalog() as $code => $item) {
            $out[] = [
                'code' => $code, 'raw_label' => $item['label'],
                'label' => $this->mailerService->translateCategoryLabel($item['label'], $effectiveLocale),
                'is_default' => $item['is_default'], 'icon_class' => $item['icon_class'],
            ];
        }

        return $out;
    }

    /** @return array{accepted: bool, status_code: string} */
    public function requestSubscription(
        CmsNewsletterSubscribeDto $dto,
        string $locale = '',
        ?string $clientIp = null,
        ?string $requestHost = null,
        ?int $authenticatedUserId = null,
        ?string $userAgent = null,
    ): array {
        $effectiveLocale = $this->resolveEffectiveLocale($dto->languageCode, $locale);
        $catalog = $this->repository->fetchAllowedCampaignCatalog();
        $requested = $this->resolveValidCampaigns($dto, $catalog);
        if ($this->residencyPolicy?->isOnDemandTier(ActiveTierContext::tier()) === true) {
            return $this->dispatchOnDemandSubscribeRequest(
                $dto, $requested, $effectiveLocale, ['ip' => $clientIp, 'host' => $requestHost, 'ua' => $userAgent]
            );
        }
        $now = gmdate(self::TS_FORMAT);
        if (!$this->isRequestDispatchable($dto, $requested, $now)) {
            return ['accepted' => true, 'status_code' => 'accepted'];
        }

        $latestEvents = $this->repository->findLatestEffectiveEventsByEmail($dto->email);
        $alreadyConfirmed = [];
        foreach ($latestEvents as $cmpName => $evRow) {
            if (($evRow['newsletter_status'] ?? '') === 'confirmed') {
                $alreadyConfirmed[] = $cmpName;
            }
        }
        $newToConfirm = CampaignPublicNameListParser::exclude($requested, $alreadyConfirmed);
        if ($newToConfirm === []) {
            $this->tokenService->performDummyAntiEnumerationWork($dto->email);
        } else {
            $ownerId = ($authenticatedUserId !== null && $authenticatedUserId > 1)
                ? $authenticatedUserId : ($this->repository->resolveVerifiedShopUserIdByEmail($dto->email) ?? 1);
            $this->appendSubscribedEvents($dto, $newToConfirm, $latestEvents, [
                'locale' => $effectiveLocale, 'owner_id' => $ownerId,
                'ip' => $clientIp, 'ua' => $userAgent, 'now' => $now,
            ]);
            $token = $this->issueDoiToken($dto, $newToConfirm, $catalog, $effectiveLocale, $ownerId, $userAgent);
            $labels = $this->mapCampaignLabels($newToConfirm, $catalog, $effectiveLocale);
            $scope = count($newToConfirm) === 1 ? $newToConfirm[0] : '*';
            $this->mailerService->sendDoiConfirmationEmail(
                $dto->email, $this->resolveGreetingName($latestEvents, $dto->firstName),
                $token['raw'], $labels, $effectiveLocale, $requestHost, $scope
            );
        }

        return ['accepted' => true, 'status_code' => 'accepted'];
    }

    /** @return array{valid: bool, reason: string, masked_email: string, categories: list<string>} */
    public function inspectDoiToken(string $rawToken, string $locale = 'en'): array
    {
        $effectiveLocale = $this->resolveEffectiveLocale('', $locale);
        $row = $this->loadValidTokenRow($rawToken);
        if ($row === null) {
            return ['valid' => false, 'reason' => 'invalid_or_expired', 'masked_email' => '', 'categories' => []];
        }

        $catalog = $this->repository->fetchAllowedCampaignCatalog();
        $campaigns = CampaignPublicNameListParser::parse($row['campaigns_json'] ?? '[]');

        return [
            'valid' => true, 'reason' => 'ok',
            'masked_email' => \App\Shared\Utils\ScalarNormalizer::maskEmail((string) $row['email']),
            'categories' => $this->mapCampaignLabels($campaigns, $catalog, $effectiveLocale),
        ];
    }

    /** @return array{confirmed: bool, categories: list<string>} */
    public function confirmDoiToken(
        string $rawToken,
        ?string $clientIp = null,
        ?int $authenticatedUserId = null,
        ?string $userAgent = null,
    ): array {
        $row = $this->loadValidTokenRow($rawToken);
        $now = gmdate(self::TS_FORMAT);
        if ($row === null || !$this->repository->markTokenUsed((int) $row['token_id'], $now)) {
            return ['confirmed' => false, 'categories' => []];
        }

        $email = strtolower(trim((string) $row['email']));
        $tokenCampaigns = CampaignPublicNameListParser::parse($row['campaigns_json'] ?? '[]');
        $meta = $this->decodeMetadata($row['metadata_json'] ?? null);
        $ownerId = $this->resolveConfirmationOwnerId($email, $row, $authenticatedUserId);
        if ($ownerId > 1) {
            $this->repository->claimUnlinkedEventsForUser($email, $ownerId);
        }

        $lang = $meta['language_code'] ?: $this->configService->newsletterDefaultLanguage();
        $tokenConsents = is_string($row['consents_json'] ?? null) ? $row['consents_json'] : null;
        foreach ($tokenCampaigns as $campaignName) {
            $fallbackVer = $meta['consent_version'] ?: self::CONSENT_VERSION;
            $fromToken = NewsletterPluginConsentSpecParser::extractConfirmedFromTokenJson(
                $tokenConsents,
                $campaignName,
                $now,
                $fallbackVer,
            );
            $eventId = $this->repository->appendEvent([
                'campaign_public_name' => $campaignName, 'email' => $email,
                'first_name' => (string) ($row['first_name'] ?? ''), 'last_name' => $row['last_name'] ?? null,
                'contact_payload_json' => $row['contact_payload_json'] ?? null,
                'consents_json' => $fromToken['json'] ?? null,
                'newsletter_status' => 'confirmed', 'requested_action' => 'confirm', 'occurred_at' => $now,
                'ip_address' => $clientIp, 'user_agent' => $userAgent ?? ($meta['user_agent'] ?: null),
                'source' => $meta['source'] ?: 'shop_doi', 'language_code' => $lang,
                'consent_version' => $fromToken['version'] ?? $fallbackVer,
                'created_by' => $ownerId, 'owner' => $ownerId,
            ]);
            $this->outboxService?->enqueueImmediateSync('cms_newsletter', $eventId, 'create');
        }

        $activeConfirmed = [];
        foreach ($this->repository->findLatestEffectiveEventsByEmail($email) as $cmp => $ev) {
            if (($ev['newsletter_status'] ?? '') === 'confirmed') {
                $activeConfirmed[] = $cmp;
            }
        }

        return ['confirmed' => true, 'categories' => $activeConfirmed];
    }

    /** @param array<string, array{code: string, label: string}> $catalog @return list<string> */
    private function resolveValidCampaigns(CmsNewsletterSubscribeDto $dto, array $catalog): array
    {
        $explicit = $dto->sanitizedCampaigns();
        $allowed = array_keys($catalog);
        if ($explicit !== []) {
            return CampaignPublicNameListParser::intersectAllowed($explicit, $allowed);
        }
        $matched = CampaignPublicNameListParser::intersectAllowed(
            [$this->configService->newsletterDefaultCategory()], $allowed
        );
        return $matched !== [] ? $matched : [$allowed[0] ?? 'Store News'];
    }

    /** @param list<string> $requested */
    private function isRequestDispatchable(CmsNewsletterSubscribeDto $dto, array $requested, string $now): bool
    {
        if (
            $dto->honeypot !== '' || $requested === []
            || $this->repository->hasBlockedEventsForEmail($dto->email)
            || !$this->isOutsideCooldown($dto->email) || !$this->hasOpenTokenBudget($dto->email, $now)
        ) {
            $this->tokenService->performDummyAntiEnumerationWork($dto->email);
            return false;
        }
        return true;
    }

    private function isOutsideCooldown(string $email): bool
    {
        $lastSent = $this->repository->findLatestTokenCreatedAt($email, self::PURPOSE_DOI);
        $cooldown = $this->configService->newsletterResendCooldownSeconds();
        $lastTs = ($lastSent !== null && $cooldown > 0) ? strtotime($lastSent . ' UTC') : false;
        return $lastTs === false || (time() - $lastTs) >= $cooldown;
    }

    private function hasOpenTokenBudget(string $email, string $now): bool
    {
        $max = (int) RuntimeSettingResolver::getFloat('cms.newsletter_max_open_doi_tokens', default: 3.0);
        return $this->repository->countOpenTokensByEmail($email, self::PURPOSE_DOI, $now) < max(1, min(10, $max));
    }

    /**
     * @param list<string> $newToConfirm
     * @param array<string, array<string, mixed>> $latestEvents
     * @param array{locale: string, owner_id: int, ip: ?string, ua: ?string, now: string} $meta
     */
    private function appendSubscribedEvents(
        CmsNewsletterSubscribeDto $dto, array $newToConfirm, array $latestEvents, array $meta,
    ): void {
        $existingStatuses = [];
        foreach ($latestEvents as $cmp => $ev) {
            $existingStatuses[mb_strtolower($cmp, 'UTF-8')] = (string) ($ev['newsletter_status'] ?? '');
        }
        if (in_array('confirmed', $existingStatuses, true)) {
            return;
        }
        foreach ($newToConfirm as $campaignName) {
            if (($existingStatuses[mb_strtolower($campaignName, 'UTF-8')] ?? '') === 'subscribed') {
                continue;
            }
            $eventId = $this->repository->appendEvent([
                'campaign_public_name' => $campaignName, 'email' => $dto->email,
                'first_name' => $dto->firstName, 'last_name' => $dto->lastName,
                'contact_payload' => $dto->sanitizedContactPayload(),
                'newsletter_status' => 'subscribed', 'requested_action' => 'subscribe', 'occurred_at' => $meta['now'],
                'ip_address' => $meta['ip'], 'user_agent' => $meta['ua'], 'source' => $dto->source,
                'language_code' => $meta['locale'], 'consent_version' => self::CONSENT_VERSION,
                'created_by' => $meta['owner_id'], 'owner' => $meta['owner_id'],
            ]);
            $this->outboxService?->enqueueImmediateSync('cms_newsletter', $eventId, 'create');
        }
    }

    /**
     * @param list<string>                        $campaigns
     * @param array<string, array<string, mixed>> $catalog
     * @return array{raw: string, hash: string}
     */
    private function issueDoiToken(
        CmsNewsletterSubscribeDto $dto, array $campaigns, array $catalog, string $locale, int $ownerId, ?string $ua,
    ): array {
        $token = $this->tokenService->generateSingleUseToken();
        $ttl = max(1, $this->configService->newsletterDoiTtlHours()) * 3600;
        $batch = NewsletterPluginConsentSpecParser::freezeCatalogBatch(
            $campaigns, $catalog, gmdate(self::TS_FORMAT), self::CONSENT_VERSION
        );
        $this->repository->createToken([
            'email' => $dto->email, 'first_name' => $dto->firstName, 'last_name' => $dto->lastName,
            'contact_payload' => $dto->sanitizedContactPayload(), 'consents_json' => $batch['records'],
            'purpose' => self::PURPOSE_DOI, 'token_hash' => $token['hash'], 'campaigns' => $campaigns,
            'owner_user_id' => $ownerId > 1 ? $ownerId : null, 'expires_at' => gmdate(self::TS_FORMAT, time() + $ttl),
            'metadata' => [
                'language_code' => $locale, 'source' => $dto->source,
                'consent_version' => $batch['version'], 'user_agent' => $ua ?? '',
            ],
        ]);
        return $token;
    }

    /** @param array<string, mixed> $tokenRow */
    private function resolveConfirmationOwnerId(string $email, array $tokenRow, ?int $authenticatedUserId): int
    {
        if ($authenticatedUserId !== null && $authenticatedUserId > 1) {
            return $authenticatedUserId;
        }
        $tokOwner = (int) ($tokenRow['owner_user_id'] ?? 0);

        return $tokOwner > 1 ? $tokOwner : ($this->repository->resolveVerifiedShopUserIdByEmail($email) ?? 1);
    }

    /** @param array<string, array<string, mixed>> $latestEvents */
    private function resolveGreetingName(array $latestEvents, string $fallbackFirstName): string
    {
        foreach ($latestEvents as $ev) {
            $fn = trim((string) ($ev['first_name'] ?? ''));
            if (($ev['newsletter_status'] ?? '') === 'confirmed' && $fn !== '') {
                return $fn;
            }
        }

        return $fallbackFirstName;
    }

    /** @return array{language_code: string, source: string, consent_version: string, user_agent: string} */
    private function decodeMetadata(mixed $raw): array
    {
        $arr = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $map = is_array($arr) ? $arr : [];

        return [
            'language_code' => trim((string) ($map['language_code'] ?? '')),
            'source' => trim((string) ($map['source'] ?? '')),
            'consent_version' => trim((string) ($map['consent_version'] ?? '')),
            'user_agent' => trim((string) ($map['user_agent'] ?? '')),
        ];
    }

    /** @return array<string, mixed>|null */
    private function loadValidTokenRow(string $rawToken): ?array
    {
        if (!$this->tokenService->isWellFormedRawToken($rawToken)) {
            $this->tokenService->performDummyAntiEnumerationWork($rawToken);

            return null;
        }

        $row = $this->repository->findTokenByHash($this->tokenService->hashToken($rawToken), self::PURPOSE_DOI);
        $expTs = $row !== null ? strtotime((string) $row['expires_at'] . ' UTC') : false;

        return (
            $row !== null && $row['used_at'] === null && $row['revoked_at'] === null
            && $expTs !== false && $expTs > time()
            && !$this->repository->hasBlockedEventsForEmail((string) ($row['email'] ?? ''))
        ) ? $row : null;
    }

    /**
     * @param list<string>                                       $campaigns
     * @param array<string, array{code: string, label: string}> $catalog
     * @return list<string>
     */
    private function mapCampaignLabels(array $campaigns, array $catalog, string $locale): array
    {
        $labels = [];
        foreach ($campaigns as $name) {
            $labels[] = $this->mailerService->translateCategoryLabel($catalog[$name]['label'] ?? $name, $locale);
        }

        return $labels;
    }

    /**
     * @param list<string>                                $requested
     * @param array{ip: ?string, host: ?string, ua: ?string} $http
     * @return array{accepted: bool, status_code: string}
     */
    private function dispatchOnDemandSubscribeRequest(
        CmsNewsletterSubscribeDto $dto, array $requested, string $loc, array $http,
    ): array {
        if ($dto->honeypot === '' && $requested !== []) {
            $this->outboxService?->enqueueHubPayloadEvent('newsletter_subscribe_request', 0, 'create', [
                'email' => strtolower(trim($dto->email)), 'first_name' => $dto->firstName,
                'last_name' => $dto->lastName, 'contact_payload' => $dto->sanitizedContactPayload(),
                'campaigns' => $requested, 'language_code' => $loc, 'source' => $dto->source,
                'request_host' => $http['host'], 'consent_version' => self::CONSENT_VERSION,
                'ip_address' => $http['ip'], 'user_agent' => $http['ua'],
                'ttl_hours' => $this->configService->newsletterDoiTtlHours(),
            ]);
        }
        $this->tokenService->performDummyAntiEnumerationWork($dto->email);

        return ['accepted' => true, 'status_code' => 'accepted'];
    }

    private function resolveEffectiveLocale(string $dtoLanguageCode, string $callerLocale): string
    {
        $allowed = $this->configService->allowedLocales();
        foreach ([$dtoLanguageCode, $callerLocale] as $raw) {
            $clean = strtolower(substr(trim($raw), 0, 2));
            if ($clean !== '' && in_array($clean, $allowed, true)) {
                return $clean;
            }
        }

        return $this->configService->newsletterDefaultLanguage();
    }
}
