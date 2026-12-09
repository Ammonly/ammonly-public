<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Newsletter\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Domain\Service\NewsletterCategoryMergeEngine;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Newsletter\Application\DTO\ShopNewsletterTokenActionDto;
use App\Modules\Shop\Newsletter\Application\DTO\ShopNewsletterUnsubscribeRequestDto;
use App\Modules\Shop\Newsletter\Domain\Repository\ShopNewsletterRepositoryInterface;

/**
 * Handles public Storefront Newsletter unsubscribe verification links (24h TTL, scanner-safe GET/POST),
 * per-category vs global opt-out, and stateless RFC 8058 Gmail/Yahoo One-Click Unsubscribe.
 *
 * @package App\Modules\Shop\Newsletter\Application\Service
 */
final readonly class ShopNewsletterUnsubscribeService
{
    public const string PURPOSE_UNSUB = 'unsub_confirm';
    private const string TS_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private ShopNewsletterRepositoryInterface $repository,
        private ShopNewsletterTokenService $tokenService,
        private ShopNewsletterMailerService $mailerService,
        private StorefrontConfigService $configService,
        private NewsletterCategoryMergeEngine $mergeEngine = new NewsletterCategoryMergeEngine(),
        private ?ShopSyncOutboxService $outboxService = null
    ) {
    }

    /**
     * Sends a 24h unsubscribe / preference-management verification link with anti-enumeration parity.
     *
     * @return array{accepted: bool}
     */
    public function requestUnsubscribeLink(
        ShopNewsletterUnsubscribeRequestDto $dto,
        string $locale = 'en',
        ?string $clientIp = null,
        ?string $requestHost = null
    ): array {
        if ($dto->honeypot !== '') {
            $this->tokenService->performDummyAntiEnumerationWork($dto->email);
            return ['accepted' => true];
        }

        $existing = $this->repository->findByEmail($dto->email);
        $activeCats = $existing !== null ? $this->decodeList($existing['categories'] ?? '[]') : [];
        if ($existing === null || $activeCats === [] || !$this->isOutsideCooldown($existing, $dto->email)) {
            $this->tokenService->performDummyAntiEnumerationWork($dto->email);
            return ['accepted' => true];
        }
        $effectiveLocale = trim($locale) !== ''
            ? $locale
            : ((string) ($existing['language_code'] ?? $this->configService->newsletterDefaultLanguage()));

        $subId = (int) $existing['id'];
        $now = gmdate(self::TS_FORMAT);
        $this->repository->updateSubscription($subId, ['last_verification_sent_at' => $now, 'updated_at' => $now]);
        $this->repository->revokeActiveTokens($subId, self::PURPOSE_UNSUB, $now);

        $token = $this->tokenService->generateSingleUseToken();
        $ttlHours = max(1, $this->configService->newsletterUnsubTokenTtlHours());
        $expiresAt = gmdate(self::TS_FORMAT, time() + $ttlHours * 3600);
        $this->repository->createToken($subId, self::PURPOSE_UNSUB, $token['hash'], $activeCats, $expiresAt);

        $catalog = $this->repository->fetchActiveCategories();
        $this->appendLogs($subId, $dto->email, ['*'], 'unsub_requested', 'shop_footer', $catalog, $clientIp);
        $labels = [];
        foreach ($activeCats as $code) {
            $rawLabel = $catalog[$code]['label'] ?? $code;
            $labels[] = $this->mailerService->translateCategoryLabel($rawLabel, $effectiveLocale);
        }

        $this->mailerService->sendUnsubscribeConfirmationEmail(
            $dto->email, (string) ($existing['first_name'] ?? ''), $token['raw'],
            $labels, $effectiveLocale, $requestHost
        );

        return ['accepted' => true];
    }

    /**
     * Read-only scanner-safe inspection of an Unsubscribe token (`GET /shop/newsletter/unsubscribe/confirm`).
     * Supports both 24h single-use DB tokens and 365d stateless HMAC-signed email unsubscribe tokens.
     *
     * @return array{
     *     valid: bool,
     *     masked_email: string,
     *     active_categories: list<array{code: string, label: string}>,
     *     already_unsubscribed?: bool
     * }
     */
    public function inspectUnsubscribeToken(string $rawToken, string $locale = 'en'): array
    {
        $row = $this->loadValidTokenRow($rawToken) ?? $this->loadSignedUnsubscribeTarget($rawToken);
        if ($row === null) {
            return ['valid' => false, 'masked_email' => '', 'active_categories' => []];
        }

        $catalog = $this->repository->fetchActiveCategories();
        $activeCodes = $this->decodeList($row['categories'] ?? '[]');
        $items = [];
        foreach ($activeCodes as $code) {
            $rawLabel = $catalog[$code]['label'] ?? $code;
            $items[] = [
                'code'  => $code,
                'label' => $this->mailerService->translateCategoryLabel($rawLabel, $locale),
            ];
        }

        return [
            'valid'                => true,
            'masked_email'         => $this->maskEmail((string) $row['email']),
            'active_categories'    => $items,
            'already_unsubscribed' => $items === [],
        ];
    }

    /**
     * Consumes a 24h DB Unsubscribe token OR verifies a 365d signed email link and applies opt-out.
     *
     * @return array{updated: bool, status: string, remaining_categories: list<string>}
     */
    public function confirmUnsubscribeToken(
        ShopNewsletterTokenActionDto $dto,
        ?string $clientIp = null
    ): array {
        $now = gmdate(self::TS_FORMAT);
        [$row, $subId, $source] = $this->resolveConsumableUnsubscribeTarget($dto->token, $now);
        if ($row === null || $subId <= 0) {
            return ['updated' => false, 'status' => 'invalid', 'remaining_categories' => []];
        }

        $currentActive = $this->decodeList($row['categories'] ?? '[]');
        if ($currentActive === [] && ($dto->unsubscribeAll || $dto->categories === [])) {
            return [
                'updated'              => true,
                'status'               => NewsletterCategoryMergeEngine::STATUS_UNSUBSCRIBED,
                'remaining_categories' => [],
            ];
        }
        $keep = $dto->unsubscribeAll ? [] : array_values(array_intersect($currentActive, $dto->categories));
        $removed = array_values(array_diff($currentActive, $keep));
        $action = $keep === [] ? 'global_unsubscribed' : 'category_unsubscribed';

        $newStatus = $this->persistCategoryOptOut($subId, $row, $keep, [
            'logged_codes' => $removed !== [] ? $removed : ['*'],
            'action'       => $action,
            'source'       => $source,
            'now'          => $now,
            'client_ip'    => $clientIp,
        ]);

        return ['updated' => true, 'status' => $newStatus, 'remaining_categories' => $keep];
    }

    /**
     * Processes RFC 8058 Gmail / Yahoo `POST List-Unsubscribe=One-Click` without session cookies.
     */
    public function handleOneClickUnsubscribe(
        string $signedToken,
        string $listUnsubscribePostValue,
        ?string $clientIp = null
    ): bool {
        if (strcasecmp(trim($listUnsubscribePostValue), 'One-Click') !== 0) {
            $this->tokenService->performDummyAntiEnumerationWork($signedToken);
            return false;
        }
        $claims = $this->tokenService->verifyOneClickToken($signedToken);
        $existing = $claims !== null ? $this->repository->findByEmail($claims['email']) : null;
        if (
            $claims === null
            || ($existing !== null && $this->isSignedTokenSupersededByResubscription($existing, $claims['issued_at']))
        ) {
            return false;
        }
        if ($existing !== null) {
            $currentActive = $this->decodeList($existing['categories'] ?? '[]');
            $keep = $claims['scope'] === '*'
                ? []
                : array_values(array_diff($currentActive, [$claims['scope']]));
            $this->persistCategoryOptOut((int) $existing['id'], $existing, $keep, [
                'logged_codes' => [$claims['scope']],
                'action'       => 'rfc8058_one_click',
                'source'       => 'rfc8058',
                'now'          => gmdate(self::TS_FORMAT),
                'client_ip'    => $clientIp,
            ]);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $keep
     * @param array{
     *     logged_codes: list<string>,
     *     action: string,
     *     source: string,
     *     now: string,
     *     client_ip: ?string
     * } $auditCtx
     */
    private function persistCategoryOptOut(
        int $subId,
        array $row,
        array $keep,
        array $auditCtx
    ): string {
        $now = $auditCtx['now'];
        $source = $auditCtx['source'];
        $currentActive = $this->decodeList($row['categories'] ?? '[]');
        $states = $this->mergeEngine->parseCategoryStates($row['category_states_json'] ?? null);
        $newStates = $keep === []
            ? $this->mergeEngine->markAllUnsubscribed($states, $currentActive, $now, $source)
            : $this->mergeEngine->applyExplicitSelection($states, $keep, $now, $source, true);
        $newStatus = $keep !== []
            ? NewsletterCategoryMergeEngine::STATUS_SUBSCRIBED
            : NewsletterCategoryMergeEngine::STATUS_UNSUBSCRIBED;

        $this->repository->updateSubscription($subId, [
            'categories'           => $keep,
            'pending_categories'   => $keep === [] ? [] : $this->decodeList($row['pending_categories'] ?? '[]'),
            'category_states_json' => $newStates,
            'status'               => $newStatus,
            'unsubscribed_at'      => $keep === [] ? $now : null,
            'updated_at'           => $now,
        ]);

        $catalog = $this->repository->fetchActiveCategories();
        $this->appendLogs(
            $subId, (string) $row['email'], $auditCtx['logged_codes'],
            $auditCtx['action'], $source, $catalog, $auditCtx['client_ip']
        );
        $this->outboxService?->enqueueImmediateSync('shop_newsletter', $subId, 'update');

        return $newStatus;
    }

    /** @param array<string, mixed> $existing */
    private function isOutsideCooldown(array $existing, string $email): bool
    {
        if (((string) ($existing['status'] ?? '')) === NewsletterCategoryMergeEngine::STATUS_BOUNCED) {
            return false;
        }
        $lastSent = trim((string) ($existing['last_verification_sent_at'] ?? ''));
        $cooldown = $this->configService->newsletterResendCooldownSeconds();
        if ($lastSent !== '' && $cooldown > 0) {
            $lastTs = strtotime($lastSent . ' UTC');
            if ($lastTs !== false && (time() - $lastTs) < $cooldown) {
                $this->tokenService->performDummyAntiEnumerationWork($email);
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed>|null */
    private function loadValidTokenRow(string $rawToken): ?array
    {
        if (!$this->tokenService->isWellFormedRawToken($rawToken)) {
            $this->tokenService->performDummyAntiEnumerationWork($rawToken);
            return null;
        }

        $row = $this->repository->findTokenByHash($this->tokenService->hashToken($rawToken), self::PURPOSE_UNSUB);
        if ($row === null || $row['used_at'] !== null || $row['revoked_at'] !== null) {
            return null;
        }

        $expTs = strtotime((string) $row['expires_at'] . ' UTC');

        return ($expTs !== false && $expTs > time()) ? $row : null;
    }

    /** @return array{0: ?array<string, mixed>, 1: int, 2: string} */
    private function resolveConsumableUnsubscribeTarget(string $token, string $now): array
    {
        $dbRow = $this->loadValidTokenRow($token);
        if ($dbRow !== null) {
            return $this->repository->markTokenUsed((int) $dbRow['token_id'], $now)
                ? [$dbRow, (int) $dbRow['subscription_id'], 'shop_unsub']
                : [null, 0, 'shop_unsub'];
        }
        $signedRow = $this->loadSignedUnsubscribeTarget($token);

        return $signedRow !== null
            ? [$signedRow, (int) $signedRow['id'], 'newsletter_email_link']
            : [null, 0, 'newsletter_email_link'];
    }

    /** @return array<string, mixed>|null */
    private function loadSignedUnsubscribeTarget(string $rawToken): ?array
    {
        $ttlSeconds = max(1, $this->configService->newsletterUnsubscribeLinkTtlDays()) * 86400;
        $claims = str_contains($rawToken, '.')
            ? $this->tokenService->verifyUnsubscribeConfirmToken($rawToken, $ttlSeconds)
            : null;
        if ($claims === null) {
            return null;
        }
        $existing = $this->repository->findByEmail($claims['email']);
        if (
            $existing === null
            || (int) ($existing['special_access'] ?? 1) !== 1
            || $this->isSignedTokenSupersededByResubscription($existing, $claims['issued_at'])
        ) {
            return null;
        }

        return $existing;
    }

    /** @param array<string, mixed> $subscriberRow */
    private function isSignedTokenSupersededByResubscription(array $subscriberRow, int $issuedAt): bool
    {
        $confirmedRaw = trim((string) ($subscriberRow['confirmed_at'] ?? ''));
        if ($confirmedRaw === '') {
            return false;
        }
        $confirmedSec = strtotime(substr($confirmedRaw, 0, 19) . ' UTC');

        return $confirmedSec !== false && $issuedAt < $confirmedSec;
    }

    /**
     * @param list<string>                                         $codes
     * @param array<string, array{code: string, label: string}> $catalog
     */
    private function appendLogs(
        int $subId,
        string $email,
        array $codes,
        string $action,
        string $source,
        array $catalog,
        ?string $clientIp
    ): void {
        $emailHash = $this->tokenService->hashIdentifierForAudit($email);
        $ipHash = ($clientIp !== null && trim($clientIp) !== '')
            ? $this->tokenService->hashIdentifierForAudit($clientIp)
            : null;
        foreach ($codes as $code) {
            $this->repository->appendConsentLog([
                'subscription_id'        => $subId,
                'email_hash'             => $emailHash,
                'category_code'          => $code,
                'action'                 => $action,
                'source'                 => $source,
                'consent_label_snapshot' => $catalog[$code]['label'] ?? null,
                'consent_version'        => ShopNewsletterService::CONSENT_VERSION,
                'ip_hash'                => $ipHash,
            ]);
        }
    }

    /** @return list<string> */
    private function decodeList(mixed $raw): array
    {
        $arr = [];
        if (is_array($raw)) {
            $arr = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $arr = is_array($decoded) ? $decoded : [];
        }

        return $this->mergeEngine->sanitizeCategoryList(array_values($arr));
    }

    private function maskEmail(string $email): string
    {
        $parts = explode('@', strtolower(trim($email)), 2);
        if (count($parts) !== 2) {
            return '***';
        }
        $visible = substr($parts[0], 0, min(2, strlen($parts[0])));

        return $visible . '***@' . $parts[1];
    }
}
