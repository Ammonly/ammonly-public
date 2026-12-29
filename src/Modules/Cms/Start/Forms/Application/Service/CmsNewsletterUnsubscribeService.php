<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterTokenActionDto;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterUnsubscribeRequestDto;
use App\Modules\Cms\Start\Forms\Domain\Repository\CmsNewsletterRepositoryInterface;
use App\Modules\Cms\Start\Forms\Domain\Service\CampaignPublicNameListParser;

/**
 * Handles public Storefront Newsletter unsubscribe verification links (24h TTL, scanner-safe GET/POST),
 * per-campaign vs global opt-out, and stateless RFC 8058 Gmail/Yahoo One-Click Unsubscribe on
 * the append-only `s_mod_newsletter_records` event ledger.
 */
final readonly class CmsNewsletterUnsubscribeService
{
    public const string PURPOSE_UNSUB = 'unsub_confirm';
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

    /** @return array{accepted: bool} */
    public function requestUnsubscribeLink(
        CmsNewsletterUnsubscribeRequestDto $dto,
        string $locale = 'en',
        ?string $clientIp = null,
        ?string $requestHost = null,
    ): array {
        unset($clientIp);
        if ($this->isOnDemandMode()) {
            if ($dto->honeypot === '') {
                $this->outboxService?->enqueueHubPayloadEvent('newsletter_unsubscribe_request', 0, 'create', [
                    'email' => strtolower(trim($dto->email)), 'locale' => $locale, 'request_host' => $requestHost,
                ]);
            }
            $this->tokenService->performDummyAntiEnumerationWork($dto->email);

            return ['accepted' => true];
        }
        $blocked = $dto->honeypot !== '' || $this->repository->hasBlockedEventsForEmail($dto->email);
        $latestEvents = $blocked ? [] : $this->repository->findLatestEffectiveEventsByEmail($dto->email);
        $activeCampaigns = $blocked ? [] : $this->extractActiveCampaignNames($latestEvents);
        $outsideCooldown = !$blocked && $this->isOutsideCooldown($dto->email);
        if ($blocked || !$outsideCooldown || $activeCampaigns === []) {
            $this->tokenService->performDummyAntiEnumerationWork($dto->email);

            return ['accepted' => true];
        }

        $firstRow = reset($latestEvents);
        $rawRowLang = (string) ($firstRow['language_code'] ?? '');
        $fallbackLocale = $rawRowLang !== '' ? $rawRowLang : $this->configService->newsletterDefaultLanguage();
        $effectiveLocale = trim($locale) !== '' ? $locale : $fallbackLocale;
        $now = gmdate(self::TS_FORMAT);
        $this->repository->revokeActiveTokensByEmail($dto->email, self::PURPOSE_UNSUB, $now);
        $token = $this->tokenService->generateSingleUseToken();
        $ttlHours = max(1, $this->configService->newsletterUnsubTokenTtlHours());
        $firstName = is_array($firstRow) ? (string) ($firstRow['first_name'] ?? '') : '';
        $this->repository->createToken([
            'email' => $dto->email, 'first_name' => $firstName,
            'last_name' => is_array($firstRow) ? ($firstRow['last_name'] ?? null) : null,
            'purpose' => self::PURPOSE_UNSUB, 'token_hash' => $token['hash'],
            'campaigns' => $activeCampaigns, 'expires_at' => gmdate(self::TS_FORMAT, time() + $ttlHours * 3600),
        ]);

        $catalog = $this->repository->fetchAllowedCampaignCatalog();
        $labels = [];
        foreach ($activeCampaigns as $name) {
            $rawLabel = $catalog[$name]['label'] ?? $name;
            $labels[] = $this->mailerService->translateCategoryLabel($rawLabel, $effectiveLocale);
        }
        $this->mailerService->sendUnsubscribeConfirmationEmail(
            $dto->email, $firstName, $token['raw'], $labels, $effectiveLocale, $requestHost
        );

        return ['accepted' => true];
    }

    /**
     * @return array{
     *     valid: bool, masked_email: string,
     *     active_categories: list<array{code: string, label: string}>, already_unsubscribed?: bool
     * }
     */
    public function inspectUnsubscribeToken(string $rawToken, string $locale = 'en'): array
    {
        $target = $this->loadValidDbUnsubscribeTarget($rawToken) ?? $this->loadSignedUnsubscribeTarget($rawToken);
        if ($target === null) {
            return ['valid' => false, 'masked_email' => '', 'active_categories' => []];
        }

        $catalog = $this->repository->fetchAllowedCampaignCatalog();
        $items = [];
        foreach ($target['active_campaigns'] as $name) {
            $items[] = [
                'code' => $name,
                'label' => $this->mailerService->translateCategoryLabel($catalog[$name]['label'] ?? $name, $locale),
            ];
        }

        return [
            'valid' => true, 'masked_email' => $this->maskEmail($target['email']),
            'active_categories' => $items, 'already_unsubscribed' => $items === [],
        ];
    }

    /** @return array{updated: bool, status: string, remaining_categories: list<string>} */
    public function confirmUnsubscribeToken(
        CmsNewsletterTokenActionDto $dto,
        ?string $clientIp = null,
        ?string $userAgent = null,
    ): array {
        $now = gmdate(self::TS_FORMAT);
        $target = $this->consumeUnsubscribeTarget($dto->token, $now);
        if ($target === null) {
            return ['updated' => false, 'status' => 'invalid', 'remaining_categories' => []];
        }

        $currentActive = $target['active_campaigns'];
        $selectedToKeep = $dto->sanitizedCampaigns();
        if ($currentActive === [] && ($dto->unsubscribeAll || $selectedToKeep === [])) {
            return ['updated' => true, 'status' => 'unsubscribed', 'remaining_categories' => []];
        }

        $keep = $dto->unsubscribeAll
            ? [] : CampaignPublicNameListParser::intersectAllowed($selectedToKeep, $currentActive);
        $removed = CampaignPublicNameListParser::exclude($currentActive, $keep);
        $this->appendUnsubscribedEvents(
            $target['email'], $removed, $target['latest_events'], $target['source'], $clientIp, $userAgent, $now
        );

        return [
            'updated' => true, 'status' => $keep !== [] ? 'confirmed' : 'unsubscribed',
            'remaining_categories' => $keep,
        ];
    }

    public function handleOneClickUnsubscribe(
        string $signedToken,
        string $listUnsubscribePostValue,
        ?string $clientIp = null,
        ?string $userAgent = null,
    ): bool {
        if (strcasecmp(trim($listUnsubscribePostValue), 'One-Click') !== 0) {
            $this->tokenService->performDummyAntiEnumerationWork($signedToken);

            return false;
        }
        $claims = $this->tokenService->verifyOneClickToken($signedToken);
        $latestEvents = ($claims !== null && !$this->repository->hasBlockedEventsForEmail($claims['email']))
            ? $this->repository->findLatestEffectiveEventsByEmail($claims['email'])
            : null;
        if (
            $claims === null
            || $latestEvents === null
            || ($latestEvents !== [] && $this->isTokenSuperseded($latestEvents, $claims['issued_at']))
        ) {
            return false;
        }

        $currentActive = $this->extractActiveCampaignNames($latestEvents);
        if ($currentActive === [] && $this->isOnDemandMode()) {
            $currentActive = $this->resolveStatelessScopeCampaigns($claims['scope']);
        }
        if ($currentActive !== []) {
            $removed = $claims['scope'] === '*'
                ? $currentActive
                : CampaignPublicNameListParser::intersectAllowed([$claims['scope']], $currentActive);
            $this->appendUnsubscribedEvents(
                $claims['email'], $removed, $latestEvents, 'rfc8058', $clientIp, $userAgent, gmdate(self::TS_FORMAT)
            );
        }

        return true;
    }

    /**
     * @param list<string>                        $removedCampaigns
     * @param array<string, array<string, mixed>> $latestEvents
     */
    private function appendUnsubscribedEvents(
        string $email,
        array $removedCampaigns,
        array $latestEvents,
        string $source,
        ?string $clientIp,
        ?string $userAgent,
        string $now,
    ): void {
        $byLower = [];
        foreach ($latestEvents as $cmp => $row) {
            $byLower[mb_strtolower($cmp, 'UTF-8')] = $row;
        }

        foreach ($removedCampaigns as $campaignName) {
            $prior = $byLower[mb_strtolower($campaignName, 'UTF-8')] ?? reset($latestEvents) ?: [];
            $ownerId = (int) ($prior['owner'] ?? 0);
            if ($ownerId <= 1) {
                $ownerId = $this->repository->resolveVerifiedShopUserIdByEmail($email) ?? 1;
            }
            $consentVer = (string) (($prior['consent_version'] ?? '') ?: CmsNewsletterService::CONSENT_VERSION);
            $eventId = $this->repository->appendEvent([
                'campaign_public_name' => $campaignName, 'email' => $email,
                'first_name' => (string) ($prior['first_name'] ?? ''), 'last_name' => $prior['last_name'] ?? null,
                'contact_payload_json' => $prior['contact_payload_json'] ?? null,
                'newsletter_status' => 'unsubscribed', 'requested_action' => 'unsubscribe', 'occurred_at' => $now,
                'ip_address' => $clientIp, 'user_agent' => $userAgent, 'source' => $source,
                'language_code' => (string) (($prior['language_code'] ?? '') ?: 'en'),
                'consent_version' => $consentVer, 'created_by' => $ownerId, 'owner' => $ownerId,
            ]);
            $this->outboxService?->enqueueImmediateSync('cms_newsletter', $eventId, 'create');
        }
    }

    private function isOutsideCooldown(string $email): bool
    {
        $lastSent = $this->repository->findLatestTokenCreatedAt($email, self::PURPOSE_UNSUB);
        $cooldown = $this->configService->newsletterResendCooldownSeconds();
        $lastTs = ($lastSent !== null && $cooldown > 0) ? strtotime($lastSent . ' UTC') : false;

        return $lastTs === false || (time() - $lastTs) >= $cooldown;
    }

    /**
     * @return array{
     *     token_id: int|null,
     *     email: string,
     *     source: string,
     *     active_campaigns: list<string>,
     *     latest_events: array<string, array<string, mixed>>
     * }|null
     */
    private function loadValidDbUnsubscribeTarget(string $rawToken): ?array
    {
        if (!$this->tokenService->isWellFormedRawToken($rawToken)) {
            if (!str_contains($rawToken, '.')) {
                $this->tokenService->performDummyAntiEnumerationWork($rawToken);
            }

            return null;
        }

        $row = $this->repository->findTokenByHash($this->tokenService->hashToken($rawToken), self::PURPOSE_UNSUB);
        $expTs = $row !== null ? strtotime((string) $row['expires_at'] . ' UTC') : false;
        $email = $row !== null ? strtolower(trim((string) ($row['email'] ?? ''))) : '';
        if (
            $row === null || $row['used_at'] !== null || $row['revoked_at'] !== null
            || $expTs === false || $expTs <= time() || $email === ''
            || $this->repository->hasBlockedEventsForEmail($email)
        ) {
            return null;
        }

        $latestEvents = $this->repository->findLatestEffectiveEventsByEmail($email);

        return [
            'token_id' => (int) $row['token_id'], 'email' => $email, 'source' => 'shop_unsub',
            'active_campaigns' => $this->extractActiveCampaignNames($latestEvents), 'latest_events' => $latestEvents,
        ];
    }

    /**
     * @return array{
     *     token_id: int|null, email: string, source: string,
     *     active_campaigns: list<string>, latest_events: array<string, array<string, mixed>>
     * }|null
     */
    private function loadSignedUnsubscribeTarget(string $rawToken): ?array
    {
        $ttlSeconds = max(1, $this->configService->newsletterUnsubscribeLinkTtlDays()) * 86400;
        $claims = str_contains($rawToken, '.')
            ? $this->tokenService->verifyUnsubscribeConfirmToken($rawToken, $ttlSeconds) : null;
        if ($claims === null || $this->repository->hasBlockedEventsForEmail($claims['email'])) {
            return null;
        }

        $latestEvents = $this->repository->findLatestEffectiveEventsByEmail($claims['email']);
        $supersededOrMissing = ($latestEvents !== [] && $this->isTokenSuperseded($latestEvents, $claims['issued_at']))
            || ($latestEvents === [] && !$this->isOnDemandMode());
        if ($supersededOrMissing) {
            return null;
        }
        $active = $latestEvents === []
            ? $this->resolveStatelessScopeCampaigns($claims['scope'])
            : $this->extractActiveCampaignNames($latestEvents);

        return [
            'token_id' => null, 'email' => $claims['email'], 'source' => 'newsletter_email_link',
            'active_campaigns' => $active, 'latest_events' => $latestEvents,
        ];
    }

    /**
     * @return array{
     *     token_id: int|null, email: string, source: string,
     *     active_campaigns: list<string>, latest_events: array<string, array<string, mixed>>
     * }|null
     */
    private function consumeUnsubscribeTarget(string $rawToken, string $now): ?array
    {
        $dbTarget = $this->loadValidDbUnsubscribeTarget($rawToken);
        if ($dbTarget !== null) {
            return ($dbTarget['token_id'] !== null && $this->repository->markTokenUsed($dbTarget['token_id'], $now))
                ? $dbTarget : null;
        }

        return $this->loadSignedUnsubscribeTarget($rawToken);
    }

    /** @param array<string, array<string, mixed>> $latestEvents */
    private function isTokenSuperseded(array $latestEvents, int $issuedAt): bool
    {
        foreach ($latestEvents as $row) {
            if (($row['newsletter_status'] ?? '') !== 'confirmed') {
                continue;
            }
            $occRaw = trim((string) ($row['occurred_at'] ?? ''));
            $confirmedSec = $occRaw !== '' ? strtotime(substr($occRaw, 0, 19) . ' UTC') : false;
            if ($confirmedSec !== false && $issuedAt < $confirmedSec) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, array<string, mixed>> $latestEvents
     * @return list<string>
     */
    private function extractActiveCampaignNames(array $latestEvents): array
    {
        $active = [];
        foreach ($latestEvents as $campaignName => $row) {
            if (in_array((string) ($row['newsletter_status'] ?? ''), ['confirmed', 'subscribed'], true)) {
                $active[] = $campaignName;
            }
        }

        return $active;
    }

    private function isOnDemandMode(): bool
    {
        return $this->residencyPolicy !== null && $this->residencyPolicy->isOnDemandTier(CmsTierContext::tier());
    }

    /** @return list<string> */
    private function resolveStatelessScopeCampaigns(string $scope): array
    {
        $allowed = array_keys($this->repository->fetchAllowedCampaignCatalog());

        return ($scope === '*' || trim($scope) === '')
            ? $allowed
            : CampaignPublicNameListParser::intersectAllowed([$scope], $allowed);
    }

    private function maskEmail(string $email): string
    {
        $parts = explode('@', strtolower(trim($email)), 2);

        return count($parts) === 2
            ? substr($parts[0], 0, min(2, strlen($parts[0]))) . '***@' . $parts[1] : '***';
    }
}
