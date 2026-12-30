<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Control-Plane (`panel`) Active Lease Registry backed by `t1_core_ephemeral_leases`.
 *
 * Tracks currently active hydrated customer sessions on subordinate `On-Demand` tiers so
 * `PanelOnDemandHydrationOrchestrator` can push live `Persistent -> On-Demand` updates
 * exclusively to online sessions (`< 1 s`) while dropping events for offline users (`0` resting PII).
 */
final readonly class SqlControlPlaneActiveLeaseRegistry
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';
    private const string GRANT_KIND_ACTIVE_PUSH = 'active_session_push';

    private const array CANDIDATE_EMAIL_KEYS = [
        'contact_email',
        'requester_email',
        'buyer_email',
        'customer_email',
        'recipient_email',
        'email',
    ];

    public function __construct(
        private ?PDO $panelPdo = null,
    ) {
    }

    /**
     * Extracts normalized recipient email candidates from an outbound business record payload.
     *
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    public static function extractCandidateRecipientEmails(array $payload): array
    {
        $emails = [];
        foreach (self::CANDIDATE_EMAIL_KEYS as $key) {
            $raw = isset($payload[$key]) && is_scalar($payload[$key]) ? strtolower(trim((string) $payload[$key])) : '';
            if ($raw !== '' && filter_var($raw, FILTER_VALIDATE_EMAIL) !== false) {
                $emails[$raw] = $raw;
            }
        }

        return array_values($emails);
    }

    /**
     * Registers or refreshes an active hydrated customer session lease on Control Plane.
     */
    public function registerActiveSessionLease(
        AppTier $onDemandTier,
        string $leaseUuid,
        string $actorEmail,
        int $sourceActorId,
        string $expiresAt,
    ): void {
        $cleanLease = trim($leaseUuid);
        $cleanEmail = strtolower(trim($actorEmail));
        $table = $this->resolveControlPlaneLeasesTable();
        if ($table === null || $this->panelPdo === null || $cleanLease === '' || $cleanEmail === '') {
            return;
        }

        $quoted = SqlIdentifierValidator::quote($table);
        $emailHash = hash('sha256', $cleanEmail);
        $tierSelector = mb_substr($onDemandTier->value, 0, 32);
        $expMicro = $this->normalizeExpiresMicro($expiresAt);
        $now = gmdate(self::TS_MICRO);
        $safeActorId = max(1, $sourceActorId);

        $stmt = $this->panelPdo->prepare("SELECT `id` FROM {$quoted} WHERE `lease_uuid` = :lu LIMIT 1");
        $stmt->execute([':lu' => $cleanLease]);
        $existingId = $stmt->fetchColumn();
        $stmt->closeCursor();

        if ($existingId !== false) {
            $this->panelPdo->prepare(
                "UPDATE {$quoted} SET `actor_id` = :aid, `grant_selector` = :gs, `grant_kind` = :gk, "
                . "`session_id_hash` = :sh, `status` = 'ready', `hydrated_at` = :hyd, `expires_at` = :exp, "
                . '`special_access` = 1, `updated_at` = :now WHERE `lease_uuid` = :lu'
            )->execute([
                ':aid' => $safeActorId, ':gs' => $tierSelector, ':gk' => self::GRANT_KIND_ACTIVE_PUSH,
                ':sh' => $emailHash, ':hyd' => $now, ':exp' => $expMicro, ':now' => $now, ':lu' => $cleanLease,
            ]);

            return;
        }

        $this->panelPdo->prepare(
            "INSERT INTO {$quoted} (`lease_uuid`, `principal_type`, `actor_id`, `grant_selector`, `grant_kind`, "
            . '`session_id_hash`, `status`, `hydrated_at`, `expires_at`, `special_access`, `created_at`, `updated_at`) '
            . "VALUES (:lu, 'authenticated_session', :aid, :gs, :gk, :sh, 'ready', :hyd, :exp, 1, :now, :now2)"
        )->execute([
            ':lu' => $cleanLease, ':aid' => $safeActorId, ':gs' => $tierSelector,
            ':gk' => self::GRANT_KIND_ACTIVE_PUSH, ':sh' => $emailHash, ':hyd' => $now,
            ':exp' => $expMicro, ':now' => $now, ':now2' => $now,
        ]);
    }

    public function evictLease(string $leaseUuid): void
    {
        $cleanLease = trim($leaseUuid);
        $table = $this->resolveControlPlaneLeasesTable();
        if ($table === null || $this->panelPdo === null || $cleanLease === '') {
            return;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $this->panelPdo->prepare(
            "UPDATE {$quoted} SET `status` = 'evicted', `special_access` = 0, `updated_at` = :now "
            . 'WHERE `lease_uuid` = :lu'
        )->execute([':now' => gmdate(self::TS_MICRO), ':lu' => $cleanLease]);
    }

    /**
     * Finds active non-expired hydrated session leases on `$onDemandTier` matching `$candidateEmails`.
     *
     * @param list<string> $candidateEmails
     * @return list<array{lease_uuid: string, actor_id: int, expires_at: string}>
     */
    public function findActiveLeasesForEmails(AppTier $onDemandTier, array $candidateEmails): array
    {
        $table = $this->resolveControlPlaneLeasesTable();
        if ($table === null || $this->panelPdo === null || $candidateEmails === []) {
            return [];
        }
        $hashes = [];
        foreach ($candidateEmails as $em) {
            $clean = strtolower(trim($em));
            if ($clean !== '') {
                $hashes[] = hash('sha256', $clean);
            }
        }
        $uniqueHashes = array_values(array_unique($hashes));
        if ($uniqueHashes === []) {
            return [];
        }

        $quoted = SqlIdentifierValidator::quote($table);
        $ph = implode(', ', array_fill(0, count($uniqueHashes), '?'));
        $stmt = $this->panelPdo->prepare(
            "SELECT `lease_uuid`, `actor_id`, `expires_at` FROM {$quoted} "
            . "WHERE `special_access` = 1 AND `principal_type` = 'authenticated_session' "
            . "AND `grant_selector` = ? AND `status` = 'ready' AND `expires_at` > ? "
            . "AND `session_id_hash` IN ({$ph}) ORDER BY `id` DESC LIMIT 10"
        );
        $stmt->execute([mb_substr($onDemandTier->value, 0, 32), gmdate(self::TS_MICRO), ...$uniqueHashes]);

        $leases = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $uuid = trim((string) ($row['lease_uuid'] ?? ''));
            if ($uuid !== '') {
                $leases[] = [
                    'lease_uuid' => $uuid,
                    'actor_id'   => max(1, (int) ($row['actor_id'] ?? 1)),
                    'expires_at' => (string) ($row['expires_at'] ?? ''),
                ];
            }
        }

        return $leases;
    }

    private function resolveControlPlaneLeasesTable(): ?string
    {
        if ($this->panelPdo === null) {
            return null;
        }
        $table = AppTier::controlPlane()->coreTable('ephemeral_leases');

        return SqlTableSchemaHelper::tableExists($this->panelPdo, $table) ? $table : null;
    }

    private function normalizeExpiresMicro(string $raw): string
    {
        $ts = trim($raw) !== '' ? strtotime(trim($raw) . ' UTC') : false;

        return gmdate(self::TS_MICRO, $ts !== false ? $ts : (time() + 1800));
    }
}
