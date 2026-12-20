<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\RecordPasswordRepositoryInterface;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Security\StepUp\ReAuthenticationServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Evaluates cross-tier boundaries, CBAC authorization, account mutation policies,
 * and operator step-up credentials for record-level password operations.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class RecordPasswordAuthorizationPolicy
{
    private const string MODULE_HELPDESK_USERS = 'helpdesk.users';
    public const array SUPPORTED_MODULES = [
        'system_users', 'users', 'panel.users', self::MODULE_HELPDESK_USERS, 'crm.users', 'shop.users',
    ];
    private const string USERS_SUFFIX = '.users';
    private const string ERR_INSUFFICIENT_RESET = 'Insufficient permissions to change user passwords.';

    public function __construct(
        private ?PermissionGuard $permissionGuard = null,
        private ?RecordPasswordRepositoryInterface $passwordRepository = null,
        private ?SessionInterface $session = null,
        private ?ReAuthenticationServiceInterface $reAuthService = null
    ) {
    }

    public function resolveEffectiveTargetModule(
        ServerRequestInterface $request,
        string $module,
        PermissionContext $context
    ): string {
        if (!in_array($module, self::SUPPORTED_MODULES, true) || $context->actorUserId <= 0) {
            return $module;
        }

        CrossTierBoundaryGuard::assertModuleTierBoundary($module, $context);
        $queryParams = $request->getQueryParams();
        $rawTier = trim((string) ($queryParams['tier'] ?? $queryParams['level'] ?? ''));
        CrossTierBoundaryGuard::assertAndResolveLevel($rawTier !== '' ? $rawTier : null, $context);

        if ($rawTier !== '') {
            $resolvedTier = AppTier::tryFromProfile($rawTier);
            if ($resolvedTier === null) {
                throw new PermissionDeniedException(sprintf('Unsupported target tier "%s".', $rawTier));
            }
            return $resolvedTier->value . self::USERS_SUFFIX;
        }

        $actorTier = $context->actorTierId !== AppTier::panel()->tierId() && !str_contains($module, '.')
            ? AppTier::tryFromTierId($context->actorTierId)
            : null;

        return $actorTier !== null ? $actorTier->value . self::USERS_SUFFIX : $module;
    }

    public function resolveTargetTier(string $effectiveModule): AppTier
    {
        return match ($effectiveModule) {
            self::MODULE_HELPDESK_USERS => AppTier::helpdesk(),
            'crm.users', 'system_users' => AppTier::crm(),
            'shop.users' => AppTier::shop(),
            default => AppTier::panel(),
        };
    }

    public function isSelfTarget(string $effectiveModule, int $id, PermissionContext $context): bool
    {
        return $context->actorUserId > 0
            && $context->actorUserId === $id
            && $this->resolveTargetTier($effectiveModule)->tierId() === $context->actorTierId;
    }

    /** @param array<string, mixed>|null $target */
    public function checkAuthorization(
        string $module,
        int $id,
        PermissionContext $context,
        ?array $target
    ): ?string {
        if (!$context->isAuthenticated()) {
            return 'Authentication required.';
        }
        if ($id > 0 && $this->isSelfTarget($module, $id, $context)) {
            return null;
        }
        if ($this->permissionGuard === null) {
            $err = self::ERR_INSUFFICIENT_RESET;
        } elseif ($id <= 0) {
            $canCreateOrReset = $this->permissionGuard->canAction($context, 'create', $module)
                || $this->permissionGuard->canAction($context, 'reset_password', $module);
            $err = $canCreateOrReset ? null : self::ERR_INSUFFICIENT_RESET;
        } else {
            $err = $this->checkTargetRecordResetPermission($this->permissionGuard, $module, $id, $context, $target);
        }

        return $err;
    }

    /** @param array<string, mixed>|null $target */
    private function checkTargetRecordResetPermission(
        PermissionGuard $guard,
        string $module,
        int $id,
        PermissionContext $context,
        ?array $target
    ): ?string {
        if (!$guard->canAction($context, 'reset_password', $module)) {
            return self::ERR_INSUFFICIENT_RESET;
        }
        if ($module === self::MODULE_HELPDESK_USERS && $target === null) {
            return 'Insufficient permissions to modify target user record.';
        }
        $targetRecord = [
            'id'             => $id,
            'module_name'    => $module,
            'module'         => $module,
            'owner'          => $target['owner'] ?? null,
            'owner_type'     => $target['owner_type'] ?? null,
            'company_id'     => $target['company_id'] ?? null,
            'special_access' => $target['special_access'] ?? 1,
            'entity'         => $target['entity'] ?? null,
        ];

        return $guard->canRecord($context, $targetRecord, 'edit')
            ? null
            : 'Insufficient permissions to modify target user record.';
    }

    /** @param array<string, mixed>|null $target */
    public function checkAccountMutationPolicy(AppTier $targetTier, int $id, ?array $target): ?string
    {
        $isSystemAccount = ($targetTier === AppTier::panel() && $id === 1)
            || ($target !== null && strtolower((string) ($target['username'] ?? '')) === 'system');
        if ($isSystemAccount) {
            return 'System account password cannot be modified.';
        }
        if ($target !== null && ($target['allows_local_password'] ?? true) === false) {
            return 'Password operations are disabled for SSO-only accounts.';
        }

        return null;
    }

    public function verifyOperatorCredentials(
        PermissionContext $context,
        string $currentPassword,
        string $mfaCode
    ): bool {
        if ($this->isMfaStepUpRequired($context) || $mfaCode !== '') {
            return $this->verifyMfaOnlyStepUp($context, $mfaCode);
        }
        if ($this->verifyReAuthSession($context, $currentPassword)) {
            return true;
        }
        $actorModule = (AppTier::tryFromTierId($context->actorTierId) ?? AppTier::panel())->value . self::USERS_SUFFIX;

        return $currentPassword !== ''
            && $this->passwordRepository !== null
            && $this->passwordRepository->verifyCurrentPassword($actorModule, $context->actorUserId, $currentPassword);
    }

    private function isMfaStepUpRequired(PermissionContext $context): bool
    {
        if ($this->session !== null && (bool) ($this->session->get('require_mfa') ?? false)) {
            return true;
        }

        return $this->reAuthService !== null && $this->reAuthService->hasActiveMfaForUser($context->actorUserId);
    }

    private function verifyMfaOnlyStepUp(PermissionContext $context, string $mfaCode): bool
    {
        if ($this->reAuthService === null || $this->session === null) {
            return false;
        }
        if ($this->reAuthService->hasFreshMfa($this->session)) {
            return true;
        }

        return $mfaCode !== '' && ($this->reAuthService instanceof ReAuthenticationService
            ? $this->reAuthService->verifyStepUpWithContext(
                $context->actorUserId, $this->session, $context->actorTierId, $context->actorIp, null, $mfaCode
            )
            : $this->reAuthService->verifyMfaAndRefresh($context->actorUserId, $mfaCode, $this->session));
    }

    private function verifyReAuthSession(PermissionContext $context, string $currentPassword): bool
    {
        if ($this->reAuthService === null || $this->session === null) {
            return false;
        }
        if ($this->reAuthService->hasFreshAuth($this->session)) {
            return true;
        }

        return $currentPassword !== '' && ($this->reAuthService instanceof ReAuthenticationService
            ? $this->reAuthService->verifyStepUpWithContext(
                $context->actorUserId, $this->session, $context->actorTierId, $context->actorIp, $currentPassword, null
            )
            : $this->reAuthService->verifyStepUp($context->actorUserId, $this->session, $currentPassword, null));
    }
}
