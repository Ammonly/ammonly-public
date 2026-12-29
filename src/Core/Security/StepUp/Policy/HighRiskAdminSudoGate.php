<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use Closure;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Declarative Profile-Driven MFA Step-Up Gate.
 *
 * Evaluates per-module (`mfa_create`, `mfa_edit`, `mfa_delete`) and per-action (`require_mfa`)
 * flags configured in the actor's Permission Profile (`/system/profiles`) without hardcoded URL lists,
 * gated globally by `security.enable_operation_mfa_step_up` in `/settings/parameters`.
 */
final readonly class HighRiskAdminSudoGate
{
    public const int MFA_STEP_UP_WINDOW_SECONDS = 300;
    public const string SETTING_ENABLE_OPERATION_STEP_UP = 'security.enable_operation_mfa_step_up';

    public static function isOperationStepUpEnabled(?PDO $pdo = null, ?string $prefix = null): bool
    {
        return RuntimeSettingResolver::getBool(self::SETTING_ENABLE_OPERATION_STEP_UP, $pdo, $prefix, true);
    }

    /**
     * Returns false when operational step-up is disabled or no declarative profile MFA policy is provided.
     */
    public static function requiresSudo(
        string $normalizedPath,
        string $method,
        ?ProfileMfaPermissionRepositoryInterface $mfaRepo = null,
        ?int $profileId = null,
    ): bool {
        if ($mfaRepo === null || $profileId === null || $profileId <= 0 || !self::isOperationStepUpEnabled()) {
            return false;
        }

        return self::isProfileMfaRequired($mfaRepo, $profileId, $normalizedPath, $method);
    }

    /**
     * @param Closure(): ResponseInterface $next
     */
    public static function guardIfRequired(
        ?SudoModeMiddleware $sudoMiddleware,
        string $normalizedPath,
        ServerRequestInterface $request,
        Closure $next,
        ?ProfileMfaPermissionRepositoryInterface $mfaRepo = null,
    ): ResponseInterface {
        if (!self::shouldEvaluateStepUp($sudoMiddleware, $mfaRepo, $normalizedPath, $request)) {
            return $next();
        }

        $decision = self::evaluateActorMfaState($sudoMiddleware, $request);

        return $decision ?? $next();
    }

    private static function shouldEvaluateStepUp(
        ?SudoModeMiddleware $sudoMiddleware,
        ?ProfileMfaPermissionRepositoryInterface $mfaRepo,
        string $normalizedPath,
        ServerRequestInterface $request,
    ): bool {
        if (
            $sudoMiddleware === null
            || $mfaRepo === null
            || $request->getAttribute('auth_type') !== 'session'
            || !self::isOperationStepUpEnabled()
        ) {
            return false;
        }
        $ctx = $request->getAttribute('permission_context');
        $profileId = $ctx instanceof PermissionContext ? $ctx->actorProfileId : null;

        return $profileId !== null
            && $profileId > 0
            && self::isProfileMfaRequired($mfaRepo, $profileId, $normalizedPath, $request->getMethod(), $request);
    }

    private static function evaluateActorMfaState(
        SudoModeMiddleware $sudoMiddleware,
        ServerRequestInterface $request,
    ): ?ResponseInterface {
        $session = $sudoMiddleware->resolveRequestSession($request);
        $userId = $sudoMiddleware->resolveRequestUserId($request);
        if ($session === null || $userId === null) {
            return $sudoMiddleware->buildMfaDecisionResponse($request, false);
        }

        $reAuth = $sudoMiddleware->getReAuthService();
        $enrolled = $reAuth->hasActiveMfaForUser($userId);
        $isFresh = $enrolled && $reAuth->hasFreshMfa($session, self::MFA_STEP_UP_WINDOW_SECONDS);

        return $isFresh ? null : $sudoMiddleware->buildMfaDecisionResponse($request, $enrolled);
    }

    private static function isProfileMfaRequired(
        ProfileMfaPermissionRepositoryInterface $mfaRepo,
        int $profileId,
        string $normalizedPath,
        string $method,
        ?ServerRequestInterface $request = null,
    ): bool {
        $upper = strtoupper($method);
        if (in_array($upper, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }

        $target = self::resolveRouteOperationTarget($normalizedPath, $upper, $request);
        if ($target === null) {
            return false;
        }

        return $target['kind'] === 'action'
            ? $mfaRepo->requiresMfaForAction($profileId, $target['action'], $target['module'])
            : $mfaRepo->requiresMfaForModuleOperation($profileId, $target['module'], $target['op']);
    }

    /**
     * @return array{kind: 'crud', module: string, op: string}
     *     |array{kind: 'action', module: ?string, action: string}
     *     |null
     */
    public static function resolveRouteOperationTarget(
        string $path,
        string $method,
        ?ServerRequestInterface $request = null,
    ): ?array {
        return StateChangingRouteStepUpClassifier::resolveOperationTarget($path, $method, $request);
    }
}
