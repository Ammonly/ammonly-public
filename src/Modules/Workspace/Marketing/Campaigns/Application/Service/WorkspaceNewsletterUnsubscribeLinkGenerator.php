<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Campaigns\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Sync\Infrastructure\Repository\SqlNewsletterSharedConfigRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use PDO;
use UnexpectedValueException;

/**
 * Generates stateless HMAC-SHA256 signed CMS unsubscribe confirmation links (`365d` TTL)
 * and RFC 8058 One-Click `List-Unsubscribe` headers on Workspace and Panel tiers without cross-tier CMS imports.
 *
 * Strictly validates the target public CMS host against `TrustedDomainService` (zero hardcoded domains).
 *
 * @package App\Modules\Workspace\Marketing\Campaigns\Application\Service
 */
final readonly class WorkspaceNewsletterUnsubscribeLinkGenerator
{
    private const string DOMAIN_ONE_CLICK = 'ammonly-shop-newsletter-oneclick-v1';
    private const string DOMAIN_UNSUB_CONFIRM = 'ammonly-shop-newsletter-unsub-confirm-v1';
    private const string PURPOSE_ONE_CLICK = 'one_click';
    private const string PURPOSE_UNSUB_CONFIRM = 'unsub_confirm';

    private TrustedDomainService $trustedDomains;
    private AppTier $tier;

    public function __construct(
        private ?PDO $pdo = null,
        ?AppTier $tier = null,
        private ?object $tokenService = null,
        ?TrustedDomainService $trustedDomains = null,
        private ?string $explicitStorefrontBaseUrl = null,
    ) {
        $defaultTier = array_find(
            AppTier::cases(),
            static fn(AppTier $t): bool => !$t->isControlPlane() && $t->hasCapability('workspace')
        );
        $this->tier = $tier ?? (new TierPrefixResolver($defaultTier, $pdo))->resolveTier();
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
        $hasCustomConfirm = $this->tokenService !== null
            && method_exists($this->tokenService, 'createUnsubscribeConfirmToken');
        $confirmToken = $hasCustomConfirm
            ? (string) $this->tokenService->createUnsubscribeConfirmToken($email, $scope, $issuedAt)
            : $this->signClaims($email, $scope, $issuedAt, self::PURPOSE_UNSUB_CONFIRM, self::DOMAIN_UNSUB_CONFIRM);
        $hasCustomOneClick = $this->tokenService !== null
            && method_exists($this->tokenService, 'createOneClickToken');
        $oneClickToken = $hasCustomOneClick
            ? (string) $this->tokenService->createOneClickToken($email, $scope, $issuedAt)
            : $this->signClaims($email, $scope, $issuedAt, self::PURPOSE_ONE_CLICK, self::DOMAIN_ONE_CLICK);

        $confirmUrl = $baseUrl . '/cms/newsletter/unsubscribe/confirm?token=' . rawurlencode($confirmToken);
        $oneClickUrl = rtrim($baseUrl, '/')
            . '/cms/newsletter/one-click-unsubscribe?token=' . rawurlencode($oneClickToken);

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

        throw new UnexpectedValueException(
            'Newsletter CMS base URL (newsletter.storefront_base_url) is not configured or not trusted.'
        );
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
            if ($this->tier->isControlPlane()) {
                $panelUrl = $config->resolvePanelStorefrontBaseUrl();
                if ($panelUrl !== '') {
                    $candidates[] = $panelUrl;
                }
            }
        }
        $topoCms = $this->readCmsDomainFromTopology();
        if ($topoCms !== '') {
            $candidates[] = str_contains($topoCms, '://') ? $topoCms : ('https://' . $topoCms);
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

    private function readCmsDomainFromTopology(): string
    {
        $path = InstanceConfigPaths::rootDir() . '/storage/topology.php';
        if (!is_file($path) || !is_readable($path)) {
            return '';
        }
        $manifest = (static fn(string $p): mixed => require $p)($path);
        $cmsDomain = is_array($manifest)
            ? ($manifest['domains']['cms'] ?? '')
            : '';

        return is_string($cmsDomain) ? trim($cmsDomain) : '';
    }

    private function signClaims(
        string $email,
        string $scope,
        ?int $issuedAt,
        string $purpose,
        string $domainInfo,
    ): string {
        $explicitKey = null;
        if ($this->pdo !== null) {
            $shared = (new SqlNewsletterSharedConfigRepository($this->pdo))->readDecryptedSetting(
                $this->tier,
                SqlNewsletterSharedConfigRepository::SETTING_SIGNING_SECRET
            );
            $explicitKey = $shared !== '' ? $shared : null;
        }
        $signingKey = AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: $domainInfo,
            dedicatedEnvKeys: ['CMS_NEWSLETTER_SECRET', 'SHOP_NEWSLETTER_SECRET'],
            explicitKey: $explicitKey
        );
        $claims = [
            'e' => strtolower(trim($email)),
            's' => trim($scope) !== '' ? strtolower(trim($scope)) : '*',
            't' => $issuedAt ?? time(),
            'p' => $purpose,
        ];
        $payload = rtrim(strtr(base64_encode((string) json_encode($claims, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');

        return $payload . '.' . hash_hmac('sha256', $payload, $signingKey);
    }
}
