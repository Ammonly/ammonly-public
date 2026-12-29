<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Service\EngineModuleTierGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Enforces tier-scoped superuser evaluation across architectural boundaries.
 *
 * Implements the centralized capability rule where:
 * - Panel Superuser (Tier 1) operates as global platform root with authority across all tiers.
 * - Tier Superuser (CRM, Helpdesk, Shop) operates with superuser authority strictly inside their assigned tier.
 *
 * @package App\Core\Engine\Application\Security\Support
 */
final readonly class TierScopedSuperuserGuard
{
    /** @var list<string> Administrative views requiring platform superuser privileges by default. */
    public const array RESTRICTED_VIEWS = [
        'matrix', 'settings', 'system.settings', 'access_api', 'hidden_record', 'all_filters', 'superuser_module',
        'all_companies',
    ];

    /** @var list<string> Administrative system tools requiring platform superuser privileges by default. */
    public const array RESTRICTED_TOOLS = [
        'impersonate', 'cron_manager', 'system_console', 'pdf_queue',
        'system_audit', 'structure', 'module_builder', 'server_instances',
    ];

    /** @var list<string> Administrative actions requiring platform superuser privileges by default. */
    public const array RESTRICTED_ACTIONS = [
        'unlock', 'manage_system_filters', 'manage_permissions', 'manage_users',
        'modify_special_access', 'view_archived', 'reset_password', 'delete_any',
        'manage_fields', 'manage_relations', 'pdf_queue',
    ];

    /** @var list<string> Administrative fields requiring platform superuser privileges for modification. */
    public const array RESTRICTED_WRITE_FIELDS = [
        'special_access', 'record_status', 'is_superuser',
    ];

    public function __construct(
        private TierPrefixResolver $tierResolver = new TierPrefixResolver()
    ) {
    }

    /**
     * Resolves target tier for a module name or metadata in the context of the actor.
     *
     * Explicit tier modules resolve to their bound tier. Cross-tier or shared
     * modules (e.g. 'access', 'settings') resolve to the actor's current tier.
     *
     * @param ModuleMetadata|string $module Target module metadata or machine name.
     * @param PermissionContext     $context Actor security context.
     * @return AppTier Resolved target tier.
     */
    public function resolveTargetTier(ModuleMetadata|string $module, PermissionContext $context): AppTier
    {
        if ($module instanceof ModuleMetadata) {
            return $this->resolveMetadataTableTier($module->tableName)
                ?? $this->resolveTargetTier($module->name, $context);
        }

        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if (
            $actorTier !== null
            && !$actorTier->isControlPlane()
            && (
                (new EngineModuleTierGuard())->isModuleAllowedForTier($module, $actorTier)
                || $this->isAllowedExtensionTierModule($module, $actorTier)
            )
        ) {
            return $actorTier;
        }

        return $this->tierResolver->findModuleTier($module)
            ?? $this->resolveFallbackModuleTier($module, $actorTier);
    }

    private function isAllowedExtensionTierModule(string $module, AppTier $actorTier): bool
    {
        $clean = strtolower(trim($module));
        $coreTiers = [
            AppTier::from('panel')->value,
            AppTier::from('workspace')->value,
            AppTier::from('cms')->value,
        ];
        if (
            $clean === ''
            || in_array($actorTier->value, $coreTiers, true)
            || in_array($clean, self::RESTRICTED_VIEWS, true)
            || in_array($clean, self::RESTRICTED_TOOLS, true)
            || in_array($clean, EngineModuleTierGuard::getControlPlaneOnlyModules(), true)
        ) {
            return false;
        }
        if (str_contains($clean, '.')) {
            [$prefix] = explode('.', $clean, 2);

            return $prefix === $actorTier->value;
        }

        return true;
    }

    private function resolveMetadataTableTier(string $tableName): ?AppTier
    {
        $prefix = TierRegistry::extractTablePrefix($tableName);

        return $prefix !== null ? AppTier::tryFromPrefix($prefix) : null;
    }

    private function resolveFallbackModuleTier(string $module, ?AppTier $actorTier): AppTier
    {
        if (in_array($module, self::RESTRICTED_VIEWS, true) || in_array($module, self::RESTRICTED_TOOLS, true)) {
            return AppTier::from('panel');
        }

        return $actorTier ?? AppTier::from('panel');
    }

    private function isModuleInActorTier(string $module, PermissionContext $context): bool
    {
        return $module !== '' && $this->resolveTargetTier($module, $context)->tierId() === $context->actorTierId;
    }

    /**
     * Determines whether the actor has superuser privileges for the designated module.
     *
     * @param ModuleMetadata|string $module Target module metadata or machine name.
     * @param PermissionContext     $context Security context of the actor.
     * @return bool True if actor is superuser in the target module's tier.
     */
    public function isSuperuserForModule(ModuleMetadata|string $module, PermissionContext $context): bool
    {
        if (!$context->isAuthenticated() || !$context->isSuperuser) {
            return false;
        }

        if ($context->actorTierId === AppTier::from('panel')->tierId()) {
            return true;
        }

        $targetTier = $this->resolveTargetTier($module, $context);

        return $targetTier->tierId() === $context->actorTierId;
    }

    /**
     * Determines whether the actor has superuser privileges for a specific view.
     *
     * @param PermissionContext $context Security context of the actor.
     * @param string            $view    Target view identifier.
     * @param string|null       $module  Optional module machine name.
     * @return bool True if actor is superuser for the view.
     */
    public function isSuperuserForView(PermissionContext $context, string $view, ?string $module = null): bool
    {
        if (!$context->isAuthenticated() || !$context->isSuperuser) {
            return false;
        }
        if ($context->actorTierId === AppTier::from('panel')->tierId()) {
            return true;
        }
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        $allowedNonPanelView = !in_array($view, self::RESTRICTED_VIEWS, true)
            || ($view === 'all_companies' && $actorTier !== null && $actorTier->hasCapability('company_isolation'));
        $targetModule = ($module !== null && $module !== '') ? $module : $view;

        return $allowedNonPanelView && $this->isModuleInActorTier($targetModule, $context);
    }

    /**
     * Determines whether the actor has superuser privileges for a system tool.
     *
     * @param PermissionContext $context Security context of the actor.
     * @param string            $tool    Tool identifier.
     * @return bool True if actor is superuser for the tool.
     */
    public function isSuperuserForTool(PermissionContext $context, string $tool): bool
    {
        if (!$context->isAuthenticated() || !$context->isSuperuser) {
            return false;
        }

        if ($context->actorTierId === AppTier::from('panel')->tierId()) {
            return true;
        }

        return !in_array($tool, self::RESTRICTED_TOOLS, true);
    }

    /**
     * Determines whether the actor has superuser privileges for a specific field.
     *
     * @param PermissionContext $context Security context of the actor.
     * @param string            $module  Module machine name.
     * @param string            $field   Field database key name.
     * @param string            $mode    Access mode ('read' or 'write').
     * @return bool True if actor is superuser for this field.
     */
    public function isSuperuserForField(
        PermissionContext $context,
        string $module,
        string $field,
        string $mode = 'read'
    ): bool {
        if (!$context->isAuthenticated() || !$context->isSuperuser) {
            return false;
        }
        if ($context->actorTierId === AppTier::from('panel')->tierId()) {
            return true;
        }

        return ($mode !== 'write' || !in_array($field, self::RESTRICTED_WRITE_FIELDS, true))
            && $this->isModuleInActorTier($module, $context);
    }

    /**
     * Determines whether the actor has superuser privileges for an action.
     *
     * @param PermissionContext $context Security context of the actor.
     * @param string            $action  Action identifier.
     * @param string|null       $module  Optional module machine name.
     * @return bool True if actor is superuser for the action.
     */
    public function isSuperuserForAction(
        PermissionContext $context,
        string $action,
        ?string $module = null
    ): bool {
        if (!$context->isAuthenticated() || !$context->isSuperuser) {
            return false;
        }
        if ($context->actorTierId === AppTier::from('panel')->tierId()) {
            return true;
        }

        return !in_array($action, self::RESTRICTED_ACTIONS, true)
            && $this->isModuleInActorTier((string) $module, $context);
    }

    /**
     * Determines whether the actor has superuser privileges for a record entity.
     *
     * @param PermissionContext    $context Security context of the actor.
     * @param array<string, mixed> $data    Record data payload.
     * @return bool True if actor is superuser for the record.
     */
    public function isSuperuserForRecord(PermissionContext $context, array $data): bool
    {
        if (!$context->isAuthenticated() || !$context->isSuperuser) {
            return false;
        }
        if ($context->actorTierId === AppTier::from('panel')->tierId()) {
            return true;
        }

        return $this->isRecordInActorTier($context, $data);
    }

    /** @param array<string, mixed> $data */
    private function isRecordInActorTier(PermissionContext $context, array $data): bool
    {
        $module = (string) ($data['module_name'] ?? $data['module'] ?? '');
        if ($module !== '') {
            return $this->resolveTargetTier($module, $context)->tierId() === $context->actorTierId;
        }

        if (isset($data['tier_id']) && is_numeric($data['tier_id'])) {
            return (int) $data['tier_id'] === $context->actorTierId;
        }

        return false;
    }
}
