<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\{CrossTierBoundaryGuard, PermissionGuard};
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\{ModuleMetadata, PermissionContext, RelationGridMetadata};
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;

/**
 * Enforces CBAC, cross-tier boundary, auth telemetry, and source-module override rules for Grid widgets.
 *
 * @package App\Core\Engine\Presentation\Api\Support
 */
final readonly class GridWidgetAccessPolicy
{
    public const string ERR_ACCESS_DENIED = 'Access denied.';

    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        private ?PermissionGuard $guard = null,
    ) {
    }

    public function canViewRelation(RelationGridMetadata $rel, PermissionContext $ctx): bool
    {
        return !$this->isAuthTelemetryRelation($rel)
            || ($this->guard !== null && $this->guard->canView($ctx, 'logs_auth', 'logs_auth'));
    }

    public function authorizeModuleRead(string $moduleName, PermissionContext $context): ModuleMetadata
    {
        if ($this->guard === null) {
            throw new PermissionDeniedException(self::ERR_ACCESS_DENIED);
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $module = $this->metadataRepository->findModule($moduleName);
        $this->guard->assertReadAccess($module, $context);

        return $module;
    }

    public function authorizeModulePreferenceAccess(string $moduleName, PermissionContext $context): void
    {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        if ($this->guard === null || !$this->guard->canView($context, $moduleName, $moduleName)) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
    }

    public function canAccessOverriddenSourceModule(string $overrideMod, PermissionContext $ctx): bool
    {
        if ($overrideMod === '') {
            return true;
        }

        return $this->isTierBoundaryPermitted($overrideMod, $ctx)
            && $this->guard !== null
            && $this->guard->canView($ctx, $overrideMod, $overrideMod);
    }

    /**
     * @param array<int, mixed> $userParams
     * @return array<int, mixed>
     */
    public function sanitizeUserParamsOverride(array $userParams, int $relId, PermissionContext $ctx): array
    {
        if (isset($userParams[$relId]) && is_array($userParams[$relId])) {
            $overrideMod = $this->extractOverriddenSourceModule($userParams[$relId]);
            if (!$this->canAccessOverriddenSourceModule($overrideMod, $ctx)) {
                unset($userParams[$relId]['source_module'], $userParams[$relId]['module']);
            }
        }

        return $userParams;
    }

    /** @param array<string, mixed> $params */
    public function extractOverriddenSourceModule(array $params): string
    {
        return trim((string) ($params['source_module'] ?? $params['module'] ?? ''));
    }

    private function isTierBoundaryPermitted(string $moduleName, PermissionContext $ctx): bool
    {
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $ctx);
            return true;
        } catch (PermissionDeniedException) {
            return false;
        }
    }

    private function isAuthTelemetryRelation(RelationGridMetadata $rel): bool
    {
        $wName = $rel->widget !== null ? $rel->widget->name : '';
        $hClass = $rel->widget !== null ? ($rel->widget->handlerClass ?? '') : '';
        $srcMod = (string) ($rel->widgetParams['source_module'] ?? '');

        return in_array($wName, ['admin_failed_logins_chart', 'admin_password_resets_chart'], true)
            || str_contains($hClass, 'FailedLoginsWidgetRenderer')
            || str_contains($hClass, 'PasswordResetsWidgetRenderer')
            || $srcMod === 'logs_auth';
    }
}
