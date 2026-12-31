<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\FieldVisibilityPolicyInterface;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\CompanyIsolationKeyPolicy;
use App\Core\Engine\Application\Security\Support\KnowledgeBaseVisibilityPolicy;
use App\Core\Engine\Application\Security\Support\RecordCapabilityEvaluator;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\SpecialAccess;

/**
 * Enforces ownership scope, system record protection, and profile field-level security policies.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class UniversalRecordSecurityPolicy implements FieldVisibilityPolicyInterface
{
    public function __construct(
        private PermissionGuard $guard
    ) {
    }

    /**
     * Asserts that a record is not a system-protected entity.
     *
     * @throws PermissionDeniedException
     */
    public function assertNotSystemRecord(string $moduleName, array $snapshot, string $action = 'modified'): void
    {
        $isSystem = (bool) ($snapshot['is_system'] ?? false);
        if ($isSystem) {
            $msg = $action === 'deleted'
                ? sprintf('System records in module "%s" cannot be deleted.', $moduleName)
                : sprintf('System records in module "%s" are read-only and cannot be modified.', $moduleName);
            throw new PermissionDeniedException($msg);
        }
    }

    /**
     * Asserts that the actor has read permissions via direct or co-ownership.
     *
     * @throws PermissionDeniedException
     */
    public function assertRecordReadOwnership(
        ModuleMetadata    $module,
        PermissionContext $context,
        array             $snapshot
    ): void {
        $recStatus = $this->resolveRecordStatus($snapshot);

        if ($recStatus === SpecialAccess::HIDDEN && !$this->guard->canView($context, 'hidden_record', $module->name)) {
            throw new PermissionDeniedException(sprintf(
                'Record #%d in module "%s" is hidden and accessible only to superusers.',
                $snapshot['id'] ?? 0,
                $module->name
            ));
        }

        $ownerId   = (int) ($snapshot['owner'] ?? 0);
        $ownerType = (string) ($snapshot['owner_type'] ?? 'user');
        $coOwners  = $snapshot['co_owners'] ?? null;

        $isOwnerOrCoOwner = $this->isOwnerOrCoOwner($context, $ownerId, $ownerType, $coOwners)
            || $this->guard->isRecordOwner($context, $snapshot + ['module_name' => $module->name]);

        if (!$this->guard->canAction($context, 'view_archived', $module->name)
            && ($recStatus === SpecialAccess::ARCHIVED || $recStatus === SpecialAccess::DELETED)
            && !$isOwnerOrCoOwner
        ) {
            throw new PermissionDeniedException(sprintf(
                'Record #%d in module "%s" is archived or deleted and accessible only to its owner or co-owners.',
                $snapshot['id'] ?? 0,
                $module->name
            ));
        }

        if (
            TierAccessPolicy::hasCompanyIsolationForContext($context)
            && !$this->guard->canView($context, 'all_companies', $module->name)
        ) {
            $this->assertHelpdeskCompanyIsolation($module, $snapshot, $context);
        }

        KnowledgeBaseVisibilityPolicy::assertReadableSnapshot(
            $module,
            $context,
            $this->guard,
            $snapshot,
            $isOwnerOrCoOwner
        );

        if (!$this->guard->shouldApplyOwnerScope($module, $context)) {
            return;
        }

        if (!$isOwnerOrCoOwner) {
            if ($this->guard->hasSharedRecordAccess($module->name, $context, $ownerType, $ownerId, 'read')) {
                return;
            }
            throw new PermissionDeniedException(sprintf(
                'Record #%d in module "%s" is not visible to the current actor.',
                $snapshot['id'] ?? 0,
                $module->name
            ));
        }
    }

    /**
     * Strips fields with HIDE permission from read results for non-superusers.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function filterHiddenReadFields(string $moduleName, array $record, PermissionContext $context): array
    {
        foreach (array_keys($record) as $key) {
            $strKey = (string) $key;
            if ($strKey === 'id') {
                continue;
            }
            $checkKey = $this->resolveReadFieldCheckKey($strKey, $record);
            if (!$this->guard->canField($context, $moduleName, $checkKey, 'read')) {
                unset($record[$key]);
            }
        }

        return $record;
    }

    /** @param array<string, mixed> $record */
    private function resolveReadFieldCheckKey(string $key, array $record): string
    {
        foreach (['_unlinked', '_labels', '_label', '_avatar', '_badge'] as $suffix) {
            if (str_ends_with($key, $suffix)) {
                $base = substr($key, 0, -strlen($suffix));
                if ($base !== '' && ($suffix === '_unlinked' || array_key_exists($base, $record))) {
                    return $base;
                }
            }
        }

        return $key;
    }

    /**
     * Filters out fields marked as HIDE in actor profile permissions.
     *
     * @param array<int, FieldMetadata> $fields
     * @return array<int, FieldMetadata>
     */
    public function filterVisibleFieldsByProfile(
        string            $moduleName,
        array             $fields,
        PermissionContext $context
    ): array {
        return array_values(array_filter(
            $fields,
            fn(FieldMetadata $f): bool => $this->guard->canField($context, $moduleName, $f->fieldKey, 'read')
        ));
    }

    /**
     * Sanitizes write data payload by removing fields where actor lacks EDIT permission.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function sanitizeWriteFields(string $moduleName, array $data, PermissionContext $context): array
    {
        foreach (array_keys($data) as $key) {
            if (!$this->guard->canField($context, $moduleName, (string) $key, 'write')) {
                unset($data[$key]);
            }
        }

        return $data;
    }

    /**
     * Sanitizes auxiliary side-effect payload keys so raw `$input` never bypasses field-level security.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws PermissionDeniedException
     */
    public function sanitizeSideEffectInput(
        string $moduleName,
        ModuleMetadata $module,
        array $input,
        PermissionContext $context
    ): array {
        $this->assertProfileMatrixPermission($module, $input, $context);
        $sanitized = $this->sanitizeWriteFields($moduleName, $input, $context);

        if ($module->isProfileModule() && $this->guard->canAction($context, 'manage_permissions', 'profiles')) {
            $matrixKeys = [
                'matrix_modules', 'matrix_fields', 'matrix_modules_json', 'matrix_fields_json', 'duplicate_from',
            ];
            $sanitized = $this->retainKeys($sanitized, $input, $matrixKeys);
        }
        if ($module->isPicklistModule() && $this->guard->canAction($context, 'create', $moduleName)) {
            $sanitized = $this->retainKeys($sanitized, $input, ['duplicate_from']);
        }
        if (
            $module->isFieldDefinitionModule()
            && $this->guard->canField($context, $moduleName, 'picklist_id', 'write')
        ) {
            $sanitized = $this->retainKeys($sanitized, $input, ['new_picklist_name', 'new_picklist_values']);
        }
        $rawItems = $input['items'] ?? ($input['inventory_items'] ?? null);
        if (
            is_array($rawItems)
            && ($module->hasLineItems || ModuleMetadata::matchesBootstrapCapability($moduleName, 'line_items'))
            && ($this->guard->canAction($context, 'create', $moduleName)
                || $this->guard->canAction($context, 'edit', $moduleName))
        ) {
            $sanitized['items'] = $rawItems;
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $source
     * @param list<string>         $keys
     * @return array<string, mixed>
     */
    private function retainKeys(array $target, array $source, array $keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $source)) {
                $target[$key] = $source[$key];
            }
        }

        return $target;
    }

    /**
     * Enforces explicit `manage_permissions` capability before persisting profile permission matrices.
     *
     * @param array<string, mixed> $input
     * @throws PermissionDeniedException
     */
    public function assertProfileMatrixPermission(
        ModuleMetadata $module,
        array $input,
        PermissionContext $context
    ): void {
        if (!$module->isProfileModule()) {
            return;
        }
        $hasMatrixPayload = !empty($input['matrix_modules'])
            || !empty($input['matrix_fields'])
            || !empty($input['matrix_modules_json'])
            || !empty($input['matrix_fields_json'])
            || !empty($input['duplicate_from']);
        if ($hasMatrixPayload && !$this->guard->canAction($context, 'manage_permissions', 'profiles')) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
    }

    /**
     * Resolves record access status from snapshot.
     *
     * @param array<string, mixed> $snapshot
     */
    public function resolveRecordStatus(array $snapshot): ?int
    {
        return isset($snapshot['special_access']) ? (int) $snapshot['special_access'] : null;
    }

    /**
     * Checks if current actor is owner or co-owner (user or `struct_<id>` structure) of the record.
     */
    public function isOwnerOrCoOwner(
        PermissionContext $context,
        int $ownerId,
        string $ownerType,
        mixed $coOwners
    ): bool {
        $hasDirect = ($ownerType === 'structure')
            ? in_array($ownerId, $context->actorStructureIds, true)
            : ($ownerId === $context->actorUserId);
        $parsed = RecordCapabilityEvaluator::extractCoOwnerNamespaces($coOwners);
        $hasCo = in_array($context->actorUserId, $parsed['users'], true);
        if (!$hasCo && $context->actorStructureIds !== [] && $parsed['structures'] !== []) {
            $hasCo = array_intersect($context->actorStructureIds, $parsed['structures']) !== [];
        }

        return $hasDirect || $hasCo;
    }

    /**
     * Enforces strict single-company data silo in Helpdesk tier for customers (fails closed when unassigned).
     *
     * @param ModuleMetadata       $module   Module metadata.
     * @param array<string, mixed> $snapshot Record snapshot data.
     * @param PermissionContext    $context  Security context.
     * @throws PermissionDeniedException
     */
    public function assertHelpdeskCompanyIsolation(
        ModuleMetadata $module,
        array $snapshot,
        PermissionContext $context
    ): void {
        if (
            !TierAccessPolicy::hasCompanyIsolationForContext($context)
            || $this->guard->canView($context, 'all_companies', $module->name)
        ) {
            return;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            throw new PermissionDeniedException(sprintf(
                'Helpdesk company context is missing for actor accessing module "%s".',
                $module->name
            ));
        }
        if (!CompanyIsolationKeyPolicy::recordBelongsToCompany($module->name, $snapshot, $context->actorCompanyId)) {
            throw new PermissionDeniedException(sprintf(
                'Record #%d in module "%s" belongs to another company and access is strictly forbidden.',
                $snapshot['id'] ?? 0,
                $module->name
            ));
        }
    }

    /**
     * Enforces Helpdesk company isolation on create/update payloads and prevents cross-company injection.
     *
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $data
     * @throws PermissionDeniedException
     */
    public function enforceHelpdeskWriteCompanyScope(
        string $moduleName,
        array $fields,
        array &$data,
        PermissionContext $context,
        bool $isCreate,
    ): void {
        if (
            !TierAccessPolicy::hasCompanyIsolationForContext($context)
            || $this->guard->canView($context, 'all_companies', $moduleName)
        ) {
            return;
        }
        $hasCompanyField = array_any($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === 'company_id');
        if (!$hasCompanyField && !array_key_exists('company_id', $data)) {
            return;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            throw new PermissionDeniedException(sprintf(
                'Helpdesk company context is required to write records in module "%s".',
                $moduleName
            ));
        }
        if (array_key_exists('company_id', $data)
            && $data['company_id'] !== null
            && $data['company_id'] !== ''
            && (int) $data['company_id'] !== $context->actorCompanyId
        ) {
            throw new PermissionDeniedException(sprintf(
                'Cross-company write in Helpdesk module "%s" is strictly forbidden.',
                $moduleName
            ));
        }
        if ($isCreate && $hasCompanyField) {
            $data['company_id'] = $context->actorCompanyId;
        }
    }
}
