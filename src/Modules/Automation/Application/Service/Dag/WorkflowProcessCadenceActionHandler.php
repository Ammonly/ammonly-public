<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Process\Infrastructure\Repository\SqlProcessMetadataRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Domain\Model\WorkflowExecutionContext;
use App\Modules\Automation\Infrastructure\Repository\SqlWorkflowProcessCadenceRepository;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Executes universal Process Automation nodes in `workflows` (`#65`):
 *  1. `assign_round_robin` — assigns record owner by least open workload across any module in the active tier.
 *  2. `cadence_step` — schedules 1:1 follow-up steps (`start_date` + `end_date` + queued `cadence_ref`)
 *     while automatically cancelling queued steps upon inbound email reply or stage transition.
 *
 * @package App\Modules\Automation\Application\Service\Dag
 */
final readonly class WorkflowProcessCadenceActionHandler
{
    private const string DT_FMT = 'Y-m-d H:i:s';

    private string $tablePrefix;
    private SqlWorkflowProcessCadenceRepository $repo;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?SqlWorkflowProcessCadenceRepository $repo = null,
    ) {
        $this->tablePrefix = $this->resolvePrefix($tablePrefix, false);
        $this->repo = $repo ?? new SqlWorkflowProcessCadenceRepository($pdo, $this->tablePrefix);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function executeUniversalRoundRobin(
        WorkflowExecutionContext $execContext,
        array $params = [],
    ): WorkflowExecutionContext {
        $mod = strtolower(trim($execContext->moduleName));
        $recId = (int) ($execContext->recordId ?? ($execContext->currentData['id'] ?? 0));
        $prefix = $this->resolvePrefix($this->tablePrefix);
        $candidates = $mod !== '' ? $this->repo->fetchCandidateUserIds($prefix, $params) : [];
        if ($candidates === []) {
            return $execContext;
        }

        $recTable = $prefix . 'mod_' . $mod . '_records';
        $chosenUserId = $this->repo->pickLeastLoadedUser($mod, $recTable, $candidates, $prefix);
        if ($recId > 0) {
            $this->repo->persistOwnerAssignment($recTable, $recId, $chosenUserId);
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'owner' => $chosenUserId,
        ]));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function executeCadenceStep(
        WorkflowExecutionContext $execContext,
        array $params = [],
    ): WorkflowExecutionContext {
        $mod = strtolower(trim($execContext->moduleName));
        $recId = (int) ($execContext->recordId ?? ($execContext->currentData['id'] ?? 0));
        $prefix = $this->resolvePrefix($this->tablePrefix);
        if ($this->pdo === null || $mod === '' || $recId <= 0) {
            return $execContext;
        }

        $cancelReason = $this->resolveCadenceCancellationReason($prefix, $mod, $recId, $execContext, $params);
        if ($cancelReason !== null) {
            $this->repo->cancelPendingQueueSteps($prefix, $mod, $recId);

            return $execContext->withCurrentData(array_merge($execContext->currentData, [
                'cadence_status' => $cancelReason,
                'cadence_ref'    => "{$mod}:{$recId}",
            ]));
        }

        $days = max(1, min(365, (int) ($params['delay_days'] ?? $params['offset_days'] ?? 2)));
        $startDt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify("+{$days} days")
            ->setTime(9, 0);
        $startAt = $startDt->format(self::DT_FMT);
        $endAt = $startDt->modify('+30 minutes')->format(self::DT_FMT);
        $subject = trim((string) ($params['subject'] ?? 'Cadence Follow-up'));
        $channel = trim((string) ($params['channel'] ?? 'call')) ?: 'call';
        $owner = (int) ($execContext->currentData['owner'] ?? 1);

        $this->repo->insertFollowupCalendarRow($prefix, $mod, $recId, $subject, $startAt, $owner, [
            'end_at'     => $endAt,
            'event_type' => $channel,
        ]);
        $this->repo->enqueueCadenceQueueStep($prefix, $mod, $recId, $subject, $startAt, $owner, $channel);

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'cadence_status'       => 'scheduled',
            'cadence_ref'          => "{$mod}:{$recId}",
            'cadence_scheduled_at' => $startAt,
        ]));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function resolveCadenceCancellationReason(
        string $prefix,
        string $mod,
        int $recId,
        WorkflowExecutionContext $execContext,
        array $params,
    ): ?string {
        $stopOnReply = !array_key_exists('stop_on_reply', $params) || (bool) $params['stop_on_reply'];
        $since = (string) ($params['cadence_started_at'] ?? ($execContext->currentData['created_at'] ?? ''));
        if ($stopOnReply && $this->repo->hasInboundReplySince($prefix, $mod, $recId, $since)) {
            return 'cancelled_on_reply';
        }

        return $this->hasExitedCadenceStage($prefix, $mod, $execContext->currentData, $params)
            ? 'cancelled_on_stage_change'
            : null;
    }

    /**
     * @param array<string, mixed> $recordData
     * @param array<string, mixed> $params
     */
    private function hasExitedCadenceStage(string $prefix, string $mod, array $recordData, array $params): bool
    {
        $procRepo = new SqlProcessMetadataRepository($this->pdo, $prefix);
        $cfg = $procRepo->findModuleProcessConfig($mod, $prefix);
        if ($cfg === null || $cfg->stageField === '') {
            return false;
        }
        $curVal = trim((string) ($recordData[$cfg->stageField] ?? ''));
        $meta = $curVal !== '' ? ($procRepo->findStageOptions($mod, $cfg->stageField, $prefix)[$curVal] ?? null) : null;
        if ($meta !== null && $meta->isTerminal()) {
            return true;
        }
        $expectedStage = trim((string) ($params['expected_stage'] ?? ''));

        return $expectedStage !== '' && $curVal !== '' && $curVal !== $expectedStage;
    }

    private function resolvePrefix(?string $prefix, bool $useDefault = true): string
    {
        $candidate = $prefix !== null ? trim($prefix) : '';
        if (TierRegistry::isValidPrefix((string) ($candidate))) {
            return $candidate;
        }
        if ($useDefault && TierRegistry::isValidPrefix((string) ($this->tablePrefix))) {
            return $this->tablePrefix;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
    }
}
