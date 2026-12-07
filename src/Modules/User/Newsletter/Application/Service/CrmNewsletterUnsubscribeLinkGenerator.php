<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Newsletter\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Repository\SqlNewsletterSharedConfigRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterTokenService;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use PDO;

/**
 * Generates stateless HMAC-SHA256 signed Storefront unsubscribe confirmation links (`365d` TTL)
 * and RFC 8058 One-Click `List-Unsubscribe` headers on the CRM / Panel tiers.
 *
 * Strictly validates the target Storefront host against `TrustedDomainService` (zero hardcoded domains).
 *
 * @package App\Modules\User\Newsletter\Application\Service
 */
final readonly class CrmNewsletterUnsubscribeLinkGenerator
{
    private ShopNewsletterTokenService $tokenService;
    private TrustedDomainService $trustedDomains;
    private AppTier $tier;

    public function __construct(
        private ?PDO $pdo = null,
        ?AppTier $tier = null,
        ?ShopNewsletterTokenService $tokenService = null,
        ?TrustedDomainService $trustedDomains = null,
        private ?string $explicitStorefrontBaseUrl = null,
    ) {
        $this->tier = $tier ?? AppTier::crm();
        $this->tokenService = $tokenService ?? new ShopNewsletterTokenService(pdo: $pdo, tier: $this->tier);
        $this->trustedDomains = $trustedDomains ?? new TrustedDomainService();
    }

    /**
     * Builds both the direct scanner-safe confirmation page URL (`GET` preview -> `POST` opt-out)
     * and RFC 8058 One-Click unsubscribe headers for a subscriber email & optional category scope.
     *
     * @return array{
     *     unsubscribe_confirm_url: string,
     *     one_click_url: string,
     *     headers: array<string, string>
     * }
     */
    public function buildUnsubscribeBundle(string $email, string $scope = '*', ?int $issuedAt = null): array
    {
        $baseUrl = $this->resolveStorefrontBaseUrl();
        $confirmToken = $this->tokenService->createUnsubscribeConfirmToken($email, $scope, $issuedAt);
        $oneClickToken = $this->tokenService->createOneClickToken($email, $scope, $issuedAt);

        $confirmUrl = $baseUrl . '/shop/newsletter/unsubscribe/confirm?token=' . rawurlencode($confirmToken);
        $oneClickUrl = $baseUrl . '/api/v1/shop/newsletter/unsubscribe?token=' . rawurlencode($oneClickToken);

        return [
            'unsubscribe_confirm_url' => $confirmUrl,
            'one_click_url'           => $oneClickUrl,
            'headers'                 => [
                'List-Unsubscribe'      => '<' . $oneClickUrl . '>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ],
        ];
    }

    public function resolveStorefrontBaseUrl(): string
    {
        foreach ($this->collectCandidateBaseUrls() as $candidate) {
            $validated = $this->validateBaseUrl($candidate);
            if ($validated !== null) {
                return $validated;
            }
        }

        foreach ($this->trustedDomains->getAllowedDomains() as $domain) {
            $clean = ltrim($domain, '*.');
            if ($clean !== '') {
                $scheme = in_array($clean, ['localhost', '127.0.0.1'], true) ? 'http' : 'https';

                return $scheme . '://' . $clean;
            }
        }

        return 'http://localhost';
    }

    /** @return list<string> */
    private function collectCandidateBaseUrls(): array
    {
        $candidates = [];
        if ($this->explicitStorefrontBaseUrl !== null && trim($this->explicitStorefrontBaseUrl) !== '') {
            $candidates[] = trim($this->explicitStorefrontBaseUrl);
        }
        if ($this->pdo !== null) {
            $config = new SqlNewsletterSharedConfigRepository($this->pdo);
            $stored = $config->readPlainSetting(
                $this->tier,
                SqlNewsletterSharedConfigRepository::SETTING_STOREFRONT_URL
            );
            if ($stored !== '') {
                $candidates[] = $stored;
            }
            $panelUrl = $config->resolvePanelStorefrontBaseUrl();
            if ($panelUrl !== '') {
                $candidates[] = $panelUrl;
            }
        }
        $topoShop = $this->readShopDomainFromTopology();
        if ($topoShop !== '') {
            $candidates[] = str_contains($topoShop, '://') ? $topoShop : ('https://' . $topoShop);
        }

        return $candidates;
    }

    private function validateBaseUrl(string $raw): ?string
    {
        $trimmed = rtrim(trim($raw), '/');
        $parsed = $trimmed !== '' ? SafeUriParser::parse($trimmed) : null;
        $scheme = strtolower((string) ($parsed->scheme ?? ''));
        $isValidShape = $parsed !== null
            && $parsed->host !== null
            && $parsed->host !== ''
            && in_array($scheme, ['http', 'https'], true)
            && $parsed->user === null
            && $parsed->pass === null;
        if (!$isValidShape) {
            return null;
        }
        $hostPort = $parsed->port !== null ? ($parsed->host . ':' . $parsed->port) : $parsed->host;

        return $this->trustedDomains->isHostTrusted($hostPort) ? ($scheme . '://' . $hostPort) : null;
    }

    private function readShopDomainFromTopology(): string
    {
        $path = InstanceConfigPaths::rootDir() . '/storage/topology.php';
        if (!is_file($path) || !is_readable($path)) {
            return '';
        }
        $manifest = (static fn(string $p): mixed => require $p)($path);
        $shopDomain = is_array($manifest) ? ($manifest['domains']['shop'] ?? '') : '';

        return is_string($shopDomain) ? trim($shopDomain) : '';
    }
}
