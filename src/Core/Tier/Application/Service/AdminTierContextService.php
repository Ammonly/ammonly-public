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

    /** @var array{key: string, type: string, params: array<string, mixed>}|null */
    private ?array $inMemoryToast = null;

    /**
     * AdminTierContextService constructor.
     *
     * @param SessionInterface|null $session Session service.
     * @param TierPrefixResolverInterface|null $prefixResolver Table prefix resolver.
     */
    public function __construct(
        private readonly ?SessionInterface $session = null,
        private readonly ?TierPrefixResolverInterface $prefixResolver = null,
        private readonly ?TierTopologyService $topologyService = null,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getActiveTier(?ServerRequestInterface $request = null): AppTier
    {
        $sessionCandidate = $this->resolveFromSession();
        if ($sessionCandidate !== null) {
            $this->cachedTier = $sessionCandidate;
            $this->syncPrefixResolver($sessionCandidate);

            return $sessionCandidate;
        }

        $headerCandidate = $request !== null ? $this->resolveFromHeader($request) : null;
        if ($headerCandidate !== null) {
            $this->syncPrefixResolver($headerCandidate);

            return $headerCandidate;
        }

        return $this->cachedTier ?? $this->resolveAndCacheDefaultTier();
    }

    /**
     * Detects whether a browser tab's `X-Admin-Tier` header conflicts with the active session tier.
     */
    public function hasConflictingTabHeader(ServerRequestInterface $request): bool
    {
        $sessionTier = $this->resolveFromSession();
        $headerTier = $this->resolveFromHeader($request);

        return $sessionTier !== null && $headerTier !== null && $sessionTier !== $headerTier;
    }

    private function resolveAndCacheDefaultTier(): AppTier
    {
        $sessionCandidate = $this->resolveFromSession();
        $tier = $sessionCandidate ?? AppTier::from('panel');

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
        if ($this->topologyService === null) {
            return AppTier::cases();
        }
        $activeTiers = [];
        foreach ($this->topologyService->listTiers() as $dto) {
            $tier = AppTier::tryFromProfile($dto->code) ?? AppTier::tryFromTierId($dto->tierId);
            if ($tier !== null) {
                $activeTiers[$tier->value] = $tier;
            }
        }

        return $activeTiers !== [] ? array_values($activeTiers) : AppTier::cases();
    }

    /**
     * {@inheritdoc}
     */
    public function buildTierUrl(AppTier $targetTier, ?string $currentUri = null): string
    {
        $uri = $currentUri ?? (string) ($_SERVER['REQUEST_URI'] ?? '');
        $parsed = \App\Shared\Http\SafeUriParser::parse($uri);
        $path = ($parsed->path ?? '') !== '' ? (string) $parsed->path : '/dashboard';
        $queryStr = $parsed->query ?? '';

        parse_str($queryStr, $params);
        unset($params['tier'], $params['level'], $params['tier_id'], $params['force_refresh'], $params['refresh']);

        if ($params === []) {
            return $path;
        }

        return $path . '?' . http_build_query($params);
    }

    /**
     * {@inheritdoc}
     */
    public function queueTierToast(string $messageKey, string $type = 'info', array $params = []): void
    {
        $payload = [
            'key'    => trim($messageKey),
            'type'   => in_array($type, ['info', 'success', 'warning', 'danger'], true) ? $type : 'info',
            'params' => $params,
        ];
        $this->inMemoryToast = $payload;
        if ($this->session !== null && $this->session->isActive()) {
            $this->session->set(self::TOAST_SESSION_KEY, $payload);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function consumePendingTierToast(): ?array
    {
        $toast = $this->inMemoryToast;
        $this->inMemoryToast = null;
        if ($this->session === null || !$this->session->isActive()) {
            return $toast;
        }

        $raw = $this->session->get(self::TOAST_SESSION_KEY);
        if ($raw === null) {
            return $toast;
        }

        $this->session->remove(self::TOAST_SESSION_KEY);

        return $this->normalizeToastPayload($raw) ?? $toast;
    }

    /**
     * @return array{key: string, type: string, params: array<string, mixed>}|null
     */
    private function normalizeToastPayload(mixed $raw): ?array
    {
        if (!is_array($raw) || !isset($raw['key']) || !is_string($raw['key'])) {
            return null;
        }

        return [
            'key'    => $raw['key'],
            'type'   => isset($raw['type']) && is_string($raw['type']) ? $raw['type'] : 'info',
            'params' => isset($raw['params']) && is_array($raw['params']) ? $raw['params'] : [],
        ];
    }

    private function resolveFromHeader(ServerRequestInterface $request): ?AppTier
    {
        $header = trim($request->getHeaderLine('X-Admin-Tier'));

        return $header !== '' ? AppTier::tryFromProfile(strtolower($header)) : null;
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
