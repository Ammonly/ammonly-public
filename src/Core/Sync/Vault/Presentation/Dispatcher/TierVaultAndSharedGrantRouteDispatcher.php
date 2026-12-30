<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Bootstrap\Dispatcher\ActiveTierRequestResolver;
use App\Core\Bootstrap\Dispatcher\ModuleRouteDispatcherInterface;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Application\Service\OnDemandLeaseContextFactory;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Core\Sync\Vault\Application\Service\PostSyncEvictionService;
use App\Core\Sync\Vault\Application\Service\TierSharedGrantAccessService;
use App\Core\Sync\Vault\Presentation\Interceptor\OnDemandTierRouteInterceptor;
use App\Core\Sync\Vault\Presentation\Web\TierSharedGrantWebController;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierCapability;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;

/**
 * Multi-tier route dispatcher activating stateless share links (`/{tier}/s/{envelope}`)
 * and HTMX hydration polling (`/{tier}/htmx/vault/hydration-status`) on ANY tier declaring
 * `shared_grants` or `residency_mode = 'on_demand'`, without requiring a storefront dispatcher.
 */
final readonly class TierVaultAndSharedGrantRouteDispatcher implements ModuleRouteDispatcherInterface
{
    public function __construct(
        private PDO $pdo,
        private Environment $twig,
        private BootstrapRouteDispatcher $bootstrapDispatcher,
    ) {
    }

    public static function fromRouteDispatcher(BootstrapRouteDispatcher $d): ?self
    {
        $pdo = $d->resolvePdo();
        if ($pdo === null || $d->twig === null) {
            return null;
        }

        return new self($pdo, $d->twig, $d);
    }

    public function canDispatch(string $path): bool
    {
        $clean = '/' . ltrim($path, '/');
        $pattern = '#^(?:/[A-Za-z0-9_-]+)?(?:/s/[A-Za-z0-9._-]+|(?:/htmx)?/vault/hydration-status)#';

        return preg_match($pattern, $clean) === 1;
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $tier = AppTier::tryFromRequestUri($path)
            ?? ActiveTierRequestResolver::resolve($request, $this->bootstrapDispatcher->appProfile);
        $residencyPolicy = new TierResidencyPolicy($this->pdo);
        $supportsVault = $tier->hasCapability(TierCapability::SharedGrants->value)
            || $residencyPolicy->isOnDemandTier($tier, $this->pdo);
        if (!$supportsVault) {
            return null;
        }

        $mount = '/' . $tier->folderName();
        $clean = '/' . ltrim($path, '/');
        $normPath = str_starts_with($clean, $mount . '/') ? substr($clean, strlen($mount)) : $clean;
        if (!str_starts_with($normPath, '/s/')
            && $normPath !== '/vault/hydration-status'
            && $normPath !== '/htmx/vault/hydration-status'
        ) {
            return null;
        }

        $leaseFactory = new OnDemandLeaseContextFactory($this->pdo);
        $vaultRead = new OnDemandVaultReadService($this->pdo, $residencyPolicy, $leaseFactory);
        $grantSvc = new TierSharedGrantAccessService(
            $this->pdo,
            null,
            $leaseFactory,
            $vaultRead,
            new PostSyncEvictionService($this->pdo, $residencyPolicy),
            null,
            $tier
        );
        $grantWeb = new TierSharedGrantWebController(
            $grantSvc,
            $this->twig,
            $this->bootstrapDispatcher->psr17Factory,
            $this->bootstrapDispatcher->session,
            new RequestValidationService()
        );
        $interceptor = new OnDemandTierRouteInterceptor(
            $vaultRead,
            $grantWeb,
            $this->twig,
            $this->bootstrapDispatcher->psr17Factory,
            $this->bootstrapDispatcher->session,
            $this->bootstrapDispatcher->csrfMiddleware,
            $tier
        );

        return $interceptor->interceptWeb($normPath, strtoupper($request->getMethod()), $request);
    }
}
