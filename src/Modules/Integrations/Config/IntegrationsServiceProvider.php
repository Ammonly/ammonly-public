<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Integrations\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Integrations\Application\Service\CompromisedPasswordCheckService;
use App\Modules\Integrations\Application\Service\EmailSecurityScanner;
use App\Modules\Integrations\Infrastructure\Provider\HaveIBeenPwnedProvider;
use App\Modules\Integrations\Infrastructure\Provider\NullSecurityProvider;
use App\Modules\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use PDO;
use Psr\Container\ContainerInterface;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * IntegrationsModuleServiceProvider.
 *
 * Configures DI container definitions for Integrations, SSRF protection, and Security Scanner.
 *
 * @package App\Modules\Integrations\Config
 */
final class IntegrationsServiceProvider implements ServiceProviderInterface
{
    /**
     * @return array<string, mixed> Definitions mapping for PSR-11 container.
     */
    public function getDefinitions(): array
    {
        return [
            SsrfProtectionClient::class => static fn(): SsrfProtectionClient => new SsrfProtectionClient(),
            SsrfProtectionClientInterface::class => static fn(ContainerInterface $c): SsrfProtectionClientInterface => (
                $c->get(SsrfProtectionClient::class)
            ),
            NullSecurityProvider::class => static fn(): NullSecurityProvider => new NullSecurityProvider(),
            HaveIBeenPwnedProvider::class => static fn(ContainerInterface $c): HaveIBeenPwnedProvider => (
                new HaveIBeenPwnedProvider($c->get(SsrfProtectionClientInterface::class))
            ),
            CompromisedPasswordCheckService::class => static fn(
                ContainerInterface $c
            ): CompromisedPasswordCheckService => new CompromisedPasswordCheckService(
                $c->has(PDO::class) ? $c->get(PDO::class) : null,
                $c->get(HaveIBeenPwnedProvider::class),
                $c->has(CacheInterface::class) ? $c->get(CacheInterface::class) : null
            ),
            EmailSecurityScanner::class => static fn(ContainerInterface $c): EmailSecurityScanner => (
                new EmailSecurityScanner(
                    $c->has(PDO::class) ? $c->get(PDO::class) : null,
                    $c->has(CacheInterface::class) ? $c->get(CacheInterface::class) : null,
                    $c->get(SsrfProtectionClient::class)
                )
            ),
        ];
    }

    /**
     * @return array<string, mixed> Service extensions mapping.
     */
    public function getExtensions(): array
    {
        return [];
    }
}
