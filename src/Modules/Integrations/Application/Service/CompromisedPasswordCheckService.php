<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Integrations\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Integrations\Domain\Contract\CompromisedPasswordProviderInterface;
use App\Modules\Integrations\Infrastructure\Provider\HaveIBeenPwnedProvider;
use PDO;
use Exception;
use Yiisoft\Cache\CacheInterface;

/**
 * Application service for compromised password verification via registered security integrations.
 *
 * Checks database integration status and delegates to the configured provider with caching resilience.
 */
final class CompromisedPasswordCheckService
{
    private const string CACHE_PREFIX = 'integ_pwd_comp_';
    private const int CACHE_TTL_SECONDS = 3600;

    private readonly CompromisedPasswordProviderInterface $provider;

    public function __construct(
        private readonly ?PDO $pdo = null,
        ?CompromisedPasswordProviderInterface $provider = null,
        private readonly ?CacheInterface $cache = null
    ) {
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

        $isCompromised = $this->provider->isCompromised(
            password: $normalized,
            apiUrl: $integration['api_url'] ?? null,
            config: $integration['config'] ?? []
        );

        $this->setCache($cacheKey, $isCompromised);

        return $isCompromised;
    }

    /**
     * Retrieves the integration record for HaveIBeenPwned from the database.
     *
     * @return array{status: string, api_url: ?string, config: array<string, mixed>}|null
     */
    public function loadIntegrationRecord(): ?array
    {
        if ($this->pdo === null) {
            return null;
        }

        try {
            $tbl = $this->resolveIntegrationsTable();
            $stmt = $this->pdo->prepare(
                'SELECT status, api_url, config_parameters ' .
                "FROM `{$tbl}` " .
                'WHERE driver = :driver AND special_access = 1 ' .
                'LIMIT 1'
            );
            $stmt->execute([':driver' => $this->provider->getDriver()]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row) {
                return [
                    'status'  => (string) ($row['status'] ?? 'inactive'),
                    'api_url' => !empty($row['api_url']) ? (string) $row['api_url'] : null,
                    'config'  => $this->parseConfigParameters($row['config_parameters'] ?? null),
                ];
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    /**
     * Resolves active integrations table from the Panel tier.
     */
    private function resolveIntegrationsTable(): string
    {
        return AppTier::from('panel')->moduleTable('integrations');
    }

    /**
     * @return array<string, mixed>
     */
    private function parseConfigParameters(mixed $raw): array
    {
        if (!empty($raw) && is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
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
            error_log($e->getMessage());
        }
    }
}
