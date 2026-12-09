<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\SessionStepUpState;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Modules\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Service-Layer Declarative Profile MFA Step-Up Enforcer (`ADR-0023`, `ADR-0035`).
 *
 * Evaluates per-module (`mfa_create`, `mfa_edit`, `mfa_delete`) and per-action (`require_mfa`)
 * policies directly inside Application Services and Domain Action Executors where the resolved
 * target module and operation are authoritatively known, independent of URL regexes or transport
 * surface (`/api/v1/*`, `/htmx/*`, Web).
 *
 * @package App\Core\Security\StepUp\Policy
 */
final readonly class ProfileMfaStepUpEnforcer
{
    public const int MFA_STEP_UP_WINDOW_SECONDS = 300;

    /**
     * Enriches PermissionContext with interactive session MFA step-up state from SudoModeMiddleware.
     */
    public static function enrichContextFromRequest(
        PermissionContext $context,
        ServerRequestInterface $request,
        ?SudoModeMiddleware $sudoMiddleware = null,
    ): PermissionContext {
        if ($sudoMiddleware === null || !self::isInteractiveSessionRequest($request)) {
            return $context;
        }

        $session = $sudoMiddleware->resolveRequestSession($request);
        $userId = $sudoMiddleware->resolveRequestUserId($request) ?? $context->actorUserId;
        $reAuth = $sudoMiddleware->getReAuthService();
        $hasFreshMfa = $session !== null
            && $userId > 0
            && $reAuth->hasFreshMfa($session, self::MFA_STEP_UP_WINDOW_SECONDS);

        $state = new SessionStepUpState(
            isInteractiveSession: true,
            hasFreshMfa: $hasFreshMfa,
            hasEnrolledMfa: null,
            enrollmentResolver: static fn(int $uid): bool => $session !== null
                && $uid > 0
                && $reAuth->hasActiveMfaForUser($uid),
            enabledResolver: static fn(): bool => HighRiskAdminSudoGate::isOperationStepUpEnabled(),
        );

        return $context->withStepUpState($state);
    }

    /**
     * Asserts that an interactive session actor satisfies declarative Profile MFA for a module operation.
     *
     * @throws MfaStepUpRequiredException
     */
    public static function assertModuleOperation(
        ?object $profileRepo,
        PermissionContext $context,
        string $moduleName,
        string $operation,
        ?string $resolvedModuleName = null,
    ): void {
        if (!self::shouldEnforce($profileRepo, $context)) {
            return;
        }
        assert($profileRepo instanceof ProfileMfaPermissionRepositoryInterface);
        assert($context->actorProfileId !== null);

        $normalizedOp = self::normalizeCrudOperation($operation);
        if ($normalizedOp === null) {
            return;
        }

        $primaryModule = strtolower(trim($moduleName));
        $secondaryModule = $resolvedModuleName !== null ? strtolower(trim($resolvedModuleName)) : '';
        $requiresMfa = ($primaryModule !== '' && $profileRepo->requiresMfaForModuleOperation(
            $context->actorProfileId,
            $primaryModule,
            $normalizedOp
        )) || (
            $secondaryModule !== ''
            && $secondaryModule !== $primaryModule
            && $profileRepo->requiresMfaForModuleOperation($context->actorProfileId, $secondaryModule, $normalizedOp)
        );

        if ($requiresMfa) {
            $effectiveModule = $primaryModule !== '' ? $primaryModule : $secondaryModule;
            self::assertFreshActorMfa($context, $effectiveModule, $normalizedOp);
        }
    }

    /**
     * Asserts that an interactive session actor satisfies declarative Profile MFA for a domain action.
     *
     * @throws MfaStepUpRequiredException
     */
    public static function assertDomainAction(
        ?object $profileRepo,
        PermissionContext $context,
        string $actionName,
        ?string $moduleName = null,
    ): void {
        if (!self::shouldEnforce($profileRepo, $context)) {
            return;
        }
        assert($profileRepo instanceof ProfileMfaPermissionRepositoryInterface);
        assert($context->actorProfileId !== null);

        $cleanAction = strtolower(trim($actionName));
        $cleanModule = ($moduleName !== null && trim($moduleName) !== '') ? strtolower(trim($moduleName)) : null;
        if (
            $cleanAction === ''
            || !$profileRepo->requiresMfaForAction($context->actorProfileId, $cleanAction, $cleanModule)
        ) {
            return;
        }

        self::assertFreshActorMfa($context, $cleanModule ?? 'global', 'action:' . $cleanAction);
    }

    public static function isInteractiveSessionRequest(ServerRequestInterface $request): bool
    {
        if (
            $request->getAttribute('tier_signature_verified') === true
            || $request->getAttribute('internal_subrequest') === true
        ) {
            return false;
        }
        $authType = $request->getAttribute('auth_type');
        if (is_string($authType) && $authType !== '') {
            return $authType === 'session';
        }

        return $request->getHeaderLine('Authorization') === ''
            && $request->getHeaderLine('X-API-Key') === '';
    }

    private static function shouldEnforce(?object $profileRepo, PermissionContext $context): bool
    {
        $state = $context->stepUpState;

        return $state !== null
            && $state->isInteractiveSession
            && $profileRepo instanceof ProfileMfaPermissionRepositoryInterface
            && $context->isAuthenticated()
            && !$context->isSuperuser
            && $context->actorProfileId !== null
            && $context->actorProfileId > 0
            && $state->isOperationStepUpEnabled();
    }

    private static function normalizeCrudOperation(string $operation): ?string
    {
        return match (strtolower(trim($operation))) {
            'create' => 'create',
            'edit', 'update', 'bulk_edit', 'bulk_archive', 'bulk_restore' => 'edit',
            'delete', 'bulk_delete' => 'delete',
            default => null,
        };
    }

    private static function assertFreshActorMfa(
        PermissionContext $context,
        string $targetModule,
        string $targetOperation,
    ): void {
        $state = $context->stepUpState;
        $enrolled = $state !== null && $state->isUserMfaEnrolled($context->actorUserId);
        $isFresh = $enrolled && $state->hasFreshMfa;
        if (!$isFresh) {
            throw new MfaStepUpRequiredException($enrolled, $targetModule, $targetOperation);
        }
    }
}
