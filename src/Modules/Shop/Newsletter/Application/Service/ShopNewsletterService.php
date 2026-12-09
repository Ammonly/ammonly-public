<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Newsletter\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Domain\Service\NewsletterCategoryMergeEngine;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Newsletter\Application\DTO\ShopNewsletterSubscribeDto;
use App\Modules\Shop\Newsletter\Domain\Repository\ShopNewsletterRepositoryInterface;
use App\Modules\Shop\Newsletter\Infrastructure\Repository\SqlShopNewsletterRepository;

/**
 * Independent Storefront Newsletter subscription & 24h Double Opt-In confirmation service.
 * @package App\Modules\Shop\Newsletter\Application\Service
 */
final readonly class ShopNewsletterService
{
    public const string PURPOSE_DOI = 'doi_confirm';
    public const string CONSENT_VERSION = '2026.1';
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

    /** @return list<array{code: string, label: string, raw_label: string, is_default: bool, icon_class: string}> */
    public function getAvailableCategories(string $locale = 'en'): array
    {
        $effectiveLocale = $this->resolveEffectiveLocale('', $locale);
        $out = [];
        foreach ($this->repository->fetchActiveCategories() as $code => $item) {
            $out[] = [
                'code'       => $code,
                'raw_label'  => $item['label'],
                'label'      => $this->mailerService->translateCategoryLabel($item['label'], $effectiveLocale),
                'is_default' => $item['is_default'],
                'icon_class' => $item['icon_class'],
            ];
        }

        return $out;
    }

    /** @return array{accepted: bool, status_code: string} */
    public function requestSubscription(
        ShopNewsletterSubscribeDto $dto,
        string $locale = '',
        ?string $clientIp = null,
        ?string $requestHost = null
    ): array {
        $effectiveLocale = $this->resolveEffectiveLocale($dto->languageCode, $locale);
        $catalog = $this->repository->fetchActiveCategories();
        $requested = $this->resolveValidCategories($dto->categories, $catalog);
        $existing = $dto->honeypot === '' ? $this->repository->findByEmail($dto->email) : null;
        $now = gmdate(self::TS_FORMAT);

        $activeCats = $existing !== null ? $this->decodeList($existing['categories'] ?? '[]') : [];
        $newToConfirm = array_values(array_diff($requested, $activeCats));
        if (!$this->isRequestDispatchable($dto, $existing, $newToConfirm, $now)) {
            return ['accepted' => true, 'status_code' => 'accepted'];
        }

        $subId = $this->persistPendingSubscription($existing, $dto, $newToConfirm, $effectiveLocale, $now);
        $token = $this->issueDoiToken($subId, $newToConfirm, [
            'language_code' => $effectiveLocale, 'source' => $dto->source, 'consent_version' => self::CONSENT_VERSION,
        ]);
        $this->logCategoriesAction(
            $subId, $dto->email, $newToConfirm, 'doi_requested', $dto->source, $catalog, $clientIp
        );

        $labels = $this->mapCategoryLabels($newToConfirm, $catalog, $effectiveLocale);
        $scope = count($newToConfirm) === 1 ? $newToConfirm[0] : '*';
        $greetingName = $existing !== null ? (string) ($existing['first_name'] ?? '') : $dto->firstName;
        $this->mailerService->sendDoiConfirmationEmail(
            $dto->email, $greetingName, $token['raw'], $labels, $effectiveLocale, $requestHost, $scope
        );
        if ($existing === null) { $this->outboxService?->enqueueImmediateSync('shop_newsletter', $subId, 'create'); }

        return ['accepted' => true, 'status_code' => 'accepted'];
    }

    /**
     * @param array<string, mixed>|null $existing
     * @param list<string>              $newToConfirm
     */
    private function isRequestDispatchable(
        ShopNewsletterSubscribeDto $dto,
        ?array $existing,
        array $newToConfirm,
        string $now
    ): bool {
        if ($dto->honeypot !== '') {
            $this->tokenService->performDummyAntiEnumerationWork($dto->email);
            return false;
        }
        if ($existing === null) {
            return true;
        }
        $allowed = $this->canProceedWithVerification($existing, $dto->email);
        if ($allowed) {
            $isBlocked = (int) ($existing['special_access'] ?? 1) !== 1;
            $allowed = !$isBlocked && $newToConfirm !== [] && $this->hasOpenTokenBudget((int) $existing['id'], $now);
            if (!$allowed) {
                $this->tokenService->performDummyAntiEnumerationWork($dto->email);
            }
        }

        return $allowed;
    }

    /** @return array{valid: bool, reason: string, masked_email: string, categories: list<string>} */
    public function inspectDoiToken(string $rawToken, string $locale = 'en'): array
    {
        $effectiveLocale = $this->resolveEffectiveLocale('', $locale);
        $row = $this->loadValidTokenRow($rawToken);
        if ($row === null) {
            return ['valid' => false, 'reason' => 'invalid_or_expired', 'masked_email' => '', 'categories' => []];
        }

        $catalog = $this->repository->fetchActiveCategories();
        $codes = $this->decodeList($row['categories_json'] ?? '[]');

        return [
            'valid'        => true,
            'reason'       => 'ok',
            'masked_email' => $this->maskEmail((string) $row['email']),
            'categories'   => $this->mapCategoryLabels($codes, $catalog, $effectiveLocale),
        ];
    }

    /** @return array{confirmed: bool, categories: list<string>} */
    public function confirmDoiToken(string $rawToken, ?string $clientIp = null): array
    {
        $row = $this->loadValidTokenRow($rawToken);
        $now = gmdate(self::TS_FORMAT);
        if ($row === null || !$this->repository->markTokenUsed((int) $row['token_id'], $now)) {
            return ['confirmed' => false, 'categories' => []];
        }

        $subId = (int) $row['subscription_id'];
        $tokenCats = $this->decodeList($row['categories_json'] ?? '[]');
        $existingActive = $this->decodeList($row['categories'] ?? '[]');
        $existingPending = $this->decodeList($row['pending_categories'] ?? '[]');
        $existingStates = $this->mergeEngine->parseCategoryStates($row['category_states_json'] ?? null);

        $mergedStates = $this->mergeEngine->applyExplicitSelection(
            $existingStates, $tokenCats, $now, 'shop_doi', false
        );
        $mergedActive = array_values(array_unique(array_merge(
            $existingActive,
            $this->mergeEngine->extractActiveCategories($mergedStates)
        )));
        $updates = array_merge([
            'categories' => $mergedActive,
            'pending_categories' => array_values(array_diff($existingPending, $tokenCats)),
            'category_states_json' => $mergedStates, 'status' => NewsletterCategoryMergeEngine::STATUS_SUBSCRIBED,
            'confirmed_at' => $now, 'unsubscribed_at' => null, 'updated_at' => $now,
        ], array_filter($this->decodeMetadata($row['metadata_json'] ?? null), static fn(string $v): bool => $v !== ''));
        $this->repository->updateSubscription($subId, $updates);

        $catalog = $this->repository->fetchActiveCategories();
        $this->logCategoriesAction(
            $subId, (string) $row['email'], $tokenCats, 'doi_confirmed', 'shop_doi', $catalog, $clientIp
        );
        $this->outboxService?->enqueueImmediateSync('shop_newsletter', $subId, 'update');

        return ['confirmed' => true, 'categories' => $mergedActive];
    }

    /**
     * @param array<int, string>                                 $requested
     * @param array<string, array{code: string, label: string}> $catalog
     * @return list<string>
     */
    private function resolveValidCategories(array $requested, array $catalog): array
    {
        $valid = [];
        foreach ($requested as $code) {
            if (isset($catalog[$code]) && !in_array($code, $valid, true)) {
                $valid[] = $code;
            }
        }
        if ($valid !== []) {
            return $valid;
        }

        $defaultCode = $this->configService->newsletterDefaultCategory();

        return isset($catalog[$defaultCode]) ? [$defaultCode] : [array_key_first($catalog) ?? 'shop_news'];
    }

    /** @param array<string, mixed> $existing */
    private function canProceedWithVerification(array $existing, string $email): bool
    {
        if (((string) ($existing['status'] ?? '')) === NewsletterCategoryMergeEngine::STATUS_BOUNCED) {
            $this->tokenService->performDummyAntiEnumerationWork($email);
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

    /**
     * @param array<string, mixed>|null $existing
     * @param list<string>              $newToConfirm
     */
    private function persistPendingSubscription(
        ?array $existing, ShopNewsletterSubscribeDto $dto, array $newToConfirm, string $locale, string $now
    ): int {
        if ($existing === null) {
            return $this->repository->insertSubscription([
                'email' => $dto->email, 'first_name' => $dto->firstName, 'last_name' => $dto->lastName,
                'categories' => [], 'pending_categories' => $newToConfirm, 'category_states_json' => [],
                'status' => NewsletterCategoryMergeEngine::STATUS_PENDING, 'source' => $dto->source,
                'language_code' => $locale, 'consent_version' => self::CONSENT_VERSION,
                'subscribed_at' => $now, 'last_verification_sent_at' => $now,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $subId = (int) $existing['id'];
        // Security invariant (#229): never overwrite subscriber preferences before DOI link confirmation.
        $this->repository->updateSubscription($subId, ['last_verification_sent_at' => $now, 'updated_at' => $now]);

        return $subId;
    }

    private function hasOpenTokenBudget(int $subscriptionId, string $now): bool
    {
        if (!$this->repository instanceof SqlShopNewsletterRepository) {
            return true;
        }
        $maxOpen = max(1, min(10, (int) RuntimeSettingResolver::getFloat(
            'shop.newsletter_max_open_doi_tokens',
            default: 3.0
        )));

        return $this->repository->countOpenTokens($subscriptionId, self::PURPOSE_DOI, $now) < $maxOpen;
    }

    /**
     * @param list<string>         $categories
     * @param array<string, mixed> $metadata
     * @return array{raw: string, hash: string}
     */
    private function issueDoiToken(int $subscriptionId, array $categories, array $metadata): array
    {
        $token = $this->tokenService->generateSingleUseToken();
        $expiresAt = gmdate(self::TS_FORMAT, time() + max(1, $this->configService->newsletterDoiTtlHours()) * 3600);
        $this->repository->createToken(
            $subscriptionId, self::PURPOSE_DOI, $token['hash'], $categories, $expiresAt, $metadata
        );

        return $token;
    }

    /** @return array{language_code: string, source: string, consent_version: string} */
    private function decodeMetadata(mixed $raw): array
    {
        $arr = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $map = is_array($arr) ? $arr : [];

        return [
            'language_code'   => trim((string) ($map['language_code'] ?? '')),
            'source'          => trim((string) ($map['source'] ?? '')),
            'consent_version' => trim((string) ($map['consent_version'] ?? '')),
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
        if ($row === null || $row['used_at'] !== null || $row['revoked_at'] !== null) {
            return null;
        }

        $expTs = strtotime((string) $row['expires_at'] . ' UTC');

        return ($expTs !== false && $expTs > time()) ? $row : null;
    }

    /**
     * @param list<string>                                       $codes
     * @param array<string, array{code: string, label: string}> $catalog
     * @return list<string>
     */
    private function mapCategoryLabels(array $codes, array $catalog, string $locale): array
    {
        $labels = [];
        foreach ($codes as $code) {
            $labels[] = $this->mailerService->translateCategoryLabel($catalog[$code]['label'] ?? $code, $locale);
        }

        return $labels;
    }

    /**
     * @param list<string>                                       $codes
     * @param array<string, array{code: string, label: string}> $catalog
     */
    private function logCategoriesAction(
        int $subId, string $email, array $codes, string $action, string $source, array $catalog, ?string $clientIp
    ): void {
        $emailHash = $this->tokenService->hashIdentifierForAudit($email);
        $ipHash = ($clientIp !== null && trim($clientIp) !== '')
            ? $this->tokenService->hashIdentifierForAudit($clientIp) : null;
        foreach ($codes as $code) {
            $this->repository->appendConsentLog([
                'subscription_id' => $subId, 'email_hash' => $emailHash, 'category_code' => $code,
                'action' => $action, 'source' => $source, 'consent_label_snapshot' => $catalog[$code]['label'] ?? null,
                'consent_version' => self::CONSENT_VERSION, 'ip_hash' => $ipHash,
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
