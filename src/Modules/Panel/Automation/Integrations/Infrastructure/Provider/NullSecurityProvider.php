<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\IntegrationProviderInterface;
use App\Modules\Panel\Automation\Integrations\Domain\Contract\SecurityCheckResult;

/**
 * Neutral fallback security provider when external integration is unconfigured.
 *
 * Delegates to the off-repository sandbox provider when the extension is loaded.
 */
final class NullSecurityProvider implements IntegrationProviderInterface
{
    private const string SUMMARY_UNCONFIGURED = 'Security provider unconfigured';
    private const string PROVIDER_NAME = 'NullSecurityProvider';

    private readonly ?IntegrationProviderInterface $delegate;

    public function __construct(?IntegrationProviderInterface $delegate = null)
    {
        if ($delegate !== null) {
            $this->delegate = $delegate;
            return;
        }
        $instance = \App\Core\Installer\Service\WorkspaceExtensionBridge::getSecurityFallbackProvider();
        $this->delegate = $instance instanceof IntegrationProviderInterface ? $instance : null;
    }

    public function getDriver(): string
    {
        return $this->delegate?->getDriver() ?? 'null_security';
    }

    public function checkIp(string $ip, ?string $apiKey, array $config = []): SecurityCheckResult
    {
        if ($this->delegate !== null) {
            return $this->delegate->checkIp($ip, $apiKey, $config);
        }

        return new SecurityCheckResult(
            type: 'ip',
            target: $ip,
            isSafe: true,
            status: 'safe',
            summary: self::SUMMARY_UNCONFIGURED,
            provider: self::PROVIDER_NAME
        );
    }

    public function checkDomain(string $domain, ?string $apiKey, array $config = []): SecurityCheckResult
    {
        if ($this->delegate !== null) {
            return $this->delegate->checkDomain($domain, $apiKey, $config);
        }

        return new SecurityCheckResult(
            type: 'domain',
            target: strtolower(trim($domain)),
            isSafe: true,
            status: 'safe',
            summary: self::SUMMARY_UNCONFIGURED,
            provider: self::PROVIDER_NAME
        );
    }

    public function checkUrl(string $url, ?string $apiKey, array $config = []): SecurityCheckResult
    {
        if ($this->delegate !== null) {
            return $this->delegate->checkUrl($url, $apiKey, $config);
        }

        return new SecurityCheckResult(
            type: 'url',
            target: $url,
            isSafe: true,
            status: 'safe',
            summary: self::SUMMARY_UNCONFIGURED,
            provider: self::PROVIDER_NAME
        );
    }
}
