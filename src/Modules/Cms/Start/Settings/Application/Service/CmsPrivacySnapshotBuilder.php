<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;

use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterCustomerPreferenceService;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsPrivacyRepository;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Builds detailed read-only security telemetry and user-clearable privacy snapshots for Guest and Customer views.
 *
 * @package App\Modules\Cms\Start\Settings\Application\Service
 */
final readonly class CmsPrivacySnapshotBuilder
{
    public function __construct(
        private ?SessionInterface $session = null,
        private ?CmsConfigService $configService = null,
        private ?CmsCartService $cartService = null,
        private ?SqlCmsPrivacyRepository $privacyRepo = null,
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

        $base['protected_data'] = [
            'ip_address'            => ClientIpResolver::fromEnvironment()->resolve($request),
            'session_id_masked'     => CmsPrivacyCookieHelper::maskToken($rawSessionId),
            'has_active_session'    => $this->session !== null && $this->session->isActive(),
            'session_created_at'    => $sessionMeta['created_at'] ?? null,
            'session_last_activity' => $sessionMeta['last_activity'] ?? null,
            'recent_auth_logs'      => $isCustomer && $customerId !== null
                ? ($this->privacyRepo?->fetchRecentCustomerAuthLogs($customerId, 8) ?? [])
                : [],
            'product_inquiries'     => $isCustomer && $customerId !== null
                ? ($this->privacyRepo?->fetchCustomerProductInquiries($customerId, 10) ?? [])
                : [],
            'customer_summary'      => ($isCustomer && $customer !== null) ? [
                'email'        => $customer->email,
                'account_type' => $customer->accountType,
                'created_at'   => $customer->createdAt?->format('Y-m-d H:i:s'),
                'last_login'   => $customer->lastLoginAt?->format('Y-m-d H:i:s'),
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
}
