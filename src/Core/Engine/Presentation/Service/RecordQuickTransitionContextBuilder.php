<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\GridRequest;
use App\Core\Grid\GridResult;
use Closure;
use Exception;
use InvalidArgumentException;

/**
 * Resolves 1-click primary status picklist transitions and manual workflow triggers for Record Detail views.
 *
 * Strictly Presentation/Application-isolated: uses MetadataRepositoryInterface, PermissionGuard,
 * and UniversalCrudService without direct PDO or SQL repository access.
 */
final readonly class RecordQuickTransitionContextBuilder
{
    private const array PRIMARY_STATUS_FIELD_PRIORITY = [
        'ticket_status',
        'order_status',
        'quote_stage',
        'invoice_status',
        'project_status',
        'opportunity_status',
        'stage_status',
        'task_status',
        'contract_status',
        'inquiry_status',
        'lead_status',
        'status',
    ];

    private const array ALLOWED_BADGE_COLORS = [
        'primary', 'secondary', 'success', 'danger', 'warning', 'info',
        'azure', 'blue', 'indigo', 'purple', 'pink', 'red', 'orange', 'yellow', 'lime', 'green', 'teal', 'cyan',
    ];

    private MetadataRepositoryInterface $metadataRepository;
    private PermissionGuard $permissionGuard;

    /** @param null|Closure(GridRequest, PermissionContext): GridResult $workflowListLoader */
    public function __construct(
        private ?UniversalCrudService $crudService = null,
        ?MetadataRepositoryInterface $metadataRepository = null,
        ?PermissionGuard $permissionGuard = null,
        private ?Closure $workflowListLoader = null,
    ) {
        $this->metadataRepository = $metadataRepository
            ?? $crudService?->getMetadataRepository()
            ?? throw new InvalidArgumentException('MetadataRepositoryInterface is required.');
        $this->permissionGuard = $permissionGuard
            ?? $crudService?->getPermissionGuard()
            ?? throw new InvalidArgumentException('PermissionGuard is required.');
    }

    /**
     * Builds quick status transition options and active manual workflow actions for a record.
     *
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $record
     * @return array{quick_status: array<string, mixed>|null, manual_workflows: list<array<string, mixed>>}
     */
    public function buildContext(
        ModuleMetadata $module,
        array $fields,
        array $record,
        PermissionContext $context
    ): array {
        if (!$this->canMutateRecord($module, $record, $context)) {
            return ['quick_status' => null, 'manual_workflows' => []];
        }

        return [
            'quick_status'     => $this->resolveQuickStatusContext($module, $fields, $record, $context),
            'manual_workflows' => $this->resolveManualWorkflows($module, $context),
        ];
    }

    /** @param array<string, mixed> $record */
    private function canMutateRecord(
        ModuleMetadata $module,
        array $record,
        PermissionContext $context
    ): bool {
        if (!$context->isAuthenticated() || !$module->isWritable()) {
            return false;
        }
        $isReadonlyRecord = (int) ($record['is_system'] ?? 0) === 1 || (int) ($record['is_readonly'] ?? 0) === 1;
        $lockedBy = (int) ($record['locked_by'] ?? 0);
        $isLockedByOther = (int) ($record['is_locked'] ?? 0) === 1
            && $lockedBy > 0
            && $lockedBy !== $context->actorUserId
            && !$this->permissionGuard->canAction($context, 'force_unlock_record', $module->name);
        if (
            $isReadonlyRecord
            || $isLockedByOther
            || !$this->permissionGuard->canAction($context, 'edit', $module->name)
        ) {
            return false;
        }
        $hasOwnershipCols = array_key_exists('owner', $record) || array_key_exists('created_by', $record);

        return !$hasOwnershipCols
            || $this->permissionGuard->canRecord($context, $record + ['module_name' => $module->name], 'edit');
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $record
     * @return array<string, mixed>|null
     */
    private function resolveQuickStatusContext(
        ModuleMetadata $module,
        array $fields,
        array $record,
        PermissionContext $context
    ): ?array {
        $statusField = $this->findPrimaryStatusField($module->name, $fields, $context);
        if ($statusField === null || $statusField->picklistId === null) {
            return null;
        }

        $rawValues = $this->metadataRepository->findPicklistValues($statusField->picklistId);
        if (count($rawValues) < 2) {
            return null;
        }

        $rawCurrent = $record[$statusField->fieldKey . '_raw'] ?? $record[$statusField->fieldKey] ?? '';
        $currentValue = trim((string) (is_scalar($rawCurrent) ? $rawCurrent : ''));
        $options = [];
        foreach ($rawValues as $row) {
            $val = trim((string) ($row['value'] ?? ''));
            if ($val === '') {
                continue;
            }
            $lbl = trim((string) ($row['label'] ?? $val));
            $isCurrent = $currentValue !== ''
                && (strcasecmp($val, $currentValue) === 0 || strcasecmp($lbl, $currentValue) === 0);
            $options[] = [
                'id'         => (int) ($row['id'] ?? 0),
                'value'      => $val,
                'label'      => $lbl,
                'color'      => $this->normalizeBadgeColor((string) ($row['color'] ?? '')),
                'icon_class' => trim((string) ($row['icon_class'] ?? '')),
                'is_current' => $isCurrent,
            ];
        }

        return count($options) >= 2 ? [
            'field_key'     => $statusField->fieldKey,
            'field_label'   => $statusField->label,
            'picklist_id'   => $statusField->picklistId,
            'current_value' => $currentValue,
            'options'       => $options,
        ] : null;
    }

    /** @param array<int, FieldMetadata> $fields */
    private function findPrimaryStatusField(
        string $moduleName,
        array $fields,
        PermissionContext $context
    ): ?FieldMetadata {
        $eligibleByKey = [];
        foreach ($fields as $field) {
            if (
                !$field instanceof FieldMetadata
                || $field->isSystem
                || $field->isReadonly
                || $field->picklistId === null
                || $field->picklistId <= 0
                || in_array($field->fieldKey, ['special_access', 'record_status'], true)
                || !$this->permissionGuard->canField($context, $moduleName, $field->fieldKey, 'write')
            ) {
                continue;
            }
            $eligibleByKey[$field->fieldKey] = $field;
        }

        foreach (self::PRIMARY_STATUS_FIELD_PRIORITY as $candidateKey) {
            if (isset($eligibleByKey[$candidateKey])) {
                return $eligibleByKey[$candidateKey];
            }
        }

        return array_find(
            $eligibleByKey,
            static fn(FieldMetadata $f): bool => str_ends_with($f->fieldKey, '_status')
                || str_ends_with($f->fieldKey, '_stage')
        );
    }

    /** @return list<array<string, mixed>> */
    private function resolveManualWorkflows(ModuleMetadata $module, PermissionContext $context): array
    {
        $loader = $this->workflowListLoader ?? ($this->crudService !== null
            ? fn(GridRequest $req, PermissionContext $ctx): GridResult => $this->crudService->list(
                'workflows',
                $req,
                $ctx
            )
            : null);
        if (
            $loader === null
            || $module->isConfiguration
            || str_ends_with($module->tableName, '_mod_workflows_records')
            || !$this->permissionGuard->canView($context, 'module', 'workflows')
        ) {
            return [];
        }

        try {
            $gridReq = new GridRequest(1, 25, 'id', 'ASC', ['trigger_type' => 'manual', 'is_active' => '1']);
            $result = $loader($gridReq, $context);
        } catch (Exception $e) {
            error_log('[RecordQuickTransitionContextBuilder] Manual workflow lookup skipped: ' . $e->getMessage());

            return [];
        }

        $matched = [];
        foreach ($result->rows as $row) {
            if ($this->matchesManualWorkflowForModule($row, $module)) {
                $wfId = (int) ($row['id'] ?? 0);
                $matched[] = [
                    'id'          => $wfId,
                    'name'        => trim((string) ($row['name'] ?? ('#' . $wfId))),
                    'description' => trim((string) ($row['description'] ?? '')),
                ];
            }
        }

        return $matched;
    }

    /** @param array<string, mixed> $row */
    private function matchesManualWorkflowForModule(array $row, ModuleMetadata $module): bool
    {
        $wfId = (int) ($row['id'] ?? 0);
        $isActive = (int) ($row['is_active'] ?? 1) === 1 && (int) ($row['special_access'] ?? 1) === 1;
        $isManual = strtolower(trim((string) ($row['trigger_type'] ?? ''))) === 'manual';
        $mode = strtolower(trim((string) ($row['execution_mode'] ?? 'manual')));
        $rawTarget = trim((string) ($row['target_module'] ?? ''));
        $targetMatches = $rawTarget === $module->name
            || $rawTarget === (string) $module->id
            || strtolower(trim((string) ($row['target_module_name'] ?? ''))) === $module->name;

        return $wfId > 0 && $isActive && $isManual && $mode !== 'disabled' && $targetMatches;
    }

    private function normalizeBadgeColor(string $rawColor): string
    {
        $clean = strtolower(trim(str_replace(['bg-', 'text-', '-lt', '-subtle'], '', $rawColor)));

        return in_array($clean, self::ALLOWED_BADGE_COLORS, true) ? $clean : 'secondary';
    }
}
