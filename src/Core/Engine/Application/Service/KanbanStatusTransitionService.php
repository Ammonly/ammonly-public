<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Contract\KanbanCascadeRollupInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Universal Kanban Status Transition Service enforcing fail-closed CBAC, BOLA, state lock checks,
 * and declarative `#19 system_picklists` stage completion semantics.
 */
final readonly class KanbanStatusTransitionService
{
    private ?PermissionGuard $guard;
    private BusinessRecordStateLockGuard $stateLockGuard;

    /**
     * @param array<int, KanbanCascadeRollupInterface>|KanbanCascadeRollupInterface|object|null $rollupHandlers
     */
    public function __construct(
        private PDO $pdo,
        private object|array|null $rollupHandlers = null,
        ?PermissionGuard $guard = null,
        ?BusinessRecordStateLockGuard $stateLockGuard = null,
    ) {
        $this->guard = $guard;
        $this->stateLockGuard = $stateLockGuard ?? new BusinessRecordStateLockGuard();
    }

    /**
     * @param array<string, mixed> $config
     * @return array{success: bool, rollup: array<string, mixed>}
     */
    public function updateStatus(
        array $config,
        string $module,
        int $id,
        string $newStatus,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): array {
        $activeGuard = $guard ?? $this->guard;
        $table = (string) ($config['table'] ?? '');
        $statusCol = (string) ($config['status_col'] ?? '');
        if (
            $context === null
            || $activeGuard === null
            || !SqlIdentifierValidator::isValid($table)
            || !SqlIdentifierValidator::isValid($statusCol)
            || $id <= 0
            || !$this->canTransitionRecord($table, $module, $statusCol, $id, $newStatus, $context, $activeGuard)
        ) {
            return ['success' => false, 'rollup' => []];
        }
        $activeGuard->assertOperationMfaStepUp($context, $module, 'edit');
        if (!$this->applyStatusUpdate($config, $id, $newStatus)) {
            return ['success' => false, 'rollup' => []];
        }

        return ['success' => true, 'rollup' => $this->cascadeProgressRollup($module, $id)];
    }

    /** @return array<string, mixed> */
    public function cascadeProgressRollup(string $module, int $recordId): array
    {
        if ($this->rollupHandlers === null) {
            return ['cascaded' => false];
        }
        $handlers = is_array($this->rollupHandlers) ? $this->rollupHandlers : [$this->rollupHandlers];
        foreach ($handlers as $handler) {
            if ($handler instanceof KanbanCascadeRollupInterface && $handler->supports($module)) {
                return $handler->cascadeRollup($recordId);
            }
        }

        return ['cascaded' => false];
    }

    private function canTransitionRecord(
        string $table,
        string $module,
        string $statusCol,
        int $id,
        string $newStatus,
        PermissionContext $context,
        PermissionGuard $activeGuard
    ): bool {
        if (!$this->passesTransitionBoundaryChecks($table, $module, $statusCol, $context, $activeGuard)) {
            return false;
        }
        $row = $this->fetchTargetRecord($table, $id);

        return $row !== null
            && $this->isRowMutableInTenantScope(
                $table,
                $module,
                $row,
                [$statusCol => trim($newStatus)],
                $context,
                $activeGuard
            )
            && $activeGuard->canRecord($context, $row + ['module_name' => $module], 'edit');
    }

    private function passesTransitionBoundaryChecks(
        string $table,
        string $module,
        string $statusCol,
        PermissionContext $context,
        PermissionGuard $activeGuard
    ): bool {
        if (!$context->isAuthenticated() || !$this->isTableInActorTier($table, $context)) {
            return false;
        }
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($module, $context);
        } catch (PermissionDeniedException) {
            return false;
        }

        return $activeGuard->canView($context, $module, $module)
            && $activeGuard->canAction($context, 'edit', $module)
            && $activeGuard->canField($context, $module, $statusCol, 'write');
    }

    private function isTableInActorTier(string $table, PermissionContext $context): bool
    {
        if ($context->actorTierId === AppTier::from('panel')->tierId()) {
            return true;
        }
        $tier = AppTier::tryFromTierId($context->actorTierId);

        return $tier !== null && str_starts_with($table, $tier->prefix());
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $proposedChanges
     */
    private function isRowMutableInTenantScope(
        string $table,
        string $module,
        array $row,
        array $proposedChanges,
        PermissionContext $context,
        PermissionGuard $activeGuard
    ): bool {
        $lockReason = $this->stateLockGuard->detectMutationBlockReason(
            $module,
            $row,
            'edit',
            $proposedChanges,
            [],
            $context,
            $activeGuard
        );
        if ((int) ($row['special_access'] ?? 1) !== 1 || $lockReason !== null) {
            return false;
        }
        $helpdesk = AppTier::helpdesk();
        $isHd = TierRegistry::extractTablePrefix($table) === $helpdesk->prefix()
            || $context->actorTierId === $helpdesk->tierId();
        if (
            !$isHd
            || $activeGuard->canView($context, 'all_companies', $module)
            || !array_key_exists('company_id', $row)
        ) {
            return true;
        }

        return $context->actorCompanyId !== null
            && $context->actorCompanyId > 0
            && (int) $row['company_id'] === $context->actorCompanyId;
    }

    /** @param array<string, mixed> $cfg */
    private function applyStatusUpdate(array $cfg, int $id, string $newStatus): bool
    {
        $table = (string) ($cfg['table'] ?? '');
        $statusCol = (string) ($cfg['status_col'] ?? '');
        $trimmedStatus = trim($newStatus);
        if (
            !SqlIdentifierValidator::isValid($table)
            || !SqlIdentifierValidator::isValid($statusCol)
            || $id <= 0
            || $trimmedStatus === ''
            || !$this->isAllowedPicklistStatus($cfg, $table, $statusCol, $trimmedStatus)
        ) {
            return false;
        }

        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $safeTable = SqlIdentifierValidator::quote($table);
        $safeCol = SqlIdentifierValidator::quote($statusCol);
        $where = ['`id` = :id'];
        if (isset($cols['special_access'])) {
            $where[] = '`special_access` = 1';
        }
        if (isset($cols['is_locked'])) {
            $where[] = '(`is_locked` = 0 OR `is_locked` IS NULL)';
        }
        $whereSql = implode(' AND ', $where);

        $sql = "UPDATE {$safeTable} SET {$safeCol} = :status";
        $params = [':status' => $trimmedStatus, ':id' => $id];
        $this->appendStageSemanticsMutations($cfg, $table, $statusCol, $trimmedStatus, $cols, $sql, $params);
        $sql .= " WHERE {$whereSql}";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            error_log('[KanbanStatusTransitionService::applyStatusUpdate] ' . $e->getMessage());
            $stmtFallback = $this->pdo->prepare("UPDATE {$safeTable} SET {$safeCol} = :status WHERE {$whereSql}");
            $stmtFallback->execute([':status' => $trimmedStatus, ':id' => $id]);

            return $stmtFallback->rowCount() > 0;
        }
    }

    /** @param array<string, mixed> $cfg */
    private function isAllowedPicklistStatus(
        array $cfg,
        string $table,
        string $statusCol,
        string $status
    ): bool {
        if (isset($cfg['allowed_statuses']) && is_array($cfg['allowed_statuses']) && $cfg['allowed_statuses'] !== []) {
            return in_array($status, $cfg['allowed_statuses'], true);
        }

        $prefix = TierRegistry::extractTablePrefix($table) ?? AppTier::crm()->prefix();
        $picklistName = trim((string) ($cfg['picklist_name'] ?? $statusCol));
        $picklistId = isset($cfg['picklist_id']) && is_numeric($cfg['picklist_id']) ? (int) $cfg['picklist_id'] : 0;
        $repo = new SqlPicklistSemanticsRepository($this->pdo, $prefix);
        $options = $picklistId > 0
            ? $repo->getOptionsSemanticsById($picklistId, $picklistName)
            : $repo->getOptionsSemantics($picklistName);
        if ($options === []) {
            return false;
        }

        return isset($options[$status]) || isset($options[mb_strtolower($status)]);
    }

    /**
     * @param array<string, mixed> $cfg
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $params
     */
    private function appendStageSemanticsMutations(
        array $cfg,
        string $table,
        string $statusCol,
        string $newStatus,
        array $cols,
        string &$sql,
        array &$params
    ): void {
        $prefix = TierRegistry::extractTablePrefix($table) ?? AppTier::crm()->prefix();
        $picklistName = trim((string) ($cfg['picklist_name'] ?? $statusCol));
        $opt = (new SqlPicklistSemanticsRepository($this->pdo, $prefix))
            ->getOptionSemantics($picklistName, $newStatus);
        if ($opt === null) {
            return;
        }

        $progressCol = trim((string) ($cfg['progress_col'] ?? 'progress'));
        $completedAtCol = trim((string) ($cfg['completed_at_col'] ?? 'actual_end_date'));
        $role = (string) ($opt['meta']['progress_role'] ?? '');
        $isCompleted = $role === 'completed'
            || ($opt['stage_category'] === 'won' && ($opt['default_probability'] ?? null) === 100);
        $isInitial = $role === 'initial'
            || ($opt['stage_category'] === 'open' && ($opt['default_probability'] ?? null) === 0);

        if ($isCompleted && isset($cols[$progressCol]) && SqlIdentifierValidator::isValid($progressCol)) {
            $quotedProg = SqlIdentifierValidator::quote($progressCol);
            $sql .= ", {$quotedProg} = :prog";
            $params[':prog'] = (int) ($opt['meta']['max_progress'] ?? $opt['default_probability'] ?? 100);
            if (isset($cols[$completedAtCol]) && SqlIdentifierValidator::isValid($completedAtCol)) {
                $quotedEnd = SqlIdentifierValidator::quote($completedAtCol);
                $sql .= ", {$quotedEnd} = COALESCE({$quotedEnd}, :now)";
                $params[':now'] = date('Y-m-d H:i:s');
            }
        } elseif ($isInitial && isset($cols[$progressCol]) && SqlIdentifierValidator::isValid($progressCol)) {
            $quotedProg = SqlIdentifierValidator::quote($progressCol);
            $sql .= ", {$quotedProg} = :prog";
            $params[':prog'] = (int) ($opt['meta']['min_progress'] ?? $opt['default_probability'] ?? 0);
        }
    }

    /** @return array<string, mixed>|null */
    private function fetchTargetRecord(string $table, int $id): ?array
    {
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
        if ($cols === []) {
            return null;
        }
        $safeTable = SqlIdentifierValidator::quote($table);
        $colSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
        $stmt = $this->pdo->prepare("SELECT {$colSql} FROM {$safeTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }
}
