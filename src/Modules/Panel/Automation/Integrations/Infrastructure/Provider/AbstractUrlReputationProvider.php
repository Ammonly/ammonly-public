<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\IntegrationProviderInterface;
use App\Modules\Panel\Automation\Integrations\Domain\Contract\SecurityCheckResult;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;

/**
 * Base abstract class for URL and threat reputation security providers.
 *
 * Encapsulates mock fallback mode, IP/domain forwarding, and HTTP client dependencies.
 *
 * @package App\Modules\Panel\Automation\Integrations\Infrastructure\Provider
 */
abstract class AbstractUrlReputationProvider implements IntegrationProviderInterface
{
    /**
     * AbstractUrlReputationProvider constructor.
     *
     * @param SsrfProtectionClientInterface $httpClient   SSRF-protected HTTP client.
     * @param IntegrationProviderInterface  $mockProvider Fallback provider for unconfigured/sandbox environments.
     */
    public function __construct(
        protected readonly SsrfProtectionClientInterface $httpClient,
        protected readonly IntegrationProviderInterface $mockProvider = new NullSecurityProvider()
    ) {
    }

    /** {@inheritdoc} */
    public function checkIp(string $ip, ?string $apiKey, array $config = []): SecurityCheckResult
    {
        return $this->mockProvider->checkIp($ip, $apiKey, $config);
    }

    /** {@inheritdoc} */
    public function checkDomain(string $domain, ?string $apiKey, array $config = []): SecurityCheckResult
    {
        return $this->checkUrl('https://' . $domain, $apiKey, $config);
    }

    /** {@inheritdoc} */
    public function checkUrl(string $url, ?string $apiKey, array $config = []): SecurityCheckResult
    {
        if ($this->isMockMode($apiKey, $config)) {
            return $this->mockProvider->checkUrl($url, $apiKey, $config);
        }

        return $this->queryRemoteUrl($url, $apiKey, $config);
    }

    /**
     * Determines whether mock simulation mode should be used.
     *
     * @param string|null          $apiKey API key or token.
     * @param array<string, mixed> $config Provider configuration options.
     * @return bool True if mock mode is active.
     */
    protected function isMockMode(?string $apiKey, array $config): bool
    {
        $apiUrl = trim((string) ($config['api_url'] ?? ''));
        return !empty($config['mock_mode'])
            || empty($apiKey)
            || str_starts_with((string) $apiKey, 'demo_')
            || $apiUrl === '';
    }

    /**
     * Queries remote reputation endpoint for the given URL.
     *
     * @param string               $url    Target URL.
     * @param string|null          $apiKey Provider API token.
     * @param array<string, mixed> $config Provider configuration options.
     * @return SecurityCheckResult Check outcome.
     */
    abstract protected function queryRemoteUrl(string $url, ?string $apiKey, array $config): SecurityCheckResult;
}
