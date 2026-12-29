<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Mail\MailReputation\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Mail\MailReputation\Domain\Model\MailReputationTarget;
use App\Modules\Panel\Mail\MailReputation\Domain\Model\ReputationOverrideMode;
use App\Modules\Panel\Mail\MailReputation\Domain\Model\ReputationStatus;

/**
 * Persistence contract for `#58 mail_reputation` targets and `#59 mail_reputation_events` 1:M audit history.
 */
interface MailReputationRepositoryInterface
{
    public function findTarget(string $targetType, string $targetValue): ?MailReputationTarget;

    /** Resolves an active Control-Plane (`p_`) administrator override when evaluating from `h_`/`c_`. */
    public function findGlobalOverrideTarget(string $targetType, string $targetValue): ?MailReputationTarget;

    /**
     * @param array{
     *     actorUserId?: int,
     *     relatedTargetId?: ?int,
     *     incidentsWindowCount?: int,
     *     lastIncidentAt?: ?string,
     *     lastIncidentSummary?: ?string,
     *     overrideApprovedAt?: ?string,
     *     overrideApprovedBy?: ?int,
     *     overrideReason?: ?string
     * } $meta
     */
    public function upsertTarget(
        string $targetType,
        string $targetValue,
        bool $userTrusted,
        ReputationStatus $computedStatus,
        ReputationOverrideMode $adminOverride,
        ReputationStatus $effectiveStatus,
        array $meta = [],
    ): int;

    /**
     * @param array{
     *     mailboxId?: ?int,
     *     sourceEmail?: ?string,
     *     messageUid?: ?string,
     *     details?: array<string, mixed>,
     *     occurredAt?: ?string
     * } $context
     */
    public function appendEvent(
        int $reputationId,
        string $eventType,
        string $severity,
        string $summary,
        int $actorUserId = 1,
        array $context = [],
    ): int;

    /**
     * Counts negative security events within the rolling lookback window and returns the latest timestamp.
     *
     * @return array{count: int, latestAt: string|null, latestSummary: string|null}
     */
    public function getNegativeIncidentStats(int $reputationId, int $lookbackDays): array;
}
