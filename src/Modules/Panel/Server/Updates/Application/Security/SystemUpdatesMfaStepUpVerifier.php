<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Security\StepUp\Policy\HighRiskAdminSudoGate;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Application security verifier enforcing Panel tier scope, S2S control-plane verification, and Profile MFA step-up.
 *
 * @package App\Modules\Panel\Server\Updates\Application\Security
 */
final readonly class SystemUpdatesMfaStepUpVerifier
{
    public function __construct(
        private ?ProfileMfaPermissionRepositoryInterface $profileMfaRepo = null,
        private ?SudoModeMiddleware $sudoMiddleware = null,
    ) {
    }

    /**
     * Adapts an existing verifier instance or `ProfileMfaPermissionRepositoryInterface` source.
     */
    public static function fromSource(?object $mfaSource = null, ?SudoModeMiddleware $sudoMiddleware = null): self
    {
        if ($mfaSource instanceof self) {
            return $sudoMiddleware !== null ? new self($mfaSource->profileMfaRepo, $sudoMiddleware) : $mfaSource;
        }
        $repo = $mfaSource instanceof ProfileMfaPermissionRepositoryInterface ? $mfaSource : null;

        return new self($repo, $sudoMiddleware);
    }

    public function isVerifiedPanelControlPlaneCall(ServerRequestInterface $request): bool
    {
        $issuer = $request->getAttribute('issuer_tier');
        $appTier = $request->getAttribute('app_tier');

        return $issuer instanceof AppTier
            && $issuer->isControlPlane()
            && $request->getAttribute('tier_signature_verified') === true
            && $appTier instanceof AppTier
            && !$appTier->isControlPlane();
    }

    /**
     * Verifies authenticated Panel actor identity and API key scope allowlist, returning `[status, message]` on denial.
     *
     * @return array{0: int, 1: string}|null
     */
    public function detectActorOrScopeDenial(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        bool $mutation,
    ): ?array {
        if (!$ctx->isAuthenticated() || $ctx->actorUserId <= 0) {
            return [401, 'Authentication required.'];
        }
        if ($ctx->actorTierId !== AppTier::panel()->tierId()) {
            return [403, 'Access denied: Panel tier required.'];
        }
        $scopes = $request->getAttribute('api_key_scopes');
        $allowed = $mutation
            ? ['*', 'system:write', 'system_updates:write']
            : ['*', 'system:read', 'system:write', 'system_updates:read', 'system_updates:write'];

        return (is_array($scopes) && array_intersect($allowed, $scopes) === [])
            ? [403, 'Insufficient API key scopes.']
            : null;
    }

    public function resolveRequestedTier(?string $explicit, ServerRequestInterface $request): AppTier
    {
        $attrTier = $request->getAttribute('app_tier');
        $runtimeTier = $attrTier instanceof AppTier ? $attrTier : (new TierPrefixResolver())->resolveTier();
        if (!$runtimeTier->isControlPlane()) {
            return $runtimeTier;
        }
        $expTier = ($explicit !== null && trim($explicit) !== '')
            ? AppTier::tryFromProfile(strtolower(trim($explicit)))
            : null;
        $q = SystemLevelResolver::extractRequestTier($request);
        $qTier = is_string($q) && trim($q) !== '' ? AppTier::tryFromProfile(strtolower(trim($q))) : null;

        return $expTier ?? $qTier ?? $runtimeTier;
    }

    /**
     * Evaluates declarative Profile MFA step-up policy (`300s` fresh MFA window; fail-close when unenrolled).
     */
    public function verifyStepUp(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        string $moduleName = 'system_updates',
        string $actionName = 'apply_update',
    ): ?ResponseInterface {
        $profileId = $ctx->actorProfileId;
        $needsCheck = HighRiskAdminSudoGate::isOperationStepUpEnabled()
            && $this->profileMfaRepo !== null
            && $this->sudoMiddleware !== null
            && $profileId !== null && $profileId > 0
            && $request->getAttribute('auth_type') === 'session'
            && ($this->profileMfaRepo->requiresMfaForAction($profileId, $actionName, $moduleName)
                || $this->profileMfaRepo->requiresMfaForModuleOperation($profileId, $moduleName, 'edit'));
        if (!$needsCheck || $this->sudoMiddleware === null) {
            return null;
        }

        $session = $this->sudoMiddleware->resolveRequestSession($request);
        $userId = $this->sudoMiddleware->resolveRequestUserId($request);
        if ($session === null || $userId === null) {
            return $this->sudoMiddleware->buildMfaDecisionResponse($request, false);
        }

        $reAuth = $this->sudoMiddleware->getReAuthService();
        $enrolled = $reAuth instanceof ReAuthenticationService && $reAuth->hasActiveMfaForUser($userId);
        $fresh = $enrolled && $reAuth->hasFreshMfa($session, HighRiskAdminSudoGate::MFA_STEP_UP_WINDOW_SECONDS);

        return !$reAuth instanceof ReAuthenticationService || $fresh
            ? null
            : $this->sudoMiddleware->buildMfaDecisionResponse($request, $enrolled);
    }
}
