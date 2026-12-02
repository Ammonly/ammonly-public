<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Modules\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Declarative Profile-Driven MFA Step-Up Gate.
 *
 * Evaluates per-module (`mfa_create`, `mfa_edit`, `mfa_delete`) and per-action (`require_mfa`)
 * flags configured in the actor's Permission Profile (`/system/profiles`) without hardcoded URL lists.
 * Enforces a strict 5-minute (`300s`) MFA-only freshness window and blocks unenrolled accounts.
 */
final readonly class HighRiskAdminSudoGate
{
    public const int MFA_STEP_UP_WINDOW_SECONDS = 300;

    /** @var array<string, string> */
    private const array DEDICATED_PREFIX_MODULES = [
        '/api/v1/access'                => 'system_access',
        '/api/v1/system/sso-providers'  => 'sso_providers',
        '/api/v1/system/module-builder' => 'system_modules',
        '/api/v1/system/updates'        => 'system_updates',
    ];

    /**
     * Returns false when no declarative profile MFA policy is provided (zero hardcoded URL lists).
     */
    public static function requiresSudo(
        string $normalizedPath,
        string $method,
        ?ProfileMfaPermissionRepositoryInterface $mfaRepo = null,
        ?int $profileId = null,
    ): bool {
        if ($mfaRepo === null || $profileId === null || $profileId <= 0) {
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
        if ($sudoMiddleware === null || $mfaRepo === null || $request->getAttribute('auth_type') !== 'session') {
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
        $normalizedPath = self::normalizePath($path);
        $upperMethod = strtoupper($method);
        $enginePattern = '#^/api/v1/engine/([a-z0-9_]+)(?:/(\d+))?(?:/([a-z0-9_-]+))?(?:/([a-z0-9_-]+))?$#i';
        if (preg_match($enginePattern, $normalizedPath, $m)) {
            return self::resolveEngineTarget($m, $upperMethod, $request);
        }

        return self::resolveDedicatedModuleTarget($normalizedPath, $upperMethod);
    }

    private static function normalizePath(string $path): string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || $trimmed === '/') {
            return $trimmed;
        }

        return rtrim($trimmed, '/');
    }

    /**
     * @return array{kind: 'crud', module: string, op: string}|null
     */
    private static function resolveDedicatedModuleTarget(string $path, string $method): ?array
    {
        if ($path === '/api/v1/profiles' || str_starts_with($path, '/api/v1/profiles/')) {
            $isProfileSubEdit = $method === 'POST' && preg_match('#^/api/v1/profiles/\d+/#', $path) === 1;
            $op = $isProfileSubEdit ? 'edit' : self::mapMethodToCrudOp($method);

            return ['kind' => 'crud', 'module' => 'system_profiles', 'op' => $op];
        }
        if (
            str_starts_with($path, '/api/v1/server/instances')
            || $path === '/api/v1/cluster/unpair'
            || $path === '/api/v1/cluster/indexing'
        ) {
            $op = ($method === 'DELETE' || $path === '/api/v1/cluster/unpair') ? 'delete' : 'edit';
            return ['kind' => 'crud', 'module' => 'server_instances', 'op' => $op];
        }

        $matched = null;
        foreach (self::DEDICATED_PREFIX_MODULES as $prefix => $modName) {
            if (str_starts_with($path, $prefix)) {
                $matched = ['kind' => 'crud', 'module' => $modName, 'op' => self::mapMethodToCrudOp($method)];
                break;
            }
        }

        return $matched;
    }

    private static function mapMethodToCrudOp(string $method): string
    {
        if ($method === 'DELETE') {
            return 'delete';
        }

        return $method === 'POST' ? 'create' : 'edit';
    }

    /**
     * @param array<int, string> $m
     * @return array{kind: 'crud', module: string, op: string}
     *     |array{kind: 'action', module: ?string, action: string}
     *     |null
     */
    private static function resolveEngineTarget(
        array $m,
        string $method,
        ?ServerRequestInterface $request,
    ): ?array {
        $module = strtolower($m[1]);
        $idPart = $m[2] ?? '';
        $seg3 = strtolower($m[3] ?? '');
        $seg4 = strtolower($m[4] ?? '');

        if ($seg3 === 'actions' && $seg4 !== '') {
            return ['kind' => 'action', 'module' => $module, 'action' => $seg4];
        }

        $crudOp = self::resolveEngineCrudOp($idPart, $seg3, $method, $request);

        return $crudOp !== null ? ['kind' => 'crud', 'module' => $module, 'op' => $crudOp] : null;
    }

    private static function resolveEngineCrudOp(
        string $idPart,
        string $seg3,
        string $method,
        ?ServerRequestInterface $request,
    ): ?string {
        $resolved = null;
        if ($idPart === '' && $seg3 === '' && $method === 'POST') {
            $resolved = 'create';
        } elseif ($idPart === '' && $seg3 === 'bulk' && $method === 'POST') {
            $body = $request?->getParsedBody();
            $bulkAct = is_array($body) ? strtolower((string) ($body['action'] ?? '')) : '';
            $resolved = $bulkAct === 'delete' ? 'delete' : 'edit';
        } elseif ($idPart !== '' && ($seg3 === '' || $seg3 === 'status')) {
            $resolved = ($seg3 === '' && $method === 'DELETE') ? 'delete' : 'edit';
        }

        return $resolved;
    }
}
