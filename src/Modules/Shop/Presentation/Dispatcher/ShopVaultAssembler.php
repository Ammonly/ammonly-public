<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Application\Service\OnDemandLeaseContextFactory;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Core\Sync\Vault\Application\Service\PostSyncEvictionService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Vault\Application\Service\ShopSharedGrantAccessService;
use App\Modules\Shop\Vault\Presentation\Web\ShopSharedGrantWebController;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use PDO;
use Twig\Environment;
use Yiisoft\Session\SessionInterface;

/**
 * Composition Assembler wiring On-Demand Vault session lifecycle callbacks (`login` hydration
 * pre-request + synchronous `logout` eviction) and `OnDemandStorefrontRouteInterceptor`.
 *
 * @package App\Modules\Shop\Presentation\Dispatcher
 */
final readonly class ShopVaultAssembler
{
    public static function createSessionManager(PDO $pdo): ShopCustomerSessionManager
    {
        $residencyPolicy = new TierResidencyPolicy($pdo);
        $leaseFactory = new OnDemandLeaseContextFactory($pdo);
        $evictionService = new PostSyncEvictionService($pdo, $residencyPolicy);

        $onLogin = static function (
            SessionInterface $session,
            int $customerId,
            ?int $authLogId,
        ) use ($pdo, $residencyPolicy, $leaseFactory): void {
            unset($authLogId);
            if ($residencyPolicy->isOnDemandTier(AppTier::shop(), $pdo)) {
                $leaseFactory->resolveOrIssueSessionLease(AppTier::shop(), $session, $customerId);
            }
        };

        $onLogout = static function (
            ?int $customerId,
            string $rawSessionId,
            ?int $authLogId,
        ) use ($evictionService): void {
            $sessionHash = null;
            if ($customerId !== null && $customerId > 0) {
                $sessionHash = OnDemandLeaseContextFactory::computeSessionHash($rawSessionId, $customerId, $authLogId);
            } elseif ($rawSessionId !== '') {
                $sessionHash = hash('sha256', $rawSessionId);
            }
            $evictionService->evictLeasesForSessionOrActor(AppTier::shop(), $customerId, $sessionHash);
        };

        return new ShopCustomerSessionManager(
            ShopCustomerAuthSecurityAssembler::createAuditService($pdo),
            null,
            $onLogin,
            $onLogout
        );
    }

    public static function createInterceptor(
        PDO $pdo,
        BootstrapRouteDispatcher $d,
        Environment $twig,
        ShopCustomerSessionManager $sessionManager,
        ?PowChallengeService $powService = null,
    ): OnDemandStorefrontRouteInterceptor {
        $residencyPolicy = new TierResidencyPolicy($pdo);
        $leaseFactory = new OnDemandLeaseContextFactory($pdo);
        $vaultReadService = new OnDemandVaultReadService($pdo, $residencyPolicy, $leaseFactory);
        $grantAccessService = new ShopSharedGrantAccessService(
            $pdo,
            null,
            $leaseFactory,
            $vaultReadService,
            new PostSyncEvictionService($pdo, $residencyPolicy)
        );
        $sharedGrantWeb = new ShopSharedGrantWebController(
            $grantAccessService,
            $twig,
            $d->psr17Factory,
            $d->session,
            new RequestValidationService(),
            $powService,
            $powService !== null
        );

        return new OnDemandStorefrontRouteInterceptor(
            $vaultReadService,
            $sharedGrantWeb,
            $sessionManager,
            $twig,
            $d->psr17Factory,
            $d->session,
            $d->csrfMiddleware
        );
    }
}
