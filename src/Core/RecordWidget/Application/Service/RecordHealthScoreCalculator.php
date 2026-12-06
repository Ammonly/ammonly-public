<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Service\Kanban\KanbanBatchSignalsLoader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Process\Domain\Model\ModuleProcessConfig;
use App\Core\Process\Domain\Model\StageOptionMetadata;
use App\Core\Process\Infrastructure\Repository\SqlProcessMetadataRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Computes a zero-hardcoding `0–100` Record Health Score driven by `widget_params.weights`:
 *  1. Activity recency (`activity_recency`)
 *  2. Planned follow-up task presence (`planned_followup`)
 *  3. Checklist weighted completion (`checklist_progress`)
 *  4. Stage SLA compliance (`sla_compliance`)
 *  5. Key field completeness (`field_completeness`)
 *
 * @package App\Core\RecordWidget\Application\Service
 */
final readonly class RecordHealthScoreCalculator
{
    private const array DEFAULT_WEIGHTS = [
        'activity_recency'   => 25,
        'planned_followup'   => 25,
        'checklist_progress' => 20,
        'sla_compliance'     => 15,
        'field_completeness' => 15,
    ];

    private string $defaultPrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $defaultPrefix = null,
    ) {
        $this->defaultPrefix = $this->resolveActivePrefix($defaultPrefix, false);
    }

    /**
     * Evaluates health score (`0..100`), grade (`healthy` | `warning` | `critical`), and sub-scores.
     *
     * Accepts either `calculate($module, $record, $widgetParams, $prefix)` or
     * `calculate($module, $record, $prefix)` for direct controller invocation.
     *
     * @param array<string, mixed>        $record
     * @param array<string, mixed>|string $widgetParams
     * @return array{
     *     score: int,
     *     grade: string,
     *     badge_color: string,
     *     has_planned_followup: bool,
     *     sla_breached: bool,
     *     breakdown: array<string, int>
     * }
     */
    public function calculate(
        string $moduleName,
        array $record,
        array|string $widgetParams = [],
        ?string $tablePrefix = null,
    ): array {
        $resolvedParams = is_array($widgetParams) ? $widgetParams : [];
        $explicitPrefix = is_string($widgetParams) ? $widgetParams : $tablePrefix;
        $mod = strtolower(trim($moduleName));
        $id = (int) ($record['id'] ?? 0);
        $prefix = $this->resolveActivePrefix($explicitPrefix);

        $procRepo = new SqlProcessMetadataRepository($this->pdo, $prefix);
        $procConfig = $procRepo->findModuleProcessConfig($mod, $prefix);
        $stageMeta = $this->resolveCurrentStageMeta($procRepo, $procConfig, $mod, $record, $prefix);
        $isTerminal = $stageMeta?->isTerminal() ?? false;

        $hasFollowup = $isTerminal || $this->hasFutureFollowup($mod, $id, $prefix);
        $checklistPct = $this->pdo !== null ? $procRepo->computeChecklistWeightedCompletion($mod, $id, $prefix) : null;
        [$slaScore, $slaBreached] = $this->scoreSlaCompliance($record, $stageMeta, $procConfig, $isTerminal);

        $effectiveParams = array_replace_recursive($this->loadSettingsHealthConfig($prefix), $resolvedParams);
        $breakdown = [
            'activity_recency'   => $this->scoreActivityRecency($record, $isTerminal),
            'planned_followup'   => $hasFollowup ? 100 : 0,
            'checklist_progress' => $checklistPct ?? 100,
            'sla_compliance'     => $slaScore,
            'field_completeness' => $this->scoreFieldCompleteness($record, $procConfig, $effectiveParams),
        ];

        $score = $this->combineWeightedScore($breakdown, $effectiveParams['weights'] ?? null);
        $healthyMin = max(1, min(100, (int) ($effectiveParams['healthy_threshold'] ?? 75)));
        $warningMin = max(0, min($healthyMin - 1, (int) ($effectiveParams['warning_threshold'] ?? 45)));
        [$grade, $color] = match (true) {
            $score >= $healthyMin => ['healthy', 'success'],
            $score >= $warningMin => ['warning', 'warning'],
            default               => ['critical', 'danger'],
        };

        return [
            'score'                => $score,
            'grade'                => $grade,
            'badge_color'          => $color,
            'has_planned_followup' => $hasFollowup,
            'sla_breached'         => $slaBreached,
            'breakdown'            => $breakdown,
        ];
    }

    /**
     * @param array<string, mixed> $record
     */
    private function resolveCurrentStageMeta(
        SqlProcessMetadataRepository $repo,
        ?ModuleProcessConfig $cfg,
        string $mod,
        array $record,
        string $prefix,
    ): ?StageOptionMetadata {
        $stageField = $cfg->stageField ?? (isset($record['status']) ? 'status' : null);
        $stageVal = $stageField !== null ? trim((string) ($record[$stageField] ?? '')) : '';
        if ($stageField === null || $stageVal === '') {
            return null;
        }
        $options = $repo->findStageOptions($mod, $stageField, $prefix);

        return $options[$stageVal] ?? null;
    }

    private function hasFutureFollowup(string $mod, int $id, string $prefix): bool
    {
        if ($this->pdo === null || $mod === '' || $id <= 0) {
            return false;
        }
        $loader = new KanbanBatchSignalsLoader($this->pdo, $prefix);
        $matched = $loader->fetchRecordIdsWithPlannedFollowup($mod, [$id], $prefix);

        return isset($matched[$id]);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function scoreActivityRecency(array $record, bool $isTerminal): int
    {
        if ($isTerminal) {
            return 100;
        }
        $raw = (string) ($record['updated_at'] ?? $record['created_at'] ?? '');
        $ts = $raw !== '' ? strtotime($raw) : false;
        if ($ts === false) {
            return 75;
        }
        $days = max(0.0, (time() - $ts) / 86400.0);

        return match (true) {
            $days <= 3.0  => 100,
            $days <= 7.0  => 80,
            $days <= 14.0 => 55,
            $days <= 30.0 => 25,
            default       => 0,
        };
    }

    /**
     * @param array<string, mixed> $record
     * @return array{0: int, 1: bool}
     */
    private function scoreSlaCompliance(
        array $record,
        ?StageOptionMetadata $stageMeta,
        ?ModuleProcessConfig $procConfig,
        bool $isTerminal,
    ): array {
        $maxHours = $stageMeta?->slaMaxHours;
        if ($isTerminal || $maxHours === null || $maxHours <= 0) {
            return [100, false];
        }
        $col = $procConfig->stageEnteredAtField ?? 'updated_at';
        $raw = (string) ($record[$col] ?? $record['updated_at'] ?? $record['created_at'] ?? '');
        $ts = $raw !== '' ? strtotime($raw) : false;
        if ($ts === false) {
            return [100, false];
        }
        $ratio = max(0.0, ((time() - $ts) / 3600.0) / $maxHours);
        $score = match (true) {
            $ratio <= 0.5  => 100,
            $ratio <= 0.85 => 75,
            $ratio <= 1.0  => 50,
            default        => 0,
        };

        return [$score, $ratio > 1.0];
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $widgetParams
     */
    private function scoreFieldCompleteness(
        array $record,
        ?ModuleProcessConfig $procConfig,
        array $widgetParams,
    ): int {
        $configured = is_array($widgetParams['key_fields'] ?? null) ? $widgetParams['key_fields'] : [];
        $fields = $configured !== []
            ? array_values(array_filter($configured, 'is_string'))
            : array_values(array_filter([
                $procConfig?->stageField,
                $procConfig?->amountField,
                $procConfig?->closeDateField,
                'owner',
            ]));
        $presentInRecord = array_values(array_filter(
            $fields,
            static fn(string $f): bool => array_key_exists($f, $record)
        ));
        if ($presentInRecord === []) {
            return 100;
        }
        $filled = 0;
        foreach ($presentInRecord as $f) {
            $val = $record[$f];
            if ($val !== null && trim((string) $val) !== '') {
                $filled++;
            }
        }

        return (int) round(($filled / count($presentInRecord)) * 100.0);
    }

    /**
     * @param array<string, int> $breakdown
     */
    private function combineWeightedScore(array $breakdown, mixed $rawWeights): int
    {
        $weights = self::DEFAULT_WEIGHTS;
        if (is_array($rawWeights)) {
            foreach (self::DEFAULT_WEIGHTS as $k => $_) {
                if (isset($rawWeights[$k]) && is_numeric($rawWeights[$k])) {
                    $weights[$k] = max(0, (int) $rawWeights[$k]);
                }
            }
        }
        $weightSum = array_sum($weights);
        if ($weightSum <= 0) {
            return 100;
        }
        $weightedTotal = 0.0;
        foreach ($weights as $dim => $w) {
            $weightedTotal += ($breakdown[$dim] ?? 0) * $w;
        }

        return max(0, min(100, (int) round($weightedTotal / $weightSum)));
    }

    /**
     * @return array<string, mixed>
     */
    private function loadSettingsHealthConfig(string $prefix): array
    {
        $setTable = $prefix . 'core_settings_records';
        if ($this->pdo === null || SqlTableSchemaHelper::getTableColumns($this->pdo, $setTable) === []) {
            return [];
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT `setting_value` FROM ' . SqlIdentifierValidator::quote($setTable)
                . " WHERE `setting_key` = 'process.health_score_config' LIMIT 1"
            );
            if ($stmt !== false) {
                $stmt->execute();
                $decoded = json_decode((string) $stmt->fetchColumn(), true);

                return is_array($decoded) ? $decoded : [];
            }
        } catch (PDOException $e) {
            error_log('[RecordHealthScoreCalculator::loadSettingsHealthConfig] ' . $e->getMessage());
        }

        return [];
    }

    private function resolveActivePrefix(?string $tablePrefix, bool $useDefault = true): string
    {
        $candidate = $tablePrefix !== null ? trim($tablePrefix) : '';
        if (TierRegistry::isValidPrefix((string) ($candidate))) {
            return $candidate;
        }
        if ($useDefault && TierRegistry::isValidPrefix((string) ($this->defaultPrefix))) {
            return $this->defaultPrefix;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
    }
}
