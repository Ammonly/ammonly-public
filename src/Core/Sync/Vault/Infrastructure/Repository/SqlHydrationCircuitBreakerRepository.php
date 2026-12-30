<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Shared MariaDB/SQLite sliding-window persistence for `HydrationCircuitBreakerService`
 * backed by Control-Plane `t1_core_ephemeral_leases` (`principal_type = 'circuit_breaker'`,
 * `status = 'expired'`, `special_access = 0`) so rate limits hold across PHP-FPM and CLI workers.
 *
 * @package App\Core\Sync\Vault\Infrastructure\Repository
 */
final readonly class SqlHydrationCircuitBreakerRepository
{
    private const string PRINCIPAL_TYPE_CB = 'circuit_breaker';
    private const string GRANT_KIND_SLOT = 'hydration_cb_slot';
    private const string TS_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private ?PDO $panelPdo = null,
    ) {
    }

    public function isPersistentStoreAvailable(): bool
    {
        if (!$this->panelPdo instanceof PDO) {
            return false;
        }
        $table = AppTier::controlPlane()->coreTable('ephemeral_leases');

        return SqlTableSchemaHelper::tableExists($this->panelPdo, $table);
    }

    /**
     * Atomically evaluates per-principal cooldown and per-tier 60s ceiling in shared DB storage.
     *
     * @return ?string Null when allowed and recorded; `'principal_cooldown'` or `'circuit_breaker_open'` when denied.
     */
    public function evaluateAndRecordShared(
        AppTier $onDemandTier,
        string $principalKey,
        int $cooldownSeconds,
        int $perMinuteCap,
        int $nowUnix,
    ): ?string {
        if (!$this->panelPdo instanceof PDO || !$this->isPersistentStoreAvailable()) {
            return null;
        }

        $table = AppTier::controlPlane()->coreTable('ephemeral_leases');
        $quoted = SqlIdentifierValidator::quote($table);
        $tierSelector = mb_substr($onDemandTier->value, 0, 32);
        $principalHash = hash('sha256', $onDemandTier->value . ':' . strtolower(trim($principalKey)));
        $pruneCutoff = gmdate(self::TS_FORMAT, $nowUnix - max(3600, $cooldownSeconds + 120));
        $windowCutoff = gmdate(self::TS_FORMAT, $nowUnix - 60);
        $nowTs = gmdate(self::TS_FORMAT, $nowUnix);
        $expiresTs = gmdate(self::TS_FORMAT, $nowUnix + max(60, $cooldownSeconds));

        $startedTx = !$this->panelPdo->inTransaction();
        if ($startedTx) {
            $this->panelPdo->beginTransaction();
        }

        try {
            $this->pruneExpiredSlots($quoted, $pruneCutoff);
            $denial = null;
            if (
                $cooldownSeconds > 0
                && $this->hasRecentPrincipalHit($quoted, $tierSelector, $principalHash, $nowUnix - $cooldownSeconds)
            ) {
                $denial = 'principal_cooldown';
            } elseif ($this->countTierWindowHits($quoted, $tierSelector, $windowCutoff) >= $perMinuteCap) {
                $denial = 'circuit_breaker_open';
            } else {
                $this->insertRateSlot($quoted, $tierSelector, $principalHash, $nowTs, $expiresTs);
            }
            $this->commitIfStarted($startedTx);

            return $denial;
        } catch (Exception $e) {
            if ($startedTx && $this->panelPdo->inTransaction()) {
                $this->panelPdo->rollBack();
            }

            throw $e;
        }
    }

    private function pruneExpiredSlots(string $quotedTable, string $pruneCutoff): void
    {
        $this->panelPdo?->prepare(
            "DELETE FROM {$quotedTable} WHERE `principal_type` = :pt AND `created_at` <= :cutoff"
        )->execute([
            ':pt'     => self::PRINCIPAL_TYPE_CB,
            ':cutoff' => $pruneCutoff,
        ]);
    }

    private function hasRecentPrincipalHit(
        string $quotedTable,
        string $tierSelector,
        string $principalHash,
        int $cutoffUnix,
    ): bool {
        if (!$this->panelPdo instanceof PDO) {
            return false;
        }
        $stmt = $this->panelPdo->prepare(
            "SELECT 1 FROM {$quotedTable} "
            . 'WHERE `principal_type` = :pt AND `grant_selector` = :gs '
            . 'AND `session_id_hash` = :sh AND `created_at` > :cutoff LIMIT 1'
        );
        $stmt->execute([
            ':pt'     => self::PRINCIPAL_TYPE_CB,
            ':gs'     => $tierSelector,
            ':sh'     => $principalHash,
            ':cutoff' => gmdate(self::TS_FORMAT, $cutoffUnix),
        ]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }

    private function countTierWindowHits(string $quotedTable, string $tierSelector, string $windowCutoff): int
    {
        if (!$this->panelPdo instanceof PDO) {
            return 0;
        }
        $stmt = $this->panelPdo->prepare(
            "SELECT COUNT(*) FROM {$quotedTable} "
            . 'WHERE `principal_type` = :pt AND `grant_selector` = :gs AND `created_at` > :cutoff'
        );
        $stmt->execute([
            ':pt'     => self::PRINCIPAL_TYPE_CB,
            ':gs'     => $tierSelector,
            ':cutoff' => $windowCutoff,
        ]);
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $count;
    }

    private function insertRateSlot(
        string $quotedTable,
        string $tierSelector,
        string $principalHash,
        string $nowTs,
        string $expiresTs,
    ): void {
        $slotUuid = sprintf(
            '%08s-%04s-4%03s-8%03s-%012s',
            bin2hex(random_bytes(4)),
            bin2hex(random_bytes(2)),
            substr(bin2hex(random_bytes(2)), 0, 3),
            substr(bin2hex(random_bytes(2)), 0, 3),
            bin2hex(random_bytes(6))
        );
        $this->panelPdo?->prepare(
            "INSERT INTO {$quotedTable} "
            . '(`lease_uuid`, `principal_type`, `grant_selector`, `grant_kind`, `session_id_hash`, '
            . "`status`, `expires_at`, `special_access`, `created_at`, `updated_at`) "
            . "VALUES (:lu, :pt, :gs, :gk, :sh, 'expired', :exp, 0, :now, :now2)"
        )->execute([
            ':lu'   => $slotUuid,
            ':pt'   => self::PRINCIPAL_TYPE_CB,
            ':gs'   => $tierSelector,
            ':gk'   => self::GRANT_KIND_SLOT,
            ':sh'   => $principalHash,
            ':exp'  => $expiresTs,
            ':now'  => $nowTs,
            ':now2' => $nowTs,
        ]);
    }

    private function commitIfStarted(bool $startedTx): void
    {
        if ($startedTx && $this->panelPdo instanceof PDO && $this->panelPdo->inTransaction()) {
            $this->panelPdo->commit();
        }
    }
}
