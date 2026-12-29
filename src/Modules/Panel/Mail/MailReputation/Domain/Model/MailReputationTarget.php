<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Mail\MailReputation\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain aggregate representing a tracked email domain or sender IP address
 * with rolling security incident telemetry and Panel administrator overrides.
 */
final readonly class MailReputationTarget
{
    public function __construct(
        public int $id,
        public string $targetType,
        public string $targetValue,
        public bool $userTrusted,
        public ReputationStatus $computedStatus,
        public ReputationOverrideMode $adminOverride,
        public ReputationStatus $effectiveStatus,
        public ?string $overrideApprovedAt = null,
        public ?int $overrideApprovedBy = null,
        public ?string $overrideReason = null,
        public ?int $relatedTargetId = null,
        public int $incidentsWindowCount = 0,
        public ?string $lastIncidentAt = null,
        public ?string $lastIncidentSummary = null,
    ) {
    }

    /**
     * Pure domain state-machine calculating `[computedStatus, effectiveStatus]` from rolling
     * incidents within `lookbackDays` and timestamped/permanent administrator overrides.
     *
     * @return array{computed: ReputationStatus, effective: ReputationStatus, overrideExpired: bool}
     */
    public static function evaluateStatuses(
        bool $userTrusted,
        int $incidentsInLookbackWindow,
        ReputationOverrideMode $overrideMode,
        ?string $overrideApprovedAt,
        ?string $latestIncidentAt
    ): array {
        $computed = $userTrusted ? ReputationStatus::Trusted : ReputationStatus::Neutral;
        if ($incidentsInLookbackWindow > 0) {
            $computed = ReputationStatus::Untrusted;
        }

        $effective = $computed;
        $overrideExpired = false;
        if ($overrideMode === ReputationOverrideMode::ForceBlocked) {
            $effective = ReputationStatus::Blocked;
        } elseif ($overrideMode === ReputationOverrideMode::PermanentTrusted) {
            $effective = ReputationStatus::Trusted;
        } elseif ($overrideMode === ReputationOverrideMode::TimestampedTrusted) {
            $hasPostOverrideIncident = $latestIncidentAt !== null
                && $overrideApprovedAt !== null
                && strtotime($latestIncidentAt) > strtotime($overrideApprovedAt);
            if ($hasPostOverrideIncident) {
                $computed = ReputationStatus::Untrusted;
                $effective = ReputationStatus::Untrusted;
                $overrideExpired = true;
            } else {
                $effective = ReputationStatus::Trusted;
            }
        }

        return [
            'computed'        => $computed,
            'effective'       => $effective,
            'overrideExpired' => $overrideExpired,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            targetType: (string) ($row['target_type'] ?? 'domain'),
            targetValue: (string) ($row['target_value'] ?? ''),
            userTrusted: (bool) ($row['user_trusted'] ?? false),
            computedStatus: ReputationStatus::tryFrom((string) ($row['computed_status'] ?? ''))
                ?? ReputationStatus::Neutral,
            adminOverride: ReputationOverrideMode::tryFrom((string) ($row['admin_override'] ?? ''))
                ?? ReputationOverrideMode::None,
            effectiveStatus: ReputationStatus::tryFrom((string) ($row['effective_status'] ?? ''))
                ?? ReputationStatus::Neutral,
            overrideApprovedAt: isset($row['override_approved_at']) ? (string) $row['override_approved_at'] : null,
            overrideApprovedBy: isset($row['override_approved_by']) ? (int) $row['override_approved_by'] : null,
            overrideReason: isset($row['override_reason']) ? (string) $row['override_reason'] : null,
            relatedTargetId: isset($row['related_target_id']) ? (int) $row['related_target_id'] : null,
            incidentsWindowCount: (int) ($row['incidents_window_count'] ?? 0),
            lastIncidentAt: isset($row['last_incident_at']) ? (string) $row['last_incident_at'] : null,
            lastIncidentSummary: isset($row['last_incident_summary']) ? (string) $row['last_incident_summary'] : null,
        );
    }
}
