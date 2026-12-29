<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Repository\TierSearchPolicyRepositoryInterface;
use App\Core\Tier\Infrastructure\Repository\SqlTierSearchPolicyRepository;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Per-tier search engine indexing gate enforcing fail-closed `noindex` policies
 * across `panel`, `workspace`, and `cms` based on `<prefix>core_tiers.is_search_indexable`.
 *
 * @package App\Core\Tier\Application\Service
 */
final class TierSearchIndexingPolicy
{
    public const string NOINDEX_DIRECTIVE = 'noindex, nofollow, noarchive, nosnippet';
    public const string REQUEST_FRAME_ORIGINS_ATTR = 'cms_allowed_frame_origins';

    private readonly ?TierSearchPolicyRepositoryInterface $repository;
    private readonly ?PDO $fallbackPdo;

    /** @var array<string, bool> */
    private array $tierCache = [];

    /**
     * @param array<string, bool> $explicitOverrides Optional tier code => indexable overrides.
     */
    public function __construct(
        PDO|TierSearchPolicyRepositoryInterface|null $source = null,
        private readonly array $explicitOverrides = [],
    ) {
        $this->fallbackPdo = $source instanceof PDO ? $source : null;
        $this->repository = match (true) {
            $source instanceof TierSearchPolicyRepositoryInterface => $source,
            $source instanceof PDO => new SqlTierSearchPolicyRepository($source),
            default => null,
        };
    }

    public function clearCache(): void
    {
        $this->tierCache = [];
    }

    /**
     * Evaluates whether search engine indexing is enabled for the given tier.
     * Fails closed (`false`) when unconfigured, missing in DB, or `is_search_indexable = 0`.
     */
    public function isTierIndexable(AppTier $tier): bool
    {
        if (array_key_exists($tier->value, $this->explicitOverrides)) {
            return (bool) $this->explicitOverrides[$tier->value];
        }
        if (isset($this->tierCache[$tier->value])) {
            return $this->tierCache[$tier->value];
        }

        $result = $this->repository?->readTierSearchIndexingFlag($tier);

        return $this->tierCache[$tier->value] = ($result === true);
    }

    /**
     * Resolves the effective `AppTier` for an incoming HTTP request and checks its indexing policy.
     */
    public function isRequestIndexable(ServerRequestInterface $request): bool
    {
        return $this->isTierIndexable($this->resolveRequestTier($request));
    }

    /**
     * Returns the mandatory `X-Robots-Tag` header directive when indexing is disabled for the request's tier,
     * or `null` when the tier permits search engine indexing.
     */
    public function resolveForcedRobotsDirective(ServerRequestInterface $request): ?string
    {
        return $this->isRequestIndexable($request) ? null : self::NOINDEX_DIRECTIVE;
    }

    public function resolveRequestTier(ServerRequestInterface $request): AppTier
    {
        $fromAttr = $this->resolveAttributeTier($request);
        if ($fromAttr !== null) {
            return $fromAttr;
        }
        $path = '/' . ltrim($request->getUri()->getPath(), '/');
        $fromPath = $this->matchPathPrefixTier($path) ?? (
            defined('AMMONLY_APP_PROFILE')
                ? AppTier::tryFromProfile((string) constant('AMMONLY_APP_PROFILE'))
                : null
        );

        return $fromPath ?? (new TierPrefixResolver(pdo: $this->fallbackPdo))->resolveTier($path);
    }

    private function resolveAttributeTier(ServerRequestInterface $request): ?AppTier
    {
        $attrTier = $request->getAttribute('active_tier') ?? $request->getAttribute('scope_tier');
        if ($attrTier instanceof AppTier) {
            return $attrTier;
        }

        return is_string($attrTier) && trim($attrTier) !== ''
            ? AppTier::tryFromProfile(trim($attrTier))
            : null;
    }

    private function matchPathPrefixTier(string $path): ?AppTier
    {
        foreach (AppTier::cases() as $candidate) {
            $prefix = '/' . $candidate->folderName();
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return $candidate;
            }
        }

        return null;
    }
}
