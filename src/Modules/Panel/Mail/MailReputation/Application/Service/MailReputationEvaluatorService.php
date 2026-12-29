<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Mail\MailReputation\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Mail\MailReputation\Domain\Model\MailReputationTarget;
use App\Modules\Panel\Mail\MailReputation\Domain\Model\ReputationOverrideMode;
use App\Modules\Panel\Mail\MailReputation\Domain\Model\ReputationStatus;
use App\Modules\Panel\Mail\MailReputation\Domain\Repository\MailReputationRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailTrustedSenderService;

/**
 * Evaluates and updates sender Domain & IP reputation (`#58 mail_reputation` + `#59 mail_reputation_events`).
 *
 * Implements rolling-window incident evaluation (`mail.reputation_lookback_days = 90` default),
 * links Domain <-> Sender IP targets, records 1:M audit events, and enforces Panel Timestamped Overrides.
 */
final readonly class MailReputationEvaluatorService
{
    public const int DEFAULT_LOOKBACK_DAYS = 90;
    private const string SQL_TS_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private MailReputationRepositoryInterface $repository,
        private int $lookbackDays = self::DEFAULT_LOOKBACK_DAYS,
    ) {
    }

    /** Records a user's "Always trust sender" click and appends a 1:M audit event. */
    public function recordUserTrust(
        string $domainOrEmail,
        int $actorUserId,
        ?int $mailboxId = null,
        ?string $sourceEmail = null,
        ?string $messageUid = null,
        ?string $senderIp = null,
    ): MailReputationTarget {
        $target = $this->normalizeTarget('auto', $domainOrEmail);
        $ipId = ($senderIp !== null && filter_var($senderIp, FILTER_VALIDATE_IP) !== false)
            ? $this->ensureObservedIpTarget($senderIp, $actorUserId)
            : null;

        $existing = $this->repository->findTarget($target['type'], $target['value']);
        $stats = $existing !== null
            ? $this->repository->getNegativeIncidentStats($existing->id, $this->effectiveLookbackDays())
            : ['count' => 0, 'latestAt' => null, 'latestSummary' => null];

        $overrideMode = $existing !== null ? $existing->adminOverride : ReputationOverrideMode::None;
        $evaluated = MailReputationTarget::evaluateStatuses(
            true,
            $stats['count'],
            $overrideMode,
            $existing?->overrideApprovedAt,
            $stats['latestAt']
        );

        $reputationId = $this->repository->upsertTarget(
            $target['type'], $target['value'], true, $evaluated['computed'], $overrideMode, $evaluated['effective'],
            [
                'actorUserId'          => $actorUserId,
                'relatedTargetId'      => $ipId ?? $existing?->relatedTargetId,
                'incidentsWindowCount' => $stats['count'],
                'lastIncidentAt'       => $stats['latestAt'],
                'lastIncidentSummary'  => $stats['latestSummary'],
                'overrideApprovedAt'   => $existing?->overrideApprovedAt,
                'overrideApprovedBy'   => $existing?->overrideApprovedBy,
                'overrideReason'       => $existing?->overrideReason,
            ]
        );
        $this->repository->appendEvent(
            $reputationId, 'user_trust_added', 'info',
            sprintf('User #%d marked sender (%s) as trusted.', $actorUserId, $sourceEmail ?? $target['value']),
            $actorUserId,
            [
                'mailboxId'   => $mailboxId,
                'sourceEmail' => $sourceEmail,
                'messageUid'  => $messageUid,
                'details'     => ['sender_ip' => $senderIp],
            ]
        );

        return $this->repository->findTarget($target['type'], $target['value'])
            ?? new MailReputationTarget(
                $reputationId, $target['type'], $target['value'], true,
                $evaluated['computed'], $overrideMode, $evaluated['effective']
            );
    }

    /** Revokes user-initiated image trust on a domain or email target. */
    public function revokeUserTrust(string $domainOrEmail, int $actorUserId): void
    {
        $target = $this->normalizeTarget('auto', $domainOrEmail);
        $existing = $this->repository->findTarget($target['type'], $target['value']);
        if ($existing === null) {
            return;
        }
        $stats = $this->repository->getNegativeIncidentStats($existing->id, $this->effectiveLookbackDays());
        $evaluated = MailReputationTarget::evaluateStatuses(
            false, $stats['count'], $existing->adminOverride, $existing->overrideApprovedAt, $stats['latestAt']
        );
        $this->repository->upsertTarget(
            $existing->targetType, $existing->targetValue, false,
            $evaluated['computed'], $existing->adminOverride, $evaluated['effective'],
            [
                'actorUserId'          => $actorUserId,
                'relatedTargetId'      => $existing->relatedTargetId,
                'incidentsWindowCount' => $stats['count'],
                'lastIncidentAt'       => $stats['latestAt'],
                'lastIncidentSummary'  => $stats['latestSummary'],
                'overrideApprovedAt'   => $existing->overrideApprovedAt,
                'overrideApprovedBy'   => $existing->overrideApprovedBy,
                'overrideReason'       => $existing->overrideReason,
            ]
        );
        $this->repository->appendEvent(
            $existing->id, 'user_trust_revoked', 'info',
            sprintf('User #%d revoked sender trust.', $actorUserId), $actorUserId
        );
    }

    /**
     * Records a negative security incident and transitions the target to `untrusted`.
     *
     * @param array{
     *     mailboxId?: ?int,
     *     sourceEmail?: ?string,
     *     messageUid?: ?string,
     *     relatedIp?: ?string,
     *     details?: array<string, mixed>,
     *     occurredAt?: ?string
     * } $context
     */
    public function recordSecurityIncident(
        string $targetType,
        string $targetValue,
        string $eventType,
        string $summary,
        int $actorUserId = 1,
        array $context = [],
    ): MailReputationTarget {
        $norm = $this->normalizeTarget($targetType, $targetValue);
        $relatedIp = $context['relatedIp'] ?? null;
        $validRelatedIp = $relatedIp !== null && filter_var($relatedIp, FILTER_VALIDATE_IP) !== false;
        $ipId = ($norm['type'] === 'domain' && $validRelatedIp)
            ? $this->ensureObservedIpTarget((string) $relatedIp, $actorUserId)
            : null;

        $nowTimestamp = $context['occurredAt'] ?? date(self::SQL_TS_FORMAT);
        $existing = $this->repository->findTarget($norm['type'], $norm['value']);
        $overrideMode = $existing !== null ? $existing->adminOverride : ReputationOverrideMode::None;

        $reputationId = $this->repository->upsertTarget(
            $norm['type'], $norm['value'], $existing !== null && $existing->userTrusted,
            ReputationStatus::Untrusted, $overrideMode, ReputationStatus::Untrusted,
            [
                'actorUserId'          => $actorUserId,
                'relatedTargetId'      => $ipId ?? $existing?->relatedTargetId,
                'incidentsWindowCount' => ($existing !== null ? $existing->incidentsWindowCount : 0) + 1,
                'lastIncidentAt'       => $nowTimestamp,
                'lastIncidentSummary'  => $summary,
                'overrideApprovedAt'   => $existing?->overrideApprovedAt,
                'overrideApprovedBy'   => $existing?->overrideApprovedBy,
                'overrideReason'       => $existing?->overrideReason,
            ]
        );
        $this->repository->appendEvent($reputationId, $eventType, 'high', $summary, $actorUserId, [
            'mailboxId'   => $context['mailboxId'] ?? null,
            'sourceEmail' => $context['sourceEmail'] ?? null,
            'messageUid'  => $context['messageUid'] ?? null,
            'details'     => $context['details'] ?? [],
            'occurredAt'  => $nowTimestamp,
        ]);

        return $this->refreshTargetState($norm['type'], $norm['value'], $actorUserId);
    }

    /** Applies a Panel administrator override (`timestamped_trusted`, `permanent_trusted`, `force_blocked`, `none`). */
    public function applyAdminOverride(
        string $targetType, string $targetValue, ReputationOverrideMode $mode,
        int $adminUserId, string $reason = '', ?string $approvedAt = null,
    ): MailReputationTarget {
        $norm = $this->normalizeTarget($targetType, $targetValue);
        $existing = $this->repository->findTarget($norm['type'], $norm['value']);
        $stamp = $mode === ReputationOverrideMode::None ? null : ($approvedAt ?? date(self::SQL_TS_FORMAT));
        $stats = $existing !== null
            ? $this->repository->getNegativeIncidentStats($existing->id, $this->effectiveLookbackDays())
            : ['count' => 0, 'latestAt' => null, 'latestSummary' => null];
        $userTrusted = $existing !== null && $existing->userTrusted;
        $evaluated = MailReputationTarget::evaluateStatuses(
            $userTrusted, $stats['count'], $mode, $stamp, $stats['latestAt']
        );

        $reputationId = $this->repository->upsertTarget(
            $norm['type'], $norm['value'], $userTrusted, $evaluated['computed'], $mode, $evaluated['effective'],
            [
                'actorUserId'          => $adminUserId,
                'relatedTargetId'      => $existing?->relatedTargetId,
                'incidentsWindowCount' => $stats['count'],
                'lastIncidentAt'       => $stats['latestAt'],
                'lastIncidentSummary'  => $stats['latestSummary'],
                'overrideApprovedAt'   => $stamp,
                'overrideApprovedBy'   => $mode === ReputationOverrideMode::None ? null : $adminUserId,
                'overrideReason'       => $reason !== '' ? $reason : null,
            ]
        );
        $this->repository->appendEvent(
            $reputationId, 'admin_override', 'notice',
            sprintf('Administrator #%d set override mode to `%s`.', $adminUserId, $mode->value),
            $adminUserId,
            [
                'details'    => ['mode' => $mode->value, 'reason' => $reason],
                'occurredAt' => $stamp ?? date(self::SQL_TS_FORMAT),
            ]
        );

        return $this->refreshTargetState($norm['type'], $norm['value'], $adminUserId);
    }

    public function isRemoteImagesAllowed(string $senderEmail, ?string $senderIp = null): bool
    {
        $cleanEmail = strtolower(trim($senderEmail));
        $atPos = strrpos($cleanEmail, '@');
        $domain = $atPos !== false ? trim(substr($cleanEmail, $atPos + 1)) : $cleanEmail;

        $globalVerdict = $this->resolveGlobalControlPlaneVerdict($cleanEmail, $domain, $senderIp);
        if ($globalVerdict !== null) {
            return $globalVerdict;
        }
        if ($this->isIpBlockedOrUntrusted($senderIp)) {
            return false;
        }

        $target = $this->refreshIfPresent('email', $cleanEmail)
            ?? ($domain !== '' ? $this->refreshIfPresent('domain', $domain) : null);

        return $target !== null && $target->effectiveStatus->allowsRemoteImages();
    }

    private function resolveGlobalControlPlaneVerdict(
        string $cleanEmail,
        string $domain,
        ?string $senderIp
    ): ?bool {
        if ($senderIp !== null && filter_var($senderIp, FILTER_VALIDATE_IP) !== false) {
            $globalIp = $this->repository->findGlobalOverrideTarget('ip', $senderIp);
            if ($globalIp !== null && !$globalIp->effectiveStatus->allowsRemoteImages()) {
                return false;
            }
        }
        $globalTarget = ($cleanEmail !== '' ? $this->repository->findGlobalOverrideTarget('email', $cleanEmail) : null)
            ?? ($domain !== '' ? $this->repository->findGlobalOverrideTarget('domain', $domain) : null);

        return $globalTarget?->effectiveStatus->allowsRemoteImages();
    }

    private function isIpBlockedOrUntrusted(?string $senderIp): bool
    {
        if ($senderIp === null || filter_var($senderIp, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $ipTarget = $this->refreshIfPresent('ip', $senderIp);

        return $ipTarget !== null
            && in_array($ipTarget->effectiveStatus, [ReputationStatus::Untrusted, ReputationStatus::Blocked], true);
    }

    private function refreshIfPresent(string $type, string $value): ?MailReputationTarget
    {
        $existing = $this->repository->findTarget($type, $value);
        if ($existing === null) {
            return null;
        }

        return $this->refreshTargetState($type, $value, 1);
    }

    /** Re-evaluates computed/effective status against the active rolling lookback window. */
    public function refreshTargetState(string $type, string $value, int $actorUserId = 1): MailReputationTarget
    {
        $existing = $this->repository->findTarget($type, $value);
        if ($existing === null) {
            return new MailReputationTarget(
                0,
                $type,
                $value,
                false,
                ReputationStatus::Neutral,
                ReputationOverrideMode::None,
                ReputationStatus::Neutral
            );
        }

        $stats = $this->repository->getNegativeIncidentStats($existing->id, $this->effectiveLookbackDays());
        $evaluated = MailReputationTarget::evaluateStatuses(
            $existing->userTrusted,
            $stats['count'],
            $existing->adminOverride,
            $existing->overrideApprovedAt,
            $stats['latestAt']
        );

        $needsSync = $evaluated['computed'] !== $existing->computedStatus
            || $evaluated['effective'] !== $existing->effectiveStatus
            || $stats['count'] !== $existing->incidentsWindowCount
            || $stats['latestAt'] !== $existing->lastIncidentAt;

        if (!$needsSync) {
            return $existing;
        }

        $this->repository->upsertTarget(
            $existing->targetType,
            $existing->targetValue,
            $existing->userTrusted,
            $evaluated['computed'],
            $existing->adminOverride,
            $evaluated['effective'],
            [
                'actorUserId'          => $actorUserId,
                'relatedTargetId'      => $existing->relatedTargetId,
                'incidentsWindowCount' => $stats['count'],
                'lastIncidentAt'       => $stats['latestAt'],
                'lastIncidentSummary'  => $stats['latestSummary'],
                'overrideApprovedAt'   => $existing->overrideApprovedAt,
                'overrideApprovedBy'   => $existing->overrideApprovedBy,
                'overrideReason'       => $existing->overrideReason,
            ]
        );

        return $this->repository->findTarget($type, $value) ?? $existing;
    }

    private function ensureObservedIpTarget(string $ip, int $actorUserId): int
    {
        $cleanIp = trim($ip);
        $existing = $this->repository->findTarget('ip', $cleanIp);
        if ($existing !== null) {
            return $existing->id;
        }

        return $this->repository->upsertTarget(
            'ip',
            $cleanIp,
            false,
            ReputationStatus::Neutral,
            ReputationOverrideMode::None,
            ReputationStatus::Neutral,
            ['actorUserId' => $actorUserId]
        );
    }

    /** @return array{type: string, value: string} */
    private function normalizeTarget(string $requestedType, string $rawValue): array
    {
        $clean = strtolower(trim($rawValue, " \t\n\r\0\x0B<>\"'"));
        if ($requestedType === 'ip' || filter_var($clean, FILTER_VALIDATE_IP) !== false) {
            return ['type' => 'ip', 'value' => $clean];
        }
        $resolvedType = 'domain';
        $resolvedVal = $clean;
        if (str_contains($clean, '@')) {
            $domainPart = substr($clean, (int) strrpos($clean, '@') + 1);
            $isFreemail = in_array($domainPart, WebmailTrustedSenderService::PUBLIC_FREEMAIL_DOMAINS, true);
            if ($requestedType === 'email' || ($requestedType === 'auto' && $isFreemail)) {
                $resolvedType = 'email';
            } else {
                $resolvedVal = $domainPart;
            }
        }

        return ['type' => $resolvedType, 'value' => $resolvedVal];
    }

    private function effectiveLookbackDays(): int
    {
        return max(1, $this->lookbackDays);
    }
}
