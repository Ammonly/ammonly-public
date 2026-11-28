<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface;
use App\Core\Tier\Application\Service\Contract\TierPrefixResolverInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Service managing active administrative tier context across requests and sessions.
 *
 * @package App\Core\Tier\Application\Service
 */
final class AdminTierContextService implements AdminTierContextServiceInterface
{
    private ?AppTier $cachedTier = null;

    /**
     * AdminTierContextService constructor.
     *
     * @param SessionInterface|null $session Session service.
     * @param TierPrefixResolverInterface|null $prefixResolver Table prefix resolver.
     */
    public function __construct(
        private readonly ?SessionInterface $session = null,
        private readonly ?TierPrefixResolverInterface $prefixResolver = null
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getActiveTier(?ServerRequestInterface $request = null): AppTier
    {
        if ($request !== null) {
            $candidate = $this->resolveFromRequest($request);
            if ($candidate !== null) {
                $this->setActiveTier($candidate);
                return $candidate;
            }
        }

        if ($this->cachedTier !== null) {
            return $this->cachedTier;
        }

        return $this->resolveAndCacheDefaultTier();
    }

    private function resolveAndCacheDefaultTier(): AppTier
    {
        $sessionCandidate = $this->resolveFromSession();
        $tier = $sessionCandidate ?? AppTier::Panel;

        $this->cachedTier = $tier;
        $this->syncPrefixResolver($tier);

        return $tier;
    }

    /**
     * {@inheritdoc}
     */
    public function setActiveTier(AppTier $tier): void
    {
        $this->cachedTier = $tier;
        if ($this->session !== null && $this->session->isActive()) {
            $this->session->set(self::SESSION_KEY, $tier->value);
        }
        $this->syncPrefixResolver($tier);
    }

    /**
     * {@inheritdoc}
     */
    public function getAllTiers(): array
    {
        return [
            AppTier::Panel,
            AppTier::Helpdesk,
            AppTier::Crm,
            AppTier::Shop,
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function buildTierUrl(AppTier $targetTier, ?string $currentUri = null): string
    {
        $uri = $currentUri ?? (string) ($_SERVER['REQUEST_URI'] ?? '');
        $parsed = \App\Shared\Http\SafeUriParser::parse($uri);
        $path = $parsed->path ?? '';
        $queryStr = $parsed->query ?? '';

        parse_str($queryStr, $params);
        $folder = $targetTier->folderName();
        $params['tier'] = $folder;
        if (isset($params['level'])) {
            $params['level'] = $folder;
        }
        unset($params['tier_id'], $params['force_refresh'], $params['refresh']);

        return $path . '?' . http_build_query($params);
    }

    private function resolveFromRequest(ServerRequestInterface $request): ?AppTier
    {
        $query = $request->getQueryParams();
        $raw = $query['tier'] ?? $query['tier_id'] ?? $query['level'] ?? null;

        if ($raw !== null && (is_string($raw) || is_int($raw)) && trim((string) $raw) !== '') {
            $clean = strtolower(trim((string) $raw));
            return match ($clean) {
                '1', 'panel', 'p', 'admin', 'platform' => AppTier::Panel,
                '2', 'helpdesk', 'h', 'tenant' => AppTier::Helpdesk,
                '3', 'crm', 'c', 'u', 'user' => AppTier::Crm,
                '4', 'shop', 's' => AppTier::Shop,
                default => AppTier::tryFromProfile($clean),
            };
        }

        $header = $request->getHeaderLine('X-Admin-Tier');
        if ($header !== '') {
            return AppTier::tryFromProfile($header);
        }

        return null;
    }

    private function resolveFromSession(): ?AppTier
    {
        if ($this->session === null || !$this->session->isActive()) {
            return null;
        }

        $val = $this->session->get(self::SESSION_KEY);
        if (is_string($val) && trim($val) !== '') {
            return AppTier::tryFromProfile($val);
        }

        return null;
    }

    private function syncPrefixResolver(AppTier $tier): void
    {
        if ($this->prefixResolver instanceof TierPrefixResolver) {
            $this->prefixResolver->setDefaultTier($tier);
        }
    }
}
