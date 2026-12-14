<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use DomainException;
use PDO;

/**
 * Centralized CBAC, cross-tier boundary, and auth-telemetry access guard for Grid Widget endpoints.
 *
 * @package App\Core\Grid\Widget\Application\Security
 */
final readonly class GridWidgetAccessGuard
{
    public function __construct(
        private ?PermissionGuard $guard = null
    ) {
    }

    /** @throws PermissionDeniedException */
    public function authorizeModuleRead(
        string $moduleName,
        PermissionContext $context,
        MetadataRepositoryInterface $metaRepo
    ): ModuleMetadata {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $module = $metaRepo->findModule($moduleName);
        if ($this->guard === null) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        $this->guard->assertReadAccess($module, $context);

        return $module;
    }

    /** @throws PermissionDeniedException */
    public function authorizeModulePreferenceAccess(string $moduleName, PermissionContext $context): void
    {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        if ($this->guard === null || !$this->guard->canView($context, $moduleName, $moduleName)) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
    }

    public function canViewRelation(RelationGridMetadata $rel, PermissionContext $context): bool
    {
        if (!$rel->isVisibleToActor($context->actorUserId, $context->actorStructureIds)) {
            return false;
        }

        return !$this->isAuthTelemetryRelation($rel)
            || ($this->guard !== null && $this->guard->canView($context, 'logs_auth', 'logs_auth'));
    }

    public function canManageDatabasePositions(PermissionContext $context): bool
    {
        return $this->guard !== null && $this->guard->canTool($context, 'module_builder');
    }

    /**
     * Validates an overridden `source_module` / `module` widget parameter against tier boundaries and CBAC.
     *
     * @param array<string, mixed> $params
     * @throws PermissionDeniedException
     */
    public function assertSourceModuleOverrideAllowed(array $params, PermissionContext $context): void
    {
        $overrideMod = $this->extractOverriddenSourceModule($params);
        if ($overrideMod === '') {
            return;
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($overrideMod, $context);
        if ($this->guard === null || !$this->guard->canView($context, $overrideMod, $overrideMod)) {
            throw new PermissionDeniedException("Access denied to source module '{$overrideMod}'.");
        }
    }

    /**
     * Strips forbidden `source_module` / `module` overrides from persisted user widget parameters.
     *
     * @param array<int, mixed> $userParams
     * @return array<int, mixed>
     */
    public function sanitizeUserParamsOverride(array $userParams, int $relId, PermissionContext $context): array
    {
        if (!isset($userParams[$relId]) || !is_array($userParams[$relId])) {
            return $userParams;
        }
        $overrideMod = $this->extractOverriddenSourceModule($userParams[$relId]);
        if ($overrideMod !== '' && !$this->isSourceModulePermitted($overrideMod, $context)) {
            unset($userParams[$relId]['source_module'], $userParams[$relId]['module']);
        }

        return $userParams;
    }

    /** @param array<string, mixed> $params */
    public function extractOverriddenSourceModule(array $params): string
    {
        return trim((string) ($params['source_module'] ?? $params['module'] ?? ''));
    }

    public function isAuthTelemetryRelation(RelationGridMetadata $rel): bool
    {
        $wName = $rel->widget !== null ? $rel->widget->name : '';
        $hClass = $rel->widget !== null ? ($rel->widget->handlerClass ?? '') : '';
        $srcMod = (string) ($rel->widgetParams['source_module'] ?? '');

        return in_array($wName, ['admin_failed_logins_chart', 'admin_password_resets_chart'], true)
            || str_contains($hClass, 'FailedLoginsWidgetRenderer')
            || str_contains($hClass, 'PasswordResetsWidgetRenderer')
            || $srcMod === 'logs_auth';
    }

    private function isSourceModulePermitted(string $moduleName, PermissionContext $context): bool
    {
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);

            return $this->guard !== null && $this->guard->canView($context, $moduleName, $moduleName);
        } catch (PermissionDeniedException) {
            return false;
        }
    }

    /** @param array<string, mixed> $data */
    public function canCreatePlacementOnTarget(
        PermissionContext $context,
        ModuleMetadata $targetModule,
        array $data,
    ): bool {
        if (
            $this->guard === null
            || !$this->guard->canView($context, 'module', $targetModule->name)
            || !$this->guard->canAction($context, 'add_widget', $targetModule->name)
        ) {
            return false;
        }
        $sourceModule = trim((string) (
            $data['widget_params']['source_module'] ?? $data['widget_params']['module']
            ?? $data['source_module'] ?? $data['module'] ?? ''
        ));
        if ($sourceModule !== '') {
            CrossTierBoundaryGuard::assertModuleTierBoundary($sourceModule, $context);
        }

        return $sourceModule === '' || $this->guard->canView($context, 'module', $sourceModule);
    }

    /** @throws PermissionDeniedException|DomainException */
    public function assertTargetTabWritable(
        PDO $pdo,
        string $tablePrefix,
        int $tabId,
        ModuleMetadata $targetModule,
        PermissionContext $context,
    ): void {
        $tabsRaw = $tablePrefix . 'core_grid_tab_records';
        if (!SqlTableSchemaHelper::hasColumn($pdo, $tabsRaw, 'module_id')) {
            return;
        }
        $quoted = SqlIdentifierValidator::quote($tabsRaw);
        $stmt = $pdo->prepare(
            "SELECT `id`, `module_id`, `owner`, `created_by`, `special_access` "
            . "FROM {$quoted} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $tabId]);
        /** @var array<string, mixed>|false $tabRow */
        $tabRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$tabRow) {
            throw new DomainException('Grid tab not found.', 404);
        }
        if ((int) $tabRow['module_id'] !== $targetModule->id) {
            throw new DomainException('Target tab belongs to a different module.', 422);
        }
        $tabRow['module_name'] = $targetModule->name;
        if (
            (int) ($tabRow['owner'] ?? 0) !== $context->actorUserId
            && ($this->guard === null || !$this->guard->canRecord($context, $tabRow, 'edit'))
        ) {
            throw new PermissionDeniedException('Forbidden: You do not own this grid tab.');
        }
    }

    /** @param array<string, mixed> $row */
    public function canManagePlacementRow(
        array $row,
        ?ModuleMetadata $targetModule,
        string $effectiveModule,
        PermissionContext $context,
        string $operation,
    ): bool {
        CrossTierBoundaryGuard::assertModuleTierBoundary($effectiveModule, $context);
        $ownerId = (int) ($row['owner'] ?? 0);
        $isPrivate = empty($row['is_shared'])
            && (array_key_exists('is_private', $row) ? (bool) $row['is_private'] : $ownerId > 1);
        $eligible = $this->guard !== null
            && $context->isAuthenticated()
            && $context->actorUserId > 0
            && (!$isPrivate || $ownerId === $context->actorUserId)
            && $this->guard->canView($context, 'module', $effectiveModule);
        if (!$eligible) {
            return false;
        }
        if (
            $isPrivate
            && $ownerId === $context->actorUserId
            && $targetModule !== null
            && $targetModule->type !== 'crud'
            && $this->guard->canAction($context, 'add_widget', $effectiveModule)
        ) {
            return true;
        }
        $row['module_name'] = $effectiveModule;

        return $this->guard->canAction($context, $operation, $effectiveModule)
            && $this->guard->canRecord($context, $row, $operation);
    }
}
