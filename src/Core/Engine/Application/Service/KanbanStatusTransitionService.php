<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Contract\KanbanCascadeRollupInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineKanbanSignalsRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Engine\Infrastructure\Repository\SqlEngineKanbanSignalsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Universal Kanban Status Transition Service enforcing fail-closed CBAC, BOLA, state lock checks,
 * and declarative `#19 system_picklists` stage completion semantics.
 */
final readonly class KanbanStatusTransitionService
{
    private ?PDO $pdo;
    private EngineKanbanSignalsRepositoryInterface $repository;
    private ?PermissionGuard $guard;
    private BusinessRecordStateLockGuard $stateLockGuard;

    /**
     * @param array<int, KanbanCascadeRollupInterface>|KanbanCascadeRollupInterface|object|null $rollupHandlers
     */
    public function __construct(
        PDO|EngineKanbanSignalsRepositoryInterface $pdo,
        private object|array|null $rollupHandlers = null,
        ?PermissionGuard $guard = null,
        ?BusinessRecordStateLockGuard $stateLockGuard = null,
        ?EngineKanbanSignalsRepositoryInterface $repository = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->repository = $repository
            ?? ($pdo instanceof EngineKanbanSignalsRepositoryInterface
                ? $pdo
                : new SqlEngineKanbanSignalsRepository($pdo));
        $this->guard = $guard;
        $this->stateLockGuard = $stateLockGuard ?? new BusinessRecordStateLockGuard($this->pdo);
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
        $isIsolated = TierAccessPolicy::hasCompanyIsolationForTable($table)
            || TierAccessPolicy::hasCompanyIsolationForContext($context);
        if (
            !$isIsolated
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

        $cols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];
        $extraSql = '';
        $extraParams = [];
        $this->appendStageSemanticsMutations($cfg, $table, $statusCol, $trimmedStatus, $cols, $extraSql, $extraParams);

        return $this->repository->executeStatusTransitionUpdate(
            $table,
            $statusCol,
            $id,
            $trimmedStatus,
            ['extra_sql' => $extraSql, 'extra_params' => $extraParams]
        );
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
        if ($this->pdo === null) {
            return false;
        }
        $prefix = TierRegistry::extractTablePrefix($table) ?? AppTier::workspace()->prefix();
        $picklistName = trim((string) ($cfg['picklist_name'] ?? $statusCol));
        $picklistId = isset($cfg['picklist_id']) && is_numeric($cfg['picklist_id']) ? (int) $cfg['picklist_id'] : 0;
        $repo = new SqlPicklistSemanticsRepository($this->pdo, $prefix);
        $options = $picklistId > 0
            ? $repo->getOptionsSemanticsById($picklistId, $picklistName)
            : $repo->getOptionsSemantics($picklistName);

        return $options !== [] && (isset($options[$status]) || isset($options[mb_strtolower($status)]));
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
        if ($this->pdo === null) {
            return;
        }
        $prefix = TierRegistry::extractTablePrefix($table) ?? AppTier::workspace()->prefix();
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
        if ($this->pdo === null) {
            return null;
        }
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
        if ($cols === []) {
            return null;
        }

        return (new RecordSecurityRowReader())->fetch($this->pdo, $table, $id, $cols);
    }
}
