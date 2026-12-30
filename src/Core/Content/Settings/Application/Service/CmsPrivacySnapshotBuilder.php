<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;

use App\Core\Commerce\Cart\Application\Service\CmsCartService;
use App\Core\Portal\Account\Domain\Model\CmsCustomer;
use App\Core\Content\Forms\Application\Service\CmsNewsletterCustomerPreferenceService;
use App\Core\Content\Settings\Infrastructure\Repository\SqlTierPrivacyRepository;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Builds detailed read-only security telemetry and user-clearable privacy snapshots for Guest and Customer views.
 *
 * @package App\Core\Content\Settings\Application\Service
 */
final readonly class CmsPrivacySnapshotBuilder
{
    private const string DATETIME_FMT = 'Y-m-d H:i:s';

    public function __construct(
        private ?SessionInterface $session = null,
        private ?CmsConfigService $configService = null,
        private ?CmsCartService $cartService = null,
        private ?SqlTierPrivacyRepository $privacyRepo = null,
        private ?CmsNewsletterCustomerPreferenceService $newsletterPrefService = null
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function buildEndpoints(bool $isCustomer): array
    {
        $prefix = $isCustomer ? '/cms/account/privacy' : '/cms/guest/privacy';
        $endpoints = [
            'page_url'        => $prefix,
            'modal_url'       => $prefix . '/modal',
            'consent_url'     => $prefix . '/consent',
            'preferences_url' => $prefix . '/preferences',
            'clear_url'       => $prefix . '/clear',
        ];
        if ($isCustomer) {
            $endpoints['newsletter_url'] = $prefix . '/newsletter';
        }

        return $endpoints;
    }

    /**
     * Enriches lightweight context with masked session telemetry, customer auth logs, and clearable cart state.
     *
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    public function enrichDetailedSnapshot(
        array $base,
        ServerRequestInterface $request,
        ?int $customerId = null,
        ?CmsCustomer $customer = null
    ): array {
        $isCustomer = (bool) ($base['is_customer_authenticated'] ?? false);
        $targetCustomerId = $isCustomer ? $customerId : null;
        $rawSessionId = $this->session?->getId();
        $sessionMeta = is_string($rawSessionId) && $rawSessionId !== ''
            ? $this->privacyRepo?->fetchSessionMetadata($rawSessionId, $targetCustomerId)
            : null;

        $cartToken = (string) ($request->getCookieParams()[CmsPrivacyCookieHelper::COOKIE_CART] ?? '');
        $cartSummary = $this->resolveCartSummary($cartToken, $isCustomer ? $customerId : null);
        $rawLogs = $isCustomer && $customerId !== null
            ? ($this->privacyRepo?->fetchRecentCustomerAuthLogs($customerId, 8) ?? [])
            : [];

        $base['protected_data'] = [
            'ip_address'            => ClientIpResolver::fromEnvironment()->resolve($request),
            'session_id_masked'     => CmsPrivacyCookieHelper::maskToken($rawSessionId),
            'has_active_session'    => $this->session !== null && $this->session->isActive(),
            'session_created_at'    => self::formatPrivacyTimestamp($sessionMeta['created_at'] ?? null, false),
            'session_last_activity' => self::formatPrivacyTimestamp($sessionMeta['last_activity'] ?? null, true),
            'recent_auth_logs'      => array_map([self::class, 'enrichAuthLogRow'], $rawLogs),
            'product_inquiries'     => $isCustomer && $customerId !== null
                ? ($this->privacyRepo?->fetchCustomerProductInquiries($customerId, 10) ?? [])
                : [],
            'customer_summary'      => ($isCustomer && $customer !== null) ? [
                'email'        => $customer->email,
                'account_type' => $customer->accountType,
                'created_at'   => $customer->createdAt?->format(self::DATETIME_FMT),
                'last_login'   => $customer->lastLoginAt?->format(self::DATETIME_FMT),
            ] : null,
        ];

        $base['clearable_data'] = [
            'cart'                        => $cartSummary,
            'preferences'                 => $base['preferences'] ?? [],
            'consent'                     => $base['consent'] ?? [],
            'browser_chat_storage_prefix' => 'ammonly_chat_token_',
        ];
        if ($isCustomer && $customer !== null && $this->newsletterPrefService !== null) {
            $defaultLocale = $this->configService?->newsletterDefaultLanguage() ?? 'en';
            $locale = (string) ($base['preferences']['locale'] ?? $defaultLocale);
            $base['newsletter'] = $this->newsletterPrefService->buildCustomerSnapshot(
                $customer->email,
                $locale,
                $customer->id
            );
        }

        return $base;
    }

    /**
     * @return array{has_cart: bool, token_masked: ?string, items_count: int, total_gross: float, currency: string}
     */
    private function resolveCartSummary(string $cartToken, ?int $customerId): array
    {
        $currency = $this->configService?->defaultCurrency() ?? '';
        if ($this->cartService === null || ($cartToken === '' && $customerId === null)) {
            return $this->emptyCartSummary($cartToken, $currency);
        }

        $cart = $this->cartService->findExistingCart($cartToken, $customerId);
        if ($cart === null) {
            return $this->emptyCartSummary($cartToken, $currency);
        }

        return [
            'has_cart'     => true,
            'token_masked' => CmsPrivacyCookieHelper::maskToken($cart->sessionToken),
            'items_count'  => $cart->itemsCount,
            'total_gross'  => $cart->totalGross,
            'currency'     => $cart->currency !== '' ? $cart->currency : $currency,
        ];
    }

    /**
     * @return array{has_cart: bool, token_masked: ?string, items_count: int, total_gross: float, currency: string}
     */
    private function emptyCartSummary(string $cartToken, string $currency): array
    {
        return [
            'has_cart'     => false,
            'token_masked' => CmsPrivacyCookieHelper::maskToken($cartToken),
            'items_count'  => 0,
            'total_gross'  => 0.0,
            'currency'     => $currency,
        ];
    }

    /**
     * Normalizes Unix epoch integers and SQL datetime strings (stripping microseconds & aligning UTC auth logs).
     */
    public static function formatPrivacyTimestamp(int|string|null $raw, bool $assumeUtcForString): ?string
    {
        if ($raw === null || $raw === '' || $raw === 0 || $raw === '0') {
            return null;
        }
        $localTz = new \DateTimeZone(date_default_timezone_get() ?: 'UTC');
        $trimmedRaw = trim((string) $raw);
        if (is_int($raw) || preg_match('/^\d{9,12}(?:\.\d+)?$/', $trimmedRaw) === 1) {
            $epoch = is_int($raw) ? $raw : (int) floor((float) $trimmedRaw);

            return $epoch > 0
                ? (new \DateTimeImmutable('@' . $epoch))->setTimezone($localTz)->format(self::DATETIME_FMT)
                : null;
        }
        $clean = trim((string) preg_replace('/\.\d+$/', '', $trimmedRaw));
        $formatted = $clean !== '' ? $clean : null;
        try {
            $srcTz = $assumeUtcForString ? new \DateTimeZone('UTC') : $localTz;
            $formatted = (new \DateTimeImmutable($clean, $srcTz))->setTimezone($localTz)->format(self::DATETIME_FMT);
        } catch (\Exception) {
            $formatted = $clean !== '' ? $clean : null;
        }

        return $formatted;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function enrichAuthLogRow(array $row): array
    {
        $status = (int) ($row['status'] ?? 0);
        $reason = (int) ($row['failure_reason'] ?? 0);
        $created = self::formatPrivacyTimestamp((string) ($row['created_at'] ?? ''), true);

        return array_merge($row, [
            'created_at'     => $created ?? (string) ($row['created_at'] ?? ''),
            'is_success'     => $status === 1,
            'status_key'     => $status === 1 ? 'privacy_auth_status_success' : 'privacy_auth_status_failed',
            'status_default' => $status === 1 ? 'Success' : 'Failed',
            'reason_key'     => 'privacy_auth_reason_' . $reason,
            'reason_default' => match ($reason) {
                0       => 'IP address blocked',
                1       => 'Invalid login or user not found',
                2       => 'Invalid password',
                3       => 'Invalid MFA code',
                4       => 'Account locked (failed attempts)',
                5       => 'SSO authentication denied',
                6       => 'MFA enrollment required',
                9       => 'Logged in successfully',
                10      => 'Registered & logged in',
                11      => 'Logged out',
                12      => 'Session expired',
                default => 'Authentication event',
            },
        ]);
    }
}
