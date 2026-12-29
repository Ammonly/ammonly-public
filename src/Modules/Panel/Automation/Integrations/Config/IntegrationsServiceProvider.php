<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Application\Service\CompromisedPasswordCheckService;
use App\Modules\Panel\Automation\Integrations\Application\Service\EmailSecurityScanner;
use App\Modules\Panel\Automation\Integrations\Domain\Repository\SecurityIntegrationLookupRepositoryInterface;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Provider\HaveIBeenPwnedProvider;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Provider\NullSecurityProvider;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Repository\SqlSecurityIntegrationLookupRepository;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use PDO;
use Psr\Container\ContainerInterface;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * IntegrationsModuleServiceProvider.
 *
 * Configures DI container definitions for Integrations, SSRF protection, and Security Scanner.
 *
 * @package App\Modules\Panel\Automation\Integrations\Config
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
            SqlSecurityIntegrationLookupRepository::class => static fn(
                PDO $pdo,
            ): SqlSecurityIntegrationLookupRepository => new SqlSecurityIntegrationLookupRepository($pdo),
            SecurityIntegrationLookupRepositoryInterface::class => static fn(
                SqlSecurityIntegrationLookupRepository $repo,
            ): SecurityIntegrationLookupRepositoryInterface => $repo,
            CompromisedPasswordCheckService::class => static fn(
                ContainerInterface $c,
            ): CompromisedPasswordCheckService => new CompromisedPasswordCheckService(
                self::resolveLookupRepository($c),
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

    private static function resolveLookupRepository(
        ContainerInterface $c,
    ): ?SecurityIntegrationLookupRepositoryInterface {
        if ($c->has(SecurityIntegrationLookupRepositoryInterface::class)) {
            $repo = $c->get(SecurityIntegrationLookupRepositoryInterface::class);
            if ($repo instanceof SecurityIntegrationLookupRepositoryInterface) {
                return $repo;
            }
        }
        if ($c->has(PDO::class)) {
            $pdo = $c->get(PDO::class);
            if ($pdo instanceof PDO) {
                return new SqlSecurityIntegrationLookupRepository($pdo);
            }
        }

        return null;
    }
}
