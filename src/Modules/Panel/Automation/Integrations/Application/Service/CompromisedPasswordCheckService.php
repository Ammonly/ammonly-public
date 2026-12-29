<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\CompromisedPasswordProviderInterface;
use App\Modules\Panel\Automation\Integrations\Domain\Repository\SecurityIntegrationLookupRepositoryInterface;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Provider\HaveIBeenPwnedProvider;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Repository\SqlSecurityIntegrationLookupRepository;
use Exception;
use PDO;
use Yiisoft\Cache\CacheInterface;

/**
 * Application service for compromised password verification via registered security integrations.
 *
 * Checks database integration status via repository contract and delegates to the configured provider with caching.
 */
final class CompromisedPasswordCheckService
{
    private const string CACHE_PREFIX = 'integ_pwd_comp_';
    private const int CACHE_TTL_SECONDS = 3600;

    private readonly ?SecurityIntegrationLookupRepositoryInterface $lookupRepository;
    private readonly CompromisedPasswordProviderInterface $provider;

    public function __construct(
        PDO|SecurityIntegrationLookupRepositoryInterface|null $pdo = null,
        ?CompromisedPasswordProviderInterface $provider = null,
        private readonly ?CacheInterface $cache = null,
    ) {
        $this->lookupRepository = $pdo instanceof PDO
            ? new SqlSecurityIntegrationLookupRepository($pdo)
            : $pdo;
        $this->provider = $provider ?? new HaveIBeenPwnedProvider();
    }

    /**
     * Checks if the given password is known to be compromised in accordance with the active integration.
     *
     * @param string $password Candidate plain text password.
     * @return bool True if compromised, false if safe or service disabled.
     */
    public function isCompromised(string $password): bool
    {
        $normalized = trim($password);
        if ($normalized === '') {
            return false;
        }

        $integration = $this->loadIntegrationRecord();
        $fallback = $this->resolveInactiveOrFallbackResult($integration, $normalized);
        if ($fallback !== null) {
            return $fallback;
        }

        return $this->resolveAndCacheResult((array) $integration, $normalized);
    }

    /**
     * Retrieves the integration record for the active provider driver.
     *
     * @return array{status: string, api_url: ?string, config: array<string, mixed>}|null
     */
    public function loadIntegrationRecord(): ?array
    {
        if ($this->lookupRepository === null) {
            return null;
        }

        return $this->lookupRepository->findActiveDriverConfig($this->provider->getDriver());
    }

    /**
     * @param array<string, mixed>|null $integration
     */
    private function resolveInactiveOrFallbackResult(?array $integration, string $normalized): ?bool
    {
        if ($integration === null) {
            return $this->provider->isCompromised($normalized);
        }

        $isInactive = ($integration['status'] ?? 'inactive') !== 'active';
        $hasEmptyUrl = trim((string) ($integration['api_url'] ?? '')) === '';
        if ($isInactive || $hasEmptyUrl) {
            $offlineFallback = (bool) ($integration['config']['offline_fallback'] ?? false);

            return $offlineFallback
                ? $this->provider->isCompromised($normalized, null, ['offline_fallback' => true])
                : false;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $integration
     */
    private function resolveAndCacheResult(array $integration, string $normalized): bool
    {
        $cacheKey = self::CACHE_PREFIX . hash('sha256', $normalized);
        $cached = $this->getCache($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $apiUrl = isset($integration['api_url']) && is_string($integration['api_url'])
            ? $integration['api_url']
            : null;
        $config = isset($integration['config']) && is_array($integration['config'])
            ? $integration['config']
            : [];

        $isCompromised = $this->provider->isCompromised(
            password: $normalized,
            apiUrl: $apiUrl,
            config: $config
        );

        $this->setCache($cacheKey, $isCompromised);

        return $isCompromised;
    }

    private function getCache(string $key): ?bool
    {
        if ($this->cache === null) {
            return null;
        }

        try {
            $cached = $this->cache->psr()->get($key);

            return is_bool($cached) ? $cached : null;
        } catch (Exception $e) {
            error_log('[CompromisedPasswordCheckService] Cache get failed: ' . $e->getMessage());

            return null;
        }
    }

    private function setCache(string $key, bool $value): void
    {
        if ($this->cache === null) {
            return;
        }

        try {
            $this->cache->psr()->set($key, $value, self::CACHE_TTL_SECONDS);
        } catch (Exception $e) {
            error_log('[CompromisedPasswordCheckService] Cache set failed: ' . $e->getMessage());
        }
    }
}
