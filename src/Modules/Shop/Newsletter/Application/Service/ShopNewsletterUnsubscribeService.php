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
        string $locale = 'pl',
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
            $labels[] = $this->mailerService->translateCategoryLabel($catalog[$code]['label'] ?? $code, $locale);
        }

        $this->mailerService->sendUnsubscribeConfirmationEmail(
            $dto->email,
            (string) ($existing['first_name'] ?? ''),
            $token['raw'],
            $labels,
            $locale,
            $requestHost
        );

        return ['accepted' => true];
    }

    /**
     * Read-only scanner-safe inspection of an Unsubscribe token (`GET /shop/newsletter/unsubscribe/confirm`).
     *
     * @return array{
     *     valid: bool,
     *     masked_email: string,
     *     active_categories: list<array{code: string, label: string}>
     * }
     */
    public function inspectUnsubscribeToken(string $rawToken, string $locale = 'pl'): array
    {
        $row = $this->loadValidTokenRow($rawToken);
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
            'valid'             => true,
            'masked_email'      => $this->maskEmail((string) $row['email']),
            'active_categories' => $items,
        ];
    }

    /**
     * Consumes an Unsubscribe token and applies either per-category selection or global unsubscribe.
     *
     * @return array{updated: bool, status: string, remaining_categories: list<string>}
     */
    public function confirmUnsubscribeToken(
        ShopNewsletterTokenActionDto $dto,
        ?string $clientIp = null
    ): array {
        $row = $this->loadValidTokenRow($dto->token);
        $now = gmdate(self::TS_FORMAT);
        if ($row === null || !$this->repository->markTokenUsed((int) $row['token_id'], $now)) {
            return ['updated' => false, 'status' => 'invalid', 'remaining_categories' => []];
        }

        $currentActive = $this->decodeList($row['categories'] ?? '[]');
        $keep = $dto->unsubscribeAll ? [] : array_values(array_intersect($currentActive, $dto->categories));
        $removed = array_values(array_diff($currentActive, $keep));
        $action = $keep === [] ? 'global_unsubscribed' : 'category_unsubscribed';

        $newStatus = $this->persistCategoryOptOut(
            (int) $row['subscription_id'],
            $row,
            $keep,
            [
                'logged_codes' => $removed !== [] ? $removed : ['*'],
                'action'       => $action,
                'source'       => 'shop_unsub',
                'now'          => $now,
                'client_ip'    => $clientIp,
            ]
        );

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
        if ($claims === null) {
            return false;
        }

        $existing = $this->repository->findByEmail($claims['email']);
        if ($existing !== null) {
            $currentActive = $this->decodeList($existing['categories'] ?? '[]');
            $keep = $claims['scope'] === '*'
                ? []
                : array_values(array_diff($currentActive, [$claims['scope']]));

            $this->persistCategoryOptOut(
                (int) $existing['id'],
                $existing,
                $keep,
                [
                    'logged_codes' => [$claims['scope']],
                    'action'       => 'rfc8058_one_click',
                    'source'       => 'rfc8058',
                    'now'          => gmdate(self::TS_FORMAT),
                    'client_ip'    => $clientIp,
                ]
            );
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
            $subId,
            (string) $row['email'],
            $auditCtx['logged_codes'],
            $auditCtx['action'],
            $source,
            $catalog,
            $auditCtx['client_ip']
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
