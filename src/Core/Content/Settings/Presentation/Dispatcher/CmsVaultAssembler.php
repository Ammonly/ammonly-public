<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Application\Service\OnDemandLeaseContextFactory;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Core\Sync\Vault\Application\Service\PostSyncEvictionService;
use App\Core\Sync\Vault\Application\Service\TierSharedGrantAccessService;
use App\Core\Sync\Vault\Presentation\Interceptor\OnDemandTierRouteInterceptor;
use App\Core\Sync\Vault\Presentation\Web\TierSharedGrantWebController;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Portal\Account\Application\Service\CmsCustomerSessionManager;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;
use Yiisoft\Session\SessionInterface;

/**
 * Composition Assembler wiring On-Demand Vault session lifecycle callbacks (`login` hydration
 * pre-request + synchronous `logout` eviction) and centralized `OnDemandTierRouteInterceptor`.
 */
final readonly class CmsVaultAssembler
{
    public static function createSessionManager(PDO $pdo): CmsCustomerSessionManager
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
            $tier = ActiveTierContext::tier();
            if ($residencyPolicy->isOnDemandTier($tier, $pdo)) {
                $leaseFactory->resolveOrIssueSessionLease($tier, $session, $customerId);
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
            $evictionService->evictLeasesForSessionOrActor(ActiveTierContext::tier(), $customerId, $sessionHash);
        };

        return new CmsCustomerSessionManager(
            CmsCustomerAuthSecurityAssembler::createAuditService($pdo),
            null,
            $onLogin,
            $onLogout
        );
    }

    public static function createInterceptor(
        PDO $pdo,
        BootstrapRouteDispatcher $d,
        Environment $twig,
        CmsCustomerSessionManager $sessionManager,
        ?PowChallengeService $powService = null,
    ): OnDemandTierRouteInterceptor {
        $residencyPolicy = new TierResidencyPolicy($pdo);
        $leaseFactory = new OnDemandLeaseContextFactory($pdo);
        $vaultReadService = new OnDemandVaultReadService($pdo, $residencyPolicy, $leaseFactory);
        $grantAccessService = new TierSharedGrantAccessService(
            $pdo,
            null,
            $leaseFactory,
            $vaultReadService,
            new PostSyncEvictionService($pdo, $residencyPolicy)
        );
        $sharedGrantWeb = new TierSharedGrantWebController(
            $grantAccessService,
            $twig,
            $d->psr17Factory,
            $d->session,
            new RequestValidationService(),
            $powService,
            $powService !== null
        );

        return new OnDemandTierRouteInterceptor(
            $vaultReadService,
            $sharedGrantWeb,
            $twig,
            $d->psr17Factory,
            $d->session,
            $d->csrfMiddleware,
            null,
            static fn(SessionInterface $sess, ServerRequestInterface $req) => $sessionManager->logout($sess, $req)
        );
    }
}
