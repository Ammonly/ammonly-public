<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Kanban;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Application\Dto\EngineViewScopeDto;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Process\Domain\Model\ModuleProcessConfig;
use App\Core\Process\Domain\Model\StageOptionMetadata;
use App\Core\Process\Infrastructure\Repository\SqlProcessMetadataRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Enriches Kanban board payloads with process metadata, monetary/weighted sums, pagination,
 * terminal dock zones, and Momentum/SLA indicators while gating financial fields via `canField('read')`.
 *
 * @package App\Core\Engine\Application\Service\Kanban
 */
final readonly class KanbanProcessBoardEnricher
{
    private string $tablePrefix;
    private KanbanBatchSignalsLoader $signalsLoader;
    private ?PermissionGuard $guard;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?KanbanBatchSignalsLoader $signalsLoader = null,
        ?PermissionGuard $guard = null,
    ) {
        $resolved = $tablePrefix !== null && TierRegistry::isValidPrefix((string) (trim($tablePrefix)))
            ? trim($tablePrefix)
            : trim((new TierPrefixResolver())->resolvePrefix());
        $this->tablePrefix = TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
        $this->signalsLoader = $signalsLoader ?? new KanbanBatchSignalsLoader($pdo, $this->tablePrefix);
        $this->guard = $guard;
    }

    /**
     * @param array<string, mixed>      $boardData Base payload from `KanbanBoardQueryService`.
     * @param array<string, mixed>|null $modConfig Module table config (`table`, `status_col`, `mod_id`).
     * @return array<string, mixed>
     */
    public function enrichBoardPayload(
        array $boardData,
        ?array $modConfig,
        EngineViewScopeDto $scope,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): array {
        $activeGuard = $guard ?? $this->guard;
        $table = (string) ($modConfig['table'] ?? '');
        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($table))) ?? $this->tablePrefix;
        $procRepo = new SqlProcessMetadataRepository($this->pdo, $prefix);
        $procConfig = $procRepo->findModuleProcessConfig($scope->targetModule, $prefix);
        $statusField = (string) ($boardData['status_field'] ?? $procConfig->stageField ?? 'status');
        $stageMap = $procRepo->findStageOptions($scope->targetModule, $statusField, $prefix);

        $rawColumns = is_array($boardData['columns'] ?? null) ? $boardData['columns'] : [];
        $allCardIds = $this->collectCardIds($rawColumns);
        $rawRowMap = $table !== '' ? $this->signalsLoader->fetchRawRowsById($table, $allCardIds) : [];
        $fieldVis = $this->resolveFinancialFieldVisibility($procConfig, $scope->targetModule, $context, $activeGuard);
        $maps = [
            'rawRowMap'         => $rawRowMap,
            'allowedParentIds'  => $scope->hasParentScope()
                ? $this->signalsLoader->resolveParentScopedIds($table, $scope, $prefix, $rawRowMap)
                : null,
            'futureFollowupIds' => $this->signalsLoader->fetchRecordIdsWithPlannedFollowup(
                $scope->targetModule, $allCardIds, $prefix
            ),
            'checklistPctMap'   => $this->signalsLoader->fetchBatchChecklistPercentages(
                $scope->targetModule, $allCardIds, $prefix
            ),
            'fieldVis'          => $fieldVis,
        ];

        $enrichedColumns = [];
        $dockColumns = [];
        $totalCards = 0;

        foreach ($rawColumns as $col) {
            $colKey = (string) ($col['key'] ?? '');
            $built = $this->buildEnrichedColumn($col, $stageMap[$colKey] ?? null, $procConfig, $scope, $maps);
            $totalCards += (int) $built['count'];
            if ($built['is_dock_zone']) {
                $dockColumns[] = $built;
            } else {
                $enrichedColumns[] = $built;
            }
        }

        $boardData['scope'] = $scope->toArray();
        $boardData['process_config'] = $procConfig?->toArray();
        $boardData['columns'] = $enrichedColumns;
        $boardData['dock_columns'] = $dockColumns;
        $boardData['total_cards'] = $totalCards;

        return $boardData;
    }

    /**
     * Evaluates read access for financial process fields (fails closed when context or guard is absent).
     *
     * @return array{amount: bool, weighted: bool, probability: bool, currency: bool}
     */
    private function resolveFinancialFieldVisibility(
        ?ModuleProcessConfig $procConfig,
        string $module,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
    ): array {
        if ($context === null || !$context->isAuthenticated() || $guard === null) {
            return ['amount' => false, 'weighted' => false, 'probability' => false, 'currency' => false];
        }
        $canField = static fn(?string $field): bool => $field !== null
            && $field !== ''
            && $guard->canField($context, $module, $field, 'read');

        return [
            'amount'      => $canField($procConfig?->amountField),
            'weighted'    => $canField($procConfig?->weightedAmountField),
            'probability' => $canField($procConfig?->probabilityField),
            'currency'    => $canField($procConfig?->currencyField),
        ];
    }

    /**
     * @param array<string, mixed> $col
     * @param array<string, mixed> $maps
     * @return array<string, mixed>
     */
    private function buildEnrichedColumn(
        array $col,
        ?StageOptionMetadata $stageMeta,
        ?ModuleProcessConfig $procConfig,
        EngineViewScopeDto $scope,
        array $maps,
    ): array {
        $items = is_array($col['items'] ?? null) ? $col['items'] : [];
        /** @var array{amount: bool, weighted: bool, probability: bool, currency: bool} $fieldVis */
        $fieldVis = $maps['fieldVis'];
        $filtered = [];
        $metrics = [
            'amount'   => 0.0,
            'weighted' => 0.0,
            'currency' => $fieldVis['currency'] ? ($scope->currency ?? '') : '',
        ];

        foreach ($items as $card) {
            $id = (int) ($card['id'] ?? 0);
            $rawRow = $maps['rawRowMap'][$id] ?? [];
            if (!$this->matchesScopeFilters($id, $rawRow, $procConfig, $scope, $maps['allowedParentIds'])) {
                continue;
            }
            $enrichedCard = $this->enrichSingleCard($card, $rawRow, $stageMeta, $procConfig, $maps);
            $this->accumulateCardMetrics($enrichedCard, $fieldVis, $metrics);
            $filtered[] = $enrichedCard;
        }

        $totalInCol = count($filtered);
        $offset = ($scope->columnKey === null || $scope->columnKey === (string) ($col['key'] ?? ''))
            ? $scope->columnOffset
            : 0;
        $pagedItems = array_slice($filtered, $offset, $scope->limitPerColumn);

        return array_merge($col, [
            'stage_category'              => $stageMeta->stageCategory ?? StageOptionMetadata::CATEGORY_OPEN,
            'default_probability'         => $fieldVis['probability'] ? $stageMeta?->defaultProbability : null,
            'sla_max_hours'               => $stageMeta?->slaMaxHours,
            'requires_reason_picklist_id' => $stageMeta?->requiresReasonPicklistId,
            'stage_hint'                  => $stageMeta?->stageHint,
            'is_dock_zone'                => $stageMeta?->isDockZoneStage() ?? false,
            'count'                       => $totalInCol,
            'sum_amount'                  => $fieldVis['amount'] ? round($metrics['amount'], 2) : 0.0,
            'sum_weighted_amount'         => $fieldVis['weighted'] ? round($metrics['weighted'], 2) : 0.0,
            'currency'                    => $metrics['currency'],
            'has_more'                    => ($offset + count($pagedItems)) < $totalInCol,
            'next_offset'                 => $offset + count($pagedItems),
            'items'                       => $pagedItems,
        ]);
    }

    /**
     * @param array<string, mixed>                                                   $card
     * @param array{amount: bool, weighted: bool, probability: bool, currency: bool} $fieldVis
     * @param array{amount: float, weighted: float, currency: string}                $metrics
     */
    private function accumulateCardMetrics(array $card, array $fieldVis, array &$metrics): void
    {
        if ($fieldVis['amount'] && isset($card['amount'])) {
            $metrics['amount'] += (float) $card['amount'];
        }
        if ($fieldVis['weighted'] && isset($card['weighted_amount'])) {
            $metrics['weighted'] += (float) $card['weighted_amount'];
        }
        if ($fieldVis['currency'] && $metrics['currency'] === '' && !empty($card['currency'])) {
            $metrics['currency'] = (string) $card['currency'];
        }
    }

    /**
     * @param array<string, mixed> $card
     * @param array<string, mixed> $rawRow
     * @param array<string, mixed> $maps
     * @return array<string, mixed>
     */
    private function enrichSingleCard(
        array $card,
        array $rawRow,
        ?StageOptionMetadata $stageMeta,
        ?ModuleProcessConfig $procConfig,
        array $maps,
    ): array {
        $id = (int) ($card['id'] ?? 0);
        $isTerminal = $stageMeta?->isTerminal() ?? false;
        /** @var array{amount: bool, weighted: bool, probability: bool, currency: bool} $fieldVis */
        $fieldVis = $maps['fieldVis'];

        $amount = (
            $fieldVis['amount']
            && $procConfig?->amountField !== null
            && isset($rawRow[$procConfig->amountField])
        )
            ? round((float) $rawRow[$procConfig->amountField], 2)
            : null;
        $weighted = (
            $fieldVis['weighted']
            && $procConfig?->weightedAmountField !== null
            && isset($rawRow[$procConfig->weightedAmountField])
        )
            ? round((float) $rawRow[$procConfig->weightedAmountField], 2)
            : null;
        $resolvedProb = ($procConfig?->probabilityField !== null && isset($rawRow[$procConfig->probabilityField]))
            ? (int) $rawRow[$procConfig->probabilityField]
            : $stageMeta?->defaultProbability;
        $prob = $fieldVis['probability'] ? $resolvedProb : null;
        $currency = (
            $fieldVis['currency']
            && $procConfig?->currencyField !== null
            && !empty($rawRow[$procConfig->currencyField])
        )
            ? (string) $rawRow[$procConfig->currencyField]
            : null;

        [$slaElapsedHours, $slaBreached] = $this->computeSlaState($rawRow, $stageMeta, $procConfig, $isTerminal);
        $hasFutureEvent = isset($maps['futureFollowupIds'][$id]);
        $chkPct = $maps['checklistPctMap'][$id] ?? $card['progress'] ?? null;

        return array_merge($card, [
            'amount'            => $amount,
            'weighted_amount'   => $weighted,
            'probability'       => $prob,
            'currency'          => $currency,
            'progress'          => $chkPct,
            'no_next_step'      => !$isTerminal && !$hasFutureEvent,
            'sla_breached'      => $slaBreached,
            'sla_hours_elapsed' => $slaElapsedHours,
        ]);
    }

    /**
     * @param array<string, mixed> $rawRow
     * @return array{0: int|null, 1: bool}
     */
    private function computeSlaState(
        array $rawRow,
        ?StageOptionMetadata $stageMeta,
        ?ModuleProcessConfig $procConfig,
        bool $isTerminal,
    ): array {
        if ($isTerminal || $stageMeta?->slaMaxHours === null || $stageMeta->slaMaxHours <= 0) {
            return [null, false];
        }
        $tsCol = $procConfig->stageEnteredAtField ?? 'updated_at';
        $rawTs = (string) ($rawRow[$tsCol] ?? $rawRow['updated_at'] ?? $rawRow['created_at'] ?? '');
        $enteredUnix = $rawTs !== '' ? strtotime($rawTs) : false;
        if ($enteredUnix === false) {
            return [null, false];
        }
        $hours = max(0, (int) floor((time() - $enteredUnix) / 3600));

        return [$hours, $hours > $stageMeta->slaMaxHours];
    }

    /**
     * @param array<string, mixed>  $rawRow
     * @param array<int, true>|null $allowedParentIds
     */
    private function matchesScopeFilters(
        int $id,
        array $rawRow,
        ?ModuleProcessConfig $procConfig,
        EngineViewScopeDto $scope,
        ?array $allowedParentIds,
    ): bool {
        $parentOk = $allowedParentIds === null || isset($allowedParentIds[$id]);
        $typeCol = $procConfig?->pipelineTypeField;
        $typeOk = $scope->pipelineType === null
            || $typeCol === null
            || empty($rawRow[$typeCol])
            || (string) $rawRow[$typeCol] === $scope->pipelineType;
        $currCol = $procConfig?->currencyField;
        $currOk = $scope->currency === null
            || $currCol === null
            || empty($rawRow[$currCol])
            || strtoupper((string) $rawRow[$currCol]) === strtoupper($scope->currency);

        return $parentOk && $typeOk && $currOk;
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @return list<int>
     */
    private function collectCardIds(array $columns): array
    {
        $ids = [];
        foreach ($columns as $col) {
            foreach ($col['items'] ?? [] as $item) {
                $id = (int) ($item['id'] ?? 0);
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_values($ids);
    }
}
