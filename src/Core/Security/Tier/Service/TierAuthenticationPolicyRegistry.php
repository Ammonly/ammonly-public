<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Security\TrustedDomainService;
use App\Core\Security\Tier\Contract\TierAuthenticationPolicyInterface;
use App\Core\Security\Tier\Policy\CapabilityDrivenTierAuthenticationPolicy;
use App\Core\Security\Tier\Policy\PanelAuthenticationPolicy;
use App\Core\Security\Tier\Policy\WorkloadTierAuthenticationPolicy;
use App\Core\Security\Tier\Policy\WorkspaceAuthenticationPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierCapability;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Registry holding tier-specific authentication policies.
 *
 * Resolves the active TierAuthenticationPolicyInterface dynamically based on
 * the incoming HTTP request context or specified AppTier.
 *
 * @package App\Core\Security\Tier\Service
 */
final class TierAuthenticationPolicyRegistry
{
    /** @var array<string, TierAuthenticationPolicyInterface> */
    private array $policies = [];

    /**
     * @param iterable<TierAuthenticationPolicyInterface> $policies Optional custom policy collection.
     * @param TierPrefixResolver|null $tierResolver Optional tier prefix resolver.
     * @param TrustedDomainService|null $trustedDomainService Optional host allowlist verifier.
     */
    public function __construct(
        iterable $policies = [],
        private readonly ?TierPrefixResolver $tierResolver = null,
        private readonly ?TrustedDomainService $trustedDomainService = null
    ) {
        foreach ($policies as $policy) {
            $this->register($policy);
        }

        // Initialize default policies dynamically from registered tiers and capabilities
        if (empty($this->policies)) {
            $this->register(new PanelAuthenticationPolicy());
            foreach (AppTier::cases() as $tier) {
                if (!$tier->isControlPlane()) {
                    $this->register($this->createDefaultWorkloadPolicy($tier));
                }
            }
        }
    }

    private function createDefaultWorkloadPolicy(AppTier $tier): TierAuthenticationPolicyInterface
    {
        if (TierCapability::hasAnyWebFeature($tier)) {
            return new CapabilityDrivenTierAuthenticationPolicy($tier);
        }

        return $tier->hasCapability('workspace')
            ? new WorkspaceAuthenticationPolicy()
            : new WorkloadTierAuthenticationPolicy($tier);
    }

    public function register(TierAuthenticationPolicyInterface $policy): void
    {
        $this->policies[$policy->tier()->value] = $policy;
    }

    public function get(AppTier $tier): TierAuthenticationPolicyInterface
    {
        if (isset($this->policies[$tier->value])) {
            return $this->policies[$tier->value];
        }
        if ($tier->isControlPlane()) {
            return new PanelAuthenticationPolicy();
        }

        return TierCapability::hasAnyWebFeature($tier)
            ? new CapabilityDrivenTierAuthenticationPolicy($tier)
            : new WorkloadTierAuthenticationPolicy($tier);
    }

    public function resolvePolicy(ServerRequestInterface $request): TierAuthenticationPolicyInterface
    {
        $attrTier = $this->resolveAttributeTier($request->getAttribute('tier'));
        if ($attrTier !== null) {
            return $this->get($attrTier);
        }

        $lookupPath = $this->buildLookupPath($request);
        $matchedTier = $this->resolveExplicitPathOrHostTier($lookupPath, $request->getUri()->getHost())
            ?? ($this->tierResolver ?? new TierPrefixResolver())->resolveTier($lookupPath);

        return $this->get($matchedTier);
    }

    private function resolveAttributeTier(mixed $tier): ?AppTier
    {
        if ($tier instanceof AppTier) {
            return $tier;
        }

        return (is_string($tier) && trim($tier) !== '')
            ? AppTier::tryFromProfile(trim($tier))
            : null;
    }

    private function buildLookupPath(ServerRequestInterface $request): string
    {
        $basePath = $request->getAttribute('base_path');
        $path = $request->getUri()->getPath();

        return (is_string($basePath) && $basePath !== '' && !str_starts_with($path, $basePath))
            ? rtrim($basePath, '/') . '/' . ltrim($path, '/')
            : $path;
    }

    private function resolveExplicitPathOrHostTier(string $lookupPath, string $host): ?AppTier
    {
        if (preg_match('#^/api/v1/([a-z][a-z0-9_-]{0,31})(?:/|$)#i', $lookupPath, $m) === 1) {
            $apiTier = AppTier::tryFrom(strtolower($m[1]));
            if ($apiTier !== null) {
                return $apiTier;
            }
        }
        $firstSegment = strtolower(explode('/', ltrim($lookupPath, '/'), 2)[0] ?? '');
        if ($firstSegment !== '') {
            $explicitPathTier = AppTier::tryFrom($firstSegment);
            if ($explicitPathTier !== null) {
                return $explicitPathTier;
            }
        }

        $isTrustedHost = $this->trustedDomainService === null || $this->trustedDomainService->isHostTrusted($host);

        return ($host !== '' && $isTrustedHost) ? AppTier::tryFromHost($host) : null;
    }
}
