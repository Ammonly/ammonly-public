<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Application\Service\OnDemandLeaseContextFactory;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Core\Sync\Vault\Application\Service\PostSyncEvictionService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Settings\Application\Service\CmsSharedGrantAccessService;
use App\Modules\Cms\Start\Settings\Presentation\Web\CmsSharedGrantWebController;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use PDO;
use Twig\Environment;
use Yiisoft\Session\SessionInterface;

/**
 * Composition Assembler wiring On-Demand Vault session lifecycle callbacks (`login` hydration
 * pre-request + synchronous `logout` eviction) and `OnDemandCmsRouteInterceptor`.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Dispatcher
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
            if ($residencyPolicy->isOnDemandTier(CmsTierContext::tier(), $pdo)) {
                $leaseFactory->resolveOrIssueSessionLease(CmsTierContext::tier(), $session, $customerId);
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
            $evictionService->evictLeasesForSessionOrActor(CmsTierContext::tier(), $customerId, $sessionHash);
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
    ): OnDemandCmsRouteInterceptor {
        $residencyPolicy = new TierResidencyPolicy($pdo);
        $leaseFactory = new OnDemandLeaseContextFactory($pdo);
        $vaultReadService = new OnDemandVaultReadService($pdo, $residencyPolicy, $leaseFactory);
        $grantAccessService = new CmsSharedGrantAccessService(
            $pdo,
            null,
            $leaseFactory,
            $vaultReadService,
            new PostSyncEvictionService($pdo, $residencyPolicy)
        );
        $sharedGrantWeb = new CmsSharedGrantWebController(
            $grantAccessService,
            $twig,
            $d->psr17Factory,
            $d->session,
            new RequestValidationService(),
            $powService,
            $powService !== null
        );

        return new OnDemandCmsRouteInterceptor(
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
